<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\User;
use App\Services\Payments\GooglePlay\ExternalTransactionReporter;
use App\Services\Payments\GooglePlay\GooglePlayReportingNotConfigured;
use App\Services\Payments\RazorpayClient;
use App\Services\Payments\RazorpaySignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class RazorpayConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private const KEY_SECRET = 'config_test_key_secret';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configure();
    }

    public function test_key_prefix_must_match_the_mode(): void
    {
        $client = app(RazorpayClient::class);
        $this->assertTrue($client->isConfigured());
        $this->assertSame('test', $client->mode());

        config(['services.razorpay.mode' => 'live']);
        $this->assertFalse($client->isConfigured());
        $this->assertNull($client->mode());
        $this->assertContains('RAZORPAY_KEY_ID does not match RAZORPAY_MODE', $client->configurationIssues());

        config(['services.razorpay.mode' => 'bogus']);
        $this->assertFalse($client->isConfigured());
    }

    public function test_configuration_issues_never_contain_key_values(): void
    {
        config(['services.razorpay.mode' => 'live']);

        $issues = implode(' | ', app(RazorpayClient::class)->configurationIssues());

        $this->assertStringNotContainsString(self::KEY_SECRET, $issues);
        $this->assertStringNotContainsString('rzp_test_publicid', $issues);
    }

    public function test_live_mode_is_refused_outside_production_and_allowed_in_production(): void
    {
        config(['services.razorpay.mode' => 'live', 'services.razorpay.key_id' => 'rzp_live_publicid']);
        $client = app(RazorpayClient::class);

        $this->assertFalse($client->isConfigured());
        $this->assertContains('Live mode is refused outside production', $client->configurationIssues());

        $this->app['env'] = 'production';
        $this->assertTrue($client->isConfigured());
        $this->assertSame('live', $client->mode());
    }

    public function test_test_mode_is_refused_in_production_unless_explicitly_allowed(): void
    {
        $client = app(RazorpayClient::class);
        $this->assertTrue($client->isConfigured());

        $this->app['env'] = 'production';
        $this->assertFalse($client->isConfigured());
        $this->assertNull($client->mode());
        $this->assertFalse($client->acceptsNewPayments('website'));
        $this->assertContains('Test mode is refused in production (set RAZORPAY_ALLOW_TEST_IN_PRODUCTION=true to allow it)', $client->configurationIssues());

        config(['services.razorpay.allow_test_in_production' => true]);
        $this->assertTrue($client->isConfigured());
        $this->assertSame('test', $client->mode());
    }

    public function test_unavailable_reasons_per_platform(): void
    {
        $client = app(RazorpayClient::class);
        $this->assertNull($client->unavailableReason('website'));
        $this->assertSame('platform_disabled', $client->unavailableReason('ios'));
        $this->assertSame('platform_disabled', $client->unavailableReason('android'));

        // SEC-04: android and ios are one app channel; either closed gate refuses both labels.
        config(['services.razorpay.platforms.android' => true]);
        $this->assertSame('platform_disabled', $client->unavailableReason('android'));
        $this->assertSame('platform_disabled', $client->unavailableReason('ios'));
        $this->assertSame('platform_disabled', $client->unavailableReason('unknown'));

        config(['services.razorpay.platforms.ios' => true]);
        $this->assertSame('billing_not_enrolled', $client->unavailableReason('android'));
        $this->assertSame('billing_not_enrolled', $client->unavailableReason('ios'));
        $this->assertFalse($client->acceptsNewPayments('android'));

        config(['services.google_play.alternative_billing_enrolled' => true]);
        $this->assertTrue($client->acceptsNewPayments('android'));
        $this->assertTrue($client->acceptsNewPayments('ios'));

        config(['services.razorpay.key_id' => '']);
        $this->assertSame('not_configured', $client->unavailableReason('website'));

        config(['services.razorpay.enabled' => false]);
        $this->assertSame('disabled', $client->unavailableReason('website'));
    }

    public function test_disabled_blocks_new_orders_but_an_existing_order_still_verifies_and_credits(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake([
            'api.razorpay.com/v1/orders' => Http::response(['id' => 'order_CFG1', 'amount' => 2000, 'currency' => 'INR']),
            'api.razorpay.com/v1/payments/pay_CFG1' => Http::response(['id' => 'pay_CFG1', 'order_id' => 'order_CFG1', 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured']),
        ]);

        $orderId = $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'cfg-order-key-0001'])
            ->assertCreated()->json('data.order.id');

        config(['services.razorpay.enabled' => false]);
        $this->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'cfg-order-key-0002'])
            ->assertStatus(503)->assertJsonPath('message', 'Payments are not configured yet.');
        $this->assertDatabaseCount('coin_purchases', 1);

        $this->postJson("/api/v1/wallet/orders/{$orderId}/verify", [
            'razorpay_order_id' => 'order_CFG1',
            'razorpay_payment_id' => 'pay_CFG1',
            'razorpay_signature' => hash_hmac('sha256', 'order_CFG1|pay_CFG1', self::KEY_SECRET),
        ])->assertOk()->assertJsonPath('data.order.status', 'paid');
        $this->assertDatabaseHas('coin_purchases', ['id' => $orderId, 'status' => 'paid']);
    }

    public function test_app_token_gets_403_platform_disabled_and_nothing_is_created(): void
    {
        Http::fake();
        $package = $this->package();
        $token = $this->member()->createToken('luvzy-mobile')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'cfg-order-key-0003'])
            ->assertForbidden()
            ->assertJsonPath('reason', 'platform_disabled')
            ->assertJsonPath('message', 'Coin purchases are not available on this platform yet.');

        Http::assertNothingSent();
        $this->assertDatabaseCount('coin_purchases', 0);
    }

    public function test_the_platform_header_cannot_widen_access_and_both_mobile_gates_are_required(): void
    {
        $package = $this->package();
        $token = $this->member()->createToken('luvzy-mobile')->plainTextToken;
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_IOS1', 'amount' => 2000, 'currency' => 'INR'])]);

        // Android flag on and enrolled, iOS flag off: no header value may open the app channel.
        config(['services.razorpay.platforms.android' => true, 'services.google_play.alternative_billing_enrolled' => true]);
        foreach (['IOS', 'ios', 'android', ''] as $n => $header) {
            $this->withToken($token)->withHeader('X-Client-Platform', $header)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'cfg-order-key-010'.$n])
                ->assertForbidden()->assertJsonPath('reason', 'platform_disabled');
        }

        // iOS flag on, Android flag off: same.
        config(['services.razorpay.platforms.android' => false, 'services.razorpay.platforms.ios' => true]);
        $this->withToken($token)->withHeader('X-Client-Platform', 'ios')->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'cfg-order-key-0104'])
            ->assertForbidden()->assertJsonPath('reason', 'platform_disabled');
        $this->assertDatabaseCount('coin_purchases', 0);

        // Both gates open: the Play external transaction token rule applies to every app request, whatever the header says.
        config(['services.razorpay.platforms.android' => true]);
        $this->withToken($token)->withHeader('X-Client-Platform', 'ios')->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'cfg-order-key-0004'])
            ->assertUnprocessable()->assertJsonValidationErrors('external_transaction_token');
        $this->withToken($token)->withHeader('X-Client-Platform', 'ios')->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'cfg-order-key-0004', 'external_transaction_token' => 'play-token-ios'])
            ->assertCreated();
        // The reported platform is informational only.
        $this->assertDatabaseHas('coin_purchases', ['platform' => 'ios']);
    }

    public function test_android_enabled_but_not_enrolled_reports_billing_not_enrolled(): void
    {
        config(['services.razorpay.platforms.android' => true]);
        $package = $this->package();
        $token = $this->member()->createToken('luvzy-mobile')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'cfg-order-key-0005'])
            ->assertForbidden()->assertJsonPath('reason', 'platform_disabled');

        // With the iOS gate open too, the remaining blocker is Play billing enrolment.
        config(['services.razorpay.platforms.ios' => true]);
        $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'cfg-order-key-0005'])
            ->assertForbidden()->assertJsonPath('reason', 'billing_not_enrolled');

        $this->withToken($token)->getJson('/api/v1/wallet')->assertOk()
            ->assertJsonPath('data.payments.enabled', false)
            ->assertJsonPath('data.payments.provider', null)
            ->assertJsonPath('data.payments.platform', 'android')
            ->assertJsonPath('data.payments.unavailable_reason', 'billing_not_enrolled');
    }

    public function test_android_order_requires_the_play_token_stores_it_and_queues_the_report_on_credit(): void
    {
        config(['services.razorpay.platforms.android' => true, 'services.razorpay.platforms.ios' => true, 'services.google_play.alternative_billing_enrolled' => true]);
        $user = $this->member();
        $package = $this->package();
        $token = $user->createToken('luvzy-mobile')->plainTextToken;
        Http::fake([
            'api.razorpay.com/v1/orders' => Http::response(['id' => 'order_AND1', 'amount' => 2000, 'currency' => 'INR']),
            'api.razorpay.com/v1/payments/pay_AND1' => Http::response(['id' => 'pay_AND1', 'order_id' => 'order_AND1', 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured']),
        ]);

        $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'cfg-order-key-0006'])
            ->assertUnprocessable()->assertJsonValidationErrors('external_transaction_token');

        $id = $this->withToken($token)->postJson('/api/v1/wallet/orders', [
            'package_id' => $package->id, 'idempotency_key' => 'cfg-order-key-0006', 'external_transaction_token' => 'play-token-123',
        ])->assertCreated()->json('data.order.id');

        $purchase = CoinPurchase::query()->findOrFail($id);
        $this->assertSame('android', $purchase->platform);
        $this->assertSame('play-token-123', $purchase->play_external_transaction_token);
        $this->assertNull($purchase->play_report_status);
        // Stored encrypted, never as the plain token.
        $this->assertNotSame('play-token-123', DB::table('coin_purchases')->where('id', $id)->value('play_external_transaction_token'));

        $this->withToken($token)->postJson("/api/v1/wallet/orders/{$id}/verify", [
            'razorpay_order_id' => 'order_AND1',
            'razorpay_payment_id' => 'pay_AND1',
            'razorpay_signature' => hash_hmac('sha256', 'order_AND1|pay_AND1', self::KEY_SECRET),
        ])->assertOk();

        $this->assertDatabaseHas('coin_purchases', ['id' => $id, 'play_external_transaction_id' => 'lvz_cp_'.$id, 'play_report_status' => 'pending']);
    }

    public function test_website_session_order_records_mode_and_platform(): void
    {
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_WEB1', 'amount' => 2000, 'currency' => 'INR'])]);

        $this->actingAs($this->member())->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'cfg-order-key-0007'])
            ->assertCreated()->assertJsonPath('data.order.refunded_minor', 0);

        $this->assertDatabaseHas('coin_purchases', ['provider_order_id' => 'order_WEB1', 'mode' => 'test', 'platform' => 'website']);
    }

    public function test_wallet_payments_shape_for_the_website(): void
    {
        $user = $this->member();

        $this->actingAs($user)->getJson('/api/v1/wallet')->assertOk()->assertJsonPath('data.payments', [
            'enabled' => true, 'provider' => 'razorpay', 'dummy_enabled' => false, 'unavailable_reason' => null, 'mode' => 'test', 'platform' => 'website',
        ]);
    }

    public function test_wallet_payments_shape_for_the_app(): void
    {
        $user = $this->member();

        $this->withToken($user->createToken('luvzy-mobile')->plainTextToken)->getJson('/api/v1/wallet')->assertOk()->assertJsonPath('data.payments', [
            'enabled' => false, 'provider' => null, 'dummy_enabled' => false, 'unavailable_reason' => 'platform_disabled', 'mode' => 'test', 'platform' => 'android',
        ]);
    }

    public function test_demo_is_offered_only_on_the_website_and_only_when_razorpay_is_not_accepted(): void
    {
        config(['services.coin_purchases.dummy_enabled' => true]);
        $user = $this->member();
        $package = $this->package();

        // Razorpay accepted on the website: demo refused.
        $this->actingAs($user)->postJson('/api/v1/wallet/demo-purchases', ['package_id' => $package->id, 'idempotency_key' => 'cfg-demo-key-00001'])->assertStatus(503);

        config(['services.razorpay.enabled' => false]);
        $this->getJson('/api/v1/wallet')->assertJsonPath('data.payments.provider', 'demo')->assertJsonPath('data.payments.dummy_enabled', true);
        $this->postJson('/api/v1/wallet/demo-purchases', ['package_id' => $package->id, 'idempotency_key' => 'cfg-demo-key-00001'])->assertOk();

    }

    public function test_demo_purchases_are_refused_for_the_app_even_when_razorpay_is_off(): void
    {
        config(['services.coin_purchases.dummy_enabled' => true, 'services.razorpay.enabled' => false]);
        $user = $this->member();
        $package = $this->package();

        $this->withToken($user->createToken('luvzy-mobile')->plainTextToken)->postJson('/api/v1/wallet/demo-purchases', ['package_id' => $package->id, 'idempotency_key' => 'cfg-demo-key-00002'])
            ->assertStatus(503);
        $this->assertDatabaseCount('coin_purchases', 0);
    }

    public function test_a_package_in_another_currency_is_unavailable(): void
    {
        Http::fake();
        $package = $this->package(['currency_code' => 'USD']);

        $this->actingAs($this->member())->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'cfg-order-key-0008'])
            ->assertUnprocessable()->assertJsonValidationErrors('package_id');

        Http::assertNothingSent();
        $this->assertDatabaseCount('coin_purchases', 0);
    }

    public function test_a_website_request_may_not_send_a_play_token(): void
    {
        Http::fake();
        $package = $this->package();

        $this->actingAs($this->member())->postJson('/api/v1/wallet/orders', [
            'package_id' => $package->id, 'idempotency_key' => 'cfg-order-key-0009', 'external_transaction_token' => 'play-token',
        ])->assertUnprocessable()->assertJsonValidationErrors('external_transaction_token');

        Http::assertNothingSent();
        $this->assertDatabaseCount('coin_purchases', 0);
    }

    public function test_signature_helper_accepts_valid_and_rejects_tampered_or_empty_signatures(): void
    {
        $signature = new RazorpaySignature;
        $valid = hash_hmac('sha256', 'order_X|pay_X', 'secret');

        $this->assertTrue($signature->verifyPayment('order_X', 'pay_X', $valid, 'secret'));
        $this->assertFalse($signature->verifyPayment('order_X', 'pay_X', strrev($valid), 'secret'));
        $this->assertFalse($signature->verifyPayment('order_X', 'pay_Y', $valid, 'secret'));
        $this->assertFalse($signature->verifyPayment('order_X', 'pay_X', $valid, 'other'));
        $this->assertFalse($signature->verifyPayment('order_X', 'pay_X', '', 'secret'));
        $this->assertFalse($signature->verifyPayment('order_X', 'pay_X', $valid, ''));

        $body = '{"event":"payment.captured"}';
        $this->assertTrue($signature->verifyWebhook($body, hash_hmac('sha256', $body, 'hook'), 'hook'));
        $this->assertFalse($signature->verifyWebhook($body.' ', hash_hmac('sha256', $body, 'hook'), 'hook'));
        $this->assertFalse($signature->verifyWebhook($body, 'deadbeef', 'hook'));
    }

    public function test_play_reporter_is_dormant_and_the_command_fails_without_touching_rows(): void
    {
        $user = $this->member();
        $package = $this->package();
        $purchase = CoinPurchase::query()->create([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => 'Starter', 'package_code' => 'STARTER',
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'cfg-play-key-00001', 'provider' => 'razorpay', 'status' => 'paid',
        ]);
        $purchase->forceFill(['play_report_status' => 'pending', 'play_external_transaction_token' => 'tok', 'paid_at' => now()])->save();

        $reporter = app(ExternalTransactionReporter::class);
        $this->assertFalse($reporter->isConfigured());
        $body = $reporter->requestBody($purchase->fresh(), 1695000, 305000);
        $this->assertSame('INR', $body['originalPreTaxAmount']['currency']);
        $this->assertSame('tok', $body['oneTimeTransaction']['externalTransactionToken']);
        $this->assertSame('IN', $body['userTaxAddress']['regionCode']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $body['transactionTime']);

        try {
            $reporter->report($purchase);
            $this->fail('Expected GooglePlayReportingNotConfigured.');
        } catch (GooglePlayReportingNotConfigured) {
            $this->addToAssertionCount(1);
        }

        $this->artisan('payments:report-play-external-transactions')->assertFailed();
        $this->assertDatabaseHas('coin_purchases', ['id' => $purchase->id, 'play_report_status' => 'pending', 'play_report_attempts' => 0]);
    }

    private function configure(): void
    {
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => self::KEY_SECRET, 'webhook_secret' => 'config_test_webhook_secret',
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
        ]]);
        config(['services.google_play.alternative_billing_enrolled' => false]);
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    /** @param array<string, mixed> $attributes */
    private function package(array $attributes = []): CoinPackage
    {
        return CoinPackage::query()->create([
            'code' => 'STARTER', 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1,
            ...$attributes,
        ]);
    }
}
