<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Events\MemberPageUpdated;
use App\Events\MemberPresenceChanged;
use App\Models\User;
use App\Services\Admin\AdminMemberPageUpdates;
use App\Services\Legal\HostTermsService;
use App\Services\Presence\PresenceRecorder;
use App\Services\Realtime\PresencePayload;
use Throwable;

/**
 * A girl who is online but owns no phone that can ring ({@see CalleeReachability::ringReadiness()}) cannot take calls, so
 * she is set offline (source `no_ring_device`) instead of staying switched on. Used when her device list changes, when
 * a push finds a dead registration, and by the scheduled sweep (token expiry, freshness window). A no-op while
 * `agora.require_ring_device` is off. Nothing here throws: a presence problem must not break the request or job that
 * triggered it.
 */
final class RingDevicePresence
{
    private const SWEEP_CHUNK = 500;

    public function __construct(private readonly PresenceRecorder $recorder, private readonly CalleeReachability $reachability) {}

    /** @return bool true when she was set offline */
    public function reconcile(User $user): bool
    {
        try {
            if (! (bool) config('agora.require_ring_device', true) || $user->presence_status !== 'online') {
                return false;
            }
            $user->loadMissing('profile');
            if ($user->profile?->account_type !== 'girl' || $this->reachability->hasRingDevice($user)) {
                return false;
            }

            return $this->setOffline($user);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * Scheduled catch-up: every online, active, verified girl without a ring-capable phone goes offline. Per chunk of 500
     * it runs one query for the girls and one for those that still have a phone, never one per girl.
     *
     * @return int girls set offline
     */
    public function sweep(): int
    {
        if (! (bool) config('agora.require_ring_device', true)) {
            return 0;
        }

        $ended = 0;
        $this->reachability->presentScope(User::query())->with('profile')
            ->whereHas('profile', fn ($profile) => $profile->where('account_type', 'girl'))
            ->chunkById(self::SWEEP_CHUNK, function ($girls) use (&$ended): void {
                $reachable = $this->reachability->reachableIds($girls);
                // reachableIds() also drops a Host Terms-locked girl; that lock is not a missing phone, so her switch stays.
                $locked = array_flip(app(HostTermsService::class)->lockedAmong($girls->modelKeys()));
                foreach ($girls as $girl) {
                    $id = (int) $girl->getKey();
                    if (! isset($reachable[$id]) && ! isset($locked[$id]) && $this->setOffline($girl)) {
                        $ended++;
                    }
                }
            }, 'users.id', 'id');

        return $ended;
    }

    private function setOffline(User $user): bool
    {
        try {
            if (! $this->recorder->change($user, 'offline', MemberPresenceChanged::SOURCE_NO_RING_DEVICE)) {
                return false;
            }
            app(AdminMemberPageUpdates::class)->broadcastForAccountTypes('girl', 'girl');
            PresencePayload::broadcast($user);
            // Her own open apps and website show the new switch state and readiness at once.
            event(new MemberPageUpdated((int) $user->getKey(), ['presence', 'account']));
            // Nothing can ring her phone any more: her waiting rings stop now.
            app(CallService::class)->endRingingCallsFor($user);

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}
