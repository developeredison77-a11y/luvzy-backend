<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Models\CallGiftRequest;
use App\Models\CallSession;
use App\Models\User;
use App\Services\Wallet\MemberWalletService;
use App\Support\MemberPhoto;
use Carbon\CarbonInterface;

/** Builds the viewer-specific CallPayload: billing only for the paying caller, earnings only for the host. */
final class CallPayloadBuilder
{
    public function __construct(
        private readonly MemberWalletService $wallets,
        private readonly GiftDailyCapService $giftCaps,
        private readonly CallRatingService $ratings,
    ) {}

    /** @return array<string,mixed> */
    public function make(CallSession $call, User $viewer, ?int $callerBalance = null): array
    {
        $call->loadMissing(['caller.profile', 'callee.profile']);
        $isCaller = (int) $call->caller_id === (int) $viewer->getKey();
        $peer = $isCaller ? $call->callee : $call->caller;
        $now = now();
        // Gift data is only read for an ongoing billable call (at most one), so the history list adds no queries.
        $giftsOpen = $this->giftsOpen($call);
        $latestRequest = $giftsOpen
            ? CallGiftRequest::query()->where('call_session_id', $call->getKey())->orderByDesc('id')->first()
            : null;

        return [
            'id' => $call->getKey(),
            'type' => $call->type,
            'mode' => $call->mode,
            'status' => $call->status,
            'direction' => $isCaller ? 'outgoing' : 'incoming',
            'peer' => $peer ? $this->peer($peer) : null,
            'rate_coins_per_minute' => (int) $call->rate_coins_per_minute,
            'is_billable' => (bool) $call->is_billable,
            'billed_minutes' => (int) $call->billed_minutes,
            'coins_charged' => (int) $call->coins_charged,
            'created_at' => $call->created_at?->toIso8601String(),
            'ring_expires_at' => $call->ring_expires_at?->toIso8601String(),
            'answered_at' => $call->answered_at?->toIso8601String(),
            'ended_at' => $call->ended_at?->toIso8601String(),
            'duration_seconds' => $this->durationSeconds($call, $now),
            'end_reason' => $call->end_reason,
            'billing' => $isCaller && $call->is_billable ? $this->billing($call, $callerBalance, $now) : null,
            'earnings' => ! $isCaller && $call->is_billable ? $this->earnings($call) : null,
            'gifts' => $call->is_billable ? $this->gifts($call, $isCaller) : null,
            'gift_options' => $giftsOpen ? $this->giftOptions($call, $isCaller, $latestRequest, $callerBalance, $now) : null,
            'gift_request' => $giftsOpen ? $this->giftRequest($latestRequest, $viewer, $now) : null,
            'rating' => $isCaller ? $this->rating($call, $viewer) : null,
        ];
    }

    /**
     * The caller's rating state, so the app knows whether to offer the prompt: `can_rate` is true only for an answered,
     * ended call not yet rated or skipped. `stars` / `skipped` appear once recorded. The host never gets this field.
     *
     * @return array{can_rate:bool,stars?:int,skipped?:bool}
     */
    private function rating(CallSession $call, User $viewer): array
    {
        if ($call->status !== CallSession::STATUS_ENDED || $call->answered_at === null) {
            return ['can_rate' => false];
        }
        $call->loadMissing('rating');
        if ($call->rating === null) {
            return ['can_rate' => $this->ratings->canRate($call, $viewer)];
        }

        return $call->rating->skipped
            ? ['can_rate' => false, 'skipped' => true]
            : ['can_rate' => false, 'stars' => (int) $call->rating->stars, 'skipped' => false];
    }

    /** @return array{paise:int,amount:string,gift_paise:int,total_paise:int,total_amount:string} */
    private function earnings(CallSession $call): array
    {
        $minutes = (int) $call->host_earnings_paise;
        $gifts = (int) $call->gift_host_earnings_paise;

        return [
            'paise' => $minutes,
            'amount' => $this->money($minutes),
            'gift_paise' => $gifts,
            'total_paise' => $minutes + $gifts,
            'total_amount' => $this->money($minutes + $gifts),
        ];
    }

    private function money(int $paise): string
    {
        return intdiv($paise, 100).'.'.str_pad((string) ($paise % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Caller: coins sent. Callee: coins received and what they earned the host. Never the other side's figures.
     *
     * @return array<string,mixed>
     */
    private function gifts(CallSession $call, bool $isCaller): array
    {
        if ($isCaller) {
            return ['coins_sent' => (int) $call->gift_coins];
        }
        $paise = (int) $call->gift_host_earnings_paise;

        return ['coins_received' => (int) $call->gift_coins, 'earnings' => ['paise' => $paise, 'amount' => $this->money($paise)]];
    }

    /** Ongoing, billable, with both participants and the snapshots the host share needs (as CallGiftService requires). */
    private function giftsOpen(CallSession $call): bool
    {
        return $call->status === CallSession::STATUS_ONGOING
            && $call->is_billable
            && $call->caller_id !== null
            && $call->callee_id !== null
            && $call->commission_percentage !== null
            && $call->coin_value_micro_inr !== null;
    }

    private function livePending(?CallGiftRequest $request, CarbonInterface $now): bool
    {
        return $request !== null && $request->status === CallGiftRequest::STATUS_PENDING && $request->expires_at->gt($now);
    }

    /**
     * The caller's `max_sendable` is balance minus the reserve (0 when spending is paused or the result is under the
     * minimum). The host's options carry no balance, only the cooldown after her last declined, cancelled or expired request.
     *
     * @return array<string,mixed>
     */
    private function giftOptions(CallSession $call, bool $isCaller, ?CallGiftRequest $latest, ?int $callerBalance, CarbonInterface $now): array
    {
        $min = (int) config('call_gifts.min_coins');
        $policy = app(GiftAmountPolicy::class);
        $packages = $policy->packages();
        $manualMax = $policy->manualMax();

        if ($isCaller) {
            $call->loadMissing('caller');
            $balance = $callerBalance ?? $this->wallets->balance((int) $call->caller_id);
            $reserve = (int) config('call_gifts.reserve_coins');
            // A plain (non-locking) read: the numbers are advice, the gift transaction enforces them.
            $allowance = $this->giftCaps->allowance((int) $call->caller_id, (int) $call->callee_id);
            $paused = $call->caller?->coin_spending_paused_at !== null;
            $byBalance = max(0, $balance - $reserve);
            $max = min($byBalance, $allowance->senderRemaining, $allowance->pairRemaining);
            // The constraint that sets max_sendable; a tie goes paused > balance > daily_cap > pair_cap.
            $limit = match (true) {
                $paused => 'paused',
                $byBalance === $max => 'balance',
                $allowance->senderRemaining === $max => 'daily_cap',
                default => 'pair_cap',
            };
            if ($paused || $max < $min) {
                $max = 0;
            }

            return [
                'can_send' => $max >= $min,
                'min_coins' => $min,
                'max_sendable' => $max,
                'reserve_coins' => $reserve,
                'packages' => $packages,
                'manual_max' => $manualMax,
                'limit' => $limit,
                'daily_remaining' => $allowance->senderRemaining,
                'pair_remaining' => $allowance->pairRemaining,
                'resets_at' => $allowance->resetsAt->toIso8601String(),
            ];
        }

        $cooldownUntil = null;
        if ($latest !== null) {
            // A pending request whose time is up counts as expired even before a transaction writes it.
            $from = match (true) {
                in_array($latest->status, [CallGiftRequest::STATUS_DECLINED, CallGiftRequest::STATUS_CANCELLED], true) => $latest->responded_at,
                $latest->status === CallGiftRequest::STATUS_EXPIRED,
                $latest->status === CallGiftRequest::STATUS_PENDING && ! $latest->expires_at->gt($now) => $latest->expires_at,
                default => null,
            };
            $until = $from?->toImmutable()->addSeconds((int) config('call_gifts.request_cooldown_seconds'));
            $cooldownUntil = $until !== null && $until->gt($now) ? $until : null;
        }

        return [
            'can_request' => $cooldownUntil === null && ! $this->livePending($latest, $now),
            'min_coins' => $min,
            'max_coins' => $policy->requestMax(),
            'packages' => $packages,
            'manual_max' => $manualMax,
            'cooldown_until' => $cooldownUntil?->format('Y-m-d\TH:i:s.uP'),
        ];
    }

    /** @return array{id:int,coins:int,expires_at:string,expires_in_seconds:int,mine:bool}|null */
    private function giftRequest(?CallGiftRequest $request, User $viewer, CarbonInterface $now): ?array
    {
        if (! $this->livePending($request, $now)) {
            return null;
        }

        return [
            'id' => $request->getKey(),
            'coins' => (int) $request->coins,
            'expires_at' => $request->expires_at->format('Y-m-d\TH:i:s.uP'),
            'expires_in_seconds' => $this->secondsUntil($request->expires_at, $now),
            'mine' => (int) $request->requested_by_user_id === (int) $viewer->getKey(),
        ];
    }

    public function durationSeconds(CallSession $call, CarbonInterface $now): int
    {
        if ($call->answered_at === null) {
            return 0;
        }

        $end = $call->ended_at ?? $now;
        if ($call->is_billable && $call->funded_until !== null && $end->gt($call->funded_until)) {
            $end = $call->funded_until;
        }

        return max(0, $end->getTimestamp() - $call->answered_at->getTimestamp());
    }

    /** @return array{id:int,name:string,age:int|null,photo:string|null,role:string|null} */
    private function peer(User $peer): array
    {
        return [
            'id' => $peer->getKey(),
            'handle' => $peer->handle(),
            'name' => $peer->name,
            'age' => $peer->displayAge(),
            'photo' => MemberPhoto::url($peer),
            'role' => $peer->profile?->account_type,
        ];
    }

    /**
     * Whole seconds of paid time left, rounded up (microsecond precision), so an app counting it down reaches 0 at the
     * paid horizon or just after it, never before: its "time is up" check then finds the minute over on the server.
     */
    private function secondsUntil(CarbonInterface $horizon, CarbonInterface $now): int
    {
        $micro = ($horizon->getTimestamp() - $now->getTimestamp()) * 1_000_000 + ((int) $horizon->micro - (int) $now->micro);

        return $micro <= 0 ? 0 : intdiv($micro + 999_999, 1_000_000);
    }

    /**
     * `seconds_remaining` is the paid time left; it may exceed 60 inside the billing lookahead window (the next minute is
     * prepaid shortly before it starts). `disconnect_at` / `talk_seconds_remaining` add the
     * whole further minutes the caller's current balance can still fund (none while coin spending is paused); both
     * are null unless the call is ongoing with a funded horizon. Informational only: charging is unchanged.
     *
     * @return array{balance:int,funded_until:string|null,seconds_remaining:int|null,disconnect_at:string|null,talk_seconds_remaining:int|null,low_balance:bool}
     */
    private function billing(CallSession $call, ?int $callerBalance, CarbonInterface $now): array
    {
        $balance = $callerBalance ?? $this->wallets->balance((int) $call->caller_id);
        $rate = (int) $call->rate_coins_per_minute;
        $running = $call->status === CallSession::STATUS_ONGOING && $call->funded_until !== null;

        $disconnectAt = null;
        if ($running) {
            $call->loadMissing('caller');
            $paused = $call->caller?->coin_spending_paused_at !== null;
            $extraMinutes = $paused || $rate <= 0 ? 0 : intdiv(max(0, $balance), $rate);
            $disconnectAt = $call->funded_until->toImmutable()->addSeconds($extraMinutes * 60);
        }

        return [
            'balance' => $balance,
            'funded_until' => $call->funded_until?->toIso8601String(),
            'seconds_remaining' => $running ? $this->secondsUntil($call->funded_until, $now) : null,
            'disconnect_at' => $disconnectAt?->toIso8601String(),
            'talk_seconds_remaining' => $disconnectAt !== null ? $this->secondsUntil($disconnectAt, $now) : null,
            'low_balance' => $call->isActive() && $balance < $rate,
        ];
    }
}
