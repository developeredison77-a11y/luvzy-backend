<?php

declare(strict_types=1);

namespace Tests\Feature\GooglePlay;

use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\GooglePlay\Contracts\PlayAccessTokenProvider;
use App\Services\Payments\GooglePlay\GooglePlayClient;
use App\Services\Payments\GooglePlay\GooglePlayIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeGooglePlay;
use Tests\TestCase;

final class PlayBillingApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'SECRET.play-token_0001';

    private FakeGooglePlay $google;

    private string $credentials;

    protected function setUp(): void
    {
        parent::setUp();
        $this->credentials = (string) tempnam(sys_get_temp_dir(), 'gp');
        config([
            'services.google_play.package_name' => 'in.luvzy.app',
            'services.google_play.base_url' => 'https://androidpublisher.googleapis.com/androidpublisher/v3',
            'services.google_play.billing_enabled' => true,
            'services.google_play.service_account_json' => $this->credentials,
            'services.google_play.accept_test_purchases' => true,
            'services.google_play.alternative_billing_enrolled' => false,
            'services.razorpay.enabled' => false,
            'services.coin_purchases.dummy_enabled' => false,
        ]);
        $this->app->instance(PlayAccessTokenProvider::class, new class implements PlayAccessTokenProvider
        {
            public function token(): string
            {
                return 'bearer-abc';
            }

            public function forget(): void {}
        });
        $this->app->forgetInstance(GooglePlayClient::class);
        $this->google = new FakeGooglePlay;
        $this->google->register();
    }

    protected function tearDown(): void
    {
        @unlink($this->credentials);
        parent::tearDown();
    }

    public function test_routes_are_named_throttled_and_behind_the_wallet_middleware(): void
    {
        $routes = $this->app['router']->getRoutes();
        $orders = $routes->getByName('api.wallet.play-orders.store');
        $purchases = $routes->getByName('api.wallet.play-purchases.store');

        $this->assertNotNull($orders);
        $this->assertNotNull($purchases);
        $this->assertSame('api/v1/wallet/play/orders', $orders->uri());
        $this->assertSame('api/v1/wallet/play/purchases', $purchases->uri());
        $this->assertContains('throttle:wallet-order', $orders->gatherMiddleware());
        $this->assertContains('throttle:play-verify', $purchases->gatherMiddleware());
        foreach ([$orders, $purchases] as $route) {
            foreach (['auth:sanctum', 'member.active', 'member.verified'] as $middleware) {
                $this->assertContains($middleware, $route->gatherMiddleware());
            }
        }
    }

    public function test_create_order_returns_the_order_and_play_identifiers_and_replays_idempotently(): void
    {
        [$user, $token] = $this->app_member();
        $package = $this->package();

        $first = $this->createOrder($token, $package, 'play-order-key-0001')->assertCreated()
            ->assertJsonPath('data.order.status', 'created')
            ->assertJsonPath('data.play.product_id', 'coins_starter_pack')
            ->assertJsonPath('data.play.obfuscated_account_id', GooglePlayIdentity::accountId($user));
        $id = (int) $first->json('data.order.id');
        $first->assertJsonPath('data.play.obfuscated_profile_id', 'lvz_cp_'.$id);
        $this->assertSame('google_play', CoinPurchase::query()->findOrFail($id)->provider);

        $this->createOrder($token, $package, 'play-order-key-0001')->assertCreated()->assertJsonPath('data.order.id', $id);
        $this->assertSame(1, CoinPurchase::query()->count());
    }

    public function test_create_order_refuses_an_external_transaction_token_and_bad_input(): void
    {
        [, $token] = $this->app_member();
        $package = $this->package();

        $this->postJson('/api/v1/wallet/play/orders', ['package_id' => $package->id, 'idempotency_key' => 'play-order-key-0002', 'external_transaction_token' => 'abc'], $this->bearer($token))
            ->assertStatus(422)->assertJsonValidationErrors('external_transaction_token');
        $this->postJson('/api/v1/wallet/play/orders', ['package_id' => $package->id, 'idempotency_key' => 'short'], $this->bearer($token))
            ->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
        $this->postJson('/api/v1/wallet/play/orders', ['package_id' => $package->id, 'idempotency_key' => 'play-order-key-0002', 'amount' => 1], $this->bearer($token))
            ->assertStatus(422);
        $this->assertSame(0, CoinPurchase::query()->count());
    }

    public function test_create_order_is_forbidden_when_billing_is_disabled_or_not_configured_or_from_the_website(): void
    {
        [$user, $token] = $this->app_member();
        $package = $this->package();

        $this->actingAs($user)->postJson('/api/v1/wallet/play/orders', ['package_id' => $package->id, 'idempotency_key' => 'play-order-key-0003'])
            ->assertForbidden()->assertJsonPath('reason', 'play_billing_disabled');

        config(['services.google_play.billing_enabled' => false]);
        $this->createOrder($token, $package, 'play-order-key-0003')->assertForbidden()->assertJsonPath('reason', 'play_billing_disabled');

        config(['services.google_play.billing_enabled' => true, 'services.google_play.service_account_json' => null]);
        $this->createOrder($token, $package, 'play-order-key-0003')->assertForbidden()->assertJsonPath('reason', 'play_billing_disabled');
        $this->assertSame(0, CoinPurchase::query()->count());
    }

    public function test_ios_requests_never_get_play_billing(): void
    {
        [, $token] = $this->app_member();
        $package = $this->package();
        $ios = $this->bearer($token) + ['X-Client-Platform' => 'ios'];

        $this->postJson('/api/v1/wallet/play/orders', ['package_id' => $package->id, 'idempotency_key' => 'play-order-key-ios1'], $ios)
            ->assertForbidden()->assertJsonPath('reason', 'play_billing_disabled');
        $this->postJson('/api/v1/wallet/play/purchases', ['purchase_token' => 'tok-ios-0123456789abcdef', 'product_id' => 'coins_starter_pack'], $ios)
            ->assertForbidden()->assertJsonPath('reason', 'play_billing_disabled');
        $this->getJson('/api/v1/wallet', $ios)->assertJsonPath('data.payments.play_billing.enabled', false);
        $this->assertSame(0, CoinPurchase::query()->count());
    }

    public function test_verify_has_its_own_10_per_minute_limiter_separate_from_wallet_verify(): void
    {
        [, $token] = $this->app_member();
        $this->google->product = 404;

        for ($i = 0; $i < 10; $i++) {
            $this->verify($token, 'tok-limit-0123456789-'.$i)->assertStatus(422);
        }
        $this->verify($token, 'tok-limit-0123456789-x')->assertStatus(429);
    }

    public function test_create_order_replay_of_a_tokened_row_is_order_expired(): void
    {
        [$user, $token] = $this->app_member();
        $package = $this->package();
        $id = (int) $this->createOrder($token, $package, 'play-order-key-0004')->assertCreated()->json('data.order.id');
        $this->google->product = FakeGooglePlay::purchase($user, CoinPurchase::query()->findOrFail($id), ['purchaseStateContext' => ['purchaseState' => 'PENDING']]);
        $this->verify($token, self::TOKEN)->assertStatus(202);

        $this->createOrder($token, $package, 'play-order-key-0004')->assertStatus(409)->assertJsonPath('reason', 'order_expired');
    }

    public function test_create_order_maps_paused_payments_to_429(): void
    {
        [$user, $token] = $this->app_member();
        $package = $this->package();
        DB::table('payment_restrictions')->insert([
            'user_id' => $user->id, 'rule' => 'failed_payments', 'reason' => 'test',
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addMinutes(2), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->createOrder($token, $package, 'play-order-key-0005')->assertStatus(429)
            ->assertJsonPath('reason', 'payments_paused')->assertHeader('Retry-After');
    }

    public function test_verify_credits_and_reports_balance_and_consumed(): void
    {
        [$user, $token] = $this->app_member();
        $row = $this->startedOrder($user, $token);
        $this->google->product = FakeGooglePlay::purchase($user, $row);
        $this->google->order = FakeGooglePlay::orderTotal('99');
        Event::fake([MessageLogged::class]);

        $response = $this->verify($token, self::TOKEN)->assertOk()
            ->assertJsonPath('data.order.id', $row->id)
            ->assertJsonPath('data.order.status', 'paid')
            ->assertJsonPath('data.wallet.balance', 100)
            ->assertJsonPath('data.consumed', true);

        $this->assertStringNotContainsString(self::TOKEN, (string) $response->getContent());
        Event::assertNotDispatched(MessageLogged::class, fn (MessageLogged $log): bool => str_contains($log->message.json_encode($log->context), self::TOKEN));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$row->id)->count());

        $this->verify($token, self::TOKEN)->assertOk()->assertJsonPath('data.wallet.balance', 100);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$row->id)->count());
    }

    public function test_verify_pending_is_202_with_the_order(): void
    {
        [$user, $token] = $this->app_member();
        $row = $this->startedOrder($user, $token);
        $this->google->product = FakeGooglePlay::purchase($user, $row, ['purchaseStateContext' => ['purchaseState' => 'PENDING']]);

        $response = $this->verify($token, self::TOKEN)->assertStatus(202)->assertJsonPath('data.order.id', $row->id)->assertJsonMissingPath('data.wallet');
        $this->assertStringNotContainsString(self::TOKEN, (string) $response->getContent());
    }

    public function test_verify_cancelled_quantity_and_test_purchase_are_422_with_reasons(): void
    {
        [$user, $token] = $this->app_member();
        $row = $this->startedOrder($user, $token);

        $this->google->product = FakeGooglePlay::purchase($user, $row, ['purchaseStateContext' => ['purchaseState' => 'CANCELLED']]);
        $this->verify($token, self::TOKEN)->assertStatus(422)->assertJsonPath('reason', 'purchase_cancelled');

        [$user2, $token2] = $this->app_member();
        $row2 = $this->startedOrder($user2, $token2, 'play-order-key-0007');
        $this->google->product = FakeGooglePlay::purchase($user2, $row2, ['productLineItem' => [[
            'productId' => 'coins_starter_pack', 'productOfferDetails' => ['quantity' => 2],
        ]]]);
        $this->verify($token2, 'SECRET.qty-2-0123456789')->assertStatus(422)->assertJsonPath('reason', 'quantity_unsupported');

        config(['services.google_play.accept_test_purchases' => false]);
        [$user3, $token3] = $this->app_member();
        $row3 = $this->startedOrder($user3, $token3, 'play-order-key-0008');
        $this->google->product = FakeGooglePlay::purchase($user3, $row3, ['testPurchaseContext' => ['fopType' => 'TEST']]);
        $this->verify($token3, 'SECRET.test-3-0123456789')->assertStatus(422)->assertJsonPath('reason', 'test_purchase_refused');
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_verify_a_live_purchase_on_staging_is_422_and_credits_nothing(): void
    {
        [$user, $token] = $this->app_member();
        $row = $this->startedOrder($user, $token);
        $this->google->product = FakeGooglePlay::purchase($user, $row);
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $this->app['env'] = 'staging';

        $response = $this->verify($token, self::TOKEN)->assertStatus(422)
            ->assertJsonPath('reason', 'live_purchase_refused')
            ->assertJsonPath('message', __('errors.payments.play_live_purchase_refused'))
            ->assertJsonPath('order.id', $row->id);

        $this->assertStringNotContainsString(self::TOKEN, (string) $response->getContent());
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(0, $this->google->consumeCalls);
    }

    public function test_verify_another_members_purchase_is_a_mismatch_without_an_order(): void
    {
        [$owner, $ownerToken] = $this->app_member();
        $row = $this->startedOrder($owner, $ownerToken);
        [, $thiefToken] = $this->app_member();
        $this->google->product = FakeGooglePlay::purchase($owner, $row);
        $this->google->order = FakeGooglePlay::orderTotal('99');

        $response = $this->verify($thiefToken, self::TOKEN)->assertStatus(422)->assertJsonPath('reason', 'purchase_mismatch')->assertJsonMissingPath('order');
        $this->assertStringNotContainsString(self::TOKEN, (string) $response->getContent());
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_verify_unreachable_google_is_502(): void
    {
        [$user, $token] = $this->app_member();
        $this->startedOrder($user, $token);
        $this->google->product = 500;

        $response = $this->verify($token, self::TOKEN)->assertStatus(502)->assertJsonPath('reason', 'play_unavailable');
        $this->assertStringNotContainsString(self::TOKEN, (string) $response->getContent());
    }

    public function test_verify_token_shape_needs_20_to_1024_characters_and_no_leading_dot(): void
    {
        [, $token] = $this->app_member();
        $body = fn (string $purchaseToken): array => ['purchase_token' => $purchaseToken, 'product_id' => 'coins_starter_pack'];

        foreach (['short-token-1234567', '.'.str_repeat('a', 25), '-'.str_repeat('a', 25), str_repeat('a', 1025)] as $bad) {
            $this->postJson('/api/v1/wallet/play/purchases', $body($bad), $this->bearer($token))->assertStatus(422)->assertJsonValidationErrors('purchase_token');
        }
        foreach ([str_repeat('a', 20), '_'.str_repeat('b', 19), 'a.b-c:d_'.str_repeat('e', 40), str_repeat('f', 1024)] as $good) {
            $this->postJson('/api/v1/wallet/play/purchases', $body($good), $this->bearer($token))->assertJsonMissingValidationErrors('purchase_token');
        }
    }

    public function test_play_verify_middleware_has_only_the_per_member_limits(): void
    {
        $request = request();

        $this->assertCount(2, RateLimiter::limiter('play-verify')($request));
        $this->assertCount(2, RateLimiter::limiter('wallet-verify')($request));
    }

    public function test_requests_refused_before_google_do_not_spend_the_global_verify_budget(): void
    {
        RateLimiter::clear('play-verify-global');
        [, $token] = $this->app_member();

        // No open Play order for this member: refused by the quota guard before any Google call.
        $this->verify($token, self::TOKEN)->assertStatus(422)->assertJsonPath('reason', 'purchase_mismatch');
        $this->assertSame(600, RateLimiter::remaining('play-verify-global', 600));
        $this->assertSame(0, $this->google->productCalls);
    }

    public function test_exhausted_global_verify_budget_is_502_without_a_google_call(): void
    {
        RateLimiter::clear('play-verify-global');
        [$user, $token] = $this->app_member();
        $this->startedOrder($user, $token);
        for ($i = 0; $i < 600; $i++) {
            RateLimiter::hit('play-verify-global', 60);
        }

        $this->verify($token, self::TOKEN)->assertStatus(502)->assertJsonPath('reason', 'play_unavailable');
        $this->assertSame(0, $this->google->productCalls);
    }

    public function test_verify_validates_input_and_is_forbidden_when_disabled_or_website(): void
    {
        [$user, $token] = $this->app_member();

        foreach ([
            ['purchase_token' => 'bad token!', 'product_id' => 'coins_starter_pack'],
            ['purchase_token' => str_repeat('a', 1025), 'product_id' => 'coins_starter_pack'],
            ['purchase_token' => self::TOKEN, 'product_id' => 'Bad Product'],
            ['purchase_token' => self::TOKEN],
            ['purchase_token' => self::TOKEN, 'product_id' => 'coins_starter_pack', 'coins' => 5000],
            ['purchase_token' => self::TOKEN, 'product_id' => 'coins_starter_pack', 'amount' => 1],
            ['purchase_token' => self::TOKEN, 'product_id' => 'coins_starter_pack', 'price' => 1],
        ] as $body) {
            $this->postJson('/api/v1/wallet/play/purchases', $body, $this->bearer($token))->assertStatus(422);
        }
        $this->assertSame(0, $this->google->productCalls);

        $body = ['purchase_token' => self::TOKEN, 'product_id' => 'coins_starter_pack'];
        $this->actingAs($user)->postJson('/api/v1/wallet/play/purchases', $body)->assertForbidden()->assertJsonPath('reason', 'play_billing_disabled');
        config(['services.google_play.billing_enabled' => false]);
        $this->postJson('/api/v1/wallet/play/purchases', $body, $this->bearer($token))->assertForbidden()->assertJsonPath('reason', 'play_billing_disabled');
        $this->assertSame(0, $this->google->productCalls);
    }

    public function test_unauthenticated_unverified_and_suspended_members_are_blocked_like_wallet_orders(): void
    {
        $package = $this->package();
        $orderBody = ['package_id' => $package->id, 'idempotency_key' => 'play-order-key-0009'];
        $verifyBody = ['purchase_token' => self::TOKEN, 'product_id' => 'coins_starter_pack'];

        $this->postJson('/api/v1/wallet/play/orders', $orderBody)->assertUnauthorized();
        $this->postJson('/api/v1/wallet/play/purchases', $verifyBody)->assertUnauthorized();

        $girl = User::factory()->create(['is_verified' => false]);
        $girl->profile()->create(['account_type' => 'girl', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);
        $suspended = User::factory()->create(['status' => 'suspended']);
        $suspended->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        foreach ([$girl, $suspended] as $blocked) {
            $headers = $this->bearer($blocked->createToken('luvzy-mobile')->plainTextToken);
            $reference = $this->postJson('/api/v1/wallet/orders', $orderBody, $headers)->getStatusCode();
            $this->assertContains($reference, [401, 403]);
            $this->postJson('/api/v1/wallet/play/orders', $orderBody, $headers)->assertStatus($reference);
            $this->postJson('/api/v1/wallet/play/purchases', $verifyBody, $headers)->assertStatus($reference);
        }
        $this->assertSame(0, CoinPurchase::query()->count());
        $this->assertSame(0, $this->google->productCalls);
    }

    public function test_wallet_payload_reports_play_billing_by_channel(): void
    {
        [$user, $token] = $this->app_member();

        $this->actingAs($user)->getJson('/api/v1/wallet')->assertOk()
            ->assertJsonPath('data.payments.play_billing', ['enabled' => false, 'alternative_billing' => false, 'obfuscated_account_id' => null])
            ->assertJsonPath('data.payments.platform', 'website')
            ->assertJsonPath('data.balance', 0);

        $this->getJson('/api/v1/wallet', $this->bearer($token))->assertOk()
            ->assertJsonPath('data.payments.play_billing', ['enabled' => true, 'alternative_billing' => false, 'obfuscated_account_id' => GooglePlayIdentity::accountId($user)])
            ->assertJsonPath('data.payments.enabled', false)
            ->assertJsonPath('data.payments.provider', null);

        config(['services.google_play.billing_enabled' => false]);
        $this->getJson('/api/v1/wallet', $this->bearer($token))->assertOk()
            ->assertJsonPath('data.payments.play_billing.enabled', false)
            ->assertJsonPath('data.payments.play_billing.obfuscated_account_id', null);
    }

    public function test_alternative_billing_needs_app_channel_razorpay_enrolment_and_no_sideload(): void
    {
        [$user, $token] = $this->app_member();
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'secret', 'webhook_secret' => 'wh', 'business_name' => 'Luvzy',
            'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5, 'enabled' => true, 'mode' => 'test', 'currency' => 'INR',
            'platforms' => ['website' => true, 'android' => true, 'ios' => true], 'sideload_test_checkout' => false,
        ]]);

        config(['services.google_play.alternative_billing_enrolled' => true]);
        $this->getJson('/api/v1/wallet', $this->bearer($token))->assertOk()->assertJsonPath('data.payments.play_billing.alternative_billing', true);
        $this->actingAs($user)->getJson('/api/v1/wallet')->assertOk()->assertJsonPath('data.payments.play_billing.alternative_billing', false);

        config(['services.google_play.alternative_billing_enrolled' => false]);
        $this->getJson('/api/v1/wallet', $this->bearer($token))->assertJsonPath('data.payments.play_billing.alternative_billing', false);

        config(['services.google_play.alternative_billing_enrolled' => true, 'services.razorpay.platforms.android' => false]);
        $this->getJson('/api/v1/wallet', $this->bearer($token))->assertJsonPath('data.payments.play_billing.alternative_billing', false);

        config([
            'services.razorpay.platforms.android' => true, 'services.razorpay.mode' => 'test', 'services.razorpay.key_id' => 'rzp_test_publicid',
            'services.razorpay.sideload_test_checkout' => true, 'app.url' => 'http://localhost',
        ]);
        $this->getJson('/api/v1/wallet', $this->bearer($token))->assertJsonPath('data.payments.play_billing.alternative_billing', false);
    }

    /** @return array{0: User, 1: string} */
    private function app_member(): array
    {
        $user = User::factory()->create();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return [$user, $user->createToken('luvzy-mobile')->plainTextToken];
    }

    private function package(): CoinPackage
    {
        return CoinPackage::query()->firstOrCreate(['code' => 'starter-pack'], [
            'name' => 'Starter pack', 'coin_amount' => 100, 'bonus_coins' => 0, 'price_minor' => 9900,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1,
        ]);
    }

    private function startedOrder(User $user, string $token, string $key = 'play-order-key-0006'): CoinPurchase
    {
        $id = (int) $this->createOrder($token, $this->package(), $key)->assertCreated()->json('data.order.id');

        return CoinPurchase::query()->findOrFail($id);
    }

    /** @return array<string,string> */
    private function bearer(string $token): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$token];
    }

    private function createOrder(string $token, CoinPackage $package, string $key): TestResponse
    {
        return $this->postJson('/api/v1/wallet/play/orders', ['package_id' => $package->id, 'idempotency_key' => $key], $this->bearer($token));
    }

    private function verify(string $token, string $purchaseToken): TestResponse
    {
        return $this->postJson('/api/v1/wallet/play/purchases', ['purchase_token' => $purchaseToken, 'product_id' => 'coins_starter_pack'], $this->bearer($token));
    }
}
