<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Events\AdminContactRequestsUpdated;
use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Services\Admin\AdminMfaService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

final class AdminMfaTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-battery-1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        // phpunit.xml turns MFA off for the other admin tests; these tests switch it on.
        config(['admin.mfa.enforced' => true]);
        RateLimiter::clear('admin-mfa:1|127.0.0.1');
    }

    public function test_unenrolled_admin_is_forced_to_setup_and_blocked_everywhere_else(): void
    {
        $admin = $this->admin('new@example.test');

        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD])->assertRedirect('/admin/mfa/setup');
        $this->get('/admin/dashboard')->assertRedirect('/admin/mfa/setup');
        $this->get('/admin/users')->assertRedirect('/admin/mfa/setup');
        $this->get('/admin/security')->assertRedirect('/admin/mfa/setup');
        $this->get('/admin/mfa/challenge')->assertRedirect('/admin/mfa/setup');
        $this->postJson('/admin/payments/export')->assertStatus(423)->assertJsonPath('redirect', '/admin/mfa/setup');
        $this->get('/admin/mfa/setup')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Mfa/Setup')
            ->where('qrCode', fn ($uri) => str_starts_with((string) $uri, 'data:image/svg+xml;base64,'))
            ->has('manualKey')
            ->where('auth.admin.permissions', []));
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.enrolment_started', 'admin_user_id' => $admin->id]);
    }

    public function test_setup_confirmation_enables_mfa_and_shows_recovery_codes_once(): void
    {
        $admin = $this->admin('enrol@example.test');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        $this->get('/admin/mfa/setup')->assertOk();
        // The pending secret lives only in this session: nothing is stored on the admin before the first valid code.
        $secret = app(AdminMfaService::class)->peekPendingSecret(app('session.store'), $admin->fresh());
        $this->assertNotNull($secret);
        $this->assertNull($admin->fresh()->two_factor_secret);

        $this->post('/admin/mfa/setup', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertNull($admin->fresh()->two_factor_confirmed_at);

        $this->post('/admin/mfa/setup', ['code' => $this->otp($secret)])->assertRedirect('/admin/mfa/recovery-codes');
        $fresh = $admin->fresh();
        $this->assertNotNull($fresh->two_factor_confirmed_at);
        $this->assertSame($secret, $fresh->two_factor_secret, 'The session secret is written to the admin only on confirmation.');
        $this->assertNull(session(AdminMfaService::SESSION_PENDING_SECRET));
        $this->assertCount(10, $fresh->two_factor_recovery_codes);

        $this->get('/admin/mfa/recovery-codes')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Mfa/RecoveryCodes')->has('codes', 10));
        $codes = app(AdminMfaService::class)->pendingCodes(app('session.store'));
        $this->assertCount(10, $codes);
        foreach ($codes as $code) {
            $this->assertNotContains($code, $fresh->two_factor_recovery_codes, 'Only hashes are stored.');
            $this->assertNotContains(str_replace('-', '', $code), $fresh->two_factor_recovery_codes);
        }

        // Until acknowledged, nothing else opens.
        $this->get('/admin/dashboard')->assertRedirect('/admin/mfa/recovery-codes');
        $this->post('/admin/mfa/recovery-codes', [])->assertSessionHasErrors('acknowledged');
        $this->post('/admin/mfa/recovery-codes', ['acknowledged' => true])->assertRedirect();
        $this->get('/admin/mfa/recovery-codes')->assertRedirect('/admin/dashboard');
        $this->get('/admin/dashboard')->assertOk();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.enrolment_confirm', 'result' => 'succeeded']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.enrolment_confirm', 'result' => 'failed']);
    }

    public function test_challenge_is_required_after_login_and_success_regenerates_the_session(): void
    {
        $admin = $this->enrolled('challenge@example.test');
        $secret = $admin->two_factor_secret;

        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD])->assertRedirect('/admin/mfa/challenge');
        $this->get('/admin/dashboard')->assertRedirect('/admin/mfa/challenge');
        $this->get('/admin/mfa/challenge')->assertOk()->assertInertia(fn ($page) => $page->component('Admin/Mfa/Challenge'));
        $this->post('/admin/mfa/challenge', ['code' => '123456'])->assertSessionHasErrors('code');
        $this->get('/admin/dashboard')->assertRedirect('/admin/mfa/challenge');

        $before = session()->getId();
        $this->post('/admin/mfa/challenge', ['code' => $this->otp($secret)])->assertRedirect('/admin/dashboard');
        $this->assertNotSame($before, session()->getId());
        $this->assertIsInt(session(AdminMfaService::SESSION_VERIFIED_AT));
        $this->get('/admin/dashboard')->assertOk();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.challenge', 'result' => 'succeeded', 'admin_user_id' => $admin->id]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.challenge', 'result' => 'failed', 'admin_user_id' => $admin->id]);

        $this->post('/admin/logout');
        $this->assertNull(session(AdminMfaService::SESSION_VERIFIED_AT));
    }

    public function test_replay_of_the_same_or_an_older_time_step_is_rejected(): void
    {
        $admin = $this->enrolled('replay@example.test');
        $secret = $admin->two_factor_secret;
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);

        $code = $this->otp($secret);
        $this->post('/admin/mfa/challenge', ['code' => $code])->assertRedirect('/admin/dashboard');
        $this->assertNotNull($admin->fresh()->two_factor_last_timestep);

        $this->post('/admin/mfa/confirm', ['code' => $code, 'intended' => '/admin/wallets'])->assertSessionHasErrors('code');
        $this->post('/admin/mfa/confirm', ['code' => $this->otp($secret, -1), 'intended' => '/admin/wallets'])->assertSessionHasErrors('code');
        $this->post('/admin/mfa/confirm', ['code' => $this->otp($secret, 1), 'intended' => '/admin/wallets'])->assertRedirect('/admin/wallets');
    }

    public function test_recovery_code_works_exactly_once(): void
    {
        $admin = $this->enrolled('recovery@example.test', $codes);
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);

        $this->post('/admin/mfa/challenge', ['recovery_code' => 'aaaaa-bbbbb'])->assertSessionHasErrors('recovery_code');
        $this->post('/admin/mfa/challenge', ['recovery_code' => strtoupper($codes[0])])->assertRedirect('/admin/dashboard');
        $this->assertCount(9, $admin->fresh()->two_factor_recovery_codes);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.recovery_code_used', 'result' => 'succeeded']);

        $this->post('/admin/logout');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        $this->post('/admin/mfa/challenge', ['recovery_code' => $codes[0]])->assertSessionHasErrors('recovery_code');
        $this->post('/admin/mfa/challenge', ['recovery_code' => str_replace('-', '', $codes[1])])->assertRedirect('/admin/dashboard');
        $this->assertCount(8, $admin->fresh()->two_factor_recovery_codes);
    }

    public function test_five_failures_lock_the_challenge_even_for_a_valid_code(): void
    {
        $admin = $this->enrolled('limit@example.test');
        RateLimiter::clear('admin-mfa:'.$admin->id.'|127.0.0.1');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/mfa/challenge', ['code' => '111111'])->assertSessionHasErrors(['code' => 'The code could not be verified.']);
        }
        $this->post('/admin/mfa/challenge', ['code' => $this->otp($admin->two_factor_secret)])
            ->assertSessionHasErrors(['code' => 'Too many attempts. Try again later.']);
        $this->get('/admin/dashboard')->assertRedirect('/admin/mfa/challenge');
        $this->assertSame(5, AdminAuditLog::query()->where('action', 'admin.mfa.challenge')->where('result', 'failed')->count());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.challenge', 'result' => 'throttled']);
    }

    public function test_remember_me_does_not_bypass_mfa(): void
    {
        $sessionPath = sys_get_temp_dir().'/luvzy-admin-mfa-remember-'.bin2hex(random_bytes(8));
        mkdir($sessionPath, 0700, true);
        config(['session.driver' => 'file', 'session.files' => $sessionPath]);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $admin = $this->enrolled('remember@example.test');

        $login = $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD, 'remember' => true])
            ->assertRedirect('/admin/mfa/challenge');
        $recallerName = Auth::guard('admin')->getRecallerName();
        $cookie = collect($login->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === $recallerName);
        $this->assertNotNull($cookie);

        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->forgetInstance('request');
        $this->call('GET', '/admin/dashboard', [], [$recallerName => $cookie->getValue()])->assertRedirect('/admin/mfa/challenge');
    }

    public function test_sensitive_actions_need_recent_mfa_and_the_window_expires(): void
    {
        $admin = $this->enrolled('stepup@example.test');
        $routes = [
            ['POST', '/admin/payments/999/refunds'],
            ['POST', '/admin/payments/999/reconcile'],
            ['POST', '/admin/payments/webhooks/999/replay'],
            ['POST', '/admin/payments/export'],
            ['PATCH', '/admin/withdrawals/999/status'],
            ['PATCH', '/admin/wallets/999/adjustments'],
            ['PATCH', '/admin/users/999/coin-spending'],
            ['PATCH', '/admin/users/999/earnings-hold'],
            ['PATCH', '/admin/users/999/date-of-birth-confirmation'],
            ['POST', '/admin/coin-packages'],
            ['PATCH', '/admin/coin-packages/999'],
            ['PATCH', '/admin/coin-packages/order'],
            ['PATCH', '/admin/coin-economy/settings'],
            ['POST', '/admin/coin-economy/expenses'],
            ['PATCH', '/admin/coin-economy/expenses/999/status'],
            ['POST', '/admin/users/export'],
            ['PATCH', '/admin/users/999/host-plan'],
            ['POST', '/admin/host-plans'],
            ['PATCH', '/admin/host-plans/settings'],
            ['PATCH', '/admin/host-plans/999'],
            ['DELETE', '/admin/host-plans/999'],
            ['POST', '/admin/spotlight/settings'],
            ['PATCH', '/admin/administrators/999/role'],
            ['PATCH', '/admin/administrators/roles/999/permissions'],
            ['POST', '/admin/administrators/999/mfa-reset'],
            ['PATCH', '/admin/spotlight/bookings/999/cancel'],
            ['PUT', '/admin/app-settings/version'],
            ['PUT', '/admin/app-settings/migration'],
            ['PUT', '/admin/app-settings/maintenance'],
            ['PUT', '/admin/app-settings/banner'],
            ['POST', '/admin/security/recovery-codes'],
        ];

        foreach ($routes as [$method, $uri]) {
            $this->verified($admin, 11 * 60);
            $this->call($method, $uri, [], [], [], ['HTTP_REFERER' => 'http://localhost/admin/wallets?tab=a'])
                ->assertRedirect('/admin/mfa/confirm?intended=%2Fadmin%2Fwallets%3Ftab%3Da');
            $this->verified($admin, 11 * 60);
            $this->json($method, $uri)->assertStatus(423)->assertJsonPath('redirect', '/admin/mfa/confirm?intended=%2Fadmin%2Fdashboard');

            $this->verified($admin, 60);
            $response = $this->call($method, $uri);
            $this->assertNotSame(423, $response->getStatusCode(), "$method $uri");
            $this->assertStringNotContainsString('/admin/mfa/confirm', (string) $response->headers->get('Location'), "$method $uri");
        }

        // The window is configurable and exact (the last route above left new recovery codes waiting to be acknowledged).
        $this->verified($admin, 60);
        $this->post('/admin/mfa/recovery-codes', ['acknowledged' => true])->assertSessionHasNoErrors();
        config(['admin.mfa.recent_minutes' => 5]);
        $this->verified($admin, 6 * 60);
        $this->post('/admin/payments/export')->assertRedirect();
        $this->assertStringContainsString('/admin/mfa/confirm', (string) $this->post('/admin/payments/export')->headers->get('Location'));
        $this->verified($admin, 4 * 60);
        $this->assertStringNotContainsString('/admin/mfa/confirm', (string) $this->post('/admin/payments/export')->headers->get('Location'));
    }

    public function test_step_up_confirmation_returns_to_the_intended_page_and_resets_the_window(): void
    {
        $admin = $this->enrolled('confirm@example.test');
        $this->verified($admin, 3600);

        $this->get('/admin/mfa/confirm?intended=/admin/payments')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Mfa/Confirm')->where('intended', '/admin/payments'));
        $this->post('/admin/mfa/confirm', ['code' => '000000', 'intended' => '/admin/payments'])->assertSessionHasErrors('code');
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.step_up', 'result' => 'failed']);

        $this->post('/admin/mfa/confirm', ['code' => $this->otp($admin->two_factor_secret), 'intended' => '/admin/payments'])->assertRedirect('/admin/payments');
        $this->assertTrue(app(AdminMfaService::class)->sessionIsRecent(request(), $admin->fresh(), 10));
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.step_up', 'result' => 'succeeded']);
    }

    public function test_intended_cannot_redirect_off_site(): void
    {
        $admin = $this->enrolled('redirect@example.test');
        $this->verified($admin, 3600);

        foreach (['https://evil.test/admin', '//evil.test', '/\\evil.test', '/admin/../evil', 'javascript:alert(1)', '/admin@evil.test', '/administrator', '/admin/mfa/confirm', "/admin\r\nLocation: x"] as $value) {
            $this->get('/admin/mfa/confirm?'.http_build_query(['intended' => $value]))
                ->assertInertia(fn ($page) => $page->where('intended', '/admin/dashboard'));
        }
        $this->post('/admin/mfa/confirm', ['code' => $this->otp($admin->two_factor_secret), 'intended' => 'https://evil.test/phish'])
            ->assertRedirect('/admin/dashboard');
        $this->assertSame('/admin/payments?page=2', AdminMfaService::safeIntended('/admin/payments?page=2'));
    }

    public function test_admin_cannot_reset_their_own_mfa(): void
    {
        $admin = $this->enrolled('self@example.test');
        $this->verified($admin, 30);

        $this->post('/admin/administrators/'.$admin->id.'/mfa-reset', ['reason' => 'I would like to remove it.'])->assertSessionHasErrors('reason');
        $this->assertTrue($admin->fresh()->hasConfirmedTwoFactor());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.reset', 'result' => 'denied', 'admin_user_id' => $admin->id]);
        $this->delete('/admin/security/mfa')->assertStatus(404);
        $this->patch('/admin/security', ['mfa' => false])->assertStatus(405);
        $this->assertTrue($admin->fresh()->hasConfirmedTwoFactor());
    }

    public function test_super_admin_reset_needs_permission_step_up_reason_and_ends_target_sessions(): void
    {
        $actor = $this->enrolled('boss@example.test');
        $target = $this->enrolled('target@example.test');
        $oldEpoch = AdminMfaService::epochOf($target);
        $oldRemember = $target->remember_token;
        $url = '/admin/administrators/'.$target->id.'/mfa-reset';

        $this->verified($actor, 11 * 60);
        $this->post($url, ['reason' => 'Lost phone, identity verified by phone call.'])->assertRedirect('/admin/mfa/confirm?intended=%2Fadmin%2Fdashboard');
        $this->assertTrue($target->fresh()->hasConfirmedTwoFactor());

        $this->verified($actor, 30);
        $this->post($url, ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post($url, ['reason' => 'Lost phone, identity verified by phone call.'])->assertSessionHasNoErrors();
        $fresh = $target->fresh();
        $this->assertFalse($fresh->hasConfirmedTwoFactor());
        $this->assertNull($fresh->two_factor_secret);
        $this->assertNull($fresh->two_factor_recovery_codes);
        $this->assertNotSame($oldRemember, $fresh->remember_token);
        $log = AdminAuditLog::query()->where('action', 'admin.mfa.reset')->where('result', 'succeeded')->firstOrFail();
        $this->assertSame($actor->id, $log->admin_user_id);
        $this->assertSame((string) $target->id, $log->subject_id);
        $this->assertSame('Lost phone, identity verified by phone call.', $log->reason);

        // The target's earlier verified session is dead; signing in again forces a fresh enrolment.
        Auth::guard('admin')->logout();
        $this->actingAsAdmin($fresh)->withSession([
            AdminMfaService::SESSION_VERIFIED_AT => time(),
            AdminMfaService::SESSION_EPOCH => $oldEpoch,
        ])->get('/admin/dashboard')->assertRedirect('/admin/login');
        $this->assertGuest('admin');
        $this->post('/admin/login', ['email' => $target->email, 'password' => self::PASSWORD])->assertRedirect('/admin/mfa/setup');

        // Without the reset permission (but able to manage administrators) the route is forbidden.
        $role = AdminRole::query()->create(['name' => 'Access Manager', 'slug' => 'access-manager', 'description' => 'x', 'is_system' => false]);
        $role->permissions()->sync(AdminPermission::query()->whereIn('slug', ['dashboard.view', 'admins.manage'])->pluck('id'));
        $manager = $this->enrolled('manager@example.test', roleId: $role->id);
        $this->verified($manager, 30);
        $this->post($url, ['reason' => 'Lost phone, identity verified by phone call.'])->assertForbidden();
    }

    public function test_cli_break_glass_reset(): void
    {
        $admin = $this->enrolled('cli@example.test');

        $this->artisan('admin:mfa-reset', ['email' => 'cli@example.test'])->expectsConfirmation('Reset two-factor authentication for cli@example.test? They must enrol again and all their sessions end.', 'no')->assertExitCode(1);
        $this->assertTrue($admin->fresh()->hasConfirmedTwoFactor());

        $this->artisan('admin:mfa-reset', ['email' => 'CLI@example.test'])->expectsConfirmation('Reset two-factor authentication for cli@example.test? They must enrol again and all their sessions end.', 'yes')->assertExitCode(0);
        $this->assertFalse($admin->fresh()->hasConfirmedTwoFactor());
        $this->assertNotSame($admin->remember_token, $admin->fresh()->remember_token);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.reset', 'result' => 'succeeded', 'subject_id' => (string) $admin->id]);
        $this->artisan('admin:mfa-reset', ['email' => 'nobody@example.test', '--force' => true])->assertExitCode(1);
    }

    public function test_every_session_enrolling_gets_its_own_secret_and_every_setup_view_is_audited(): void
    {
        $admin = $this->admin('own-secret@example.test');
        // A pending secret an earlier version left in the database is dropped on the next setup view and never shown.
        $admin->forceFill(['two_factor_secret' => 'LEGACYSECRETLEGACYSECRETLEGACY12'])->save();

        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        $page = $this->get('/admin/mfa/setup')->assertOk();
        $this->assertStringNotContainsString('LEGACYSECRET', (string) $page->getContent());
        $this->assertNull($admin->fresh()->two_factor_secret);
        $first = app(AdminMfaService::class)->peekPendingSecret(app('session.store'), $admin->fresh());
        $this->assertNotNull($first);
        $page->assertInertia(fn ($inertia) => $inertia->where('manualKey', trim(chunk_split($first, 4, ' '))));

        // Reloading the page in the same session keeps the secret the person already scanned; each view is audited.
        $this->get('/admin/mfa/setup')->assertOk();
        $this->assertSame($first, app(AdminMfaService::class)->peekPendingSecret(app('session.store'), $admin->fresh()));
        $this->assertSame(2, AdminAuditLog::query()->where('action', 'admin.mfa.setup_viewed')->where('admin_user_id', $admin->id)->count());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'admin.mfa.enrolment_started')->where('admin_user_id', $admin->id)->count());

        // A second password-only session (someone with the password) is shown a different secret, and nothing is stored.
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        $this->get('/admin/mfa/setup')->assertOk();
        $second = app(AdminMfaService::class)->peekPendingSecret(app('session.store'), $admin->fresh());
        $this->assertNotNull($second);
        $this->assertNotSame($first, $second);
        $this->assertNull($admin->fresh()->two_factor_secret);
        $this->assertSame(3, AdminAuditLog::query()->where('action', 'admin.mfa.setup_viewed')->where('admin_user_id', $admin->id)->count());

        // The secret of the first session does not work in this one; this session's own secret does.
        $this->post('/admin/mfa/setup', ['code' => $this->otp($first)])->assertSessionHasErrors('code');
        $this->assertNull($admin->fresh()->two_factor_confirmed_at);
        $this->post('/admin/mfa/setup', ['code' => $this->otp($second)])->assertRedirect('/admin/mfa/recovery-codes');
        $this->assertSame($second, $admin->fresh()->two_factor_secret);
    }

    public function test_the_enrolment_that_confirms_first_wins_and_the_other_session_cannot_overwrite_it(): void
    {
        $admin = $this->admin('race@example.test');
        $service = app(AdminMfaService::class);
        Log::spy();

        $codes = $service->confirmEnrolment($admin, 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', 7);
        $this->assertCount(10, $codes);
        $this->assertNull($service->confirmEnrolment($admin->fresh(), 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB', 8), 'A second confirmation after enrolment is refused.');
        $fresh = $admin->fresh();
        $this->assertSame('AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', $fresh->two_factor_secret);
        $this->assertSame(7, $fresh->two_factor_last_timestep);
        Log::shouldHaveReceived('notice')->withArgs(fn (string $message): bool => str_contains($message, 'Admin MFA enrolment completed'))->once();
    }

    public function test_an_mfa_reset_is_logged_as_an_alert_and_clears_every_counter_and_lock(): void
    {
        $admin = $this->enrolled('reset-clears@example.test');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        for ($i = 1; $i <= 11; $i++) {
            $this->fromIp('203.0.113.'.$i)->post('/admin/mfa/challenge', ['code' => '111111']);
        }
        $this->assertTrue(Cache::has('admin-mfa-lock:'.$admin->id));
        $this->assertNotNull(Cache::get('admin-mfa-lock-level:'.$admin->id));
        // Per-IP counters: five hits from one address leave it refused.
        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit('admin-mfa:'.$admin->id.'|198.51.100.7', 60);
        }
        Log::spy();

        app(AdminMfaService::class)->reset($admin->fresh());

        $this->assertFalse(Cache::has('admin-mfa-lock:'.$admin->id));
        $this->assertNull(Cache::get('admin-mfa-lock-level:'.$admin->id));
        $this->assertSame(0, RateLimiter::attempts('admin-mfa-admin:'.$admin->id));
        $this->assertSame(0, RateLimiter::attempts('admin-mfa-day:'.$admin->id));
        $request = Request::create('/admin/mfa/setup', 'POST', server: ['REMOTE_ADDR' => '198.51.100.7']);
        $this->assertTrue(app(AdminMfaService::class)->beginAttempt($request, $admin->fresh(), 'admin.mfa.enrolment_confirm'), 'The per-IP counter of the old enrolment is gone.');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'Admin MFA reset'))->once();
    }

    public function test_cli_unlock_lifts_the_attempt_lock_confirms_and_is_audited(): void
    {
        $admin = $this->enrolled('unlock@example.test');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/mfa/challenge', ['code' => '111111']);
        }
        $this->post('/admin/mfa/challenge', ['code' => $this->otp($admin->two_factor_secret)])
            ->assertSessionHasErrors(['code' => 'Too many attempts. Try again later.']);

        $prompt = 'Lift the two-factor attempt lock for unlock@example.test? Their failed-attempt counters are cleared.';
        $this->artisan('admin:mfa-unlock', ['email' => 'unlock@example.test'])->expectsConfirmation($prompt, 'no')->assertExitCode(1);
        $this->assertDatabaseMissing('admin_audit_logs', ['action' => 'admin.mfa.unlocked']);
        $this->artisan('admin:mfa-unlock', ['email' => 'nobody@example.test', '--force' => true])->assertExitCode(1);

        $this->artisan('admin:mfa-unlock', ['email' => 'UNLOCK@example.test'])->expectsConfirmation($prompt, 'yes')->assertExitCode(0);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.unlocked', 'result' => 'succeeded', 'subject_id' => (string) $admin->id]);
        $this->assertTrue($admin->fresh()->hasConfirmedTwoFactor(), 'Unlocking does not touch the enrolment.');
        $this->post('/admin/mfa/challenge', ['code' => $this->otp($admin->two_factor_secret)])->assertRedirect('/admin/dashboard');
    }

    public function test_slow_guessing_over_a_day_raises_an_alert_and_then_locks_the_account(): void
    {
        $admin = $this->enrolled('slow@example.test');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        // Wide per-admin window limit so only the 24 hour cap can lock; each guess comes from another address.
        config(['admin.mfa.max_attempts_per_admin' => 1000, 'admin.mfa.max_attempts_24h' => 30, 'admin.mfa.alert_attempts_24h' => 15]);
        Log::spy();

        for ($i = 1; $i <= 14; $i++) {
            $this->fromIp('203.0.113.'.$i)->post('/admin/mfa/challenge', ['code' => '111111']);
        }
        Log::shouldNotHaveReceived('warning');
        $this->fromIp('203.0.113.15')->post('/admin/mfa/challenge', ['code' => '111111']);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'many failed codes'))->once();

        for ($i = 16; $i <= 30; $i++) {
            $this->fromIp('203.0.113.'.$i)->post('/admin/mfa/challenge', ['code' => '111111'])
                ->assertSessionHasErrors(['code' => 'The code could not be verified.']);
        }
        $this->assertDatabaseMissing('admin_audit_logs', ['action' => 'admin.mfa.locked']);
        // The route's own 30 a minute throttle is used up by now: the 31st guess comes a little later.
        $this->travel(2)->minutes();
        $this->fromIp('203.0.113.31')->post('/admin/mfa/challenge', ['code' => $this->otp($admin->two_factor_secret)])
            ->assertSessionHasErrors(['code' => 'Too many attempts. Try again later.']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.locked', 'result' => 'throttled', 'admin_user_id' => $admin->id]);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'Admin MFA lockout'))->once();
    }

    public function test_a_burst_crossing_the_limit_together_locks_once_and_keeps_counting(): void
    {
        $admin = $this->enrolled('burst@example.test');
        $service = app(AdminMfaService::class);
        $request = Request::create('/admin/mfa/challenge', 'POST', server: ['REMOTE_ADDR' => '203.0.113.50']);
        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue($service->beginAttempt(Request::create('/', 'POST', server: ['REMOTE_ADDR' => '203.0.113.'.(100 + $i)]), $admin, 'admin.mfa.challenge'));
        }

        // Another request holds the lock guard (it is recording the lockout right now): this one is refused and adds nothing.
        Cache::add('admin-mfa-locking:'.$admin->id, 1, 10);
        $this->assertFalse($service->beginAttempt($request, $admin, 'admin.mfa.challenge'));
        $this->assertNull(Cache::get('admin-mfa-lock-level:'.$admin->id));
        $this->assertDatabaseMissing('admin_audit_logs', ['action' => 'admin.mfa.locked']);
        Cache::forget('admin-mfa-locking:'.$admin->id);

        // The crossing request locks once, one level, and does not clear the per-admin counter.
        $this->assertFalse($service->beginAttempt($request, $admin, 'admin.mfa.challenge'));
        $this->assertSame(1, (int) Cache::get('admin-mfa-lock-level:'.$admin->id));
        $this->assertGreaterThan(10, RateLimiter::attempts('admin-mfa-admin:'.$admin->id));
        // Requests arriving later see the lock and neither add counts nor raise the level.
        $this->assertFalse($service->beginAttempt($request, $admin, 'admin.mfa.challenge'));
        $this->assertSame(1, (int) Cache::get('admin-mfa-lock-level:'.$admin->id));
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'admin.mfa.locked')->count());
    }

    public function test_a_password_only_session_opened_before_enrolment_goes_to_the_challenge_when_the_admin_enrols_elsewhere(): void
    {
        $admin = $this->admin('elsewhere@example.test');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD])->assertRedirect('/admin/mfa/setup');
        $this->assertSame(0, session(AdminMfaService::SESSION_LOGIN_EPOCH));

        // The admin finishes enrolment in another browser.
        $admin->forceFill(['two_factor_secret' => (new Google2FA)->generateSecretKey(32)])->save();
        app(AdminMfaService::class)->confirmEnrolment($admin->fresh());
        $this->app['auth']->forgetGuards();

        $this->get('/admin/dashboard')->assertRedirect('/admin/mfa/challenge');
        $this->assertAuthenticated('admin');
        $this->get('/admin/mfa/setup')->assertRedirect('/admin/dashboard');
        $this->post('/admin/mfa/challenge', ['code' => $this->otp($admin->fresh()->two_factor_secret)])->assertRedirect('/admin/dashboard');
        $this->get('/admin/dashboard')->assertOk();
    }

    public function test_recovery_codes_can_be_regenerated_after_step_up_and_old_codes_die(): void
    {
        $admin = $this->enrolled('regen@example.test', $codes);
        $this->verified($admin, 11 * 60);
        $this->post('/admin/security/recovery-codes')->assertRedirect('/admin/mfa/confirm?intended=%2Fadmin%2Fdashboard');

        $this->verified($admin, 30);
        $this->post('/admin/security/recovery-codes')->assertRedirect('/admin/mfa/recovery-codes');
        $this->get('/admin/mfa/recovery-codes')->assertOk()->assertInertia(fn ($page) => $page->has('codes', 10));
        $this->assertCount(10, $admin->fresh()->two_factor_recovery_codes);
        $this->assertFalse(app(AdminMfaService::class)->consumeRecoveryCode($admin->fresh(), $codes[0]));
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.recovery_codes_regenerated']);
        $this->post('/admin/mfa/recovery-codes', ['acknowledged' => true]);
        $this->get('/admin/mfa/recovery-codes')->assertRedirect('/admin/dashboard');
    }

    public function test_secrets_never_leak_into_pages_serialisation_or_audit_logs(): void
    {
        $admin = $this->enrolled('leak@example.test', $codes);
        $secret = $admin->two_factor_secret;
        $this->verified($admin, 30);

        foreach (['/admin/security', '/admin/dashboard', '/admin/administrators', '/admin/mfa/challenge', '/admin/mfa/confirm', '/admin/audit-logs'] as $uri) {
            $content = (string) $this->get($uri)->getContent();
            $this->assertStringNotContainsString($secret, $content, $uri);
            $this->assertStringNotContainsString('two_factor', $content, $uri);
            $this->assertStringNotContainsString($codes[0], $content, $uri);
        }
        $this->get('/admin/security')->assertInertia(fn ($page) => $page->where('mfa.enrolled', true)->where('mfa.recoveryCodesRemaining', 10)->missing('mfa.secret'));

        $array = $admin->fresh()->toArray();
        $json = $admin->fresh()->toJson();
        foreach (['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_timestep', 'password', 'remember_token'] as $key) {
            $this->assertArrayNotHasKey($key, $array);
        }
        $this->assertStringNotContainsString($secret, $json);
        $this->assertNotSame($secret, $admin->fresh()->getRawOriginal('two_factor_secret'), 'Secret is encrypted at rest.');

        $this->post('/admin/mfa/confirm', ['code' => $this->otp($secret), 'intended' => '/admin/dashboard']);
        $this->post('/admin/mfa/confirm', ['code' => '654321', 'intended' => '/admin/dashboard']);
        foreach (AdminAuditLog::query()->get() as $row) {
            $blob = json_encode($row->toArray());
            $this->assertStringNotContainsString($secret, $blob);
            $this->assertStringNotContainsString($codes[0], $blob);
            $this->assertStringNotContainsString('654321', $blob);
        }
    }

    public function test_production_enforces_mfa_even_when_the_flag_is_off(): void
    {
        config(['admin.mfa.enforced' => false]);
        $admin = $this->admin('prod@example.test');

        $this->assertFalse(AdminMfaService::enforced());
        $this->actingAsAdmin($admin)->get('/admin/dashboard')->assertOk();

        $this->app['env'] = 'production';
        $this->assertTrue(AdminMfaService::enforced());
        $this->actingAsAdmin($admin)->get('/admin/dashboard')->assertRedirect('/admin/mfa/setup');
    }

    public function test_failures_spread_over_many_ips_still_lock_the_account_and_raise_an_alert(): void
    {
        $admin = $this->enrolled('rotate@example.test');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        Log::spy();

        // Every guess comes from a different IP, so the admin+IP limit never triggers; the per-admin limit does.
        for ($i = 1; $i <= 10; $i++) {
            $this->fromIp('203.0.113.'.$i)->post('/admin/mfa/challenge', ['code' => '111111'])
                ->assertSessionHasErrors(['code' => 'The code could not be verified.']);
        }
        $this->assertDatabaseMissing('admin_audit_logs', ['action' => 'admin.mfa.locked']);

        // The 11th attempt is counted before it is checked, so even the right code is refused.
        $this->fromIp('203.0.113.99')->post('/admin/mfa/challenge', ['code' => $this->otp($admin->two_factor_secret)])
            ->assertSessionHasErrors(['code' => 'Too many attempts. Try again later.']);
        $this->get('/admin/dashboard')->assertRedirect('/admin/mfa/challenge');
        $this->assertSame(10, AdminAuditLog::query()->where('action', 'admin.mfa.challenge')->where('result', 'failed')->count());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.locked', 'result' => 'throttled', 'admin_user_id' => $admin->id]);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'Admin MFA lockout'))->once();

        // Step-up and enrolment confirmation are behind the same lock, and a recovery code does not get around it.
        $this->verified($admin, 3600);
        $this->fromIp('203.0.113.100')->post('/admin/mfa/confirm', ['code' => $this->otp($admin->two_factor_secret)])
            ->assertSessionHasErrors(['code' => 'Too many attempts. Try again later.']);
        $this->fromIp('203.0.113.101')->post('/admin/mfa/challenge', ['recovery_code' => 'aaaaa-bbbbb'])
            ->assertSessionHasErrors(['recovery_code' => 'Too many attempts. Try again later.']);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'admin.mfa.locked')->count(), 'The lockout is audited once.');
    }

    public function test_lockouts_escalate_and_a_success_resets_them(): void
    {
        $admin = $this->enrolled('escalate@example.test');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        $start = Carbon::now();
        $ip = 0;
        $burn = function () use (&$ip): void {
            for ($i = 0; $i < 11; $i++) {
                $this->fromIp('198.51.100.'.(++$ip))->post('/admin/mfa/challenge', ['code' => '111111']);
            }
        };
        $valid = fn () => $this->fromIp('198.51.100.'.(++$ip))->post('/admin/mfa/challenge', ['code' => $this->otp($admin->two_factor_secret)]);

        // First lockout: 15 minutes.
        $burn();
        Carbon::setTestNow($start->copy()->addMinutes(14));
        $valid()->assertSessionHasErrors(['code' => 'Too many attempts. Try again later.']);

        // Second lockout, straight after the first ended: 30 minutes.
        Carbon::setTestNow($start->copy()->addMinutes(16));
        $burn();
        Carbon::setTestNow($start->copy()->addMinutes(16 + 29));
        $valid()->assertSessionHasErrors(['code' => 'Too many attempts. Try again later.']);

        Carbon::setTestNow($start->copy()->addMinutes(16 + 31));
        $valid()->assertRedirect('/admin/dashboard');
        $this->assertSame(2, AdminAuditLog::query()->where('action', 'admin.mfa.locked')->count());

        // The success cleared the escalation: the next lockout is back to 15 minutes.
        $this->post('/admin/logout');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        $afterSuccess = Carbon::now();
        $burn();
        Carbon::setTestNow($afterSuccess->copy()->addMinutes(16));
        $this->fromIp('198.51.100.'.(++$ip))->post('/admin/mfa/challenge', ['code' => $this->otp($admin->two_factor_secret, 1)])->assertRedirect('/admin/dashboard');
        Carbon::setTestNow();
    }

    public function test_the_mfa_post_routes_have_their_own_named_throttle(): void
    {
        foreach (['admin.mfa.setup.confirm', 'admin.mfa.challenge.verify', 'admin.mfa.confirm.verify'] as $name) {
            $this->assertContains('throttle:30,1,admin-mfa', Route::getRoutes()->getByName($name)->gatherMiddleware(), $name);
        }
    }

    public function test_step_up_accepts_a_recovery_code_once_and_audits_it(): void
    {
        $admin = $this->enrolled('stepup-recovery@example.test', $codes);
        $this->verified($admin, 3600);

        $this->post('/admin/mfa/confirm', ['recovery_code' => 'aaaaa-bbbbb', 'intended' => '/admin/wallets'])->assertSessionHasErrors('recovery_code');
        $this->post('/admin/mfa/confirm', ['recovery_code' => strtoupper($codes[0]), 'intended' => '/admin/wallets'])->assertRedirect('/admin/wallets');
        $this->assertCount(9, $admin->fresh()->two_factor_recovery_codes);
        $this->assertTrue(app(AdminMfaService::class)->sessionIsRecent(request(), $admin->fresh(), 10));
        $log = AdminAuditLog::query()->where('action', 'admin.mfa.recovery_code_used')->where('result', 'succeeded')->firstOrFail();
        $this->assertSame('step_up', $log->after_values['via']);

        $this->verified($admin->fresh(), 3600);
        $this->post('/admin/mfa/confirm', ['recovery_code' => $codes[0], 'intended' => '/admin/wallets'])->assertSessionHasErrors('recovery_code');
    }

    public function test_a_deep_link_returns_after_the_challenge_but_background_requests_do_not_set_it(): void
    {
        $admin = $this->enrolled('deeplink@example.test');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD])->assertRedirect('/admin/mfa/challenge');

        $this->get('/admin/users?page=2&q=a')->assertRedirect('/admin/mfa/challenge');
        $this->assertSame('/admin/users?page=2&q=a', session('url.intended'));

        $this->getJson('/admin/wallets')->assertStatus(423);
        $this->get('/admin/wallets', ['X-Inertia' => 'true', 'X-Inertia-Partial-Data' => 'wallets', 'X-Inertia-Partial-Component' => 'Admin/Wallets/Index']);
        $this->post('/admin/payments/export');
        $this->assertSame('/admin/users?page=2&q=a', session('url.intended'));

        $this->post('/admin/mfa/challenge', ['code' => $this->otp($admin->two_factor_secret)])->assertRedirect('/admin/users?page=2&q=a');
        $this->assertNull(session('url.intended'));
    }

    public function test_an_absolute_or_foreign_intended_url_is_never_followed(): void
    {
        $admin = $this->enrolled('foreign@example.test');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);

        session(['url.intended' => 'https://evil.test/admin/users']);
        $this->post('/admin/mfa/challenge', ['code' => $this->otp($admin->two_factor_secret)])->assertRedirect('/admin/dashboard');

        // Laravel's guest redirect stores an absolute URL on this host: it is cut down to a path.
        $this->post('/admin/logout');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        session(['url.intended' => 'http://localhost/admin/payments?page=3']);
        $this->post('/admin/mfa/challenge', ['code' => $this->otp($admin->two_factor_secret, 1)])->assertRedirect('/admin/payments?page=3');
    }

    public function test_admins_without_the_permission_get_403_before_any_code_prompt(): void
    {
        $role = AdminRole::query()->create(['name' => 'Payments Viewer', 'slug' => 'payments-viewer', 'description' => 'x', 'is_system' => false]);
        $role->permissions()->sync(AdminPermission::query()->whereIn('slug', ['dashboard.view', 'payments.view', 'withdrawals.review'])->pluck('id'));
        $viewer = $this->enrolled('viewer@example.test', roleId: $role->id);

        foreach ([['POST', '/admin/payments/999/refunds'], ['POST', '/admin/payments/999/reconcile'], ['POST', '/admin/payments/export'], ['GET', '/admin/withdrawals/999/payout-details'], ['PATCH', '/admin/users/999/coin-spending']] as [$method, $uri]) {
            $this->verified($viewer, 11 * 60);
            $this->json($method, $uri)->assertForbidden();
            $this->call($method, $uri)->assertForbidden();
        }
        // The step-up still protects an admin who does hold the permission.
        $approver = $this->enrolled('approver@example.test');
        $this->verified($approver, 11 * 60);
        $this->json('POST', '/admin/payments/999/refunds')->assertStatus(423);
    }

    public function test_payout_details_need_a_recent_check(): void
    {
        $admin = $this->enrolled('payout@example.test');
        $referer = ['Referer' => 'http://localhost/admin/withdrawals/999'];

        $this->verified($admin, 11 * 60);
        $this->getJson('/admin/withdrawals/999/payout-details', $referer)
            ->assertStatus(423)
            ->assertJsonPath('redirect', '/admin/mfa/confirm?intended=%2Fadmin%2Fwithdrawals%2F999');

        $this->verified($admin, 30);
        $this->assertNotSame(423, $this->getJson('/admin/withdrawals/999/payout-details', $referer)->getStatusCode());
    }

    public function test_pages_with_secrets_are_not_cacheable_and_history_is_encrypted_then_cleared(): void
    {
        $admin = $this->enrolled('history@example.test');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);

        $challenge = $this->get('/admin/mfa/challenge');
        $this->assertTrue($challenge->viewData('page')['encryptHistory']);
        $this->assertNoStore($challenge);

        $this->post('/admin/mfa/challenge', ['code' => $this->otp($admin->two_factor_secret)])->assertRedirect('/admin/dashboard');
        $this->assertTrue(session('inertia.clear_history'), 'Passing MFA clears the browser history.');
        $dashboard = $this->get('/admin/dashboard');
        $this->assertTrue($dashboard->viewData('page')['clearHistory']);
        $this->assertTrue($dashboard->viewData('page')['encryptHistory']);

        $security = $this->get('/admin/security');
        $this->assertFalse($security->viewData('page')['clearHistory']);
        $this->assertTrue($security->viewData('page')['encryptHistory']);
        $this->assertNoStore($security);

        $this->verified($admin, 30);
        $this->post('/admin/security/recovery-codes')->assertRedirect('/admin/mfa/recovery-codes');
        $this->assertNoStore($this->get('/admin/mfa/recovery-codes'));
        $this->post('/admin/mfa/recovery-codes', ['acknowledged' => true])->assertRedirect();
        $this->assertTrue(session('inertia.clear_history'), 'Acknowledging recovery codes clears the browser history.');

        $this->get('/admin/dashboard');
        $this->post('/admin/logout');
        $this->assertTrue(session('inertia.clear_history'), 'Logging out clears the browser history.');
        $login = $this->get('/admin/login');
        $this->assertTrue($login->viewData('page')['clearHistory']);
        $this->assertTrue($login->viewData('page')['encryptHistory']);

        // The setup page (QR code and manual key) is not cacheable either.
        $fresh = $this->admin('fresh-setup@example.test');
        $this->post('/admin/login', ['email' => $fresh->email, 'password' => self::PASSWORD]);
        $this->assertNoStore($this->get('/admin/mfa/setup'));
    }

    public function test_only_a_super_admin_can_reset_a_super_admins_mfa(): void
    {
        $role = AdminRole::query()->create(['name' => 'Access Manager', 'slug' => 'access-manager', 'description' => 'x', 'is_system' => false]);
        $role->permissions()->sync(AdminPermission::query()->whereIn('slug', ['dashboard.view', 'admins.manage', 'admins.mfa.reset'])->pluck('id'));
        $this->assertSame(3, $role->permissions()->count());
        $manager = $this->enrolled('manager2@example.test', roleId: $role->id);
        $superTarget = $this->enrolled('super-target@example.test');
        $plainRole = AdminRole::query()->where('slug', 'customer-support')->value('id');
        $plainTarget = $this->enrolled('plain-target@example.test', roleId: $plainRole);

        $this->verified($manager, 30);
        $this->post('/admin/administrators/'.$superTarget->id.'/mfa-reset', ['reason' => 'Lost phone, identity verified by phone call.'])->assertForbidden();
        $this->assertTrue($superTarget->fresh()->hasConfirmedTwoFactor());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.mfa.reset', 'result' => 'denied', 'admin_user_id' => $manager->id, 'subject_id' => (string) $superTarget->id]);

        $this->post('/admin/administrators/'.$plainTarget->id.'/mfa-reset', ['reason' => 'Lost phone, identity verified by phone call.'])->assertSessionHasNoErrors();
        $this->assertFalse($plainTarget->fresh()->hasConfirmedTwoFactor());
    }

    public function test_a_reset_also_ends_the_targets_password_only_sessions(): void
    {
        $target = $this->enrolled('stale-session@example.test');
        $this->post('/admin/login', ['email' => $target->email, 'password' => self::PASSWORD])->assertRedirect('/admin/mfa/challenge');
        $this->get('/admin/mfa/challenge')->assertOk();

        // An administrator resets the target while the target's password-only session (not yet past MFA) is still open.
        app(AdminMfaService::class)->reset($target->fresh());
        $this->app['auth']->forgetGuards();

        // That session must not be able to enrol a new authenticator (trust on first use) after the reset.
        $this->get('/admin/mfa/setup')->assertRedirect('/admin/login');
        $this->assertGuest('admin');
    }

    public function test_a_password_only_session_cannot_subscribe_to_the_admin_channel(): void
    {
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'test-key',
            'broadcasting.connections.pusher.secret' => 'test-secret',
            'broadcasting.connections.pusher.app_id' => 'test-app',
            'broadcasting.connections.pusher.options.cluster' => 'mt1',
        ]);
        Broadcast::purge();
        require base_path('routes/channels.php');
        $channel = app(Broadcaster::class)->getChannels()[AdminContactRequestsUpdated::CHANNEL];

        $admin = $this->enrolled('channel@example.test', roleId: AdminRole::query()->where('slug', 'customer-support')->value('id'));
        $session = app('session.store');
        $request = Request::create('/admin/broadcasting/auth', 'POST');
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);
        $session->put('admin_password_fingerprint', Auth::guard('admin')->hashPasswordForCookie($admin->getAuthPassword()));

        $this->assertFalse($channel($admin), 'Password only.');

        $session->put(AdminMfaService::SESSION_VERIFIED_AT, time());
        $session->put(AdminMfaService::SESSION_EPOCH, AdminMfaService::epochOf($admin));
        $this->assertTrue($channel($admin), 'Password and MFA.');

        $session->put('admin_password_fingerprint', 'changed');
        $this->assertFalse($channel($admin), 'Stale session.');
        $session->put('admin_password_fingerprint', Auth::guard('admin')->hashPasswordForCookie($admin->getAuthPassword()));

        $session->forget([AdminMfaService::SESSION_VERIFIED_AT, AdminMfaService::SESSION_EPOCH]);
        config(['admin.mfa.enforced' => false]);
        $this->assertTrue($channel($admin), 'Local and test environments may run without MFA.');
    }

    public function test_every_admin_route_is_behind_mfa_and_the_sensitive_ones_need_step_up(): void
    {
        $open = ['admin.login', 'admin.login.store', 'admin.password.request', 'admin.password.email', 'admin.password.reset', 'admin.password.update'];
        $beforeMfa = ['admin.logout', 'admin.mfa.setup', 'admin.mfa.setup.confirm', 'admin.mfa.challenge', 'admin.mfa.challenge.verify'];

        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route): bool => $route->uri() === 'admin' || str_starts_with($route->uri(), 'admin/'));
        $this->assertGreaterThan(80, $routes->count());
        foreach ($routes as $route) {
            $name = (string) $route->getName();
            $this->assertNotSame('', $name, $route->uri().' needs a name');
            $middleware = $route->gatherMiddleware();
            if (in_array($name, $open, true)) {
                continue;
            }
            if (in_array($name, $beforeMfa, true)) {
                $this->assertContains('admin.mfa:session', $middleware, $name);

                continue;
            }
            $this->assertContains('admin.mfa', $middleware, $name.' must be behind the MFA check');
        }

        $stepUp = [
            'payments.refund', 'payments.reconcile', 'payments.export', 'payments.webhooks.replay',
            'payments.monitoring.alerts.acknowledge', 'payments.monitoring.alerts.resolve', 'payments.monitoring.restrictions.lift',
            'payments.monitoring.discrepancies.acknowledge', 'payments.monitoring.discrepancies.resolve', 'payments.monitoring.discrepancies.repair',
            'withdrawals.status', 'withdrawals.payout-details', 'wallets.adjust',
            'users.coin-spending', 'users.earnings-hold', 'users.date-of-birth-confirmation', 'users.export', 'users.host-plan',
            'coin-packages.store', 'coin-packages.reorder', 'coin-packages.update',
            'coin-economy.settings', 'coin-economy.expenses.store', 'coin-economy.expenses.status',
            'host-plans.store', 'host-plans.settings', 'host-plans.update', 'host-plans.destroy',
            'spotlight.settings', 'spotlight.bookings.cancel',
            'app-settings.version', 'app-settings.migration', 'app-settings.maintenance', 'app-settings.banner',
            'administrators.role', 'administrators.roles.permissions', 'administrators.mfa-reset', 'security.recovery-codes',
        ];
        foreach ($stepUp as $name) {
            $route = Route::getRoutes()->getByName('admin.'.$name);
            $this->assertNotNull($route, $name);
            $this->assertContains('admin.mfa.recent', $route->gatherMiddleware(), $name.' must need a recent MFA check');
        }
    }

    public function test_only_local_and_testing_can_switch_mfa_off(): void
    {
        config(['admin.mfa.enforced' => false]);

        foreach (['local' => false, 'testing' => false, 'production' => true, 'staging' => true, 'development' => true] as $env => $expected) {
            $this->app['env'] = $env;
            $this->assertSame($expected, AdminMfaService::enforced(), $env);
        }

        config(['admin.mfa.enforced' => true]);
        $this->app['env'] = 'local';
        $this->assertTrue(AdminMfaService::enforced());
    }

    private function fromIp(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    private function assertNoStore(TestResponse $response): void
    {
        $cache = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);
    }

    private function admin(string $email, ?int $roleId = null): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Test Administrator',
            'email' => $email,
            'password' => Hash::make(self::PASSWORD),
            'is_active' => true,
        ]);
        $admin->roles()->attach($roleId ?? AdminRole::query()->where('slug', 'super-admin')->value('id'));

        return $admin;
    }

    /**
     * @param  list<string>|null  $codes  receives the plaintext recovery codes
     */
    private function enrolled(string $email, ?array &$codes = null, ?int $roleId = null): AdminUser
    {
        $admin = $this->admin($email, $roleId);
        $service = app(AdminMfaService::class);
        $admin->forceFill(['two_factor_secret' => (new Google2FA)->generateSecretKey(32)])->save();
        $codes = $service->confirmEnrolment($admin);

        return $admin->fresh();
    }

    /** Signs the admin in with an MFA check passed the given number of seconds ago. */
    private function verified(AdminUser $admin, int $secondsAgo): void
    {
        $this->actingAsAdmin($admin->fresh())->withSession([
            AdminMfaService::SESSION_VERIFIED_AT => time() - $secondsAgo,
            AdminMfaService::SESSION_EPOCH => AdminMfaService::epochOf($admin->fresh()),
            AdminMfaService::SESSION_LOGIN_EPOCH => AdminMfaService::epochOf($admin->fresh()),
        ]);
    }

    /** A TOTP for the current 30 second step, shifted by whole steps (the verifier accepts one step either way). */
    private function otp(string $secret, int $steps = 0): string
    {
        $google2fa = new Google2FA;

        return $google2fa->oathTotp($secret, $google2fa->getTimestamp() + $steps);
    }
}
