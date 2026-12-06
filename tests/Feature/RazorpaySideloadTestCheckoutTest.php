<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\PaymentRestriction;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Admin\RazorpayOpsReportService;
use App\Services\Payments\GooglePlay\ExternalTransactionReporter;
use App\Services\Payments\GooglePlay\GooglePlayReportingNotConfigured;
use App\Services\Payments\RazorpayClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Debug-APK Razorpay TEST checkout (RAZORPAY_SIDELOAD_TEST_CHECKOUT): works in local/testing only, never weakens production gates. */
final class RazorpaySideloadTestCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const KEY_SECRET = 'test_key_secret_value';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->configureRazorpay();
    }

    public function test_app_order_is_created_without_a_play_token_with_server_side_amounts_and_is_marked_sideload_test(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_SIDE1', 'amount' => 2000, 'currency' => 'INR'])]);

        $response = $this->withToken($user->createToken('luvzy-mobile')->plainTextToken)
            ->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000001'])
            ->assertCreated()
            ->assertJsonPath('data.order.coins', 110)
            ->assertJsonPath('data.order.amount_minor', 2000)
            ->assertJsonPath('data.checkout.order_id', 'order_SIDE1');

        $this->assertDatabaseHas('coin_purchases', [
            'id' => $response->json('data.order.id'), 'platform' => 'android', 'mode' => 'test',
            'play_report_status' => 'sideload_test', 'play_external_transaction_token' => null, 'amount_minor' => 2000, 'total_coins' => 110,
        ]);
        Http::assertSent(fn ($request): bool => $request['amount'] === 2000);
    }

    public function test_a_token_sent_by_the_client_is_discarded_for_a_sideload_order(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_SIDE1', 'amount' => 2000, 'currency' => 'INR'])]);

        $id = $this->withToken($user->createToken('luvzy-mobile')->plainTextToken)
            ->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000002', 'external_transaction_token' => 'play-token'])
            ->assertCreated()->json('data.order.id');

        $this->assertNull(CoinPurchase::query()->findOrFail($id)->getRawOriginal('play_external_transaction_token'));
    }

    public function test_client_supplied_amount_coins_and_price_are_still_prohibited(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake();
        $token = $user->createToken('luvzy-mobile')->plainTextToken;

        foreach (['amount' => 1, 'coins' => 99999, 'price' => 1] as $field => $value) {
            $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-0001'.$field, $field => $value])
                ->assertUnprocessable();
        }
        Http::assertNothingSent();
        $this->assertSame(0, CoinPurchase::query()->count());
    }

    public function test_wallet_summary_reports_payments_enabled_for_the_app_channel(): void
    {
        $user = $this->member();

        $this->withToken($user->createToken('luvzy-mobile')->plainTextToken)->getJson('/api/v1/wallet')
            ->assertOk()
            ->assertJsonPath('data.payments.enabled', true)
            ->assertJsonPath('data.payments.provider', 'razorpay')
            ->assertJsonPath('data.payments.mode', 'test')
            ->assertJsonPath('data.payments.unavailable_reason', null);
    }

    public function test_verify_credits_once_and_a_replay_does_not_double_credit(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake([
            'api.razorpay.com/v1/orders' => Http::response(['id' => 'order_SIDE1', 'amount' => 2000, 'currency' => 'INR']),
            'api.razorpay.com/v1/payments/pay_SIDE1' => Http::response(['id' => 'pay_SIDE1', 'order_id' => 'order_SIDE1', 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured']),
        ]);
        $token = $user->createToken('luvzy-mobile')->plainTextToken;
        $id = $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000003'])
            ->assertCreated()->json('data.order.id');
        $payload = ['razorpay_order_id' => 'order_SIDE1', 'razorpay_payment_id' => 'pay_SIDE1', 'razorpay_signature' => hash_hmac('sha256', 'order_SIDE1|pay_SIDE1', self::KEY_SECRET)];

        $this->withToken($token)->postJson("/api/v1/wallet/orders/{$id}/verify", $payload)->assertOk()->assertJsonPath('data.order.status', 'paid');
        $this->withToken($token)->postJson("/api/v1/wallet/orders/{$id}/verify", $payload)->assertOk();

        $this->assertSame(110, (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units'));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$id)->count());
        $purchase = CoinPurchase::query()->findOrFail($id);
        $this->assertSame('sideload_test', $purchase->play_report_status);
        $this->assertFalse(app(ExternalTransactionReporter::class)->shouldReport($purchase));
    }

    public function test_a_forged_verify_signature_is_still_rejected_for_a_sideload_order(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_SIDE1', 'amount' => 2000, 'currency' => 'INR'])]);
        $token = $user->createToken('luvzy-mobile')->plainTextToken;
        $id = $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000004'])->json('data.order.id');

        $this->withToken($token)->postJson("/api/v1/wallet/orders/{$id}/verify", ['razorpay_order_id' => 'order_SIDE1', 'razorpay_payment_id' => 'pay_X', 'razorpay_signature' => str_repeat('a', 64)])
            ->assertUnprocessable();
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_reporter_skips_sideload_orders_and_still_reports_real_play_orders(): void
    {
        $user = $this->member();
        $package = $this->package();
        $reporter = app(ExternalTransactionReporter::class);

        $sideload = $this->purchase($user, $package, 'rep-key-1', ['play_report_status' => 'sideload_test']);
        $real = $this->purchase($user, $package, 'rep-key-2', ['play_external_transaction_token' => 'play-token']);
        $noToken = $this->purchase($user, $package, 'rep-key-3');

        $this->assertFalse($reporter->shouldReport($sideload));
        $this->assertFalse($reporter->shouldReport($noToken));
        $this->assertTrue($reporter->shouldReport($real));
        $reporter->report($sideload);
        $this->expectException(GooglePlayReportingNotConfigured::class);
        $reporter->report($real);
    }

    public function test_production_environment_never_honours_the_flag_even_with_allow_test_in_production(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake();
        $this->app['env'] = 'production';
        config(['services.razorpay.allow_test_in_production' => true]);
        $token = $user->createToken('luvzy-mobile')->plainTextToken;

        $this->assertFalse(app(RazorpayClient::class)->sideloadTestCheckoutActive());
        $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000005'])
            ->assertForbidden()->assertJsonPath('reason', 'platform_disabled');

        config(['services.razorpay.platforms.android' => true, 'services.razorpay.platforms.ios' => true]);
        $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000006'])
            ->assertForbidden()->assertJsonPath('reason', 'billing_not_enrolled');
        Http::assertNothingSent();
        $this->assertSame(0, CoinPurchase::query()->count());
    }

    public function test_live_mode_or_live_key_blocks_the_sideload_path(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake();
        $token = $user->createToken('luvzy-mobile')->plainTextToken;

        foreach ([['mode' => 'live', 'key_id' => 'rzp_live_publicid'], ['mode' => 'live', 'key_id' => 'rzp_test_publicid'], ['mode' => 'test', 'key_id' => 'rzp_live_publicid']] as $n => $override) {
            config(['services.razorpay' => [...config('services.razorpay'), ...$override]]);
            $this->assertFalse(app(RazorpayClient::class)->sideloadTestCheckoutActive());
            $status = $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-00001'.$n])->status();
            $this->assertContains($status, [403, 503]);
        }
        Http::assertNothingSent();
        $this->assertSame(0, CoinPurchase::query()->count());
    }

    public function test_flag_off_keeps_the_app_channel_blocked(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake();
        config(['services.razorpay.sideload_test_checkout' => false]);

        $this->withToken($user->createToken('luvzy-mobile')->plainTextToken)
            ->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000007'])
            ->assertForbidden()->assertJsonPath('reason', 'platform_disabled');
        Http::assertNothingSent();
    }

    public function test_disabled_or_unconfigured_payments_still_block_the_sideload_path(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake();
        $token = $user->createToken('luvzy-mobile')->plainTextToken;

        config(['services.razorpay.enabled' => false]);
        $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000008'])->assertStatus(503);
        config(['services.razorpay.enabled' => true, 'services.razorpay.key_secret' => '']);
        $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000009'])->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_website_channel_is_unaffected_by_the_flag(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_WEB1', 'amount' => 2000, 'currency' => 'INR'])]);

        $id = $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000010'])
            ->assertCreated()->json('data.order.id');
        $purchase = CoinPurchase::query()->findOrFail($id);
        $this->assertSame('website', $purchase->platform);
        $this->assertNull($purchase->play_report_status);

        $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000011', 'external_transaction_token' => 'x'])
            ->assertUnprocessable();
    }

    /** Sideload is local/testing only: staging must not honour the flag. */
    public function test_staging_environment_does_not_honour_the_flag(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake();
        $this->app['env'] = 'staging';

        $this->assertFalse(app(RazorpayClient::class)->sideloadTestCheckoutActive());
        $this->withToken($user->createToken('luvzy-mobile')->plainTextToken)
            ->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000020'])
            ->assertForbidden();
        Http::assertNothingSent();
        $this->assertSame(0, CoinPurchase::query()->count());
    }

    public function test_local_environment_with_a_public_app_url_is_refused(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake();
        $this->app['env'] = 'local';
        config(['app.url' => 'https://luvzy.example.com']);

        $this->assertFalse(app(RazorpayClient::class)->sideloadTestCheckoutActive());
        $this->withToken($user->createToken('luvzy-mobile')->plainTextToken)
            ->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000030'])
            ->assertForbidden()->assertJsonPath('reason', 'platform_disabled');
        Http::assertNothingSent();

        foreach (['http://localhost', 'http://127.0.0.1:8002', 'http://[::1]', 'https://luvzy.test', 'http://app.localhost'] as $url) {
            config(['app.url' => $url]);
            $this->assertTrue(app(RazorpayClient::class)->sideloadTestCheckoutActive(), $url);
        }
    }

    public function test_only_a_strict_boolean_true_flag_enables_the_path(): void
    {
        foreach (['yes', '1', 'true', 1, 'TRUE', null, false] as $value) {
            config(['services.razorpay.sideload_test_checkout' => $value]);
            $this->assertFalse(app(RazorpayClient::class)->sideloadTestCheckoutActive(), var_export($value, true));
        }
        config(['services.razorpay.sideload_test_checkout' => true]);
        $this->assertTrue(app(RazorpayClient::class)->sideloadTestCheckoutActive());
    }

    public function test_ops_configuration_exposes_the_sideload_state(): void
    {
        $this->assertTrue(app(RazorpayOpsReportService::class)->configuration()['sideloadTestCheckoutActive']);
        config(['services.razorpay.sideload_test_checkout' => false]);
        $this->assertFalse(app(RazorpayOpsReportService::class)->configuration()['sideloadTestCheckoutActive']);
    }

    public function test_client_supplied_play_report_status_is_ignored(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::sequence()->push(['id' => 'order_SIDE1', 'amount' => 2000, 'currency' => 'INR'])->push(['id' => 'order_PLAY2', 'amount' => 2000, 'currency' => 'INR'])]);
        $token = $user->createToken('luvzy-mobile')->plainTextToken;

        $id = $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000021', 'play_report_status' => 'reported', 'mode' => 'live', 'platform' => 'website'])
            ->assertCreated()->json('data.order.id');
        $purchase = CoinPurchase::query()->findOrFail($id);
        $this->assertSame('sideload_test', $purchase->play_report_status);
        $this->assertSame('test', $purchase->mode);
        $this->assertSame('android', $purchase->platform);

        config(['services.razorpay.sideload_test_checkout' => false, 'services.razorpay.platforms' => ['website' => true, 'android' => true, 'ios' => true], 'services.google_play.alternative_billing_enrolled' => true]);
        $id2 = $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000022', 'external_transaction_token' => 'play-token', 'play_report_status' => 'sideload_test'])
            ->assertCreated()->json('data.order.id');
        $this->assertNotSame('sideload_test', CoinPurchase::query()->findOrFail($id2)->play_report_status);
    }

    public function test_website_session_request_with_flag_on_still_requires_no_token_and_gets_no_sideload_marker(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_WEB2', 'amount' => 2000, 'currency' => 'INR'])]);

        // Website channel (session, no bearer): website gate still applies when the website platform is off.
        config(['services.razorpay.platforms.website' => false]);
        $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000023'])
            ->assertForbidden();
        $this->assertSame(0, CoinPurchase::query()->count());
    }

    public function test_fraud_pause_still_blocks_sideload_orders(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake();
        PaymentRestriction::query()->forceCreate([
            'user_id' => $user->id, 'rule' => 'signature_failures', 'reason' => 'test', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(),
        ]);

        $this->withToken($user->createToken('luvzy-mobile')->plainTextToken)
            ->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000024'])
            ->assertStatus(429)->assertJsonPath('reason', 'payments_paused');
        Http::assertNothingSent();
        $this->assertSame(0, CoinPurchase::query()->count());
    }

    public function test_webhook_credits_a_sideload_order_once_and_does_not_double_credit_after_verify(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake([
            'api.razorpay.com/v1/orders' => Http::response(['id' => 'order_SIDE1', 'amount' => 2000, 'currency' => 'INR']),
            'api.razorpay.com/v1/payments/pay_SIDE1' => Http::response(['id' => 'pay_SIDE1', 'order_id' => 'order_SIDE1', 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured']),
        ]);
        $token = $user->createToken('luvzy-mobile')->plainTextToken;
        $id = $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'sideload-key-000025'])->json('data.order.id');
        $body = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
            'id' => 'pay_SIDE1', 'order_id' => 'order_SIDE1', 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured',
        ]]]], JSON_THROW_ON_ERROR);
        $hook = fn (string $event) => $this->call('POST', '/api/v1/payments/razorpay/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_RAZORPAY_EVENT_ID' => $event,
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'test_webhook_secret_value'),
        ], $body);

        $hook('evt_side_1')->assertOk();
        $hook('evt_side_1')->assertOk();
        $this->withToken($token)->postJson("/api/v1/wallet/orders/{$id}/verify", [
            'razorpay_order_id' => 'order_SIDE1', 'razorpay_payment_id' => 'pay_SIDE1', 'razorpay_signature' => hash_hmac('sha256', 'order_SIDE1|pay_SIDE1', self::KEY_SECRET),
        ])->assertOk();

        $this->assertSame(110, (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units'));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$id)->count());
        $this->assertSame('sideload_test', CoinPurchase::query()->findOrFail($id)->play_report_status);
    }

    private function configureRazorpay(): void
    {
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => self::KEY_SECRET, 'webhook_secret' => 'test_webhook_secret_value',
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR',
            'platforms' => ['website' => true, 'android' => false, 'ios' => false],
            'sideload_test_checkout' => true,
        ], 'services.google_play.alternative_billing_enrolled' => false]);
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function package(): CoinPackage
    {
        return CoinPackage::query()->create([
            'code' => 'STARTER', 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1,
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function purchase(User $user, CoinPackage $package, string $key, array $extra = []): CoinPurchase
    {
        return CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => $key, 'provider' => 'razorpay', 'status' => 'created', 'platform' => 'android', ...$extra,
        ]);
    }
}
