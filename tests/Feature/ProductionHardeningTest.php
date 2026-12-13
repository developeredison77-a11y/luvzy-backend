<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustConfiguredProxies;
use App\Models\AdminUser;
use App\Providers\AppServiceProvider;
use App\Services\Auth\OtpChallengeService;
use Database\Seeders\AdminSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class ProductionHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        URL::forceRootUrl(null);
        URL::forceScheme(null);
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        Request::setTrustedHosts([]);
        $this->app['env'] = 'testing';
        parent::tearDown();
    }

    public function test_admin_reset_link_uses_app_url_host_in_production_despite_foreign_host_header(): void
    {
        Notification::fake();
        $admin = AdminUser::query()->create([
            'name' => 'Reset Admin',
            'email' => 'reset-admin@example.test',
            'password' => 'a-long-test-password-1',
            'is_active' => true,
        ]);

        $this->app['env'] = 'production';
        config(['app.url' => 'https://admin.luvzy.example']);
        $this->app->getProvider(AppServiceProvider::class)->boot();

        // Link generation falls back to the current request's host unless the root URL is pinned.
        app('url')->setRequest(Request::create('https://evil.example/admin/password/email', 'POST'));
        Password::broker('admin_users')->sendResetLink(['email' => $admin->email]);

        Notification::assertSentTo($admin, ResetPassword::class, function (ResetPassword $notification) use ($admin): bool {
            $url = $notification->toMail($admin)->actionUrl;

            return str_starts_with($url, 'https://admin.luvzy.example/admin/password/reset/')
                && ! str_contains($url, 'evil.example');
        });
    }

    public function test_production_rejects_foreign_host_headers_but_accepts_app_url_host(): void
    {
        $this->app['env'] = 'production';
        config(['app.url' => 'https://admin.luvzy.example']);

        $this->call('GET', 'https://evil.example/admin/login')->assertStatus(400);
        $this->call('GET', 'https://admin.luvzy.example/admin/login')->assertOk();
    }

    public function test_demo_otp_requires_a_loopback_or_dev_app_url(): void
    {
        $service = app(OtpChallengeService::class);

        foreach (['http://localhost', 'http://127.0.0.1:8000', 'http://[::1]:8000', 'http://luvzy.test', 'http://api.luvzy.localhost'] as $url) {
            config(['app.url' => $url]);
            $this->assertTrue($service->demoOtpEnabled(), $url);
        }

        foreach (['https://api.luvzy.example', 'http://192.168.1.20', 'http://notlocalhost.com', ''] as $url) {
            config(['app.url' => $url]);
            $this->assertFalse($service->demoOtpEnabled(), $url);
        }
    }

    public function test_otp_request_is_limited_per_phone_across_different_ips(): void
    {
        $headers = ['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'];
        $phone = '+919876543210';

        for ($i = 1; $i <= 10; $i++) {
            $this->withHeaders($headers)->withServerVariables(['REMOTE_ADDR' => "10.1.0.$i"])
                ->postJson('/api/v1/website/auth/otp/request', ['phone' => $phone])
                ->assertAccepted();
        }

        $this->withHeaders($headers)->withServerVariables(['REMOTE_ADDR' => '10.1.0.99'])
            ->postJson('/api/v1/website/auth/otp/request', ['phone' => '+919876543210'])
            ->assertStatus(429);
    }

    public function test_bogus_verify_calls_do_not_block_the_real_phone(): void
    {
        $headers = ['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'];
        $phone = '+919876543210';

        for ($i = 1; $i <= 25; $i++) {
            $this->withHeaders($headers)->withServerVariables(['REMOTE_ADDR' => "10.2.0.$i"])
                ->postJson('/api/v1/website/auth/otp/verify', ['phone' => $phone, 'challenge_id' => (string) Str::uuid(), 'otp' => '000000'])
                ->assertUnprocessable();
        }

        $challengeId = $this->withHeaders($headers)->withServerVariables(['REMOTE_ADDR' => '10.2.1.1'])
            ->postJson('/api/v1/website/auth/otp/request', ['phone' => $phone])
            ->assertAccepted()
            ->json('challenge_id');

        $this->withHeaders($headers)->withServerVariables(['REMOTE_ADDR' => '10.2.1.2'])
            ->postJson('/api/v1/website/auth/otp/verify', ['phone' => $phone, 'challenge_id' => $challengeId, 'otp' => '123456'])
            ->assertStatus(202);
    }

    public function test_otp_requests_are_limited_per_ipv6_64_prefix(): void
    {
        $headers = ['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'];
        $send = fn (string $ip, int $n) => $this->withHeaders($headers)->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/website/auth/otp/request', ['phone' => '+9198765000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT)]);

        for ($i = 1; $i <= 10; $i++) {
            $send("2001:db8:0:1::$i", $i)->assertAccepted();
        }

        $send('2001:db8:0:1:ffff::1', 11)->assertStatus(429);
        $send('2001:db8:0:2::1', 12)->assertAccepted();
    }

    public function test_otp_sends_are_capped_globally_per_hour(): void
    {
        config(['auth.otp_global_hourly_limit' => 2]);
        $headers = ['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'];
        $send = fn (string $ip, string $phone) => $this->withHeaders($headers)->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/website/auth/otp/request', ['phone' => $phone]);

        $send('10.3.0.1', '+919876500001')->assertAccepted();
        $send('10.3.0.2', '+919876500002')->assertAccepted();
        $send('10.3.0.3', '+919876500003')->assertStatus(429);
    }

    public function test_a_sane_global_otp_cap_is_on_by_default_and_does_not_block_normal_traffic(): void
    {
        $this->assertGreaterThanOrEqual(100, (int) config('auth.otp_global_hourly_limit'));
        $headers = ['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'];
        for ($i = 1; $i <= 4; $i++) {
            $this->withHeaders($headers)->withServerVariables(['REMOTE_ADDR' => "10.4.0.$i"])
                ->postJson('/api/v1/website/auth/otp/request', ['phone' => '+9198765100'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)])
                ->assertAccepted();
        }
    }

    public function test_ipv4_mapped_ipv6_addresses_key_as_plain_ipv4(): void
    {
        $key = function (string $ip): string {
            $request = Request::create('http://localhost/x', 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);

            return (new \ReflectionMethod(AppServiceProvider::class, 'ipKey'))->invoke(null, $request);
        };

        $this->assertSame('203.0.113.9', $key('::ffff:203.0.113.9'));
        $this->assertSame('198.51.100.1', $key('::ffff:198.51.100.1'));
        $this->assertNotSame($key('::ffff:203.0.113.9'), $key('::ffff:198.51.100.1'));
        $this->assertSame($key('2001:db8:0:1::1'), $key('2001:db8:0:1:ffff::2'));
        $this->assertStringEndsWith('::/64', $key('2001:db8:0:1::1'));
    }

    public function test_demo_otp_needs_explicit_opt_in(): void
    {
        $service = app(OtpChallengeService::class);
        config(['app.url' => 'http://localhost', 'auth.demo_otp_enabled' => false]);
        $this->assertFalse($service->demoOtpEnabled());
        config(['auth.demo_otp_enabled' => true]);
        $this->assertTrue($service->demoOtpEnabled());
    }

    public function test_trusted_hosts_config_extends_the_app_url_host(): void
    {
        $this->app['env'] = 'production';
        config(['app.url' => 'https://admin.luvzy.example', 'app.trusted_hosts' => ['www.luvzy.example', 'api.luvzy.example']]);

        $this->call('GET', 'https://www.luvzy.example/admin/login')->assertOk();
        $this->call('GET', 'https://api.luvzy.example/admin/login')->assertOk();
        $this->call('GET', 'https://admin.luvzy.example/admin/login')->assertOk();
        $this->call('GET', 'https://evil.example/admin/login')->assertStatus(400);
    }

    public function test_proxy_wildcards_and_default_route_fallbacks_are_never_trusted(): void
    {
        $pass = static fn (Request $request): Response => new Response('ok');
        config(['trustedproxy.proxies' => '*']);

        foreach ([[], ['*'], ['**'], ['REMOTE_ADDR'], ['0.0.0.0/0'], ['::/0'], ['10.0.0.0/0']] as $proxies) {
            config(['app.trusted_proxies' => $proxies]);
            $request = Request::create('http://localhost/x', 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9']);
            (new TrustConfiguredProxies)->handle($request, $pass);
            $this->assertSame('10.0.0.5', $request->ip(), json_encode($proxies));
        }
    }

    public function test_security_headers_are_added_to_web_and_api_responses(): void
    {
        $this->get('/admin/login')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('Strict-Transport-Security');

        $this->postJson('/api/v1/website/auth/otp/request', [])
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");

        $this->getJson('/api/v1/auth/me')->assertUnauthorized()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->get('/admin/dashboard')->assertRedirect('/admin/login')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");

        $this->get('https://localhost/admin/login')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_security_headers_do_not_override_existing_media_headers(): void
    {
        $response = (new SecurityHeaders)->handle(Request::create('/media'), static fn (): Response => new Response('x', 200, [
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]));

        $this->assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
    }

    public function test_only_configured_proxies_are_trusted_and_forwarded_host_is_ignored(): void
    {
        $make = static fn (string $remote): Request => Request::create('http://localhost/x', 'GET', [], [], [], [
            'REMOTE_ADDR' => $remote,
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
        ]);
        $pass = static fn (Request $request): Response => new Response('ok');

        config(['app.trusted_proxies' => []]);
        $request = $make('10.0.0.5');
        (new TrustConfiguredProxies)->handle($request, $pass);
        $this->assertFalse($request->isSecure());
        $this->assertSame('10.0.0.5', $request->ip());

        config(['app.trusted_proxies' => ['*', '10.0.0.5']]);
        $request = $make('10.0.0.5');
        (new TrustConfiguredProxies)->handle($request, $pass);
        $this->assertTrue($request->isSecure());
        $this->assertSame('203.0.113.9', $request->ip());
        $this->assertSame('localhost', $request->getHost());

        $request = $make('10.9.9.9');
        (new TrustConfiguredProxies)->handle($request, $pass);
        $this->assertFalse($request->isSecure());
    }

    public function test_admin_seeder_refuses_short_password(): void
    {
        config(['services.admin.email' => 'seed-admin@example.test', 'services.admin.password' => 'short-pass13']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('at least 14 characters');
        $this->seed(AdminSeeder::class);
    }
}
