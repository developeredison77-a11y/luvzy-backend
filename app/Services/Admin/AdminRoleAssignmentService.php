<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AdminRoleAssignmentService
{
    public function assign(Request $request, AdminUser $actor, AdminUser $target, AdminRole $role, string $reason): void
    {
        if ($actor->is($target)) {
            throw ValidationException::withMessages(['role_id' => 'Administrators cannot change their own role.']);
        }

        // Same hierarchy as the MFA reset: nobody changes the role of an administrator who holds more access than they do
        // (a Super Admin can only be changed by a Super Admin). The denial is audited outside the transaction so it survives.
        if (! $this->mayChangeRoleOf($actor, $target)) {
            app(AdminAuditService::class)->record($request, 'admins.role_assigned', 'denied', $actor, AdminUser::class, $target->getKey(), $reason);
            abort(403);
        }

        DB::transaction(function () use ($request, $actor, $target, $role, $reason): void {
            $lockedTarget = AdminUser::query()->lockForUpdate()->findOrFail($target->getKey());
            if (! $this->mayChangeRoleOf($actor, $lockedTarget)) {
                abort(403);
            }
            $role = AdminRole::query()->with('permissions:id,slug')->lockForUpdate()->findOrFail($role->getKey());
            $actorIsSuperAdmin = $actor->roles()->where('slug', 'super-admin')->exists();

            if ($role->slug === 'super-admin' && ! $actorIsSuperAdmin) {
                abort(403);
            }
            if ($role->slug === 'super-admin' && ! $role->permissions->contains('slug', 'admins.manage')) {
                throw ValidationException::withMessages(['role_id' => 'The Super Admin role must retain administrator management permission.']);
            }

            $actorPermissions = $actor->roles()->with('permissions:id,slug')->get()->flatMap->permissions->pluck('slug')->unique();
            if ($role->permissions->pluck('slug')->diff($actorPermissions)->isNotEmpty()) {
                abort(403);
            }

            $previousRoles = $lockedTarget->roles()->pluck('slug')->all();
            if (in_array('super-admin', $previousRoles, true) && $role->slug !== 'super-admin') {
                $superAdminRole = AdminRole::query()->where('slug', 'super-admin')->lockForUpdate()->first();
                $otherActiveSuperAdmins = $superAdminRole
                    ? DB::table('admin_user_role')
                        ->join('admin_users', 'admin_users.id', '=', 'admin_user_role.admin_user_id')
                        ->where('admin_user_role.admin_role_id', $superAdminRole->getKey())
                        ->where('admin_user_role.admin_user_id', '!=', $lockedTarget->getKey())
                        ->where('admin_users.is_active', true)
                        ->lockForUpdate()
                        ->count()
                    : 0;
                if ($otherActiveSuperAdmins === 0) {
                    throw ValidationException::withMessages(['role_id' => 'Keep at least one active Super Admin account.']);
                }
            }

            $lockedTarget->roles()->sync([$role->getKey()]);
            app(AdminAuditService::class)->record(
                $request,
                'admins.role_assigned',
                'succeeded',
                $actor,
                AdminUser::class,
                $lockedTarget->getKey(),
                $reason,
                ['roles' => $previousRoles],
                ['roles' => [$role->slug]],
            );
        });

        // Instances still in use this request must not keep serving the old permission set.
        $target->forgetPermissionCache();
        $actor->forgetPermissionCache();
    }

    /** A Super Admin may change anyone; others only administrators whose current permissions are all within their own. */
    private function mayChangeRoleOf(AdminUser $actor, AdminUser $target): bool
    {
        if ($actor->roles()->where('slug', 'super-admin')->exists()) {
            return true;
        }
        if ($target->roles()->where('slug', 'super-admin')->exists()) {
            return false;
        }

        $actorPermissions = $actor->roles()->with('permissions:id,slug')->get()->flatMap->permissions->pluck('slug')->unique();
        $targetPermissions = $target->roles()->with('permissions:id,slug')->get()->flatMap->permissions->pluck('slug')->unique();

        return $targetPermissions->diff($actorPermissions)->isEmpty();
    }
}
