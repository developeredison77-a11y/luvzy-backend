<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Jobs\SettleCallAtFundedHorizon;
use App\Models\CallRating;
use App\Models\CallSession;
use App\Models\User;
use App\Models\WalletAccount;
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
 * Minute 1 is charged on accept. Minute n+1 starts once elapsed time since answer exceeds n x 60s, and is funded up to
 * `agora.billing_lookahead` seconds (default 40, always 35..55) before that, so the RTC token horizon extends before Agora's renewal.
 * A prepaid minute that never started is refunded when the call ends. A paid call that ends within `agora.call_grace_seconds`
 * of being answered gets minute 1 refunded too (at most `agora.call_grace_daily_limit` per caller per Asia/Kolkata day). Every charge debits the caller's coin wallet and credits the host's earnings wallet with ledger keys derived
 * from the call id and minute number, so replays, retries and concurrent sweeps can never double charge.
 */
final class CallBillingService
{
    /** Ledger type of the caller's refund for a short call's minute 1 (keeps the call prefix: the wallet refresh skips call postings). */
    public const GRACE_REFUND = 'call_grace_refund';

    /** Ledger type of the host's earning reversal for a short call's minute 1. */
    public const GRACE_EARNING_RECOVERY = 'call_grace_earning_recovery';

    private const GRACE_DAY_TIMEZONE = 'Asia/Kolkata';

    /** A late Agora leave only refunds minute 1 when the call first ended within grace + this slack, so a long call cannot be refunded by a forged early leave. */
    private const GRACE_LATE_LEAVE_SLACK_SECONDS = 10;

    public function __construct(
        private readonly MemberWalletService $wallets,
        private readonly HostEarningsCreditService $earnings,
        private readonly RevenueShareCalculator $revenue,
    ) {}

    /**
     * Apply connection staleness and bill every minute that has started, under a row lock.
     * Ends the call when the caller cannot fund a started minute or a participant went silent. Unless $fundAhead is
     * false (or the call is stale), the next minute is also prepaid once it is within the lookahead window; failing to
     * prepay never ends the call, which stays paid until funded_until.
     */
    public function settle(CallSession $call, ?CarbonInterface $now = null, bool $fundAhead = true, bool $trustedLeave = false): CallSession
    {
        $now = ($now ?? now())->toImmutable();

        return DB::transaction(function () use ($call, $now, $fundAhead, $trustedLeave): CallSession {
            $locked = $this->lockParticipantsAndCall((int) $call->getKey());
            if ($locked->status !== CallSession::STATUS_ONGOING || $locked->answered_at === null) {
                return $locked;
            }
            if ($locked->caller_id === null || $locked->callee_id === null) {
                return $this->finish($locked, CallSession::STATUS_ENDED, 'connection_lost', $now, null);
            }

            // A trusted provider leave (Agora's own timestamp) proves the member was in the channel until then, so heartbeat
            // staleness is not judged: the caller of this method ends the call at the leave time and bills through it.
            $staleAt = $trustedLeave ? null : $this->staleAt($locked, $now);
            $effective = $staleAt ?? $now;
            if ($effective->lt($locked->answered_at)) {
                $effective = $locked->answered_at;
            }

            if ($locked->is_billable) {
                // Microsecond precision: minute n+1 has started only once elapsed > n x 60 s; exactly 60.000000 s is still minute 1.
                $elapsedMicro = max(0, $this->microseconds($effective) - $this->microseconds($locked->answered_at));
                $required = $this->ceilMinutes($elapsedMicro);
                $target = ($staleAt === null && $fundAhead) ? $this->ceilMinutes($elapsedMicro + $this->lookaheadMicro()) : $required;
                while ($locked->billed_minutes < $target) {
                    if (! $this->chargeMinute($locked, $locked->billed_minutes + 1)) {
                        if ($locked->billed_minutes < $required) {
                            return $this->finish($locked, CallSession::STATUS_ENDED, 'insufficient_balance', $locked->funded_until ?? $effective, null);
                        }
                        // Only the prepaid look-ahead failed: the call stays paid until funded_until, where the token and job end it.
                        break;
                    }
                }
            }

            if ($staleAt !== null) {
                // $effective is the latest moment EITHER participant proved the call alive, so ended_at and billing agree.
                // One side silent while the other keeps beating bills on (a caller who mutes heartbeats but keeps media gets
                // no free minutes); only when both went silent are the minutes after that moment refunded.
                return $this->finish($locked, CallSession::STATUS_ENDED, 'connection_lost', $effective, null, $effective);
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
     * closed tab, frozen or modified client). A second job runs one lookahead earlier to prepay the next minute. Queued
     * after commit; a queue outage only loses this backstop (heartbeats, the sweeper and token expiry remain).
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
        $times = [$at];

        // Rounded up to the next second so the prepay job never fires before the window opens.
        $early = CarbonImmutable::instance($call->funded_until)->subSeconds(intdiv($this->lookaheadMicro(), 1_000_000));
        $early = $early->micro > 0 ? $early->addSecond()->startOfSecond() : $early;
        if ($early->isFuture()) {
            $times[] = $early;
        }

        DB::afterCommit(static function () use ($callId, $times): void {
            foreach ($times as $time) {
                try {
                    SettleCallAtFundedHorizon::dispatch($callId)->delay($time);
                } catch (Throwable $exception) {
                    Log::error('Call end at paid horizon could not be queued.', ['call_id' => $callId, 'exception' => $exception::class]);
                }
            }
        });
    }

    /** Reverse prepaid minutes that had not begun when a trusted provider leave occurred.
     * $endedAt (late leave on an ended call) is the call's original end; minute 1 is refunded only if it was within grace + slack of the answer
     * and the caller has not rated the call.
     * Caller holds the participants and call row locks. Ledger entries are append-only; each reversed minute is unique.
     */
    public function reconcileProviderLeave(CallSession $call, CarbonInterface $leftAt, ?CarbonInterface $endedAt = null): void
    {
        if (! $call->is_billable || $call->answered_at === null || $call->caller_id === null) {
            return;
        }
        // Agora reports whole seconds. Use the end of that second to avoid refunding a minute
        // which may already have started inside the same reported second.
        $through = CarbonImmutable::instance($leftAt)->endOfSecond();
        $this->reverseUnstartedMinutes($call, $through);
        // $endedAt is the original end of an already ended call: a long call is not a short call, however early the leave was.
        if ($endedAt !== null) {
            $graceSeconds = max(0, (int) config('agora.call_grace_seconds', 10));
            $limitMicro = ($graceSeconds + self::GRACE_LATE_LEAVE_SLACK_SECONDS) * 1_000_000;
            if ($graceSeconds > 0 && $this->microseconds($endedAt) - $this->microseconds($call->answered_at) > $limitMicro) {
                return;
            }
            // A refunded call never carries a rating (owner decision). The caller already rated this ended call, so it keeps
            // minute 1. Rating takes the same call row lock, and a locking read sees the latest committed rating.
            if (CallRating::query()->where('call_session_id', $call->getKey())->where('skipped', false)->lockForUpdate()->value('id') !== null) {
                return;
            }
        }
        $this->refundShortCall($call, $through);
    }

    /**
     * Refund every prepaid minute that had not started at $through (the latest possible end of the call).
     * Caller holds the participants and call row locks. Ledger entries are append-only; each reversed minute is unique.
     */
    public function reverseUnstartedMinutes(CallSession $call, CarbonInterface $through): void
    {
        // Without a caller there is nobody to refund. A deleted host (callee_id null) only skips the host recovery.
        if ($call->answered_at === null || $call->caller_id === null) {
            return;
        }
        $due = $this->ceilMinutes($this->microseconds($through) - $this->microseconds($call->answered_at));
        if ($due >= $call->billed_minutes) {
            return;
        }

        $callerWallet = $this->wallets->coinWallet((int) $call->caller_id, true);
        $hostWallet = $call->callee_id !== null ? $this->wallets->earningsWallet((int) $call->callee_id, true) : null;
        for ($minute = (int) $call->billed_minutes; $minute > $due; $minute--) {
            $reversed = $this->reverseMinute(
                $call,
                $minute,
                $callerWallet,
                $hostWallet,
                'call_minute_reversal',
                'call_earning_recovery',
                "Refund for unstarted call minute {$minute}.",
                "Recovery of unearned call minute {$minute}.",
            );
            if (! $reversed) {
                // Never block the terminal transition: keep this minute (and the earlier ones) as billed.
                $due = $minute;
                break;
            }
        }
        $call->billed_minutes = $due;
        $call->funded_until = $call->answered_at->addSeconds($due * 60);
        $call->save();
    }

    /**
     * Refund a short paid call: when a billable call ends within `agora.call_grace_seconds` of being answered (inclusive,
     * microsecond precision) and only minute 1 is still billed, minute 1 is refunded to the caller and the host's earning
     * for it is reversed. At most `agora.call_grace_daily_limit` such refunds per caller per Asia/Kolkata day; gifts are
     * never refunded. Idempotent: it reuses the minute 1 reversal keys and zeroes billed_minutes, so a replay is a no-op.
     * Caller holds the participants and call row locks and has already reversed unstarted minutes.
     */
    private function refundShortCall(CallSession $call, CarbonInterface $through): void
    {
        $graceMicro = max(0, (int) config('agora.call_grace_seconds', 10)) * 1_000_000;
        $limit = max(0, (int) config('agora.call_grace_daily_limit', 3));
        if ($graceMicro === 0 || $limit === 0
            || ! $call->is_billable || $call->answered_at === null || $call->caller_id === null
            || (int) $call->billed_minutes !== 1
            || $this->microseconds($through) - $this->microseconds($call->answered_at) > $graceMicro) {
            return;
        }

        $callerWallet = $this->wallets->coinWallet((int) $call->caller_id, true);
        if (! $callerWallet->is_active) {
            Log::warning('Short call refund skipped because the caller coin wallet is inactive.', ['call_id' => $call->getKey()]);

            return;
        }
        // Counted only after the caller wallet row lock, so concurrent ends for the same caller are serialized.
        if ($this->graceRefundsToday($callerWallet) >= $limit) {
            return;
        }
        $hostWallet = null;
        if ($call->callee_id !== null) {
            $hostWallet = $this->wallets->earningsWallet((int) $call->callee_id, true);
            if (! $hostWallet->is_active) {
                Log::warning('Short call refund skipped because the host earnings wallet is inactive.', ['call_id' => $call->getKey()]);

                return;
            }
        }

        $seconds = (int) config('agora.call_grace_seconds', 10);
        $reversed = $this->reverseMinute(
            $call,
            1,
            $callerWallet,
            $hostWallet,
            self::GRACE_REFUND,
            self::GRACE_EARNING_RECOVERY,
            "Refund of call minute 1: call ended within {$seconds} seconds.",
            "Recovery of call minute 1: call ended within {$seconds} seconds.",
        );
        if (! $reversed) {
            return;
        }

        $call->billed_minutes = 0;
        $call->save();
    }

    /**
     * Grace refunds already posted to this caller coin wallet during the current Asia/Kolkata day (by posting time).
     * A locking read: the caller wallet row lock is held, and a plain read could use an older REPEATABLE READ snapshot
     * and miss a refund a concurrent transaction just committed.
     */
    private function graceRefundsToday(WalletAccount $callerWallet): int
    {
        $start = CarbonImmutable::now(self::GRACE_DAY_TIMEZONE)->startOfDay();

        return WalletLedgerEntry::query()
            ->where('wallet_account_id', $callerWallet->getKey())
            ->where('reference_type', self::GRACE_REFUND)
            ->where('created_at', '>=', $start->utc())
            ->where('created_at', '<', $start->addDay()->utc())
            ->lockForUpdate()
            ->count();
    }

    /**
     * Reverse one billed minute: credit the caller, recover what the host can still give back (the rest becomes a
     * receivable) and record the reversal. Returns false, changing nothing, when the minute's charge row is missing.
     * Caller holds the locks and wallet rows. Entries are append-only and keyed by call and minute.
     */
    private function reverseMinute(
        CallSession $call,
        int $minute,
        WalletAccount $callerWallet,
        ?WalletAccount $hostWallet,
        string $callerType,
        string $hostType,
        string $callerReason,
        string $hostReason,
    ): bool {
        $key = "call:{$call->getKey()}:minute:{$minute}";
        $charge = WalletLedgerEntry::query()->where('idempotency_key', $key)->first();
        if ($charge === null) {
            Log::warning('Call minute charge row is missing; the minute is not reversed.', ['call_id' => $call->getKey(), 'minute' => $minute]);

            return false;
        }
        $earning = WalletLedgerEntry::query()->where('idempotency_key', $key.':earning')->first();
        $coins = (int) $charge->units;
        $paise = (int) ($earning?->units ?? 0);
        $recoverNow = $hostWallet === null ? 0 : min($paise, app(CallEarningsReceivableService::class)->recoverable($hostWallet));
        $receivable = $hostWallet === null ? 0 : $paise - $recoverNow;
        $this->wallets->credit($callerWallet, $coins, $key.':reversal', $callerType, (string) $call->getKey(), $callerReason);
        if ($hostWallet !== null && $recoverNow > 0) {
            $this->wallets->debit($hostWallet, $recoverNow, $key.':earning:reversal', $hostType, (string) $call->getKey(), $hostReason);
        }
        DB::table('call_minute_reversals')->insert([
            'call_session_id' => $call->getKey(), 'host_user_id' => $call->callee_id,
            'minute' => $minute, 'coins' => $coins, 'host_paise' => $paise,
            'receivable_paise' => $receivable, 'recovered_paise' => 0, 'created_at' => now(),
        ]);
        $call->coins_charged -= $coins;
        $call->host_earnings_paise -= $paise;

        return true;
    }

    /** Move a call to a terminal state. A billable call never ends beyond its funded horizon. */
    public function finish(CallSession $call, string $status, ?string $reason, CarbonInterface $endedAt, ?int $endedByUserId, ?CarbonInterface $billedThrough = null): CallSession
    {
        $endedAt = CarbonImmutable::instance($endedAt);
        if ($call->answered_at !== null && $endedAt->lt($call->answered_at)) {
            $endedAt = $call->answered_at;
        }
        if ($call->is_billable && $call->funded_until !== null && $endedAt->gt($call->funded_until)) {
            $endedAt = $call->funded_until;
        }

        // Prepaid minutes that never started are refunded; the caller pays only for started minutes.
        if ($call->is_billable && $call->answered_at !== null && $call->caller_id !== null && (int) $call->billed_minutes > 0) {
            $through = $billedThrough ?? $endedAt;
            $this->reverseUnstartedMinutes($call, $through);
            $this->refundShortCall($call, $through);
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

    /**
     * When any participant has been silent for longer than the stale threshold: the latest last-seen time of either
     * participant (the last moment the call was proven alive), never after $now. Null while nobody is stale.
     */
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

        $latest = null;
        foreach ([$call->caller_last_seen_at, $call->callee_last_seen_at] as $seen) {
            $seen ??= $call->answered_at;
            if ($seen !== null && ($latest === null || $this->microseconds($seen) > $this->microseconds($latest))) {
                $latest = $seen;
            }
        }
        $latest = CarbonImmutable::instance($latest ?? $stale[0]);

        return $latest->gt($now) ? $now : $latest;
    }

    /** Started minutes after $micro microseconds: minute n+1 starts only after n x 60 s, so exactly 60 s is still minute 1. */
    private function ceilMinutes(int $micro): int
    {
        return max(1, intdiv(max(0, $micro) + 59_999_999, 60_000_000));
    }

    /** Always 35..55 s: the app renews its token 30 s before expiry, so a smaller (or zero) lookahead would drop calls. */
    private static function clampLookahead(int $seconds): int
    {
        return max(35, min(55, $seconds));
    }

    /** Seconds before a minute starts at which it is prepaid, in microseconds (35..55 s). */
    private function lookaheadMicro(): int
    {
        return self::clampLookahead((int) config('agora.billing_lookahead', 40)) * 1_000_000;
    }

    private function microseconds(CarbonInterface $moment): int
    {
        return $moment->getTimestamp() * 1_000_000 + (int) $moment->micro;
    }
}
