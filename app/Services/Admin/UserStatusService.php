<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Events\MemberPageUpdated;
use App\Events\MemberSessionEnded;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserStatusHistory;
use App\Services\Auth\MemberSessionTerminator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UserStatusService
{
    public function update(Request $request, AdminUser $actor, User $user, string $status, string $reason): User
    {
        return DB::transaction(function () use ($request, $actor, $user, $status, $reason): User {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $locked->loadMissing('profile');
            $before = $locked->status;

            if ($locked->isDeleted()) {
                throw ValidationException::withMessages(['status' => 'This account was deleted and cannot be restored.']);
            }
            if ($before === $status) {
                throw ValidationException::withMessages(['status' => 'The account already has this status.']);
            }

            $locked->forceFill(['status' => $status])->save();
            UserStatusHistory::query()->create([
                'user_id' => $locked->getKey(),
                'admin_user_id' => $actor->getKey(),
                'from_status' => $before,
                'to_status' => $status,
                'reason' => $reason,
            ]);

            app(AdminAuditService::class)->record(
                $request,
                'users.status_changed',
                'succeeded',
                $actor,
                User::class,
                $locked->getKey(),
                $reason,
                ['status' => $before],
                ['status' => $status],
            );

            app(AdminMemberPageUpdates::class)->broadcastForAccountTypes(
                $locked->profile?->account_type,
                $locked->profile?->account_type,
            );

            if ($status !== 'active') {
                // Instant logout on every device, after the status change is committed.
                app(MemberSessionTerminator::class)->terminateAfterCommit($locked, MemberSessionEnded::CODE_ACCOUNT_INACTIVE);
            } else {
                // Re-activated: an open Deactivated Account page (website or app) opens Home at once. Own channel only.
                event(new MemberPageUpdated((int) $locked->getKey(), ['account']));
            }

            return $locked;
        });
    }
}
