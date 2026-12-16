<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AdminRolePermissionService
{
    /** @param list<int> $permissionIds */
    public function update(Request $request, AdminUser $actor, AdminRole $role, array $permissionIds, string $reason): void
    {
        if (! $actor->roles()->where('slug', 'super-admin')->exists()) {
            abort(403);
        }

        DB::transaction(function () use ($request, $actor, $role, $permissionIds, $reason): void {
            $lockedRole = AdminRole::query()->with('permissions:id,slug')->lockForUpdate()->findOrFail($role->getKey());
            $permissionSlugs = DB::table('admin_permissions')->whereIn('id', $permissionIds)->pluck('slug');

            if ($lockedRole->slug === 'super-admin' && (! $permissionSlugs->contains('admins.manage') || ! $permissionSlugs->contains('dashboard.view'))) {
                throw ValidationException::withMessages([
                    'permission_ids' => 'The Super Admin role must retain administrator management and dashboard access.',
                ]);
            }

            $before = $lockedRole->permissions->pluck('slug')->sort()->values()->all();
            $after = $permissionSlugs->sort()->values()->all();
            $lockedRole->permissions()->sync($permissionIds);

            app(AdminAuditService::class)->record(
                $request,
                'admins.role_permissions_updated',
                'succeeded',
                $actor,
                AdminRole::class,
                $lockedRole->getKey(),
                $reason,
                ['permissions' => $before],
                ['permissions' => $after],
            );
        });

        // The actor (a Super Admin) may hold the edited role, and its instance lives for the whole request.
        $actor->forgetPermissionCache();
    }
}
