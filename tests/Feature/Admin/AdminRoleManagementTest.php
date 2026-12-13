<?php

namespace Tests\Feature\Admin;

use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminRoleManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_super_admin_can_assign_role_with_reason_and_audit(): void
    {
        $actor = $this->adminWithRole('super-admin', 'root@example.test');
        $target = $this->adminWithRole('analytics-viewer', 'viewer@example.test');
        $role = AdminRole::query()->where('slug', 'customer-support')->firstOrFail();
        $this->login($actor);
        $this->get('/admin/administrators')->assertOk()->assertInertia(fn ($page) => $page->component('Admin/Administrators/Index')->has('admins.data', 2));

        $this->patch('/admin/administrators/'.$target->id.'/role', [
            'role_id' => $role->id,
            'reason' => 'Support access was approved by the operations lead.',
        ])->assertRedirect();

        $this->assertSame(['customer-support'], $target->fresh()->roles()->pluck('slug')->all());
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $actor->id,
            'action' => 'admins.role_assigned',
            'subject_id' => (string) $target->id,
        ]);
    }

    public function test_super_admin_cannot_change_own_role(): void
    {
        $actor = $this->adminWithRole('super-admin', 'root@example.test');
        $this->login($actor);

        $this->patch('/admin/administrators/'.$actor->id.'/role', [
            'role_id' => AdminRole::query()->where('slug', 'customer-support')->value('id'),
            'reason' => 'Trying to elevate my own access.',
        ])->assertSessionHasErrors('role_id');
    }

    public function test_admin_cannot_grant_permissions_they_do_not_hold(): void
    {
        $actor = $this->createAdmin('delegator@example.test');
        $delegator = AdminRole::query()->create(['name' => 'Access Delegator', 'slug' => 'access-delegator']);
        $delegator->permissions()->sync(AdminPermission::query()->whereIn('slug', ['admins.manage', 'dashboard.view'])->pluck('id'));
        $actor->roles()->attach($delegator->id);
        $target = $this->adminWithRole('analytics-viewer', 'viewer@example.test');
        $this->login($actor);
        $this->patch('/admin/administrators/'.$target->id.'/role', [
            'role_id' => AdminRole::query()->where('slug', 'finance-manager')->value('id'),
            'reason' => 'Trying to delegate permissions not assigned to me.',
        ])->assertForbidden();

        $this->assertSame(['analytics-viewer'], $target->fresh()->roles()->pluck('slug')->all());
    }

    public function test_last_super_admin_cannot_be_downgraded_by_a_non_super_admin(): void
    {
        $actor = $this->createAdmin('delegator@example.test');
        $delegator = AdminRole::query()->create(['name' => 'Access Delegator', 'slug' => 'access-delegator']);
        // The delegator must hold every permission of the role being assigned, otherwise the (correct) delegation
        // check returns 403 before the last-super-admin rule is reached. Derive them so new role grants cannot rot this fixture.
        $operationsPermissionIds = AdminRole::query()->where('slug', 'operations-admin')->firstOrFail()->permissions()->pluck('admin_permissions.id');
        $delegator->permissions()->sync($operationsPermissionIds->merge(
            AdminPermission::query()->where('slug', 'admins.manage')->pluck('id'),
        )->unique()->all());
        $actor->roles()->attach($delegator->id);
        $target = $this->adminWithRole('super-admin', 'only-root@example.test');
        $this->login($actor);

        $this->patch('/admin/administrators/'.$target->id.'/role', [
            'role_id' => AdminRole::query()->where('slug', 'operations-admin')->value('id'),
            'reason' => 'Attempt to remove the final active Super Admin.',
        ])->assertForbidden(); // a non-super admin may not touch a Super Admin at all (the last-one rule stays as a second guard)

        $this->assertSame(['super-admin'], $target->fresh()->roles()->pluck('slug')->all());
    }

    public function test_super_admin_can_update_role_permissions_with_reason_and_audit(): void
    {
        $actor = $this->adminWithRole('super-admin', 'permission-root@example.test');
        $role = AdminRole::query()->where('slug', 'analytics-viewer')->firstOrFail();
        $dashboardPermission = AdminPermission::query()->where('slug', 'dashboard.view')->firstOrFail();
        $this->login($actor);

        $this->patch('/admin/administrators/roles/'.$role->id.'/permissions', [
            'permission_ids' => [$dashboardPermission->id],
            'reason' => 'Align analytics access with the approved role policy.',
        ])->assertRedirect();

        $this->assertSame(['dashboard.view'], $role->fresh()->permissions()->pluck('slug')->all());
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $actor->id,
            'action' => 'admins.role_permissions_updated',
            'subject_id' => (string) $role->id,
        ]);
    }

    public function test_super_admin_recovery_permissions_cannot_be_removed(): void
    {
        $actor = $this->adminWithRole('super-admin', 'permission-root@example.test');
        $role = AdminRole::query()->where('slug', 'super-admin')->firstOrFail();
        $otherPermissionIds = $role->permissions()->whereNotIn('slug', ['admins.manage', 'dashboard.view'])->pluck('admin_permissions.id')->all();
        $this->login($actor);

        $this->patch('/admin/administrators/roles/'.$role->id.'/permissions', [
            'permission_ids' => $otherPermissionIds,
            'reason' => 'Trying to remove root recovery permissions.',
        ])->assertSessionHasErrors('permission_ids');

        $this->assertTrue($role->fresh()->permissions()->where('slug', 'admins.manage')->exists());
        $this->assertTrue($role->fresh()->permissions()->where('slug', 'dashboard.view')->exists());
    }

    public function test_non_super_admin_cannot_edit_role_permissions(): void
    {
        $actor = $this->adminWithRole('customer-support', 'support@example.test');
        $role = AdminRole::query()->where('slug', 'analytics-viewer')->firstOrFail();
        $this->login($actor);

        $this->patch('/admin/administrators/roles/'.$role->id.'/permissions', [
            'permission_ids' => [AdminPermission::query()->where('slug', 'dashboard.view')->value('id')],
            'reason' => 'Trying to edit a role without Super Admin authority.',
        ])->assertForbidden();
    }

    private function adminWithRole(string $roleSlug, string $email): AdminUser
    {
        $admin = $this->createAdmin($email);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));

        return $admin;
    }

    private function createAdmin(string $email): AdminUser
    {
        return AdminUser::query()->create([
            'name' => 'Access Administrator',
            'email' => $email,
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
    }

    private function login(AdminUser $admin): void
    {
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple'])->assertRedirect();
    }
}
