<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\CallSession;
use App\Models\Gift;
use App\Models\User;
use App\Services\Legal\HostTermsService;
use App\Services\Wallet\MemberWalletService;
use App\Services\Wallet\RevenueShareCalculator;
use App\Support\MemberPhoto;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/** Builds the viewer-specific CallPayload: billing only for the paying caller, earnings only for the host. */
final class CallPayloadBuilder
{
    public function __construct(
        private readonly MemberWalletService $wallets,
        private readonly GiftCallLimitService $giftCaps,
        private readonly CallRatingService $ratings,
        private readonly GiftCatalogPresenter $presenter,
        private readonly RevenueShareCalculator $revenue,
    ) {}

    /**
     * `$callOptions` is the history list's per-peer map from CallService::callOptionsFor (keyed by peer id); when passed,
     * the peer always carries a `call_options` key (null when none applies). Other payloads omit the key.
     *
     * @param  array<int, array{audio:bool,video:bool}|null>|null  $callOptions
     * @param  array<int,int>|null  $blockedPeerIds  history list only: the viewer's blocked peers, so can_rate needs no query per call
     * @return array<string,mixed>
     */
    public function make(CallSession $call, User $viewer, ?int $callerBalance = null, bool $withGifts = true, ?array $callOptions = null, ?array $blockedPeerIds = null): array
    {
        $call->loadMissing(['caller.profile', 'callee.profile']);
        $isCaller = (int) $call->caller_id === (int) $viewer->getKey();
        $peer = $isCaller ? $call->callee : $call->caller;
        $now = now();
        // Gift data is only read for an ongoing billable call (at most one), so the history list adds no queries.
        $giftsOpen = $withGifts && $this->giftsOpen($call);
        $latestRequest = $giftsOpen
            ? CallGiftRequest::query()->where('call_session_id', $call->getKey())->orderByDesc('id')->first()
            : null;

        return [
            'id' => $call->getKey(),
            'type' => $call->type,
            'mode' => $call->mode,
            'status' => $call->status,
            'direction' => $isCaller ? 'outgoing' : 'incoming',
            'peer' => $peer ? $this->peer($peer, $callOptions) : null,
            'rate_coins_per_minute' => (int) $call->rate_coins_per_minute,
            'is_billable' => (bool) $call->is_billable,
            'billed_minutes' => (int) $call->billed_minutes,
            'coins_charged' => (int) $call->coins_charged,
            'created_at' => $call->created_at?->toIso8601String(),
            'ring_expires_at' => $call->ring_expires_at?->toIso8601String(),
            'answered_at' => $call->answered_at?->toIso8601String(),
            'answered_at_ms' => $call->answered_at?->getTimestampMs(),
            'server_time_ms' => $now->getTimestampMs(),
            'ended_at' => $call->ended_at?->toIso8601String(),
            'duration_seconds' => $this->durationSeconds($call, $now),
            'end_reason' => $call->end_reason,
            'billing' => $isCaller && $call->is_billable ? $this->billing($call, $callerBalance, $now) : null,
            'earnings' => ! $isCaller && $call->is_billable ? $this->earnings($call, $now) : null,
            'gifts' => $call->is_billable ? $this->gifts($call, $isCaller, $giftsOpen) : null,
            'gift_options' => $giftsOpen ? $this->giftOptions($call, $viewer, $isCaller, $latestRequest, $callerBalance, $now) : null,
            'gift_request' => $giftsOpen ? $this->giftRequest($latestRequest, $viewer, $now) : null,
            'rating' => $isCaller ? $this->rating($call, $viewer, $blockedPeerIds) : null,
        ];
    }

    /**
     * The caller's rating state, so the app knows whether to offer the prompt: `can_rate` is true only for an answered,
     * ended call not yet rated or skipped. `stars` / `skipped` appear once recorded. The host never gets this field.
     *
     * @return array{can_rate:bool,stars?:int,skipped?:bool}
     */
    private function rating(CallSession $call, User $viewer, ?array $blockedPeerIds = null): array
    {
        if ($call->status !== CallSession::STATUS_ENDED || $call->answered_at === null) {
            return ['can_rate' => false];
        }
        $call->loadMissing('rating');
        if ($call->rating === null) {
            return ['can_rate' => $this->ratings->canRate($call, $viewer, $blockedPeerIds)];
        }

        return $call->rating->skipped
            ? ['can_rate' => false, 'skipped' => true]
            : ['can_rate' => false, 'stars' => (int) $call->rating->stars, 'skipped' => false];
    }

    /** @return array{paise:int,amount:string,gift_paise:int,total_paise:int,total_amount:string} */
    private function earnings(CallSession $call, CarbonInterface $now): array
    {
        $minutes = (int) $call->host_earnings_paise;
        if ($call->status === CallSession::STATUS_ONGOING && $call->answered_at !== null) {
            // Billing prepays the next minute up to 40 s early: show only minutes that have actually started.
            $elapsedMicro = max(0, $this->microseconds($now) - $this->microseconds($call->answered_at));
            $startedMinutes = max(1, intdiv($elapsedMicro + 59_999_999, 60_000_000));
            $perMinute = $this->perMinuteHostPaise($call);
            if ($perMinute !== null) {
                $minutes = min($minutes, $perMinute * min($startedMinutes, max(0, (int) $call->billed_minutes)));
            }
        }
        $gifts = (int) $call->gift_host_earnings_paise;

        return [
            'paise' => $minutes,
            'amount' => $this->money($minutes),
            'gift_paise' => $gifts,
            'total_paise' => $minutes + $gifts,
            'total_amount' => $this->money($minutes + $gifts),
        ];
    }

    /** Same snapshot-based split as CallBillingService::creditHost; null when it cannot be computed. */
    private function perMinuteHostPaise(CallSession $call): ?int
    {
        if ($call->commission_percentage === null || $call->callee_id === null || $call->coin_value_micro_inr === null) {
            return null;
        }

        try {
            return $this->revenue->split((int) $call->rate_coins_per_minute, (string) $call->commission_percentage, (int) $call->coin_value_micro_inr)->hostPaise;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function microseconds(CarbonInterface $moment): int
    {
        return $moment->getTimestamp() * 1_000_000 + (int) $moment->micro;
    }

    private function money(int $paise): string
    {
        return intdiv($paise, 100).'.'.str_pad((string) ($paise % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Caller: coins sent. Callee: coins received and what they earned the host. Never the other side's figures.
     * `latest` (the call's newest gift, so the app can show a received/sent animation) only while gifts are open.
     *
     * @return array<string,mixed>
     */
    private function gifts(CallSession $call, bool $isCaller, bool $open): array
    {
        if ($isCaller) {
            $totals = ['coins_sent' => (int) $call->gift_coins];
        } else {
            $paise = (int) $call->gift_host_earnings_paise;
            $totals = ['coins_received' => (int) $call->gift_coins, 'earnings' => ['paise' => $paise, 'amount' => $this->money($paise)]];
        }
        if (! $open || (int) $call->gift_coins === 0) {
            return $totals;
        }

        $latest = CallGift::query()->where('call_session_id', $call->getKey())->orderByDesc('id')->first();
        if ($latest === null) {
            return $totals;
        }
        $snapshot = $this->presenter->snapshot($latest);

        return $totals + ['latest' => [
            'id' => $latest->getKey(),
            'gift_id' => $snapshot['gift_id'],
            'name' => $snapshot['name'],
            'image_url' => $snapshot['image_url'],
            'coins' => $snapshot['coins'],
            'from_request' => $latest->call_gift_request_id !== null,
            'created_at' => $latest->created_at?->toIso8601String(),
        ]];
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
     * The caller's `max_sendable` is balance minus the reserve (0 when spending is paused); the per-call gift count does not
     * change it. `can_send` says it covers the cheapest active gift and the call still has gifts left
     * (`call_gifts_remaining` > 0); `limit` names why sending is blocked or limited. The host's options carry no balance,
     * only the cooldown after her last declined, cancelled or expired request.
     *
     * @return array<string,mixed>
     */
    private function giftOptions(CallSession $call, User $viewer, bool $isCaller, ?CallGiftRequest $latest, ?int $callerBalance, CarbonInterface $now): array
    {
        // Plain read, advice only: the gift transaction enforces the per-call limit.
        $callRemaining = max(0, $this->giftCaps->perCallLimit() - (int) $call->gift_count);
        if ($isCaller) {
            $call->loadMissing('caller');
            $balance = $callerBalance ?? $this->wallets->balance((int) $call->caller_id);
            $reserve = (int) config('call_gifts.reserve_coins');
            $paused = $call->caller?->coin_spending_paused_at !== null;
            $byBalance = max(0, $balance - $reserve);
            $max = $byBalance;
            $limit = $paused ? 'paused' : 'balance';
            if ($paused) {
                $max = 0;
            }
            if ($callRemaining === 0 && ! $paused) {
                $limit = 'call_cap';
            }
            $cheapest = Gift::query()->active()->min('coin_price');

            return [
                'can_send' => $callRemaining > 0 && $cheapest !== null && $max >= (int) $cheapest,
                'max_sendable' => $max,
                'reserve_coins' => $reserve,
                'limit' => $limit,
                'call_gifts_remaining' => $callRemaining,
                'call_gift_limit' => $this->giftCaps->perCallLimit(),
            ];
        }

        // A host who has not accepted the current Host Terms cannot ask for gifts (the route refuses it); her ongoing call goes on.
        $hostLocked = app(HostTermsService::class)->requiresAcceptance($viewer);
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
            'can_request' => $callRemaining > 0 && ! $hostLocked && $cooldownUntil === null && ! $this->livePending($latest, $now) && Gift::query()->active()->exists(),
            'cooldown_until' => $cooldownUntil?->format('Y-m-d\TH:i:s.uP'),
            'call_gifts_remaining' => $callRemaining,
            'call_gift_limit' => $this->giftCaps->perCallLimit(),
        ];
    }

    /** @return array{id:int,gift_id:?int,name:string,image_url:?string,coins:int,expires_at:string,expires_in_seconds:int,mine:bool}|null */
    private function giftRequest(?CallGiftRequest $request, User $viewer, CarbonInterface $now): ?array
    {
        if (! $this->livePending($request, $now)) {
            return null;
        }
        $snapshot = $this->presenter->snapshot($request);

        return [
            'id' => $request->getKey(),
            'gift_id' => $snapshot['gift_id'],
            'name' => $snapshot['name'],
            'image_url' => $snapshot['image_url'],
            'coins' => $snapshot['coins'],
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

    /**
     * @param  array<int, array{audio:bool,video:bool}|null>|null  $callOptions
     * @return array<string,mixed>
     */
    private function peer(User $peer, ?array $callOptions = null): array
    {
        $payload = [
            'id' => $peer->getKey(),
            'handle' => $peer->handle(),
            'name' => $peer->name,
            'age' => $peer->displayAge(),
            'photo' => MemberPhoto::url($peer),
            'role' => $peer->profile?->account_type,
        ];
        if ($callOptions !== null) {
            $payload['call_options'] = $callOptions[(int) $peer->getKey()] ?? null;
        }

        return $payload;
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
