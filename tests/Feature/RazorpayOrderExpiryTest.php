<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\PaymentAlert;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Payments\RazorpayClient;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** Stale order replay, no capture on expired orders, wallet range bound and the https base URL rule. */
final class RazorpayOrderExpiryTest extends TestCase
{
    use RefreshDatabase;

    private const KEY_SECRET = 'expiry_key_secret_value';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => self::KEY_SECRET, 'webhook_secret' => 'expiry_webhook_secret',
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
            'order_expiry_minutes' => 1440,
        ]]);
    }

    public function test_replaying_an_expired_order_is_a_409_without_checkout_or_a_new_gateway_order(): void
    {
        [$user, $package, $purchase] = $this->orderedPurchase(['status' => CoinPurchase::EXPIRED]);
        Http::fake();

        $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'expiry-key-000001'])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'order_expired')
            ->assertJsonPath('message', 'This order has expired. Start a new purchase.')
            ->assertJsonMissingPath('data.checkout');

        Http::assertNothingSent();
        $this->assertDatabaseCount('coin_purchases', 1);
    }

    public function test_replaying_an_aged_uncredited_order_expires_it_and_a_fresh_key_creates_a_new_order_at_the_new_price(): void
    {
        [$user, $package, $purchase] = $this->orderedPurchase(['status' => CoinPurchase::PROCESSING]);
        $purchase->forceFill(['created_at' => now()->subMinutes(1441)])->save();
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_NEW', 'amount' => 3000, 'currency' => 'INR'])]);
        $package->forceFill(['price_minor' => 3000])->save();

        $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'expiry-key-000001'])
            ->assertStatus(409)->assertJsonPath('reason', 'order_expired');
        $this->assertSame(CoinPurchase::EXPIRED, $purchase->fresh()->status);
        Http::assertNothingSent();

        $this->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'expiry-key-000002'])
            ->assertCreated()
            ->assertJsonPath('data.order.amount_minor', 3000)
            ->assertJsonPath('data.checkout.order_id', 'order_NEW')
            ->assertJsonPath('data.checkout.amount', 3000);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('coin_purchases', 2);
    }

    public function test_replay_after_the_package_was_disabled_is_a_409_and_closes_the_order(): void
    {
        [$user, $package, $purchase] = $this->orderedPurchase();
        $package->forceFill(['is_active' => false])->save();
        Http::fake();

        $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'expiry-key-000001'])
            ->assertStatus(409)->assertJsonPath('reason', 'order_expired')->assertJsonMissingPath('data.checkout');

        $this->assertSame(CoinPurchase::EXPIRED, $purchase->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_replaying_a_fresh_order_still_returns_the_same_checkout(): void
    {
        [$user, $package, $purchase] = $this->orderedPurchase();
        Http::fake();

        $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'expiry-key-000001'])
            ->assertCreated()->assertJsonPath('data.checkout.order_id', 'order_ABC123');

        Http::assertNothingSent();
        $this->assertSame(CoinPurchase::CREATED, $purchase->fresh()->status);
    }

    public function test_an_authorized_payment_on_an_expired_order_is_not_captured_and_not_credited(): void
    {
        [$user, , $purchase] = $this->orderedPurchase(['status' => CoinPurchase::EXPIRED]);
        Http::fake(['api.razorpay.com/v1/payments/pay_OK1' => Http::response($this->payment('authorized'))]);

        $this->actingAs($user)->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase))->assertStatus(202);

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/capture'));
        $this->assertSame(0, $this->balance($user));
        $this->assertSame(CoinPurchase::EXPIRED, $purchase->fresh()->status);
        $this->assertFalse($purchase->fresh()->isCredited());
        $this->assertSame(0, PaymentAlert::query()->count());
    }

    public function test_an_authorized_payment_on_an_aged_order_is_not_captured_and_the_order_is_expired(): void
    {
        [$user, , $purchase] = $this->orderedPurchase();
        $purchase->forceFill(['created_at' => now()->subMinutes(1441)])->save();
        Http::fake(['api.razorpay.com/v1/payments/pay_OK1' => Http::response($this->payment('authorized'))]);

        $result = app(CoinPurchaseService::class)->finalizePayment($purchase->fresh(), 'pay_OK1');

        $this->assertSame('expired_not_captured', $result['outcome']);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/capture'));
        $this->assertSame(0, $this->balance($user));
        $this->assertSame(CoinPurchase::EXPIRED, $purchase->fresh()->status);
    }

    public function test_a_captured_payment_on_an_expired_order_is_credited_once_and_flagged(): void
    {
        [$user, , $purchase] = $this->orderedPurchase(['status' => CoinPurchase::EXPIRED]);
        Http::fake(['api.razorpay.com/v1/payments/pay_OK1' => Http::response($this->payment('captured'))]);

        $this->actingAs($user)->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase))->assertOk();
        $this->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase))->assertOk();

        $this->assertSame(110, $this->balance($user));
        $this->assertSame(CoinPurchase::PAID, $purchase->fresh()->status);
        $this->assertSame(1, PaymentAlert::query()->where('user_id', $user->id)->where('rule', 'captured_after_expiry')->count());
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/capture'));
    }

    public function test_a_purchase_expired_between_insert_and_gateway_response_is_a_409_and_stays_expired(): void
    {
        [$user, $package, $purchase] = $this->orderedPurchase(['provider_order_id' => null]);
        Http::fake(['api.razorpay.com/v1/orders' => function () use ($purchase) {
            $purchase->forceFill(['status' => CoinPurchase::EXPIRED])->save();

            return Http::response(['id' => 'order_LATE', 'amount' => 2000, 'currency' => 'INR']);
        }]);

        $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'expiry-key-000001'])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'order_expired')
            ->assertJsonMissingPath('data.checkout');

        $fresh = $purchase->fresh();
        $this->assertSame(CoinPurchase::EXPIRED, $fresh->status);
        $this->assertSame('order_LATE', $fresh->provider_order_id);
    }

    public function test_a_client_failure_on_an_expired_purchase_changes_nothing_and_a_later_capture_still_alerts(): void
    {
        [$user, , $purchase] = $this->orderedPurchase(['status' => CoinPurchase::EXPIRED]);
        $closedAt = now()->subMinutes(10)->startOfSecond();
        DB::table('coin_purchases')->where('id', $purchase->id)->update(['updated_at' => $closedAt]);

        $result = app(CoinPurchaseService::class)->recordClientFailure($purchase->fresh(), 'cancelled', null, null);

        $this->assertSame(CoinPurchase::EXPIRED, $result->status);
        $fresh = $purchase->fresh();
        $this->assertSame(CoinPurchase::EXPIRED, $fresh->status);
        $this->assertSame($closedAt->getTimestamp(), $fresh->updated_at->getTimestamp());
        $this->assertNull($fresh->failure_code);

        Http::fake(['api.razorpay.com/v1/payments/pay_OK1' => Http::response($this->payment('captured') + ['created_at' => now()->getTimestamp()])]);
        $this->actingAs($user)->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase))->assertOk();
        $this->assertSame(1, PaymentAlert::query()->where('user_id', $user->id)->where('rule', 'captured_after_expiry')->count());
    }

    public function test_repeated_reconcile_of_an_authorized_payment_on_an_expired_order_logs_once(): void
    {
        [, , $purchase] = $this->orderedPurchase();
        $purchase->forceFill(['created_at' => now()->subMinutes(1441)])->save();
        Http::fake(['api.razorpay.com/v1/payments/pay_OK1' => Http::response($this->payment('authorized'))]);
        Log::spy();

        $service = app(CoinPurchaseService::class);
        $this->assertSame('expired_not_captured', $service->finalizePayment($purchase->fresh(), 'pay_OK1')['outcome']);
        $this->assertSame('expired_not_captured', $service->finalizePayment($purchase->fresh(), 'pay_OK1')['outcome']);

        $message = 'An authorized payment on an expired coin purchase was left uncaptured.';
        Log::shouldHaveReceived('warning')->with($message, ['purchase_id' => $purchase->id])->once();
        Log::shouldHaveReceived('channel')->with('payments')->once();
    }

    public function test_a_captured_payment_on_a_live_order_credits_without_an_alert(): void
    {
        [$user, , $purchase] = $this->orderedPurchase();
        Http::fake([
            'api.razorpay.com/v1/payments/pay_OK1/capture' => Http::response($this->payment('captured')),
            'api.razorpay.com/v1/payments/pay_OK1' => Http::response($this->payment('authorized')),
        ]);

        $this->actingAs($user)->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase))
            ->assertOk()->assertJsonPath('data.order.status', 'paid');

        $this->assertSame(110, $this->balance($user));
        $this->assertSame(0, PaymentAlert::query()->count());
    }

    public function test_the_admin_wallet_index_rejects_a_ten_year_date_range(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $admin = AdminUser::query()->create(['name' => 'Finance', 'email' => 'fin@expiry.example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'finance-manager')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        $this->get('/admin/wallets?from='.now()->subYears(10)->toDateString().'&to='.now()->toDateString())
            ->assertSessionHasErrors('from');
        $this->get('/admin/wallets?from='.now()->subDays(30)->toDateString().'&to='.now()->toDateString())
            ->assertOk();
    }

    public function test_production_refuses_a_non_https_base_url(): void
    {
        config(['services.razorpay.base_url' => 'http://api.razorpay.com/v1']);
        $client = app(RazorpayClient::class);
        $this->assertNotContains('RAZORPAY_BASE_URL must use https in production', $client->configurationIssues());
        $this->assertTrue($client->isConfigured());

        $this->app['env'] = 'production';
        config(['services.razorpay.allow_test_in_production' => true]);
        $this->assertContains('RAZORPAY_BASE_URL must use https in production', $client->configurationIssues());
        $this->assertFalse($client->isConfigured());

        config(['services.razorpay.base_url' => 'https://api.razorpay.com/v1']);
        $this->assertTrue($client->isConfigured());
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{0: User, 1: CoinPackage, 2: CoinPurchase}
     */
    private function orderedPurchase(array $attributes = []): array
    {
        $user = User::factory()->create();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);
        $package = CoinPackage::query()->create([
            'code' => 'STARTER', 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1,
        ]);
        $purchase = CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'expiry-key-000001', 'provider' => 'razorpay', 'provider_order_id' => 'order_ABC123', 'status' => CoinPurchase::CREATED,
            'mode' => 'test', 'platform' => 'website',
            ...$attributes,
        ]);

        return [$user, $package, $purchase];
    }

    private function balance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }

    private function verifyUrl(CoinPurchase $purchase): string
    {
        return "/api/v1/wallet/orders/{$purchase->id}/verify";
    }

    /** @return array<string, string> */
    private function verifyPayload(CoinPurchase $purchase): array
    {
        $orderId = (string) $purchase->provider_order_id;

        return [
            'razorpay_order_id' => $orderId,
            'razorpay_payment_id' => 'pay_OK1',
            'razorpay_signature' => hash_hmac('sha256', $orderId.'|pay_OK1', self::KEY_SECRET),
        ];
    }

    /** @return array<string, mixed> */
    private function payment(string $status): array
    {
        return ['id' => 'pay_OK1', 'order_id' => 'order_ABC123', 'amount' => 2000, 'currency' => 'INR', 'status' => $status];
    }
}
