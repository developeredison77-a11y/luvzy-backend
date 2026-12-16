<?php

declare(strict_types=1);

namespace App\Services\Presence;

use App\Events\MemberPresenceChanged;
use App\Models\User;
use App\Services\Admin\AdminMemberPageUpdates;
use App\Services\Auth\MemberSessionPayload;
use App\Services\Calls\CalleeReachability;
use App\Services\Calls\CallService;
use App\Services\Realtime\PresencePayload;
use Throwable;

/**
 * A girl whose last live session ended (sign-out, tokens revoked by an admin or a status change) can no longer answer,
 * so she is set offline instead of staying listed as online.
 *
 * {@see self::afterSessionEnded()} checks that no other live session is left; {@see self::markOffline()} is for callers
 * that just removed every session. Neither throws: a presence problem must not break the sign-out that triggered it.
 */
final class SessionEndPresence
{
    public function __construct(private readonly PresenceRecorder $recorder) {}

    /**
     * One session ended. Another valid token keeps her online; web-guard sessions count too when sessions live in the
     * database (with another driver they cannot be listed, so only tokens are checked).
     */
    public function afterSessionEnded(User $user): void
    {
        try {
            // Cheap exit on the loaded model: only an online member has anything to change.
            if ($user->presence_status !== 'online') {
                return;
            }
            $user->loadMissing('profile');
            if ($user->profile?->account_type !== 'girl') {
                return;
            }
            $reachability = app(CalleeReachability::class);
            $stillSignedIn = config('session.driver') === 'database'
                ? $reachability->hasLiveSession($user)
                : $reachability->hasLiveToken($user);
            if (! $stillSignedIn) {
                $this->markOffline($user);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Scheduled catch-up for sessions that ended without a request (a token that expired or was pruned): every girl who
     * is online with no live token (and, when sessions are in the database, no live web session) is set offline.
     * One query for the online girls per chunk and one token query per chunk, never one per girl.
     *
     * @return int girls set offline
     */
    public function sweepWithoutSession(): int
    {
        $reachability = app(CalleeReachability::class);
        $webSessions = config('session.driver') === 'database'
            ? array_flip(MemberSessionPayload::liveMemberIds(now()->subMinutes(max(1, (int) config('agora.callee_fresh_window_minutes', 15)))->getTimestamp()))
            : [];
        $ended = 0;

        User::query()->with('profile')->where('presence_status', 'online')
            ->whereHas('profile', fn ($profile) => $profile->where('account_type', 'girl'))
            ->chunkById(500, function ($girls) use ($reachability, $webSessions, &$ended): void {
                $withToken = array_flip($reachability->liveTokenHolderIds($girls->modelKeys()));
                foreach ($girls as $girl) {
                    $id = (int) $girl->getKey();
                    if (isset($withToken[$id]) || isset($webSessions[$id])) {
                        continue;
                    }
                    $this->markOffline($girl);
                    if ($girl->presence_status === 'offline') {
                        $ended++;
                    }
                }
            });

        return $ended;
    }

    /** Every session of hers is gone: set her offline (girls only, only when she was online). */
    public function markOffline(User $user, bool $announceToAudience = true): void
    {
        try {
            if ($user->presence_status !== 'online') {
                return;
            }
            $user->loadMissing('profile');
            if ($user->profile?->account_type !== 'girl') {
                return;
            }
            if (! $this->recorder->change($user, 'offline', MemberPresenceChanged::SOURCE_SESSION_ENDED)) {
                return;
            }

            // A caller that already sent the boys' page hint (account closing) asks for it not to be repeated.
            if ($announceToAudience) {
                app(AdminMemberPageUpdates::class)->broadcastForAccountTypes('girl', 'girl');
            }
            PresencePayload::broadcast($user);
            // No device is left to answer: her waiting rings stop now.
            app(CallService::class)->endRingingCallsFor($user);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
