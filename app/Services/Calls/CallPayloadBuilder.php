<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Models\CallSession;
use App\Models\User;
use App\Services\Wallet\MemberWalletService;
use Carbon\CarbonInterface;

/** Builds the viewer-specific CallPayload: billing only for the paying caller, earnings only for the host. */
final class CallPayloadBuilder
{
    public function __construct(private readonly MemberWalletService $wallets) {}

    /** @return array<string,mixed> */
    public function make(CallSession $call, User $viewer, ?int $callerBalance = null): array
    {
        $call->loadMissing(['caller.profile', 'callee.profile']);
        $isCaller = (int) $call->caller_id === (int) $viewer->getKey();
        $peer = $isCaller ? $call->callee : $call->caller;
        $now = now();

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
            'earnings' => ! $isCaller && $call->is_billable ? [
                'paise' => (int) $call->host_earnings_paise,
                'amount' => intdiv((int) $call->host_earnings_paise, 100).'.'.str_pad((string) ((int) $call->host_earnings_paise % 100), 2, '0', STR_PAD_LEFT),
            ] : null,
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
            'photo' => $peer->profile_image_path ? route('api.website.home.profile-photo', ['user' => $peer->getKey()]) : null,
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
     * `seconds_remaining` is the rest of the current paid minute. `disconnect_at` / `talk_seconds_remaining` add the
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
