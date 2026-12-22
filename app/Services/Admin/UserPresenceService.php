<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Events\MemberPageUpdated;
use App\Events\MemberPresenceChanged;
use App\Models\AdminUser;
use App\Models\User;
use App\Services\Calls\CalleeReachability;
use App\Services\Calls\CallService;
use App\Services\Calls\MissedCallPresenceGuard;
use App\Services\Notifications\GirlOnlineAlerts;
use App\Services\Presence\PresenceRecorder;
use App\Services\Realtime\PresencePayload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UserPresenceService
{
    public function update(Request $request, AdminUser $actor, User $user, string $presence, string $reason): User
    {
        return DB::transaction(function () use ($request, $actor, $user, $presence, $reason): User {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $locked->loadMissing('profile');
            if ($locked->profile?->account_type === 'boy' && $presence !== 'online') {
                throw ValidationException::withMessages(['presence' => 'Boy accounts are always online.']);
            }
            $before = $locked->presence_status;

            if ($before === $presence) {
                throw ValidationException::withMessages(['presence' => 'The user already has this manual presence status.']);
            }

            // A girl without a phone that can ring would be listed as online but never reachable (flag-gated, see CalleeReachability).
            if ($presence === 'online' && $locked->profile?->account_type === 'girl' && ! app(CalleeReachability::class)->hasRingDevice($locked)) {
                throw ValidationException::withMessages(['presence' => 'This girl has no phone that can ring (install the app, sign in, allow notifications), so she cannot be set online.']);
            }

            app(PresenceRecorder::class)->change($locked, $presence, MemberPresenceChanged::SOURCE_ADMIN, $actor);
            // Going online starts her run of unanswered calls over. Guarded and after commit: a streak problem
            // (e.g. code deployed before the migration) must never fail or roll back the presence change.
            if ($presence === 'online') {
                $lockedId = (int) $locked->getKey();
                DB::afterCommit(fn () => rescue(
                    fn () => MissedCallPresenceGuard::resetStreak($lockedId),
                    report: true,
                ));
            }

            app(AdminAuditService::class)->record(
                $request,
                'users.presence_changed',
                'succeeded',
                $actor,
                User::class,
                $locked->getKey(),
                $reason,
                ['presence_status' => $before],
                ['presence_status' => $presence],
            );

            app(AdminMemberPageUpdates::class)->broadcastForAccountTypes(
                $locked->profile?->account_type,
                $locked->profile?->account_type,
            );
            PresencePayload::broadcast($locked);
            // Her own open apps show the new status at once.
            event(new MemberPageUpdated((int) $locked->getKey(), ['presence', 'account']));
            DB::afterCommit(fn () => app(GirlOnlineAlerts::class)->presenceChanged($locked, $before, $presence));
            // Offline stops every ring still waiting for her (callers and her devices are told).
            if ($presence !== 'online') {
                DB::afterCommit(fn () => app(CallService::class)->endRingingCallsFor($locked));
            }

            return $locked;
        });
    }
}
