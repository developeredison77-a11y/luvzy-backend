<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Http\Middleware\EnsureVerifiedMember;
use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\CallSession;
use App\Models\Gift;
use App\Models\User;
use App\Services\Legal\HostTermsService;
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
 * What is sent is a gift of the catalog (`gifts`), always charged at its `coin_price` (a request charges the price frozen
 * on the request row). Lock order is the one chargeMinute uses, with the gift row added: participants (ascending id) ->
 * call -> gift requests -> gift row (shared) -> caller coin wallet -> host earnings wallet. Admin writes lock only the
 * gift row. Due minutes are settled first, so the limits are judged on the balance after settlement.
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
        private readonly GiftCallLimitService $caps,
        private readonly GiftCatalogPresenter $presenter,
    ) {}

    /**
     * Send a gift as the caller. A replay of the same (sender, key) returns the original gift without a second debit.
     * `$expectedCoins` is the price the app showed: a different current price is 409 and nothing is charged.
     *
     * @throws CallException
     * @throws ValidationException when the key was already used for a different gift
     */
    public function send(User $sender, CallSession $call, int $giftId, string $idempotencyKey, ?int $expectedCoins = null): CallGift
    {
        return $this->give($sender, $call, $giftId, $expectedCoins, $idempotencyKey, null);
    }

    /**
     * Accept a host's request as the caller. The gift and its price are the request's snapshot, whatever the catalog
     * says now. The request row is locked; replaying the same key returns the original gift, any other key on a closed
     * request is 409.
     *
     * @throws CallException
     */
    public function accept(User $caller, CallSession $call, CallGiftRequest $request, string $idempotencyKey): CallGift
    {
        return $this->give($caller, $call, null, null, $idempotencyKey, $request);
    }

    /**
     * Ask for a gift as the callee. The same gift while a request is pending returns that request; another gift is
     * 409. The caller's balance is never checked or revealed.
     *
     * @throws CallException
     */
    public function request(User $host, CallSession $call, int $giftId): CallGiftRequest
    {
        $this->calls->guardParticipant($host, $call);
        $before = $call->status;

        $result = DB::transaction(function () use ($host, $call, $giftId, $before): CallGiftRequest|CallException {
            $locked = $this->calls->lockAndSettle((int) $call->getKey());
            $this->announceIfSettled($before, $locked);
            $this->expireDue($locked);

            if ((int) $locked->callee_id !== (int) $host->getKey()) {
                return CallException::giftRequestOnlyHost();
            }
            if ($this->blockedPair($locked)) {
                return CallException::forbidden(__('errors.calls.connection_unavailable'));
            }
            if (! $this->giftsAllowed($locked)) {
                return CallException::giftUnavailable();
            }
            // She herself has to accept the current Host Terms first (same 403 body as the member lock).
            if (app(HostTermsService::class)->requiresAcceptance($host)) {
                return new CallException(403, __(EnsureVerifiedMember::HOST_TERMS_MESSAGE_KEY), ['code' => EnsureVerifiedMember::HOST_TERMS_CODE]);
            }
            $callLimit = $this->callLimitReached($locked);
            if ($callLimit !== null) {
                return $callLimit;
            }
            // After the request rows (expireDue above locked the pending ones), before any wallet. A shared lock: an admin
            // edit waits for this transaction, so the snapshot taken below is one consistent version of the gift.
            $gift = Gift::query()->sharedLock()->find($giftId);
            if ($gift === null || ! $gift->is_active) {
                return CallException::giftUnknown();
            }

            $pending = CallGiftRequest::query()->where('call_session_id', $locked->getKey())
                ->where('status', CallGiftRequest::STATUS_PENDING)->orderBy('id')->lockForUpdate()->first();
            if ($pending !== null) {
                return (int) $pending->gift_id === (int) $gift->getKey() ? $pending : CallException::giftRequestPending();
            }

            $last = CallGiftRequest::query()->where('call_session_id', $locked->getKey())->orderByDesc('id')->lockForUpdate()->first();
            $retryAfter = $last === null ? 0 : $this->cooldownRemaining($last);
            if ($retryAfter > 0) {
                return CallException::giftRequestCooldown($retryAfter);
            }

            $created = CallGiftRequest::query()->create([
                'call_session_id' => $locked->getKey(),
                'requested_by_user_id' => $host->getKey(),
                'status' => CallGiftRequest::STATUS_PENDING,
                'expires_at' => CarbonImmutable::now()->addSeconds((int) config('call_gifts.request_ttl_seconds')),
            ] + $gift->snapshot());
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

    /** A direct send names `$giftId`; an accept passes a request and takes the gift from the request's snapshot. */
    private function give(User $sender, CallSession $call, ?int $giftId, ?int $expectedCoins, string $key, ?CallGiftRequest $request): CallGift
    {
        $this->calls->guardParticipant($sender, $call);
        $before = $call->status;

        $result = DB::transaction(function () use ($sender, $call, $giftId, $expectedCoins, $key, $request, $before): CallGift|CallException|ValidationException {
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
                    ? $replay->call_gift_request_id === null && $replay->gift_id !== null && (int) $replay->gift_id === $giftId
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
            // After the replay answer above: a gift already charged is still returned; no new one is taken.
            if ($this->blockedPair($locked)) {
                return CallException::forbidden(__('errors.calls.connection_unavailable'));
            }
            if (! $this->giftsAllowed($locked)) {
                return CallException::giftUnavailable();
            }
            // A host who has not accepted the current Host Terms, or fails the age rule, takes no NEW gift. The call is left alone (an
            // ongoing call is never cut); the caller sees the same answer as for a call that takes no gifts.
            if ($this->hostLocked($locked)) {
                return CallException::giftUnavailable();
            }
            if ($row !== null && $row->status !== CallGiftRequest::STATUS_PENDING) {
                return CallException::giftRequestClosed();
            }
            // Per-call gift count: the call row is locked, so this count is exact.
            $callLimit = $this->callLimitReached($locked);
            if ($callLimit !== null) {
                return $callLimit;
            }
            // A host could swap the amount just as the caller taps Accept: a request must be on screen for a moment first.
            if ($row !== null && CarbonImmutable::instance($row->created_at)->addSecond()->gt(CarbonImmutable::now())) {
                return CallException::giftRequestTooNew();
            }
            if ($row !== null) {
                // An accept charges the request's own snapshot: catalog edits during the 60 s TTL change nothing.
                $snapshot = [
                    'gift_id' => $row->gift_id === null ? null : (int) $row->gift_id,
                    'gift_name' => $row->gift_name,
                    'gift_image_path' => $row->gift_image_path,
                    'coins' => (int) $row->coins,
                ];
            } else {
                // Shared lock on the gift row (after the request rows, before the wallet): an admin price edit waits for
                // this transaction, so the price charged is the price checked.
                $gift = Gift::query()->sharedLock()->find((int) $giftId);
                if ($gift === null || ! $gift->is_active) {
                    return CallException::giftUnknown();
                }
                if ($expectedCoins !== null && $expectedCoins !== (int) $gift->coin_price) {
                    return CallException::giftPriceChanged($this->presenter->changed($gift));
                }
                $snapshot = $gift->snapshot();
            }
            $coins = $snapshot['coins'];

            // A chargeback paused this caller's spending. The user row is already locked: use a current locking read.
            if ($this->holds->spendingPausedAfterUserLock($sender)) {
                return CallException::conflict(__('errors.wallet.spending_paused'));
            }
            $wallet = $this->wallets->coinWallet($sender, true);
            if (! $wallet->is_active) {
                return CallException::conflict(__('errors.wallet.unavailable'));
            }
            $balance = (int) $wallet->balance_units;
            $reserve = (int) config('call_gifts.reserve_coins');
            if ($coins > $balance - $reserve) {
                return CallException::giftNotEnoughCoins($balance, $reserve, $balance - $reserve);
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
                    'gift_id' => $snapshot['gift_id'],
                    'gift_name' => $snapshot['gift_name'],
                    'gift_image_path' => $snapshot['gift_image_path'],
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
                'gift_count' => (int) $locked->gift_count + 1,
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

    /** The per-call gift limit refusal when the call already carries the most gifts, else null. Call row must be locked. */
    private function callLimitReached(CallSession $call): ?CallException
    {
        $max = $this->caps->perCallLimit();
        // From the counter on the locked call row: a locking count over call_gifts would take gap locks and could deadlock with another call.
        $sent = (int) $call->gift_count;

        return $sent >= $max ? CallException::giftCallLimitReached($max, $sent) : null;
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

    private function blockedPair(CallSession $call): bool
    {
        return $this->calls->isBlocked((int) $call->caller_id, (int) $call->callee_id, currentRead: true);
    }

    /** The call's host has not accepted the current Host Terms or fails the age rule (no new gift reaches her until then). */
    private function hostLocked(CallSession $call): bool
    {
        $callee = User::query()->find($call->callee_id);

        return $callee !== null && (app(HostTermsService::class)->requiresAcceptance($callee) || ! $callee->meetsAgeRule());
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
