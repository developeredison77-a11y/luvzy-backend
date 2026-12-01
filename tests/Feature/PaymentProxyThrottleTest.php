<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\TrustConfiguredProxies;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** SEC-03: payment rate limits key on the IP resolved after trusted-proxy handling, never on a raw X-Forwarded-For. */
final class PaymentProxyThrottleTest extends TestCase
{
    use RefreshDatabase;

    private function member(): User
    {
        $user = User::factory()->create();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    /** @return list<int> status codes of 11 order attempts, each with a different X-Forwarded-For */
    private function elevenOrdersWithDistinctForwardedFor(string $remote): array
    {
        $user = $this->member();
        $codes = [];
        for ($i = 1; $i <= 11; $i++) {
            $codes[] = $this->actingAs($user)
                ->withServerVariables(['REMOTE_ADDR' => $remote, 'HTTP_X_FORWARDED_FOR' => '198.51.100.'.$i])
                ->postJson('/api/v1/wallet/orders', [])
                ->status();
        }

        return $codes;
    }

    public function test_forwarded_for_from_an_untrusted_peer_cannot_dodge_the_order_throttle(): void
    {
        config(['app.trusted_proxies' => []]);

        $codes = $this->elevenOrdersWithDistinctForwardedFor('203.0.113.7');

        $this->assertSame(429, $codes[10], json_encode($codes));
        $this->assertNotContains(429, array_slice($codes, 0, 10));
    }

    public function test_forwarded_for_from_a_peer_not_in_the_trusted_list_is_still_ignored(): void
    {
        config(['app.trusted_proxies' => ['10.0.0.0/8']]);

        $codes = $this->elevenOrdersWithDistinctForwardedFor('203.0.113.7');

        $this->assertSame(429, $codes[10], json_encode($codes));
    }

    /**
     * Inverted from the first SEC-03 version, which let one member through 11 times by rotating client IPs behind a trusted
     * proxy. The per-member limit (10 a minute) holds whatever IP the member comes from; the IP only adds a second, per-member+IP limit.
     */
    public function test_rotating_client_ips_behind_a_trusted_proxy_cannot_raise_the_per_member_cap(): void
    {
        config(['app.trusted_proxies' => ['10.0.0.0/8']]);

        $codes = $this->elevenOrdersWithDistinctForwardedFor('10.1.2.3');

        $this->assertSame(429, $codes[10], json_encode($codes));
        $this->assertNotContains(429, array_slice($codes, 0, 10), json_encode($codes));
    }

    public function test_members_behind_one_ip_have_separate_budgets(): void
    {
        config(['app.trusted_proxies' => []]);
        $first = $this->member();
        $second = $this->member();

        $codes = [];
        foreach ([$first, $second] as $user) {
            for ($i = 0; $i < 10; $i++) {
                $codes[] = $this->actingAs($user)->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->postJson('/api/v1/wallet/orders', [])->status();
            }
        }

        $this->assertNotContains(429, $codes, json_encode($codes));
    }

    public function test_orders_and_demo_purchases_share_one_budget_per_member(): void
    {
        config(['app.trusted_proxies' => []]);
        $user = $this->member();

        $codes = [];
        for ($i = 0; $i < 11; $i++) {
            $codes[] = $this->actingAs($user)->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
                ->postJson($i % 2 === 0 ? '/api/v1/wallet/orders' : '/api/v1/wallet/demo-purchases', [])->status();
        }

        $this->assertSame(429, $codes[10], json_encode($codes));
        $this->assertNotContains(429, array_slice($codes, 0, 10), json_encode($codes));
    }

    public function test_a_trusted_proxy_still_throttles_one_client_ip(): void
    {
        config(['app.trusted_proxies' => ['10.0.0.0/8']]);
        $user = $this->member();

        $codes = [];
        for ($i = 0; $i < 11; $i++) {
            $codes[] = $this->actingAs($user)
                ->withServerVariables(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => '198.51.100.9'])
                ->postJson('/api/v1/wallet/orders', [])->status();
        }

        $this->assertSame(429, $codes[10]);
    }

    public function test_payment_limiters_have_a_per_member_limit_and_a_per_member_and_resolved_ip_limit(): void
    {
        $user = $this->member();
        foreach (['wallet-order' => 10, 'wallet-verify' => 20, 'wallet-failure' => 20] as $name => $max) {
            $limiter = RateLimiter::limiter($name);
            $this->assertNotNull($limiter, $name);

            $request = Request::create('/x', 'POST', server: ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1']);
            $request->setUserResolver(static fn () => $user);
            /** @var list<Limit> $limits */
            $limits = $limiter($request);

            $this->assertCount(2, $limits, $name);
            $this->assertSame($max, $limits[0]->maxAttempts, $name);
            $this->assertSame('user:'.$user->id, $limits[0]->key, $name.' per member');
            $this->assertSame($max, $limits[1]->maxAttempts, $name);
            $this->assertSame('user:'.$user->id.'|ip:203.0.113.7', $limits[1]->key, $name.' per member and IP');
        }

        $routes = app('router')->getRoutes();
        $this->assertContains('throttle:wallet-order', $routes->getByName('api.wallet.orders.store')->gatherMiddleware());
        $this->assertContains('throttle:wallet-order', $routes->getByName('api.wallet.demo-purchases.store')->gatherMiddleware());
    }

    public function test_allow_all_is_an_explicit_opt_in_and_a_wildcard_alone_is_never_trusted(): void
    {
        $pass = static fn (Request $request): Response => new Response('ok');
        $make = static fn (): Request => Request::create('http://localhost/x', 'GET', [], [], [], ['REMOTE_ADDR' => '192.0.2.50', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9']);

        config(['app.trusted_proxies' => ['*'], 'app.trusted_proxies_allow_all' => false]);
        $request = $make();
        (new TrustConfiguredProxies)->handle($request, $pass);
        $this->assertSame('192.0.2.50', $request->ip());

        config(['app.trusted_proxies_allow_all' => true]);
        $request = $make();
        (new TrustConfiguredProxies)->handle($request, $pass);
        $this->assertSame('203.0.113.9', $request->ip());
    }

    public function test_the_webhook_throttle_is_ip_only_and_600_a_minute(): void
    {
        $route = app('router')->getRoutes()->getByName('api.payments.razorpay.webhook');

        $this->assertContains('throttle:600,1,razorpay-webhook', $route->gatherMiddleware());
    }
}
