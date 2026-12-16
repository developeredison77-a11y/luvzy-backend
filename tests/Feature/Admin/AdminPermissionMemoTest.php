<?php

namespace Tests\Feature\Admin;

use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminPermissionMemoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_has_permission_true_and_false_parity(): void
    {
        $admin = $this->adminWithPermissions(['users.view', 'dashboard.view']);

        $this->assertTrue($admin->hasPermission('users.view'));
        $this->assertTrue($admin->hasPermission('dashboard.view'));
        $this->assertFalse($admin->hasPermission('wallets.adjust'));
        $this->assertFalse($admin->hasPermission('does.not.exist'));
        $this->assertEqualsCanonicalizing(['users.view', 'dashboard.view'], $admin->permissionSlugs()->all());
    }

    public function test_inactive_admin_is_denied(): void
    {
        $admin = $this->adminWithPermissions(['users.view'], active: false);

        $this->assertFalse($admin->hasPermission('users.view'));
    }

    public function test_repeated_calls_run_at_most_one_query(): void
    {
        $admin = $this->adminWithPermissions(['users.view', 'dashboard.view']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $admin->hasPermission('users.view');
        $admin->hasPermission('dashboard.view');
        $admin->hasPermission('wallets.adjust');
        $admin->permissionSlugs();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(1, $queries);
    }

    public function test_permission_changes_are_visible_after_cache_clear(): void
    {
        $admin = $this->adminWithPermissions(['users.view']);
        $this->assertFalse($admin->hasPermission('wallets.view'));

        $role = $admin->roles()->firstOrFail();
        $role->permissions()->sync(AdminPermission::query()->whereIn('slug', ['users.view', 'wallets.view'])->pluck('id'));

        $this->assertFalse($admin->hasPermission('wallets.view'), 'memo is kept until cleared');
        $admin->forgetPermissionCache();
        $this->assertTrue($admin->hasPermission('wallets.view'));

        $admin->roles()->detach();
        $admin->refresh();
        $this->assertFalse($admin->hasPermission('users.view'));
    }

    public function test_mfa_pending_shares_empty_permissions(): void
    {
        config(['admin.mfa.enforced' => true]);
        $admin = $this->adminWithPermissions(['dashboard.view', 'users.view']);

        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple'])->assertRedirect();
        $this->get('/admin/mfa/setup')->assertOk()->assertInertia(fn ($page) => $page
            ->where('auth.admin.id', $admin->id)
            ->where('auth.admin.permissions', []));
    }

    public function test_shared_props_include_permissions_when_mfa_not_enforced(): void
    {
        config(['admin.mfa.enforced' => false]);
        $admin = $this->adminWithPermissions(['dashboard.view', 'users.view']);

        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple'])->assertRedirect();
        $this->get('/admin/dashboard')->assertOk()->assertInertia(fn ($page) => $page
            ->where('auth.admin.permissions', fn ($permissions) => collect($permissions)->sort()->values()->all() === ['dashboard.view', 'users.view']));
    }

    public function test_loading_performance_indexes_exist(): void
    {
        $this->assertTrue(Schema::hasIndex('users', 'users_pending_profile_image_idx'));
        $this->assertTrue(Schema::hasIndex('call_sessions', 'call_sessions_created_id_idx'));
        $this->assertTrue(Schema::hasIndex('coin_purchases', 'coin_purchases_paid_at_idx'));
        $this->assertTrue(Schema::hasIndex('user_notifications', 'user_notifications_user_read_idx'));
    }

    /** @param list<string> $permissions */
    private function adminWithPermissions(array $permissions, bool $active = true): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Memo Admin',
            'email' => 'memo'.uniqid().'@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
            'is_active' => $active,
        ]);
        $role = AdminRole::query()->create(['name' => 'Memo '.uniqid(), 'slug' => 'memo-'.uniqid()]);
        $role->permissions()->sync(AdminPermission::query()->whereIn('slug', $permissions)->pluck('id'));
        $admin->roles()->attach($role->id);

        return $admin;
    }
}
