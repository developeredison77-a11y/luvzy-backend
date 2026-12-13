<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\CallSession;
use App\Models\User;
use App\Services\Wallet\EarningsHoldService;
use App\Services\Wallet\HostEarningsCreditService;
use App\Services\Wallet\MemberWalletService;
use App\Services\Wallet\RevenueShareCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Gifts during a paid call: the caller sends coins (directly or by accepting the host's request), the host earns her
 * plan share of them with the call's own snapshots, exactly as for call minutes.
 *
 * Lock order is the one chargeMinute uses: participants (ascending id) -> call -> gift requests -> caller coin wallet
 * -> host earnings wallet. Due minutes are settled first, so the limits are judged on the balance after settlement.
 * Domain failures are returned from the transaction closure and thrown after commit: a settlement that ended the call
 * (or a lazily expired request) is never rolled back by the refusal that followed it.
 */
final class CallGiftService
{
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly CallService $calls,
        private readonly MemberWalletService $wallets,
        private readonly HostEarningsCreditService $earnings,
        private readonly RevenueShareCalculator $revenue,
        private readonly EarningsHoldService $holds,
        private readonly GiftDailyCapService $caps,
        private readonly GiftAmountPolicy $amounts,
    ) {}

    /**
     * Send a gift as the caller. A replay of the same (sender, key) returns the original gift without a second debit.
     *
     * @throws CallException
     * @throws ValidationException when the key was already used for a different gift
     */
    public function send(User $sender, CallSession $call, int $coins, string $idempotencyKey, ?CallGiftRequest $request = null): CallGift
    {
        return $this->give($sender, $call, $coins, $idempotencyKey, $request);
    }

    /**
     * Accept a host's request as the caller, optionally with a different amount. The request row is locked; replaying
     * the same key returns the original gift, any other key on a closed request is 409.
     *
     * @throws CallException
     */
    public function accept(User $caller, CallSession $call, CallGiftRequest $request, ?int $coins, string $idempotencyKey): CallGift
    {
        return $this->give($caller, $call, $coins, $idempotencyKey, $request);
    }

    /**
     * Ask for a gift as the callee. The same amount while a request is pending returns that request; another amount is
     * 409. The caller's balance is never checked or revealed.
     *
     * @throws CallException
     */
    public function request(User $host, CallSession $call, int $coins): CallGiftRequest
    {
        $this->calls->guardParticipant($host, $call);
        $before = $call->status;

        $result = DB::transaction(function () use ($host, $call, $coins, $before): CallGiftRequest|CallException {
            $locked = $this->calls->lockAndSettle((int) $call->getKey());
            $this->announceIfSettled($before, $locked);
            $this->expireDue($locked);

            if ((int) $locked->callee_id !== (int) $host->getKey()) {
                return CallException::giftRequestOnlyHost();
            }
            if (! $this->giftsAllowed($locked)) {
                return CallException::giftUnavailable();
            }
            $min = (int) config('call_gifts.min_coins');
            $max = (int) config('call_gifts.request_max_coins');
            if ($coins < $min || $coins > $max) {
                return CallException::giftAmountInvalid($min, $max);
            }
            // An amount above the admin-set maximum is refused, packages included.
            if (! $this->amounts->allows($coins)) {
                return CallException::giftAboveManualMax($this->amounts->manualMax(), $this->amounts->packages());
            }

            $pending = CallGiftRequest::query()->where('call_session_id', $locked->getKey())
                ->where('status', CallGiftRequest::STATUS_PENDING)->orderBy('id')->lockForUpdate()->first();
            if ($pending !== null) {
                return (int) $pending->coins === $coins ? $pending : CallException::giftRequestPending();
            }

            $last = CallGiftRequest::query()->where('call_session_id', $locked->getKey())->orderByDesc('id')->lockForUpdate()->first();
            $retryAfter = $last === null ? 0 : $this->cooldownRemaining($last);
            if ($retryAfter > 0) {
                return CallException::giftRequestCooldown($retryAfter);
            }

            $created = CallGiftRequest::query()->create([
                'call_session_id' => $locked->getKey(),
                'requested_by_user_id' => $host->getKey(),
                'coins' => $coins,
                'status' => CallGiftRequest::STATUS_PENDING,
                'expires_at' => CarbonImmutable::now()->addSeconds((int) config('call_gifts.request_ttl_seconds')),
            ]);
            $this->announce($locked);

            return $created;
        }, attempts: self::ATTEMPTS);

        $call->refresh();
        if ($result instanceof CallException) {
            throw $result;
        }

        return $result;
    }

    /** The caller declines a pending request. Repeating it is a no-op. @throws CallException */
    public function decline(User $caller, CallSession $call, CallGiftRequest $request): CallGiftRequest
    {
        return $this->close($caller, $call, $request, CallGiftRequest::STATUS_DECLINED);
    }

    /** The host withdraws her own pending request. Repeating it is a no-op. @throws CallException */
    public function cancel(User $host, CallSession $call, CallGiftRequest $request): CallGiftRequest
    {
        return $this->close($host, $call, $request, CallGiftRequest::STATUS_CANCELLED);
    }

    private function give(User $sender, CallSession $call, ?int $coins, string $key, ?CallGiftRequest $request): CallGift
    {
        $this->calls->guardParticipant($sender, $call);
        $before = $call->status;

        $result = DB::transaction(function () use ($sender, $call, $coins, $key, $request, $before): CallGift|CallException|ValidationException {
            $locked = $this->calls->lockAndSettle((int) $call->getKey());
            $this->announceIfSettled($before, $locked);
            $this->expireDue($locked);

            $row = null;
            if ($request !== null) {
                $row = CallGiftRequest::query()->lockForUpdate()->find($request->getKey());
                if ($row === null || (int) $row->call_session_id !== (int) $locked->getKey()) {
                    return CallException::notFound();
                }
            }

            // Current reads: under MySQL REPEATABLE READ a plain read would miss a gift a concurrent retry just committed.
            $findReplay = fn (): ?CallGift => CallGift::query()->where('sender_user_id', $sender->getKey())
                ->where('idempotency_key', $key)->lockForUpdate()->first();
            $resolveReplay = fn (CallGift $replay): CallGift|ValidationException => (int) $replay->call_session_id === (int) $locked->getKey()
                && ($row === null
                    ? $replay->call_gift_request_id === null && (int) $replay->coins === $coins
                    : (int) $replay->call_gift_request_id === (int) $row->getKey())
                ? $replay
                : ValidationException::withMessages(['idempotency_key' => __('errors.calls.gift_idempotency_key_reused')]);
            $replay = $findReplay();
            if ($replay !== null) {
                return $resolveReplay($replay);
            }

            if ((int) $locked->caller_id !== (int) $sender->getKey()) {
                return CallException::giftOnlyCaller();
            }
            if (! $this->giftsAllowed($locked)) {
                return CallException::giftUnavailable();
            }
            if ($row !== null && $row->status !== CallGiftRequest::STATUS_PENDING) {
                return CallException::giftRequestClosed();
            }
            // A host could swap the amount just as the caller taps Accept: a request must be on screen for a moment first.
            if ($row !== null && CarbonImmutable::instance($row->created_at)->addSecond()->gt(CarbonImmutable::now())) {
                return CallException::giftRequestTooNew();
            }
            $coins ??= (int) $row?->coins;
            // Also for a request made under an older, higher maximum: it is judged against today's setting when accepted.
            if ($coins >= (int) config('call_gifts.min_coins') && ! $this->amounts->allows($coins)) {
                return CallException::giftAboveManualMax($this->amounts->manualMax(), $this->amounts->packages());
            }

            // A chargeback paused this caller's spending. The user row is already locked: use a current locking read.
            if ($this->holds->spendingPausedAfterUserLock($sender)) {
                return CallException::conflict(__('errors.wallet.spending_paused'));
            }
            $wallet = $this->wallets->coinWallet($sender, true);
            if (! $wallet->is_active) {
                return CallException::conflict(__('errors.wallet.unavailable'));
            }
            $balance = (int) $wallet->balance_units;
            $min = (int) config('call_gifts.min_coins');
            $max = $balance - (int) config('call_gifts.reserve_coins');
            if ($coins < $min || $coins > $max) {
                return CallException::giftAmountInvalid($min, $max, $balance);
            }

            // Daily caps: the sender's user row is locked, so his gifts run one at a time and this sum is exact.
            $allowance = $this->caps->allowance((int) $sender->getKey(), (int) $locked->callee_id, lock: true);
            if ($coins > $allowance->remaining()) {
                return CallException::giftDailyCapReached($allowance->limit(), $allowance->capCoins(), $allowance->remaining(), $min, $allowance->resetsAt);
            }

            $callId = (string) $locked->getKey();
            $split = $this->revenue->split($coins, (string) $locked->commission_percentage, (int) $locked->coin_value_micro_inr);
            try {
                $gift = CallGift::query()->create([
                    'call_session_id' => $locked->getKey(),
                    'sender_user_id' => $sender->getKey(),
                    'recipient_user_id' => $locked->callee_id,
                    'call_gift_request_id' => $row?->getKey(),
                    'coins' => $coins,
                    'host_paise' => $split->hostPaise,
                    'idempotency_key' => $key,
                ]);
            } catch (QueryException $exception) {
                // A concurrent retry of the same key committed first (unique sender+key): answer with its gift.
                $replay = $findReplay();
                if ($replay === null) {
                    throw $exception;
                }

                return $resolveReplay($replay);
            }

            $debit = $this->wallets->debit($wallet, $coins, "call:{$callId}:gift:{$gift->getKey()}", 'call_gift', $callId, ucfirst($locked->type).' call gift');
            $earning = $this->earnings->credit(
                (int) $locked->callee_id,
                $split->hostPaise,
                "call:{$callId}:gift:{$gift->getKey()}:earning",
                'call_gift_earning',
                $callId,
                ucfirst($locked->type).' call gift host share',
            );

            $gift->forceFill(['debit_ledger_entry_id' => $debit->getKey(), 'earning_ledger_entry_id' => $earning?->getKey()])->save();
            $locked->forceFill([
                'gift_coins' => (int) $locked->gift_coins + $coins,
                'gift_host_earnings_paise' => (int) $locked->gift_host_earnings_paise + ($earning === null ? 0 : $split->hostPaise),
            ])->save();
            $row?->forceFill([
                'status' => CallGiftRequest::STATUS_ACCEPTED,
                'responded_at' => CarbonImmutable::now(),
                'call_gift_id' => $gift->getKey(),
            ])->save();

            // The page-update listener only tells the peer about status changes, so both participants are told here.
            $this->announce($locked);

            return $gift;
        }, attempts: self::ATTEMPTS);

        $call->refresh();
        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }

    private function close(User $user, CallSession $call, CallGiftRequest $request, string $to): CallGiftRequest
    {
        $this->calls->guardParticipant($user, $call);
        $before = $call->status;

        $result = DB::transaction(function () use ($user, $call, $request, $to, $before): CallGiftRequest|CallException {
            $locked = $this->calls->lockAndSettle((int) $call->getKey());
            $this->announceIfSettled($before, $locked);
            $this->expireDue($locked);

            if ($to === CallGiftRequest::STATUS_DECLINED && (int) $locked->caller_id !== (int) $user->getKey()) {
                return CallException::giftOnlyCaller();
            }
            if ($to === CallGiftRequest::STATUS_CANCELLED && (int) $locked->callee_id !== (int) $user->getKey()) {
                return CallException::giftRequestOnlyHost();
            }

            $row = CallGiftRequest::query()->lockForUpdate()->find($request->getKey());
            if ($row === null || (int) $row->call_session_id !== (int) $locked->getKey()) {
                return CallException::notFound();
            }
            if ($row->status === $to) {
                return $row;
            }
            if ($row->status !== CallGiftRequest::STATUS_PENDING) {
                return CallException::giftRequestClosed();
            }

            $row->forceFill(['status' => $to, 'responded_at' => CarbonImmutable::now()])->save();
            $this->announce($locked);

            return $row;
        }, attempts: self::ATTEMPTS);

        $call->refresh();
        if ($result instanceof CallException) {
            throw $result;
        }

        return $result;
    }

    /** Ongoing, billable, with both participants and the earnings snapshots the host share needs. */
    private function giftsAllowed(CallSession $call): bool
    {
        return $call->status === CallSession::STATUS_ONGOING
            && $call->is_billable
            && $call->caller_id !== null
            && $call->callee_id !== null
            && $call->commission_percentage !== null
            && $call->coin_value_micro_inr !== null;
    }

    /** Write every pending request of the call whose time is up as expired (judged to the microsecond, in PHP). */
    private function expireDue(CallSession $call): void
    {
        $now = CarbonImmutable::now();
        CallGiftRequest::query()->where('call_session_id', $call->getKey())
            ->where('status', CallGiftRequest::STATUS_PENDING)->orderBy('id')->lockForUpdate()->get()
            ->each(function (CallGiftRequest $row) use ($now): void {
                if ($row->expires_at->lte($now)) {
                    // The cooldown runs from the moment it expired, not from the moment it was noticed.
                    $row->forceFill(['status' => CallGiftRequest::STATUS_EXPIRED, 'responded_at' => $row->expires_at])->save();
                }
            });
    }

    /** Whole seconds (rounded up) until the host may ask again; 0 when she may. */
    private function cooldownRemaining(CallGiftRequest $last): int
    {
        $from = match ($last->status) {
            CallGiftRequest::STATUS_DECLINED, CallGiftRequest::STATUS_CANCELLED => $last->responded_at,
            CallGiftRequest::STATUS_EXPIRED => $last->expires_at,
            default => null,
        };
        if ($from === null) {
            return 0;
        }
        $until = CarbonImmutable::instance($from)->addSeconds((int) config('call_gifts.request_cooldown_seconds'));
        $now = CarbonImmutable::now();
        $micro = ($until->getTimestamp() - $now->getTimestamp()) * 1_000_000 + ((int) $until->micro - (int) $now->micro);

        return $micro > 0 ? (int) ceil($micro / 1_000_000) : 0;
    }

    private function announceIfSettled(string $before, CallSession $locked): void
    {
        if ($locked->status !== $before) {
            $this->announce($locked);
        }
    }

    private function announce(CallSession $call): void
    {
        $this->calls->announceChange(array_values(array_filter([(int) $call->caller_id, (int) $call->callee_id])));
    }
}
