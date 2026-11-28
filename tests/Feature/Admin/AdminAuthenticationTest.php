<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminRole;
use App\Models\AdminUser;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_admin_routes_are_separate_from_public_user_authentication(): void
    {
        $this->get('/admin/dashboard')->assertRedirect('/admin/login');
        $this->post('/admin/login', ['email' => 'unknown@example.test', 'password' => 'a-secure-password'])
            ->assertSessionHasErrors('email');
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.login', 'result' => 'failed']);
    }

    public function test_admin_with_permission_can_sign_in_and_view_demo_dashboard(): void
    {
        $admin = $this->createAdmin('super-admin');

        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'correct-horse-battery-staple',
        ])->assertRedirect('/admin/dashboard');

        $this->get('/admin/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Dashboard')
                ->where('filters.from', now(config('app.timezone'))->subDays(29)->toDateString())
                ->where('filters.to', now(config('app.timezone'))->toDateString())
                ->has('generatedAt')
                ->has('can.usersView'));

        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'admin.login',
            'result' => 'succeeded',
        ]);
    }

    public function test_admin_without_dashboard_permission_is_denied(): void
    {
        $role = AdminRole::query()->create(['name' => 'Restricted', 'slug' => 'restricted']);
        $admin = AdminUser::query()->create([
            'name' => 'Restricted Admin',
            'email' => 'restricted@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach($role->id);

        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'correct-horse-battery-staple',
        ])->assertSessionHasErrors('email');

        $this->assertGuest('admin');
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'admin.login',
            'result' => 'denied',
        ]);
    }

    public function test_inactive_admin_is_not_authenticated(): void
    {
        $admin = $this->createAdmin('super-admin', false);

        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'correct-horse-battery-staple',
        ])->assertSessionHasErrors('email');

        $this->assertGuest('admin');
    }

    public function test_logout_invalidates_admin_session_and_audit_log_cannot_be_mutated(): void
    {
        $admin = $this->createAdmin('super-admin');
        $this->actingAsAdmin($admin);
        $log = AdminAuditLog::query()->create(['admin_user_id' => $admin->id, 'action' => 'test.audit', 'result' => 'succeeded']);

        $log->update(['action' => 'changed']);
        $this->assertSame('test.audit', $log->fresh()->action);
        $log->delete();
        $this->assertDatabaseHas('admin_audit_logs', ['id' => $log->id]);

        $this->post('/admin/logout')->assertRedirect('/admin/login');
        $this->assertGuest('admin');
        $this->assertDatabaseHas('admin_audit_logs', ['admin_user_id' => $admin->id, 'action' => 'admin.logout', 'result' => 'succeeded']);
    }

    private function createAdmin(string $roleSlug, bool $active = true): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Admin Test',
            'email' => $roleSlug.'-'.uniqid().'@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
            'is_active' => $active,
        ]);
        $role = AdminRole::query()->where('slug', $roleSlug)->firstOrFail();
        $admin->roles()->attach($role->id);

        return $admin;
    }
}
