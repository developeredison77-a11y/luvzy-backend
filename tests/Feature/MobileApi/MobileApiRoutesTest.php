<?php

declare(strict_types=1);

namespace Tests\Feature\MobileApi;

use App\Events\MemberPageUpdated;
use App\Models\CallSession;
use App\Models\User;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * The mobile API (`/api/mobile/v1`) is the website member API (`/api/v1`) under a second prefix: same controllers,
 * middleware, rules and rate-limit counters, plus mobile sign-in at `/auth/*`. These tests pin that contract and the
 * path/name-sensitive middleware (verification lock, private financial headers, realtime hints, toasts).
 */
final class MobileApiRoutesTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+919876543299';

    /** Website routes that intentionally have no mobile twin (website sign-in, signed-out web account deletion, legacy password auth, webhooks such as agora/ and sms/). */
    private const WEBSITE_ONLY = '#^api/v1/(website/auth/|website/account/deletion/|auth/|payments/|agora/|sms/)#';

    /** Mobile routes that intentionally have no website twin (push device registration, signed lock-screen decline). */
    private const MOBILE_ONLY = '#^api/mobile/v1/(devices$|push/)#';

    // ---------------------------------------------------------------- route table

    public function test_every_shared_member_route_has_an_identical_mobile_twin_and_vice_versa(): void
    {
        $website = [];
        $mobile = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (str_starts_with($uri, 'api/mobile/v1/') && preg_match(self::MOBILE_ONLY, $uri) !== 1) {
                $mobile[$this->key($route, $this->canonicalUri($uri))] = $route;
            } elseif (str_starts_with($uri, 'api/v1/') && preg_match(self::WEBSITE_ONLY, $uri) !== 1) {
                $website[$this->key($route, $uri)] = $route;
            }
        }

        self::assertGreaterThan(100, count($mobile));
        self::assertSame([], array_values(array_diff(array_keys($website), array_keys($mobile))), 'Website member routes without a mobile twin');
        self::assertSame([], array_values(array_diff(array_keys($mobile), array_keys($website))), 'Mobile routes without a website twin');

        foreach ($mobile as $key => $route) {
            $twin = $website[$key];
            self::assertSame($twin->getActionName(), $route->getActionName(), $key);
            self::assertSame($twin->gatherMiddleware(), $route->gatherMiddleware(), $key);
            self::assertSame($twin->wheres, $route->wheres, $key);
            // Named website routes keep their name behind `mobile.`; unnamed ones (app auth me/logout) get a mobile name.
            $twin->getName() === null
                ? self::assertStringStartsWith('mobile.', (string) $route->getName(), $key)
                : self::assertSame('mobile.'.$twin->getName(), $route->getName(), $key);
        }
    }

    public function test_website_sign_in_legacy_auth_and_webhooks_are_not_on_the_mobile_surface(): void
    {
        foreach ([
            '/api/mobile/v1/website/auth/otp/request',
            '/api/mobile/v1/app/auth/otp/request',
            '/api/mobile/v1/auth/login',
            '/api/mobile/v1/payments/razorpay/webhook',
            '/api/mobile/v1/agora/notifications',
        ] as $path) {
            $this->postJson($path, [])->assertNotFound()->assertJsonPath('message', 'Not found.');
        }
    }

    public function test_the_openapi_contract_documents_exactly_the_mobile_routes(): void
    {
        $spec = Yaml::parseFile(base_path('docs/api/mobile-v1.openapi.yaml'));
        $documented = [];
        foreach ($spec['paths'] as $path => $operations) {
            foreach (array_keys($operations) as $verb) {
                $documented[] = strtoupper($verb).' '.ltrim((string) $path, '/');
            }
        }

        $routes = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/mobile/v1/')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $verb) {
                $routes[] = $verb.' '.substr($route->uri(), strlen('api/mobile/v1/'));
            }
        }

        sort($documented);
        sort($routes);
        self::assertSame($routes, $documented, 'Regenerate docs/api/mobile-v1.openapi.yaml (see docs/api/generate-mobile-openapi.php)');

        // Route names and public/secured status must match too.
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/mobile/v1/')) {
                continue;
            }
            $public = ! in_array('auth:sanctum', $route->gatherMiddleware(), true);
            foreach (array_diff($route->methods(), ['HEAD']) as $verb) {
                $operation = $spec['paths']['/'.substr($route->uri(), strlen('api/mobile/v1/'))][strtolower($verb)];
                self::assertSame($route->getName(), $operation['x-route-name'], $route->uri());
                self::assertSame($public, ($operation['security'] ?? null) === [], $route->uri().' security');
            }
        }
        self::assertSame('3.0.3', $spec['openapi']);
    }

    // ---------------------------------------------------------------- sign-in

    public function test_mobile_otp_registration_issues_a_bearer_token_that_works_until_logout(): void
    {
        $this->seed(HostCallPlanSeeder::class);

        $challengeId = $this->postJson('/api/mobile/v1/auth/otp/request', ['phone' => self::PHONE])
            ->assertAccepted()->assertJsonStructure(['challenge_id', 'message'])->json('challenge_id');

        $handoff = $this->postJson('/api/mobile/v1/auth/otp/verify', ['phone' => self::PHONE, 'challenge_id' => $challengeId, 'otp' => '123456'])
            ->assertAccepted()->assertJsonPath('registration_required', true)->json();

        $token = $this->postJson('/api/mobile/v1/auth/register', [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'registration_token' => $handoff['registration_token'],
            'name' => 'Mobile Member',
            'city' => 'Kochi',
            'account_type' => 'boy',
            'adult_consent' => true,
            'date_of_birth' => '1995-01-01',
        ])->assertCreated()->assertJsonPath('user.profile_type', 'boy')->json('token');
        self::assertIsString($token);

        $this->withToken($token)->getJson('/api/mobile/v1/auth/me')->assertOk()->assertJsonPath('user.name', 'Mobile Member');
        // The same token is valid on the website surface: one account, one session store.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/app/auth/me')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/mobile/v1/auth/logout')->assertSuccessful();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/mobile/v1/auth/me')->assertUnauthorized();
    }

    public function test_mobile_sign_in_validates_with_laravel_field_errors(): void
    {
        $this->postJson('/api/mobile/v1/auth/otp/request', ['phone' => '12'])->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->postJson('/api/mobile/v1/auth/otp/verify', ['phone' => self::PHONE, 'challenge_id' => 'nope', 'otp' => 'abc'])
            ->assertUnprocessable()->assertJsonValidationErrors(['challenge_id', 'otp']);
    }

    // ---------------------------------------------------------------- path- and name-sensitive middleware

    public function test_member_routes_require_a_token_on_the_mobile_surface(): void
    {
        foreach (['/api/mobile/v1/auth/me', '/api/mobile/v1/home', '/api/mobile/v1/wallet', '/api/mobile/v1/calls', '/api/mobile/v1/chat/conversations'] as $path) {
            $this->getJson($path)->assertUnauthorized();
        }
    }

    public function test_the_verification_lock_applies_identically_on_mobile(): void
    {
        $girl = $this->member('girl', verified: false);
        $other = $this->member('boy', verified: true);
        $this->actingAs($girl);

        // Allowed while waiting: account, sign-out, support, her own photo.
        $this->getJson('/api/mobile/v1/auth/me')->assertOk()->assertJsonPath('user.verification_status', 'pending');
        $this->getJson('/api/mobile/v1/support/requests')->assertOk();
        $this->assertNotSame(403, $this->get('/api/mobile/v1/home/profiles/'.$girl->id.'/photo')->getStatusCode());

        // Closed: every member feature and other members' photos.
        foreach (['/api/mobile/v1/home', '/api/mobile/v1/chat/conversations', '/api/mobile/v1/calls', '/api/mobile/v1/wallet', '/api/mobile/v1/host/earnings/overview'] as $path) {
            $this->getJson($path)->assertForbidden()->assertJsonPath('code', 'verification_pending');
        }
        $this->getJson('/api/mobile/v1/home/profiles/'.$other->id.'/photo')->assertForbidden()->assertJsonPath('code', 'verification_pending');

        $this->postJson('/api/mobile/v1/auth/logout')->assertSuccessful();
    }

    public function test_host_financial_responses_are_private_no_store_on_mobile_including_errors(): void
    {
        $this->seed(CoinRevenueSettingsSeeder::class);
        $host = $this->member('girl', verified: true);
        $host->forceFill(['is_paid_host' => true])->save();

        $ok = $this->actingAs($host)->getJson('/api/mobile/v1/host/earnings/overview')->assertOk();
        self::assertStringContainsString('no-store', (string) $ok->headers->get('Cache-Control'));

        $invalid = $this->getJson('/api/mobile/v1/host/earnings/chart?period=forever')->assertUnprocessable();
        self::assertStringContainsString('no-store', (string) $invalid->headers->get('Cache-Control'));

        $this->app['auth']->forgetGuards();
        $guest = $this->withToken('invalid')->getJson('/api/mobile/v1/host/payout-account')->assertUnauthorized();
        self::assertStringContainsString('no-store', (string) $guest->headers->get('Cache-Control'));
    }

    public function test_mobile_host_earnings_withdrawal_and_plan_endpoints_refuse_non_hosts(): void
    {
        $this->seed(CoinRevenueSettingsSeeder::class);
        $boy = $this->member('boy', verified: true);
        $unpaidGirl = $this->member('girl', verified: true);

        foreach ([$boy, $unpaidGirl] as $member) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($member);
            foreach (['overview', 'statistics', 'chart?period=7d', 'transactions'] as $path) {
                $this->getJson('/api/mobile/v1/host/earnings/'.$path)->assertForbidden();
            }
            $this->getJson('/api/mobile/v1/host/withdrawals/eligibility')->assertForbidden();
            $this->getJson('/api/mobile/v1/host/withdrawals')->assertForbidden();
            $this->postJson('/api/mobile/v1/host/withdrawals', ['amount' => '100.00', 'payout_account_id' => 1, 'idempotency_key' => 'nonhost-withdrawal-0001'])->assertForbidden();
            $this->getJson('/api/mobile/v1/host/payout-account')->assertForbidden();
            $this->getJson('/api/mobile/v1/host/plans')->assertForbidden();
            $this->getJson('/api/mobile/v1/host/plans/current')->assertForbidden();
            $this->postJson('/api/mobile/v1/host/payout-account', ['account_holder_name' => 'Non Host', 'bank_name' => 'Test Bank', 'account_number' => '123456789012', 'ifsc_code' => 'SBIN0001234'])->assertForbidden();
            $this->putJson('/api/mobile/v1/host/plans/selection', ['plan_id' => 1])->assertForbidden();
        }

        self::assertSame(0, DB::table('withdrawal_requests')->count());
        self::assertSame(0, DB::table('host_payout_accounts')->count());
    }

    public function test_mobile_writes_broadcast_the_same_realtime_hints_as_the_website(): void
    {
        $girl = $this->member('girl', verified: true);
        Event::fake([MemberPageUpdated::class]);

        $this->actingAs($girl)->patchJson('/api/mobile/v1/home/presence', ['online' => false])->assertOk();

        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === 0
            && $event->audienceRole === 'boy' && in_array('presence', $event->resources, true));
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id
            && in_array('home', $event->resources, true));
        Event::assertDispatchedTimes(MemberPageUpdated::class, 2);
    }

    public function test_mobile_writes_carry_the_same_toast_as_the_website(): void
    {
        $member = $this->member('boy', verified: true);
        $this->actingAs($member);

        $website = $this->patchJson('/api/v1/notifications/read-all')->assertOk()->json('toast');
        $mobile = $this->patchJson('/api/mobile/v1/notifications/read-all')->assertOk()->json('toast');

        self::assertNotNull($mobile);
        self::assertSame($website, $mobile);
    }

    public function test_rate_limits_are_shared_so_switching_surface_does_not_reset_them(): void
    {
        $host = $this->member('girl', verified: true);
        $this->actingAs($host);

        // throttle:6,1,host-payout-account counts every attempt, valid or not.
        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/api/v1/host/payout-account', [])->assertUnprocessable();
        }

        $this->postJson('/api/mobile/v1/host/payout-account', [])->assertTooManyRequests();
    }

    public function test_another_members_call_is_not_reachable_through_mobile(): void
    {
        $caller = $this->member('boy', verified: true);
        $callee = $this->member('girl', verified: true);
        $intruder = $this->member('boy', verified: true);
        $call = $this->makeCall($caller, $callee);

        $this->actingAs($caller)->getJson('/api/mobile/v1/calls/'.$call->id)->assertOk();

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($intruder, ['*']);
        $this->getJson('/api/mobile/v1/calls/'.$call->id)->assertNotFound();
        $this->postJson('/api/mobile/v1/calls/'.$call->id.'/end')->assertNotFound();
        $this->postJson('/api/mobile/v1/calls/'.$call->id.'/token')->assertNotFound();
        self::assertSame('ringing', CallSession::query()->findOrFail($call->id)->status);
    }

    public function test_encoded_slash_still_gets_private_no_store_on_host_financial_routes(): void
    {
        $this->seed(CoinRevenueSettingsSeeder::class);
        $host = $this->member('girl', verified: true);
        $host->forceFill(['is_paid_host' => true])->save();

        foreach (['/api/mobile/v1/host/earnings%2Foverview', '/api/v1/host/earnings%2Foverview'] as $path) {
            $response = $this->actingAs($host)->getJson($path)->assertOk();
            self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $path);
        }
    }

    public function test_mobile_logout_toast_matches_the_app_logout_twin(): void
    {
        $member = $this->member('boy', verified: true);

        $website = $this->actingAs($member)->postJson('/api/v1/app/auth/logout')->assertSuccessful()->json('toast');
        $this->app['auth']->forgetGuards();
        $mobile = $this->actingAs($member)->postJson('/api/mobile/v1/auth/logout')->assertSuccessful()->json('toast');

        self::assertNotNull($mobile);
        self::assertSame($website, $mobile);
        self::assertSame(__('auth.toast.signed_out.title'), $mobile['title']);
    }

    // ---------------------------------------------------------------- helpers

    private function canonicalUri(string $uri): string
    {
        return str_starts_with($uri, 'api/mobile/v1/auth/')
            ? 'api/v1/app/auth/'.substr($uri, strlen('api/mobile/v1/auth/'))
            : 'api/v1/'.substr($uri, strlen('api/mobile/v1/'));
    }

    private function key(LaravelRoute $route, string $uri): string
    {
        $methods = $route->methods();
        sort($methods);

        return implode('|', $methods).' '.$uri;
    }

    private function member(string $type, bool $verified): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create();
        $user->forceFill(['status' => 'active', 'is_verified' => $verified])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);
        app(MemberWalletService::class)->coinWallet($user);

        return $user->fresh();
    }

    private function makeCall(User $caller, User $callee): CallSession
    {
        $id = DB::table('call_sessions')->insertGetId([
            'caller_id' => $caller->id, 'callee_id' => $callee->id, 'type' => 'audio', 'mode' => 'paid', 'status' => 'ringing',
            'channel_name' => 'chan-mobile-authz', 'idempotency_key' => 'mobile-authz-0001', 'rate_coins_per_minute' => 20, 'is_billable' => true,
            'billed_minutes' => 0, 'coins_charged' => 0, 'host_earnings_paise' => 0,
            'created_at' => now()->subSeconds(5), 'updated_at' => now(),
        ]);

        return CallSession::query()->findOrFail($id);
    }
}
