<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

final class AdminSessionRevocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_recovery_revokes_existing_session_and_allows_a_new_login(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $sessionPath = sys_get_temp_dir().'/luvzy-admin-session-test-'.bin2hex(random_bytes(8));
        mkdir($sessionPath, 0700, true);
        config(['session.driver' => 'file', 'session.files' => $sessionPath]);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');

        $admin = AdminUser::query()->create([
            'name' => 'Test Administrator',
            'email' => 'admin-session@example.test',
            'password' => Hash::make('original-password-123'),
            'is_active' => true,
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));
        $login = $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'original-password-123',
        ])->assertRedirect('/admin/dashboard');
        $cookieName = config('session.cookie');
        $cookie = collect($login->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === $cookieName);
        $this->assertNotNull($cookie);
        $oldCookies = [$cookieName => $cookie->getValue()];

        $this->newBrowserRequest();
        $this->call('GET', '/admin/dashboard', [], $oldCookies)->assertOk();
        $token = Password::broker('admin_users')->createToken($admin);
        $this->newBrowserRequest();
        $this->call('POST', '/admin/password/reset', [
            'email' => $admin->email,
            'token' => $token,
            'password' => 'recovered-password-456',
            'password_confirmation' => 'recovered-password-456',
        ])->assertRedirect('/admin/login');
        $this->newBrowserRequest();
        $this->call('GET', '/admin/dashboard', [], $oldCookies)->assertRedirect('/admin/login');
        $this->newBrowserRequest();
        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'recovered-password-456',
        ])->assertRedirect('/admin/dashboard');
        $this->get('/admin/dashboard')->assertOk();
    }

    public function test_stale_session_inertia_patch_is_redirected_with_303_to_admin_login(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $admin = AdminUser::query()->create([
            'name' => 'Test Administrator',
            'email' => 'stale-patch-admin@example.test',
            'password' => Hash::make('original-password-123'),
            'is_active' => true,
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'original-password-123'])->assertRedirect('/admin/dashboard');
        $admin->forceFill(['password' => Hash::make('changed-password-456')])->save();

        $this->app['auth']->forgetGuards(); // the guard still caches the admin loaded at login
        // A 302 would make the browser repeat PATCH on /admin/login (405).
        $this->patch('/admin/users/order', [], ['X-Inertia' => 'true'])
            ->assertStatus(303)
            ->assertRedirect(route('admin.login'));
        $this->assertGuest('admin');
    }

    public function test_legacy_session_requires_fresh_login(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $admin = AdminUser::query()->create([
            'name' => 'Test Administrator',
            'email' => 'legacy-admin@example.test',
            'password' => Hash::make('original-password-123'),
            'is_active' => true,
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'original-password-123'])->assertRedirect('/admin/dashboard');
        session()->forget('admin_password_fingerprint');

        $this->get('/admin/dashboard')->assertRedirect('/admin/login');
        $this->assertGuest('admin');
    }

    public function test_remembered_admin_can_restore_a_session(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $sessionPath = sys_get_temp_dir().'/luvzy-admin-remember-test-'.bin2hex(random_bytes(8));
        mkdir($sessionPath, 0700, true);
        config(['session.driver' => 'file', 'session.files' => $sessionPath]);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $admin = AdminUser::query()->create([
            'name' => 'Test Administrator',
            'email' => 'remembered-admin@example.test',
            'password' => Hash::make('original-password-123'),
            'is_active' => true,
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));
        $login = $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'original-password-123',
            'remember' => true,
        ])->assertRedirect('/admin/dashboard');
        $recallerName = auth()->guard('admin')->getRecallerName();
        $cookie = collect($login->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === $recallerName);
        $this->assertNotNull($cookie);

        $this->newBrowserRequest();
        $this->call('GET', '/admin/dashboard', [], [$recallerName => $cookie->getValue()])->assertOk();
    }

    public function test_stale_session_gets_no_admin_identity_on_public_pages(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $admin = $this->superAdmin('stale-public@example.test');

        $this->actingAs($admin, 'admin')
            ->withSession(['admin_password_fingerprint' => 'stale-fingerprint'])
            ->get('/admin/password/forgot')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('auth.admin', null)
                ->where('navigationCounts.userReports', null));
    }

    public function test_deactivated_admin_gets_no_identity_on_public_pages(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $admin = $this->superAdmin('inactive-public@example.test');
        $admin->forceFill(['is_active' => false])->save();

        $this->actingAsAdmin($admin)
            ->get('/admin/password/forgot')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('auth.admin', null));
    }

    public function test_stale_session_redirects_before_route_model_binding_can_return_404(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $admin = $this->superAdmin('stale-binding@example.test');

        $this->actingAs($admin, 'admin')
            ->withSession(['admin_password_fingerprint' => 'stale-fingerprint'])
            ->get('/admin/users/999999')
            ->assertRedirect('/admin/login');
    }

    private function superAdmin(string $email): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Test Administrator',
            'email' => $email,
            'password' => Hash::make('original-password-123'),
            'is_active' => true,
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));

        return $admin;
    }

    private function newBrowserRequest(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->forgetInstance('request');
    }
}
