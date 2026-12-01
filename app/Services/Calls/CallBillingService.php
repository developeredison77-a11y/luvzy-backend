<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Jobs\SettleCallAtFundedHorizon;
use App\Models\CallSession;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Wallet\CallEarningsReceivableService;
use App\Services\Wallet\HostEarningsCreditService;
use App\Services\Wallet\InsufficientWalletBalance;
use App\Services\Wallet\MemberWalletService;
use App\Services\Wallet\RevenueShareCalculator;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Prepaid per-started-minute billing for ongoing calls.
 *
 * Minute 1 is charged on accept; minute n+1 is charged once elapsed time since answer reaches n x 60s.
 * Every charge debits the caller's coin wallet and credits the host's earnings wallet with ledger keys derived
 * from the call id and minute number, so replays, retries and concurrent sweeps can never double charge.
 */
final class CallBillingService
{
    public function __construct(
        private readonly MemberWalletService $wallets,
        private readonly HostEarningsCreditService $earnings,
        private readonly RevenueShareCalculator $revenue,
    ) {}

    /**
     * Apply connection staleness and bill every minute that has started, under a row lock.
     * Ends the call when the caller cannot fund the next minute or a participant went silent.
     */
    public function settle(CallSession $call, ?CarbonInterface $now = null): CallSession
    {
        $now = ($now ?? now())->toImmutable();

        return DB::transaction(function () use ($call, $now): CallSession {
            $locked = $this->lockParticipantsAndCall((int) $call->getKey());
            if ($locked->status !== CallSession::STATUS_ONGOING || $locked->answered_at === null) {
                return $locked;
            }
            if ($locked->caller_id === null || $locked->callee_id === null) {
                return $this->finish($locked, CallSession::STATUS_ENDED, 'connection_lost', $now, null);
            }

            $staleAt = $this->staleAt($locked, $now);
            $effective = $staleAt ?? $now;
            if ($effective->lt($locked->answered_at)) {
                $effective = $locked->answered_at;
            }

            if ($locked->is_billable) {
                // Microsecond precision: minute n+1 is due only once elapsed >= n x 60 s exactly; 59.15 s is still minute 1.
                $elapsedMicro = $this->microseconds($effective) - $this->microseconds($locked->answered_at);
                $due = intdiv(max(0, $elapsedMicro), 60_000_000) + 1;
                while ($locked->billed_minutes < $due) {
                    if (! $this->chargeMinute($locked, $locked->billed_minutes + 1)) {
                        return $this->finish($locked, CallSession::STATUS_ENDED, 'insufficient_balance', $locked->funded_until ?? $effective, null);
                    }
                }
            }

            if ($staleAt !== null) {
                return $this->finish($locked, CallSession::STATUS_ENDED, 'connection_lost', $effective, null);
            }

            return $locked;
        }, attempts: 3);
    }

    /** Lock participants in a stable order before the call and wallet. Must run inside a transaction. */
    public function lockParticipantsAndCall(int $id): CallSession
    {
        $known = CallSession::query()->findOrFail($id, ['id', 'caller_id', 'callee_id']);
        $ids = array_values(array_unique(array_filter([(int) $known->caller_id, (int) $known->callee_id])));
        sort($ids, SORT_NUMERIC);
        User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        $locked = CallSession::query()->lockForUpdate()->findOrFail($id);
        $actual = array_values(array_unique(array_filter([(int) $locked->caller_id, (int) $locked->callee_id])));
        if (array_diff($actual, $ids) !== []) {
            throw new \RuntimeException('Call participants changed while acquiring locks; retry settlement.');
        }

        return $locked;
    }

    /**
     * Charge one prepaid minute (caller debit and host credit) and advance the funded horizon.
     * Returns false, changing nothing, when the caller cannot pay. Caller holds the participant and call locks.
     */
    public function chargeMinute(CallSession $call, int $minute): bool
    {
        $rate = (int) $call->rate_coins_per_minute;
        $callId = (string) $call->getKey();
        // A chargeback paused this caller's spending: the next minute is not charged and the call ends.
        // Use a current locking read: a previous consistent read may have established an older MySQL snapshot.
        $caller = User::query()->whereKey($call->caller_id)->lockForUpdate()->first(['coin_spending_paused_at']);
        if ($caller === null || $caller->coin_spending_paused_at !== null) {
            return false;
        }

        try {
            $this->wallets->debit(
                $this->wallets->coinWallet((int) $call->caller_id),
                $rate,
                "call:{$call->getKey()}:minute:{$minute}",
                'call_minute',
                $callId,
                ucfirst($call->type)." call minute {$minute}",
            );
        } catch (InsufficientWalletBalance) {
            return false;
        }

        $paise = $this->creditHost($call, $minute);

        $call->forceFill([
            'billed_minutes' => $minute,
            'coins_charged' => (int) $call->coins_charged + $rate,
            'host_earnings_paise' => (int) $call->host_earnings_paise + $paise,
            'funded_until' => $call->answered_at?->addSeconds($minute * 60),
        ])->save();

        $this->scheduleSettleAtHorizon($call);

        return true;
    }

    /**
     * Settle the call on the server exactly when this paid minute runs out: it charges the next minute, or ends the call
     * at once when the caller cannot pay (even if the coins were spent elsewhere meanwhile and neither app checks in:
     * closed tab, frozen or modified client). Queued after commit; a queue outage only loses this backstop (heartbeats,
     * the sweeper and token expiry remain).
     */
    private function scheduleSettleAtHorizon(CallSession $call): void
    {
        if ($call->funded_until === null) {
            return;
        }

        $callId = (int) $call->getKey();
        // Queue delays are whole seconds (rounded down), so round up: the job must never run before the paid time is over.
        $at = CarbonImmutable::instance($call->funded_until);
        $at = $at->micro > 0 ? $at->addSecond()->startOfSecond() : $at;
        DB::afterCommit(static function () use ($callId, $at): void {
            try {
                SettleCallAtFundedHorizon::dispatch($callId)->delay($at);
            } catch (Throwable $exception) {
                Log::error('Call end at paid horizon could not be queued.', ['call_id' => $callId, 'exception' => $exception::class]);
            }
        });
    }

    /** Reverse prepaid minutes that had not begun when a trusted provider leave occurred.
     * Caller holds the participants and call row locks. Ledger entries are append-only; each reversed minute is unique.
     */
    public function reconcileProviderLeave(CallSession $call, CarbonInterface $leftAt): void
    {
        if (! $call->is_billable || $call->answered_at === null || $call->caller_id === null || $call->callee_id === null) {
            return;
        }
        // Agora reports whole seconds. Use the end of that second to avoid refunding a minute
        // which may already have started inside the same reported second.
        $latestPossibleLeave = CarbonImmutable::instance($leftAt)->endOfSecond();
        $elapsed = max(0, $this->microseconds($latestPossibleLeave) - $this->microseconds($call->answered_at));
        $due = intdiv($elapsed, 60_000_000) + 1;
        if ($due >= $call->billed_minutes) {
            return;
        }

        $callerWallet = $this->wallets->coinWallet((int) $call->caller_id, true);
        $hostWallet = $this->wallets->earningsWallet((int) $call->callee_id, true);
        for ($minute = (int) $call->billed_minutes; $minute > $due; $minute--) {
            $key = "call:{$call->getKey()}:minute:{$minute}";
            $charge = WalletLedgerEntry::query()->where('idempotency_key', $key)->firstOrFail();
            $earning = WalletLedgerEntry::query()->where('idempotency_key', $key.':earning')->first();
            $coins = (int) $charge->units;
            $paise = (int) ($earning?->units ?? 0);
            $recoverNow = min($paise, app(CallEarningsReceivableService::class)->recoverable($hostWallet));
            $receivable = $paise - $recoverNow;
            $this->wallets->credit($callerWallet, $coins, $key.':reversal', 'call_minute_reversal', (string) $call->getKey(), "Refund for unstarted call minute {$minute}.");
            if ($recoverNow > 0) {
                $this->wallets->debit($hostWallet, $recoverNow, $key.':earning:reversal', 'call_earning_recovery', (string) $call->getKey(), "Recovery of unearned call minute {$minute}.");
            }
            DB::table('call_minute_reversals')->insert([
                'call_session_id' => $call->getKey(), 'host_user_id' => $call->callee_id,
                'minute' => $minute, 'coins' => $coins, 'host_paise' => $paise,
                'receivable_paise' => $receivable, 'recovered_paise' => 0, 'created_at' => now(),
            ]);
            $call->coins_charged -= $coins;
            $call->host_earnings_paise -= $paise;
        }
        $call->billed_minutes = $due;
        $call->funded_until = $call->answered_at->addSeconds($due * 60);
        $call->save();
    }

    /** Move a call to a terminal state. A billable call never ends beyond its funded horizon. */
    public function finish(CallSession $call, string $status, ?string $reason, CarbonInterface $endedAt, ?int $endedByUserId): CallSession
    {
        $endedAt = CarbonImmutable::instance($endedAt);
        if ($call->answered_at !== null && $endedAt->lt($call->answered_at)) {
            $endedAt = $call->answered_at;
        }
        if ($call->is_billable && $call->funded_until !== null && $endedAt->gt($call->funded_until)) {
            $endedAt = $call->funded_until;
        }

        $call->forceFill([
            'status' => $status,
            'end_reason' => $reason,
            'ended_at' => $endedAt,
            'ended_by_user_id' => $endedByUserId,
        ])->save();

        // The single terminal writer for billed calls: ban the Agora channel once the transition commits.
        app(AgoraChannelControlService::class)->queueBan($call);

        return $call;
    }

    private function creditHost(CallSession $call, int $minute): int
    {
        if ($call->commission_percentage === null || $call->callee_id === null) {
            return 0;
        }
        // The coin value is a snapshot taken when the call was created. Without one nothing is credited: falling
        // back to today's setting would price a past call at a different rate than the one the member saw.
        if ($call->coin_value_micro_inr === null) {
            Log::warning('Call host earnings skipped because the call has no coin value snapshot.', ['call_id' => $call->getKey(), 'minute' => $minute]);

            return 0;
        }

        // Same split as chat packs: the host's plan share (30%) of this minute's revenue; the rest is the company's.
        $paise = $this->revenue->split((int) $call->rate_coins_per_minute, (string) $call->commission_percentage, (int) $call->coin_value_micro_inr)->hostPaise;

        $entry = $this->earnings->credit(
            (int) $call->callee_id,
            $paise,
            "call:{$call->getKey()}:minute:{$minute}:earning",
            'call_minute_earning',
            (string) $call->getKey(),
            ucfirst($call->type)." call minute {$minute} host share",
        );

        return $entry === null ? 0 : $paise;
    }

    /** The earliest last-seen time among participants silent for longer than the stale threshold, if any. */
    private function staleAt(CallSession $call, CarbonImmutable $now): ?CarbonImmutable
    {
        $cutoff = $now->subSeconds(max(1, (int) config('agora.heartbeat_stale', 60)));
        $stale = [];
        foreach ([$call->caller_last_seen_at, $call->callee_last_seen_at] as $seen) {
            $seen ??= $call->answered_at;
            if ($seen !== null && $seen->lt($cutoff)) {
                $stale[] = $seen;
            }
        }

        if ($stale === []) {
            return null;
        }

        usort($stale, fn (CarbonInterface $a, CarbonInterface $b): int => $this->microseconds($a) <=> $this->microseconds($b));

        return CarbonImmutable::instance($stale[0]);
    }

    private function microseconds(CarbonInterface $moment): int
    {
        return $moment->getTimestamp() * 1_000_000 + (int) $moment->micro;
    }
}
