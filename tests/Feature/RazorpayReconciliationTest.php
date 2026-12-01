<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessRazorpayWebhookEvent;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\RazorpayReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Scheduled reconciliation of unpaid Razorpay orders and stuck webhook events. One 2000 paise / 110 coin purchase. */
final class RazorpayReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'recon_webhook_secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'recon_key_secret', 'webhook_secret' => self::WEBHOOK_SECRET,
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
            'order_expiry_minutes' => 1440,
        ]]);
    }

    protected function tearDown(): void
    {
        WalletAccount::clearBootedModels();
        WalletLedgerEntry::clearBootedModels();
        parent::tearDown();
    }

    public function test_it_credits_a_captured_order_whose_webhook_never_arrived(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_1', createdMinutesAgo: 10);
        Http::fake(['*/orders/order_1/payments' => Http::response($this->collection([$this->payment('pay_1', 'order_1', 'captured')]))]);

        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();

        $fresh = $purchase->fresh();
        $this->assertSame('paid', $fresh->status);
        $this->assertSame('pay_1', $fresh->provider_payment_id);
        $this->assertSame(110, $this->balance($user));
        $this->assertNotNull($fresh->reconciled_at);
        $this->assertSame(1, $fresh->reconcile_attempts);
        // Reconciliation trusts the listed (gateway-fetched) payment: no second fetch, no capture.
        Http::assertSentCount(1);

        // Credited orders are no longer reconciled.
        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();
        $this->assertSame(1, $purchase->fresh()->reconcile_attempts);
        $this->assertSame(110, $this->balance($user));
    }

    public function test_it_captures_an_authorized_payment_and_credits_it_once(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_2', createdMinutesAgo: 10);
        Http::fake([
            '*/orders/order_2/payments' => Http::response($this->collection([$this->payment('pay_2', 'order_2', 'authorized')])),
            '*/payments/pay_2/capture' => Http::response($this->payment('pay_2', 'order_2', 'captured')),
            '*/payments/pay_2' => Http::response($this->payment('pay_2', 'order_2', 'authorized')),
        ]);

        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();

        $this->assertSame('paid', $purchase->fresh()->status);
        $this->assertSame(110, $this->balance($user));
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/capture')));
    }

    public function test_it_expires_a_stale_unpaid_order_but_not_a_young_or_still_live_one(): void
    {
        $user = $this->buyer();
        $stale = $this->purchaseRow($user, 'order_stale', createdMinutesAgo: 1441);
        $young = $this->purchaseRow($user, 'order_young', createdMinutesAgo: 60);
        $live = $this->purchaseRow($user, 'order_live', createdMinutesAgo: 1441);
        Http::fake([
            '*/orders/order_stale/payments' => Http::response($this->collection([$this->payment('pay_s', 'order_stale', 'failed')])),
            '*/orders/order_young/payments' => Http::response($this->collection([])),
            '*/orders/order_live/payments' => Http::response($this->collection([$this->payment('pay_l', 'order_live', 'created')])),
        ]);

        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();

        $this->assertSame('expired', $stale->fresh()->status);
        $this->assertSame('created', $young->fresh()->status);
        $this->assertSame('created', $live->fresh()->status);
        $this->assertSame(0, $this->balance($user));
    }

    public function test_a_late_capture_after_expiry_still_credits(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_late', createdMinutesAgo: 3000, status: CoinPurchase::EXPIRED);

        // Through a signed webhook ...
        $body = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => $this->payment('pay_late', 'order_late', 'captured')]]], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/payments/razorpay/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_late',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, self::WEBHOOK_SECRET),
        ], $body)->assertOk();

        $this->assertSame('paid', $purchase->fresh()->status);
        $this->assertSame(110, $this->balance($user));

        // ... and straight through reconciliation of another expired order.
        $other = $this->purchaseRow($user, 'order_late2', createdMinutesAgo: 3000, status: CoinPurchase::EXPIRED);
        Http::fake(['*/orders/order_late2/payments' => Http::response($this->collection([$this->payment('pay_late2', 'order_late2', 'captured')]))]);

        $this->assertSame('credited', app(RazorpayReconciliationService::class)->reconcilePurchase($other));
        $this->assertSame('paid', $other->fresh()->status);
        $this->assertSame(220, $this->balance($user));
    }

    public function test_it_does_no_work_while_another_run_holds_the_lock(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_lock', createdMinutesAgo: 10);
        Http::fake();
        $held = Cache::lock('payments:reconcile-razorpay', 60);
        $this->assertTrue($held->get());

        $this->artisan('payments:reconcile-razorpay')->expectsOutputToContain('already running')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertNull($purchase->fresh()->reconciled_at);
        $held->release();
    }

    public function test_it_warns_and_exits_cleanly_when_razorpay_is_not_configured(): void
    {
        config(['services.razorpay.key_id' => '', 'services.razorpay.key_secret' => '']);
        $this->purchaseRow($this->buyer(), 'order_nc', createdMinutesAgo: 10);
        Http::fake();

        $this->artisan('payments:reconcile-razorpay')->expectsOutputToContain('not configured')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_one_failing_purchase_does_not_stop_the_others_and_only_current_mode_orders_are_checked(): void
    {
        $user = $this->buyer();
        $broken = $this->purchaseRow($user, 'order_broken', createdMinutesAgo: 20);
        $good = $this->purchaseRow($user, 'order_good', createdMinutesAgo: 10);
        $live = $this->purchaseRow($user, 'order_live_mode', createdMinutesAgo: 10, extra: ['mode' => 'live']);
        $tooNew = $this->purchaseRow($user, 'order_too_new', createdMinutesAgo: 1);
        Http::fake([
            '*/orders/order_broken/payments' => Http::response(['error' => ['description' => 'private gateway text']], 500),
            '*/orders/order_good/payments' => Http::response($this->collection([$this->payment('pay_good', 'order_good', 'captured')])),
        ]);

        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();

        $this->assertSame('paid', $good->fresh()->status);
        $this->assertSame('created', $broken->fresh()->status);
        // The failed attempt still counts, so the order moves to the back of the queue.
        $this->assertSame(1, $broken->fresh()->reconcile_attempts);
        $this->assertNotNull($broken->fresh()->reconciled_at);
        $this->assertNull($live->fresh()->reconciled_at);
        $this->assertNull($tooNew->fresh()->reconciled_at);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'order_live_mode') || str_contains($request->url(), 'order_too_new'));
    }

    public function test_it_requeues_stuck_webhook_events_only(): void
    {
        Bus::fake([ProcessRazorpayWebhookEvent::class]);
        $stuck = $this->event('evt_stuck', createdMinutesAgo: 10);
        $this->event('evt_recent', createdMinutesAgo: 1);
        $this->event('evt_done', createdMinutesAgo: 10, attributes: ['processed_at' => now(), 'result' => 'credited']);
        $this->event('evt_failed', createdMinutesAgo: 10, attributes: ['failed_at' => now()]);
        $this->event('evt_exhausted', createdMinutesAgo: 10, attributes: ['attempts' => 12]);

        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();

        Bus::assertDispatchedTimes(ProcessRazorpayWebhookEvent::class, 1);
        Bus::assertDispatched(ProcessRazorpayWebhookEvent::class, fn (ProcessRazorpayWebhookEvent $job): bool => $job->eventId === $stuck->id);
    }

    // ------------------------------------------------------------------ helpers

    private function buyer(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true])->save();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user->fresh();
    }

    /** @param array<string, mixed> $extra */
    private function purchaseRow(User $user, string $orderId, int $createdMinutesAgo, string $status = CoinPurchase::CREATED, array $extra = []): CoinPurchase
    {
        static $n = 0;
        $n++;
        $package = CoinPackage::query()->first() ?? CoinPackage::query()->create([
            'code' => 'STARTER', 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1, 'promotional_label' => null,
        ]);

        $purchase = CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'recon-key-'.$n, 'provider' => 'razorpay', 'provider_order_id' => $orderId, 'status' => $status,
            'mode' => 'test', 'platform' => 'website',
            ...$extra,
        ]);
        $purchase->forceFill(['created_at' => now()->subMinutes($createdMinutesAgo)])->save();

        return $purchase->fresh();
    }

    /** @param array<string, mixed> $attributes */
    private function event(string $eventId, int $createdMinutesAgo, array $attributes = []): PaymentWebhookEvent
    {
        $event = PaymentWebhookEvent::query()->create(['provider' => 'razorpay', 'event_id' => $eventId, 'event_type' => 'payment.captured', 'payload' => ['event' => 'payment.captured']]);
        $event->forceFill([...$attributes, 'created_at' => now()->subMinutes($createdMinutesAgo), 'updated_at' => now()->subMinutes($createdMinutesAgo)])->save();

        return $event->fresh();
    }

    private function balance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }

    /** @return array<string, mixed> */
    private function payment(string $paymentId, string $orderId, string $status): array
    {
        return ['id' => $paymentId, 'order_id' => $orderId, 'amount' => 2000, 'currency' => 'INR', 'status' => $status];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function collection(array $items): array
    {
        return ['entity' => 'collection', 'count' => count($items), 'items' => $items];
    }
}
