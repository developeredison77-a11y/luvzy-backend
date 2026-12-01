<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminManagementIndexRequest;
use App\Http\Requests\Admin\AssignAdminRoleRequest;
use App\Http\Requests\Admin\UpdateAdminRolePermissionsRequest;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Services\Admin\AdminRoleAssignmentService;
use App\Services\Admin\AdminRolePermissionService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

final class AdminManagementController extends Controller
{
    public function index(AdminManagementIndexRequest $request): Response
    {
        $actor = $request->user('admin');
        $isSuperAdmin = $actor->roles()->where('slug', 'super-admin')->exists();
        $actorPermissions = $actor->roles()->with('permissions:id,slug')->get()->flatMap->permissions->pluck('slug')->unique();
        $roles = AdminRole::query()->with('permissions:id,slug')->orderBy('name')->get()
            ->reject(static fn (AdminRole $role): bool => $role->slug === 'super-admin' && ! $isSuperAdmin)
            ->filter(fn (AdminRole $role): bool => $role->permissions->pluck('slug')->diff($actorPermissions)->isEmpty())
            ->map(static fn (AdminRole $role): array => ['id' => $role->id, 'name' => $role->name, 'slug' => $role->slug]);
        $permissionGroups = $isSuperAdmin
            ? AdminPermission::query()->orderBy('module')->orderBy('name')->get(['id', 'name', 'slug', 'module'])->groupBy('module')
                ->map(static fn ($permissions, string $module): array => ['module' => $module, 'permissions' => $permissions->map(static fn ($permission): array => ['id' => $permission->id, 'name' => $permission->name, 'slug' => $permission->slug])->values()->all()])->values()
            : collect();
        $editableRoles = $isSuperAdmin
            ? AdminRole::query()->with('permissions:id')->orderBy('name')->get()
                ->map(static fn (AdminRole $role): array => ['id' => $role->id, 'name' => $role->name, 'slug' => $role->slug, 'permissionIds' => $role->permissions->pluck('id')->map(static fn ($id): int => (int) $id)->all()])
            : collect();
        $admins = AdminUser::query()->with('roles:id,name,slug')->orderBy('name')->paginate((int) ($request->validated('per_page') ?? 10))->withQueryString()
            ->through(static fn (AdminUser $admin): array => [
                'id' => $admin->id,
                'name' => $admin->name,
                'email' => $admin->email,
                'isActive' => $admin->is_active,
                'mfaEnrolled' => $admin->hasConfirmedTwoFactor(),
                'roles' => $admin->roles->map(static fn (AdminRole $role): array => ['id' => $role->id, 'name' => $role->name, 'slug' => $role->slug]),
            ]);

        return Inertia::render('Admin/Administrators/Index', [
            'admins' => $admins,
            'roles' => $roles->values(),
            'permissionGroups' => $permissionGroups,
            'editableRoles' => $editableRoles,
            'canEditRoles' => $isSuperAdmin,
            'canResetMfa' => $actor->hasPermission('admins.mfa.reset'),
            'actorId' => $actor->id,
        ]);
    }

    public function assignRole(AssignAdminRoleRequest $request, AdminUser $admin, AdminRoleAssignmentService $service): RedirectResponse
    {
        $role = AdminRole::query()->findOrFail($request->integer('role_id'));
        $service->assign($request, $request->user('admin'), $admin, $role, $request->string('reason')->trim()->toString());

        return back()->with('success', 'Administrator role change recorded.');
    }

    public function updateRolePermissions(UpdateAdminRolePermissionsRequest $request, AdminRole $role, AdminRolePermissionService $service): RedirectResponse
    {
        $service->update(
            $request,
            $request->user('admin'),
            $role,
            array_map('intval', $request->validated('permission_ids')),
            $request->string('reason')->trim()->toString(),
        );

        return back()->with('success', 'Role permissions updated and audited.');
    }
}
