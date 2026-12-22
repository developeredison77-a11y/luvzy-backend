<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Models\PushDevice;
use App\Models\User;
use App\Services\Auth\LiveMemberSessions;
use App\Services\Legal\HostTermsService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The one server-side answer to "can a boy ring this girl right now?", used by call creation, random matching, call
 * acceptance, the Explore/Online listings and the presence patch, so none of them can disagree.
 *
 * A girl is reachable when ALL of these hold:
 *  1. she switched herself online (`users.presence_status = online`; a push device or token alone never counts),
 *  2. her account is active and verified.
 *
 * 3. unless `agora.require_ring_device` is off: she owns a phone that can ring (see {@see self::scope()}).
 *
 * Nothing else is checked here: no live session and no recent-activity window. She stays online until she switches
 * offline, an admin does, or MissedCallPresenceGuard sets her offline after three unanswered calls in a row.
 * `hasLiveSession()` stays available for the places that genuinely need it (logout ending her ringing calls).
 *
 * {@see self::scope()} (so isReachable and reachableIds) also leaves out a girl who has not accepted the current Host
 * Terms, so no "online" flag, listing or host-online push announces a locked host. {@see self::presentScope()} and
 * {@see self::isPresent()} do not: they only guard answering a ringing call, which the member lock already closes to her,
 * and they must never affect an ongoing call. Call-type switches, plans, blocks and busy state stay with their own checks.
 */
final class CalleeReachability
{
    /**
     * Restricts a users query to reachable girls. Columns are qualified with `users.`.
     *
     * With `agora.require_ring_device` on, she also needs one push device that can ring: Android, a Sanctum token that
     * still authenticates, notifications not denied, incoming-call channel not blocked, seen within
     * `agora.ring_device_fresh_days`. It is one correlated EXISTS, so lists stay one query. {@see self::isRingCapable()}
     * mirrors it in PHP.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scope(Builder $query): Builder
    {
        $this->presentScope($query);
        app(HostTermsService::class)->whereAcceptedCurrent($query);

        if (! $this->requiresRingDevice()) {
            return $query;
        }

        $now = now();
        $fresh = $now->copy()->subDays($this->freshDays());

        return $query->whereExists(function (QueryBuilder $device) use ($now, $fresh): void {
            $device->select(DB::raw('1'))
                ->from('push_devices as ring_devices')
                ->join('personal_access_tokens as ring_tokens', 'ring_tokens.id', '=', 'ring_devices.personal_access_token_id')
                ->whereColumn('ring_devices.user_id', 'users.id')
                ->where('ring_devices.platform', 'android')
                ->where(fn (QueryBuilder $permission) => $permission->whereNull('ring_devices.notifications_permission')->orWhere('ring_devices.notifications_permission', '!=', 'denied'))
                ->where(fn (QueryBuilder $channel) => $channel->whereNull('ring_devices.incoming_call_channel')->orWhere('ring_devices.incoming_call_channel', '!=', 'blocked'))
                ->where('ring_devices.last_seen_at', '>=', $fresh);
            $this->liveToken($device, 'ring_tokens', $now);
        });
    }

    /** The presence-only rule: online, active, verified. No phone check. Accepting a ringing call uses this. @param Builder<User> $query @return Builder<User> */
    public function presentScope(Builder $query): Builder
    {
        return $query
            ->where('users.presence_status', 'online')
            ->where('users.status', 'active')
            ->where('users.is_verified', true);
    }

    /**
     * Whether she is switched online on an active, verified account, whatever her phone state (see {@see self::presentScope()}).
     * A ring-device rule that lapses mid-ring (token expiry, 30-day freshness window, a device post reporting blocked) only
     * stops her answering once RingDevicePresence sets her offline. The SendCallPush Unregistered path does so at once and
     * ends her ringing calls, by design: her FCM id is dead, so the phone cannot ring.
     */
    public function isPresent(User $user): bool
    {
        return $this->presentScope(User::query())->whereKey($user->getKey())->exists();
    }

    /** Whether any of her phones can ring now. Always true while the rule is off. */
    public function hasRingDevice(User $user): bool
    {
        return $this->ringReadiness($user)['ready'];
    }

    /**
     * Why she can or cannot be rung, from her phones: one query. `no_device` = no Android phone with a live token seen
     * within the fresh window; else `notifications_denied` when every such phone denied notifications; else
     * `call_alerts_blocked`. Always ready while the rule is off.
     *
     * @return array{ready: bool, reason: null|'no_device'|'notifications_denied'|'call_alerts_blocked'}
     */
    public function ringReadiness(User $user): array
    {
        if (! $this->requiresRingDevice()) {
            return ['ready' => true, 'reason' => null];
        }

        $now = now();
        $devices = PushDevice::query()->where('user_id', $user->getKey())->with('token')->get()
            ->filter(fn (PushDevice $device): bool => $this->isPhoneAlive($device, $now));
        if ($devices->isEmpty()) {
            return ['ready' => false, 'reason' => 'no_device'];
        }
        if ($devices->contains(fn (PushDevice $device): bool => $this->isRingCapable($device, $now))) {
            return ['ready' => true, 'reason' => null];
        }

        return [
            'ready' => false,
            'reason' => $devices->every(fn (PushDevice $device): bool => $device->notifications_permission === 'denied') ? 'notifications_denied' : 'call_alerts_blocked',
        ];
    }

    /** PHP twin of the SQL predicate in {@see self::scope()}: the device row must have its `token` relation loaded. */
    public function isRingCapable(PushDevice $device, ?CarbonInterface $now = null): bool
    {
        return $this->isPhoneAlive($device, $now ?? now())
            && $device->notifications_permission !== 'denied'
            && $device->incoming_call_channel !== 'blocked';
    }

    /** Android, seen within the fresh window, on a token that still authenticates. */
    private function isPhoneAlive(PushDevice $device, CarbonInterface $now): bool
    {
        if ($device->platform !== 'android' || $device->last_seen_at === null || $device->last_seen_at->lt($now->copy()->subDays($this->freshDays()))) {
            return false;
        }
        $token = $device->token;
        if ($token === null || $token->tokenable_type !== User::class) {
            return false;
        }
        if ($token->expires_at !== null && ! $token->expires_at->gt($now)) {
            return false;
        }
        $minutes = config('sanctum.expiration');

        return $minutes === null || ($token->created_at !== null && $token->created_at->gt($now->copy()->subMinutes((int) $minutes)));
    }

    private function requiresRingDevice(): bool
    {
        return (bool) config('agora.require_ring_device', true);
    }

    private function freshDays(): int
    {
        return max(1, (int) config('agora.ring_device_fresh_days', 30));
    }

    /**
     * Whether she still has a way to answer: a non-expired API token, or a web session row (only checked when sessions
     * live in the database; with another session driver a web login cannot be verified, so it is not required).
     * Only web-guard member sessions count: an admin session row can share the numeric user_id.
     */
    public function hasLiveSession(User $user): bool
    {
        $now = now();
        $hasToken = $this->hasLiveToken($user);
        if ($hasToken || config('session.driver') !== 'database') {
            return true;
        }

        $fresh = $now->copy()->subMinutes(max(1, (int) config('agora.callee_fresh_window_minutes', 15)));

        return in_array((int) $user->getKey(), app(LiveMemberSessions::class)->ids($fresh->getTimestamp()), true);
    }

    /** Whether she still holds an API token that authenticates (see {@see self::liveToken()}). */
    public function hasLiveToken(User $user): bool
    {
        return $this->liveToken(
            DB::table('personal_access_tokens as live_tokens')->where('live_tokens.tokenable_id', $user->getKey()),
            'live_tokens',
            now(),
        )->exists();
    }

    /**
     * Which of these members hold a live API token: one query for the whole list.
     *
     * @param  list<int>  $userIds
     * @return list<int>
     */
    public function liveTokenHolderIds(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return $this->liveToken(
            DB::table('personal_access_tokens as live_tokens')->whereIn('live_tokens.tokenable_id', $userIds),
            'live_tokens',
            now(),
        )->distinct()->pluck('live_tokens.tokenable_id')->map(fn ($id): int => (int) $id)->all();
    }

    /** Fresh database answer for one member (never cached: presence changes in seconds). */
    public function isReachable(User $user): bool
    {
        return $this->scope(User::query())->whereKey($user->getKey())->exists();
    }

    /**
     * One query for a whole list.
     *
     * @param  iterable<User>  $users
     * @return array<int,true> reachable member ids as keys
     */
    public function reachableIds(iterable $users): array
    {
        $ids = [];
        foreach ($users as $user) {
            $ids[] = (int) $user->getKey();
        }
        if ($ids === []) {
            return [];
        }

        return array_fill_keys(
            $this->scope(User::query())->whereIn('users.id', array_unique($ids))->pluck('users.id')->map(fn ($id): int => (int) $id)->all(),
            true,
        );
    }

    /** A Sanctum token that still authenticates: not past `expires_at`, not older than `sanctum.expiration`. */
    private function liveToken(QueryBuilder $query, string $alias, CarbonInterface $now): QueryBuilder
    {
        $query->where($alias.'.tokenable_type', User::class)
            ->where(fn (QueryBuilder $expiry) => $expiry->whereNull($alias.'.expires_at')->orWhere($alias.'.expires_at', '>', $now));

        $minutes = config('sanctum.expiration');
        if ($minutes !== null) {
            $query->where($alias.'.created_at', '>', $now->copy()->subMinutes((int) $minutes));
        }

        return $query;
    }
}
