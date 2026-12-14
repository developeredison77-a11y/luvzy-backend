<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\PaymentAlert;
use App\Models\User;
use App\Services\Payments\CoinPurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Welcome plan: a first-purchase-only package, enforced server-side on every order-creation path. */
final class WelcomePlanPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = 'The welcome offer is only available on your first purchase.';

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'test_key_secret_value', 'webhook_secret' => 'test_webhook_secret_value',
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
        ]]);
        config(['services.coin_purchases.dummy_enabled' => true]);
        $counter = 0;
        Http::fake(['api.razorpay.com/v1/orders' => function () use (&$counter) {
            $counter++;

            return Http::response(['id' => 'order_W'.$counter, 'amount' => 900, 'currency' => 'INR']);
        }]);
    }

    public function test_listing_shows_the_welcome_pack_before_and_hides_it_after_a_paid_purchase(): void
    {
        $this->welcome();
        $special = $this->special();
        $user = $this->member();

        $this->actingAs($user)->getJson('/api/v1/wallet/packages')->assertOk()
            ->assertJsonPath('data.0.code', 'welcome')->assertJsonPath('data.1.code', 'special');

        $this->purchase($user, $special, CoinPurchase::PAID);

        $this->getJson('/api/v1/wallet/packages')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'special');
    }

    #[DataProvider('creditedStatuses')]
    public function test_every_captured_state_blocks_the_welcome_pack(string $status): void
    {
        $welcome = $this->welcome();
        $user = $this->member();
        $this->purchase($user, $this->special(), $status);

        $this->actingAs($user)->getJson('/api/v1/wallet/packages')->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000001'])
            ->assertStatus(422)->assertJsonPath('errors.package_id.0', self::MESSAGE);
    }

    /** @return array<string, array{string}> */
    public static function creditedStatuses(): array
    {
        return ['paid' => [CoinPurchase::PAID], 'partially refunded' => [CoinPurchase::PARTIALLY_REFUNDED], 'refunded' => [CoinPurchase::REFUNDED]];
    }

    public function test_unpaid_purchases_do_not_use_up_the_welcome_offer(): void
    {
        $welcome = $this->welcome();
        $special = $this->special();
        $user = $this->member();
        foreach ([CoinPurchase::FAILED, CoinPurchase::EXPIRED] as $status) {
            $this->purchase($user, $special, $status);
        }

        $this->actingAs($user)->getJson('/api/v1/wallet/packages')->assertJsonCount(2, 'data');
        $this->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000002'])->assertCreated();
    }

    public function test_a_new_member_can_order_the_welcome_pack_by_razorpay_and_by_demo(): void
    {
        $welcome = $this->welcome();

        $this->actingAs($this->member())->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000003'])->assertCreated();
        $this->razorpayOff();
        $this->actingAs($this->member())->postJson('/api/v1/wallet/demo-purchases', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000004'])
            ->assertOk()->assertJsonPath('data.order.status', 'paid');
    }

    public function test_demo_path_refuses_the_welcome_pack_after_the_welcome_pack_and_after_any_paid_purchase(): void
    {
        $this->razorpayOff();
        $welcome = $this->welcome();
        $special = $this->special();
        $user = $this->member();

        $this->actingAs($user)->postJson('/api/v1/wallet/demo-purchases', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000005'])->assertOk();
        $this->postJson('/api/v1/wallet/demo-purchases', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000006'])
            ->assertStatus(422)->assertJsonPath('errors.package_id.0', self::MESSAGE);
        $this->postJson('/api/v1/wallet/demo-purchases', ['package_id' => $special->id, 'idempotency_key' => 'welcome-key-00000007'])->assertOk();

        $other = $this->member();
        $this->actingAs($other)->postJson('/api/v1/wallet/demo-purchases', ['package_id' => $special->id, 'idempotency_key' => 'welcome-key-00000008'])->assertOk();
        $this->postJson('/api/v1/wallet/demo-purchases', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000009'])
            ->assertStatus(422)->assertJsonPath('errors.package_id.0', self::MESSAGE);
        $this->assertDatabaseCount('coin_purchases', 3);
    }

    public function test_only_one_welcome_order_stays_open_across_welcome_packages_and_replay_of_the_closed_one_is_409(): void
    {
        $welcome = $this->welcome();
        $second = $this->welcome(['code' => 'welcome-two', 'display_order' => 5]);
        $user = $this->member();
        $payload = ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000010'];

        $first = $this->actingAs($user)->postJson('/api/v1/wallet/orders', $payload)->assertCreated()->json('data.order.id');
        $this->postJson('/api/v1/wallet/orders', ['package_id' => $second->id, 'idempotency_key' => 'welcome-key-00000012'])->assertCreated();
        $this->assertSame(CoinPurchase::EXPIRED, CoinPurchase::query()->findOrFail($first)->status);
        $this->postJson('/api/v1/wallet/orders', $payload)->assertStatus(409)->assertJsonPath('reason', 'order_expired');
        $this->assertSame(1, CoinPurchase::query()->where('status', CoinPurchase::CREATED)->count());
    }

    public function test_a_failed_welcome_order_is_expired_by_a_new_one_and_its_late_authorized_payment_is_not_captured(): void
    {
        $welcome = $this->welcome();
        $user = $this->member();
        $failed = $this->purchase($user, $welcome, CoinPurchase::FAILED);

        $new = $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000020'])
            ->assertCreated()->json('data.order.id');

        $this->assertNotSame($failed->id, $new);
        $this->assertSame(CoinPurchase::EXPIRED, $failed->fresh()->status);
        $this->assertSame(CoinPurchase::CREATED, CoinPurchase::query()->findOrFail($new)->status);
        $this->assertNotCaptured($failed, 'authorized');
        // Replaying the closed order gives the existing 409.
        $this->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => $failed->idempotency_key])
            ->assertStatus(409)->assertJsonPath('reason', 'order_expired');
    }

    public function test_a_dismissed_created_welcome_order_is_expired_when_a_new_key_orders_again(): void
    {
        $welcome = $this->welcome();
        $user = $this->member();
        $first = $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000021'])
            ->assertCreated()->json('data.order.id');
        $second = $this->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000022'])
            ->assertCreated()->json('data.order.id');

        $this->assertNotSame($first, $second);
        $this->assertSame(CoinPurchase::EXPIRED, CoinPurchase::query()->findOrFail($first)->status);
        $this->assertSame(CoinPurchase::CREATED, CoinPurchase::query()->findOrFail($second)->status);
        $this->assertSame(1, CoinPurchase::query()->where('user_id', $user->id)->where('status', CoinPurchase::CREATED)->count());
    }

    public function test_a_fresh_processing_welcome_order_blocks_a_new_one_with_the_pending_message(): void
    {
        $welcome = $this->welcome();
        $user = $this->member();
        $processing = $this->purchase($user, $welcome, CoinPurchase::PROCESSING);

        $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000023'])
            ->assertStatus(422)->assertJsonPath('errors.package_id.0', 'Your welcome offer payment is still being confirmed.');
        $this->assertSame(CoinPurchase::PROCESSING, $processing->fresh()->status);
    }

    public function test_a_welcome_payment_authorized_after_another_purchase_was_paid_is_not_captured(): void
    {
        $welcome = $this->welcome();
        $user = $this->member();
        $order = $this->purchase($user, $welcome, CoinPurchase::CREATED);
        $this->purchase($user, $this->special(), CoinPurchase::PAID);

        $this->assertNotCaptured($order, 'authorized');

        $this->assertSame(CoinPurchase::EXPIRED, $order->fresh()->status);
    }

    public function test_an_already_captured_repeat_welcome_payment_is_credited_and_flagged(): void
    {
        $welcome = $this->welcome();
        $user = $this->member();
        $this->purchase($user, $this->special(), CoinPurchase::PAID);
        $order = $this->purchase($user, $welcome, CoinPurchase::CREATED);

        $result = app(CoinPurchaseService::class)->finalizePayment($order, 'pay_repeat', $this->paymentFor($order, 'pay_repeat', 'captured'));

        $this->assertSame('credited', $result['outcome']);
        $this->assertSame(CoinPurchase::PAID, $order->fresh()->status);
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'welcome_repeat')->where('coin_purchase_id', $order->id)->count());
    }

    public function test_a_normal_first_welcome_payment_raises_no_alert(): void
    {
        $order = $this->purchase($user = $this->member(), $this->welcome(), CoinPurchase::CREATED);

        app(CoinPurchaseService::class)->finalizePayment($order, 'pay_first', $this->paymentFor($order, 'pay_first', 'captured'));

        $this->assertSame(CoinPurchase::PAID, $order->fresh()->status);
        $this->assertSame(0, PaymentAlert::query()->count());
        $this->assertNotNull($user);
    }

    public function test_a_stale_open_welcome_order_no_longer_blocks_a_new_one(): void
    {
        $welcome = $this->welcome();
        $user = $this->member();
        $stale = $this->purchase($user, $welcome, CoinPurchase::CREATED);
        CoinPurchase::query()->whereKey($stale->id)->update(['created_at' => now()->subDays(3)]);

        $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000013'])->assertCreated();
    }

    public function test_an_open_order_for_a_normal_package_does_not_block_the_welcome_pack(): void
    {
        $welcome = $this->welcome();
        $user = $this->member();
        $this->purchase($user, $this->special(), CoinPurchase::PROCESSING);

        $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000014'])->assertCreated();
    }

    public function test_a_welcome_order_replayed_after_a_purchase_was_captured_elsewhere_is_closed_not_reopened(): void
    {
        $welcome = $this->welcome();
        $user = $this->member();
        $payload = ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000015'];
        $orderId = $this->actingAs($user)->postJson('/api/v1/wallet/orders', $payload)->assertCreated()->json('data.order.id');
        $this->purchase($user, $this->special(), CoinPurchase::PAID);

        $this->postJson('/api/v1/wallet/orders', $payload)->assertStatus(422)->assertJsonPath('errors.package_id.0', self::MESSAGE);
        $this->assertSame(CoinPurchase::EXPIRED, CoinPurchase::query()->findOrFail($orderId)->status);
    }

    public function test_crediting_an_already_captured_welcome_payment_is_never_refused(): void
    {
        $welcome = $this->welcome();
        $user = $this->member();
        $this->purchase($user, $this->special(), CoinPurchase::PAID);
        $late = $this->purchase($user, $welcome, CoinPurchase::CREATED);

        $settled = app(CoinPurchaseService::class)->settle($late, 'pay_late_welcome');

        $this->assertSame(CoinPurchase::PAID, $settled->status);
    }

    public function test_service_double_order_is_serialized_per_member(): void
    {
        $welcome = $this->welcome();
        $user = $this->member();
        $service = app(CoinPurchaseService::class);

        $service->createDemoPurchase($user, $welcome->id, 'welcome-key-00000016');
        try {
            $service->createDemoPurchase($user, $welcome->id, 'welcome-key-00000017');
            $this->fail('A second welcome purchase must be refused.');
        } catch (ValidationException $exception) {
            $this->assertSame([self::MESSAGE], $exception->errors()['package_id']);
        }
        $this->assertSame(1, CoinPurchase::query()->where('user_id', $user->id)->count());
    }

    public function test_mobile_app_sideload_path_lists_and_enforces_the_welcome_pack(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['services.razorpay.sideload_test_checkout' => true, 'services.google_play.alternative_billing_enrolled' => false]);
        $welcome = $this->welcome();
        $special = $this->special();
        $new = $this->member();
        $newToken = $new->createToken('luvzy-mobile')->plainTextToken;

        $this->withToken($newToken)->getJson('/api/v1/wallet/packages')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.code', 'welcome');
        $first = $this->withToken($newToken)->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'mobile-key-00000001'])
            ->assertCreated()->json('data.order.id');
        $this->assertDatabaseHas('coin_purchases', ['id' => $first, 'platform' => 'android', 'play_report_status' => 'sideload_test']);
        $this->withToken($newToken)->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'mobile-key-00000002'])->assertCreated();
        $this->assertSame(CoinPurchase::EXPIRED, CoinPurchase::query()->findOrFail($first)->status);

        $this->app['auth']->forgetGuards();
        $paid = $this->member();
        $this->purchase($paid, $special, CoinPurchase::PAID);
        $paidToken = $paid->createToken('luvzy-mobile')->plainTextToken;
        $this->withToken($paidToken)->getJson('/api/v1/wallet/packages')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'special');
        $this->withToken($paidToken)->withHeader('X-Client-Platform', 'ios')->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'mobile-key-00000003'])
            ->assertStatus(422)->assertJsonPath('errors.package_id.0', self::MESSAGE);
    }

    public function test_mobile_app_play_token_path_enforces_the_welcome_pack(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['services.razorpay.sideload_test_checkout' => false, 'services.razorpay.platforms' => ['website' => true, 'android' => true, 'ios' => true], 'services.google_play.alternative_billing_enrolled' => true]);
        $welcome = $this->welcome();
        $user = $this->member();
        $token = $user->createToken('luvzy-mobile')->plainTextToken;
        $this->purchase($user, $this->special(), CoinPurchase::REFUNDED);

        $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'mobile-key-00000004', 'external_transaction_token' => 'play-token'])
            ->assertStatus(422)->assertJsonPath('errors.package_id.0', self::MESSAGE);
        $this->assertSame(1, CoinPurchase::query()->where('user_id', $user->id)->count());

        $this->app['auth']->forgetGuards();
        $fresh = $this->member();
        $this->withToken($fresh->createToken('luvzy-mobile')->plainTextToken)->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'mobile-key-00000005', 'external_transaction_token' => 'play-token'])
            ->assertCreated();
    }

    public function test_a_wholly_inactive_welcome_pack_is_not_listed_or_orderable(): void
    {
        $welcome = $this->welcome(['is_active' => false]);
        $user = $this->member();

        $this->actingAs($user)->getJson('/api/v1/wallet/packages')->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000018'])->assertStatus(422);
    }

    public function test_demo_path_applies_the_open_order_rules_too(): void
    {
        $this->razorpayOff();
        $welcome = $this->welcome();
        $user = $this->member();
        $created = $this->purchase($user, $welcome, CoinPurchase::CREATED);
        $failed = $this->purchase($user, $welcome, CoinPurchase::FAILED);

        $this->actingAs($user)->postJson('/api/v1/wallet/demo-purchases', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000030'])
            ->assertOk()->assertJsonPath('data.order.status', 'paid');
        $this->assertSame(CoinPurchase::EXPIRED, $created->fresh()->status);
        $this->assertSame(CoinPurchase::EXPIRED, $failed->fresh()->status);

        $blocked = $this->member();
        $processing = $this->purchase($blocked, $welcome, CoinPurchase::PROCESSING);
        $this->actingAs($blocked)->postJson('/api/v1/wallet/demo-purchases', ['package_id' => $welcome->id, 'idempotency_key' => 'welcome-key-00000031'])
            ->assertStatus(422)->assertJsonPath('errors.package_id.0', 'Your welcome offer payment is still being confirmed.');
        $this->assertSame(CoinPurchase::PROCESSING, $processing->fresh()->status);
    }

    public function test_mobile_paths_apply_pending_and_expiry_rules(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['services.razorpay.sideload_test_checkout' => true, 'services.google_play.alternative_billing_enrolled' => false]);
        $welcome = $this->welcome();

        $user = $this->member();
        $processing = $this->purchase($user, $welcome, CoinPurchase::PROCESSING);
        $this->withToken($user->createToken('luvzy-mobile')->plainTextToken)->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'mobile-key-00000010'])
            ->assertStatus(422)->assertJsonPath('errors.package_id.0', 'Your welcome offer payment is still being confirmed.');
        $this->assertSame(CoinPurchase::PROCESSING, $processing->fresh()->status);

        $this->app['auth']->forgetGuards();
        $other = $this->member();
        $failed = $this->purchase($other, $welcome, CoinPurchase::FAILED);
        $this->withToken($other->createToken('luvzy-mobile')->plainTextToken)->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'mobile-key-00000011'])
            ->assertCreated();
        $this->assertSame(CoinPurchase::EXPIRED, $failed->fresh()->status);

        // Play-token path: an older open welcome order is expired by a new one.
        config(['services.razorpay.sideload_test_checkout' => false, 'services.razorpay.platforms' => ['website' => true, 'android' => true, 'ios' => true], 'services.google_play.alternative_billing_enrolled' => true]);
        $this->app['auth']->forgetGuards();
        $play = $this->member();
        $token = $play->createToken('luvzy-mobile')->plainTextToken;
        $first = $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'mobile-key-00000012', 'external_transaction_token' => 'play-token'])
            ->assertCreated()->json('data.order.id');
        $this->withToken($token)->postJson('/api/v1/wallet/orders', ['package_id' => $welcome->id, 'idempotency_key' => 'mobile-key-00000013', 'external_transaction_token' => 'play-token'])->assertCreated();
        $this->assertSame(CoinPurchase::EXPIRED, CoinPurchase::query()->findOrFail($first)->status);
    }

    private function razorpayOff(): void
    {
        config(['services.razorpay.enabled' => false, 'services.razorpay.key_id' => '', 'services.razorpay.key_secret' => '']);
    }

    /** @param array<string, mixed> $attributes */
    private function welcome(array $attributes = []): CoinPackage
    {
        return $this->package(['code' => 'welcome', 'name' => 'Welcome', 'price_minor' => 900, 'coin_amount' => 99, 'display_order' => 1, 'is_first_purchase_only' => true, ...$attributes]);
    }

    /** @param array<string, mixed> $attributes */
    private function special(array $attributes = []): CoinPackage
    {
        return $this->package(['code' => 'special', 'name' => 'Special', 'display_order' => 2, ...$attributes]);
    }

    /** @param array<string, mixed> $attributes */
    private function package(array $attributes): CoinPackage
    {
        return CoinPackage::query()->create([
            'coin_amount' => 100, 'bonus_coins' => 0, 'price_minor' => 9900, 'currency_code' => 'INR', 'is_active' => true,
            ...$attributes,
        ]);
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    /** @return array<string, mixed> */
    private function paymentFor(CoinPurchase $order, string $paymentId, string $status): array
    {
        return ['id' => $paymentId, 'order_id' => $order->provider_order_id, 'amount' => $order->amount_minor, 'currency' => 'INR', 'status' => $status];
    }

    /** An authorized payment is finalized: it must be refused for capture and the order left uncredited. */
    private function assertNotCaptured(CoinPurchase $order, string $status): void
    {
        $payment = $this->paymentFor($order, 'pay_late_'.$order->id, $status);
        Http::fake(['api.razorpay.com/v1/payments/*' => Http::response($payment)]);

        $result = app(CoinPurchaseService::class)->finalizePayment($order->fresh(), 'pay_late_'.$order->id, $payment);

        $this->assertSame('expired_not_captured', $result['outcome']);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/capture'));
        $this->assertFalse($order->fresh()->isCredited());
    }

    private function purchase(User $user, CoinPackage $package, string $status): CoinPurchase
    {
        $this->seq++;

        $purchase = (new CoinPurchase)->forceFill([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => $package->coin_amount, 'bonus_coins' => 0, 'total_coins' => $package->coin_amount, 'amount_minor' => $package->price_minor,
            'currency' => 'INR', 'idempotency_key' => 'seed-purchase-'.str_pad((string) $this->seq, 8, '0', STR_PAD_LEFT), 'provider' => 'razorpay',
            'mode' => 'test', 'platform' => 'website', 'status' => $status, 'provider_order_id' => 'order_seed_'.$this->seq,
        ]);
        $purchase->save();

        return $purchase;
    }
}
