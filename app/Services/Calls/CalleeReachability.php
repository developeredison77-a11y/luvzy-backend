<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Models\User;
use App\Services\Auth\LiveMemberSessions;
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
 * Nothing else is checked here: no live session and no recent-activity window. She stays online until she switches
 * offline, an admin does, or MissedCallPresenceGuard sets her offline after three unanswered calls in a row.
 * `hasLiveSession()` stays available for the places that genuinely need it (logout ending her ringing calls).
 *
 * Host Terms, call-type switches, plans, blocks and busy state stay with their own checks.
 */
final class CalleeReachability
{
    /** Restricts a users query to reachable girls. Columns are qualified with `users.`. @param Builder<User> $query @return Builder<User> */
    public function scope(Builder $query): Builder
    {
        return $query
            ->where('users.presence_status', 'online')
            ->where('users.status', 'active')
            ->where('users.is_verified', true);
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
