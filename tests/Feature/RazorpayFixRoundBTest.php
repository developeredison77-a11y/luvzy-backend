<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\PaymentAlert;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Admin\RazorpayOpsReportService;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Payments\PaymentAnomalyService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

/** Fix round B: expired-order reconciliation, captured-after-expiry alerts, wallet range bounds, webhook body handling, monitoring bounds and package changes. */
final class RazorpayFixRoundBTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    private string $paymentsLog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'round_b_key_secret', 'webhook_secret' => 'round_b_webhook_secret',
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
            'order_expiry_minutes' => 1440,
        ]]);
        $this->paymentsLog = tempnam(sys_get_temp_dir(), 'payments-log-') ?: sys_get_temp_dir().'/payments-log-round-b';
        config(['logging.channels.payments' => ['driver' => 'single', 'path' => $this->paymentsLog, 'level' => 'debug']]);
        Log::forgetChannel('payments');
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('payments');
        @unlink($this->paymentsLog);
        PaymentAlert::flushEventListeners();
        WalletAccount::clearBootedModels();
        WalletLedgerEntry::clearBootedModels();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ R-M1

    public function test_a_payment_captured_on_the_gateway_after_the_order_expired_is_credited_once_by_the_scheduled_reconcile(): void
    {
        [$user, , $purchase] = $this->orderedPurchase(['created_at' => now()->subMinutes(1500)]);
        $service = app(CoinPurchaseService::class);

        // Authorized on a stale order: never captured, the order is closed.
        $result = $service->finalizePayment($purchase, 'pay_RM1', $this->payment('authorized', $purchase));
        $this->assertSame('expired_not_captured', $result['outcome']);
        $this->assertSame(CoinPurchase::EXPIRED, $purchase->fresh()->status);
        $this->assertSame(0, $this->balance($user));

        // Razorpay (dashboard auto-capture) then reports it captured: the scheduled command finds the EXPIRED order.
        Http::fake(['*/orders/order_ABC123/payments' => Http::response(['entity' => 'collection', 'count' => 1, 'items' => [$this->payment('captured', $purchase)]])]);
        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();
        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();

        $this->assertSame(110, $this->balance($user));
        $this->assertSame(CoinPurchase::PAID, $purchase->fresh()->status);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
        Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/capture'));
    }

    // ------------------------------------------------------------------ R-L1

    public function test_an_alert_insert_failure_never_rolls_back_the_credit(): void
    {
        [$user, , $purchase] = $this->orderedPurchase(['status' => CoinPurchase::EXPIRED]);
        PaymentAlert::creating(static function (): never {
            throw new RuntimeException('alert store down');
        });

        $result = app(CoinPurchaseService::class)->finalizePayment($purchase, 'pay_RM1', $this->payment('captured', $purchase));

        $this->assertSame('credited', $result['outcome']);
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(CoinPurchase::PAID, $purchase->fresh()->status);
        $this->assertSame(0, PaymentAlert::query()->count());
    }

    public function test_a_payment_created_before_expiry_but_settled_late_raises_no_alert(): void
    {
        [$user, , $purchase] = $this->orderedPurchase(['created_at' => now()->subMinutes(1500)]);
        $createdAt = $purchase->created_at->copy()->addMinutes(30)->getTimestamp();

        $result = app(CoinPurchaseService::class)->finalizePayment($purchase, 'pay_RM1', $this->payment('captured', $purchase, $createdAt));

        $this->assertSame('credited', $result['outcome']);
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(0, PaymentAlert::query()->count());
    }

    public function test_a_payment_created_after_expiry_raises_one_alert_that_carries_the_purchase_id(): void
    {
        [$user, , $purchase] = $this->orderedPurchase(['created_at' => now()->subMinutes(1500)]);
        $createdAt = $purchase->created_at->copy()->addMinutes(1450)->getTimestamp();

        app(CoinPurchaseService::class)->finalizePayment($purchase, 'pay_RM1', $this->payment('captured', $purchase, $createdAt));

        $alert = PaymentAlert::query()->sole();
        $this->assertSame('captured_after_expiry', $alert->rule);
        $this->assertSame($user->id, $alert->user_id);
        $this->assertSame($purchase->id, $alert->coin_purchase_id);
        $this->assertSame(110, $this->balance($user));
    }

    // ------------------------------------------------------------------ N-01 / R-L2

    public function test_the_admin_wallet_index_rejects_an_oversized_or_garbage_date_range_with_422(): void
    {
        $this->loginAs('finance-manager');
        $today = now()->toDateString();

        $this->getJson('/admin/wallets?from='.now()->subYears(10)->toDateString())->assertStatus(422)->assertJsonValidationErrors('from');
        $this->getJson('/admin/wallets?from=garbage')->assertStatus(422)->assertJsonValidationErrors('from');
        $this->getJson('/admin/wallets?to=garbage')->assertStatus(422)->assertJsonValidationErrors('to');
        $this->getJson('/admin/wallets?from=1900-01-01&to='.$today)->assertStatus(422)->assertJsonValidationErrors('from');
        $this->getJson('/admin/wallets?from=2026-13-45&to=2026-99-99')->assertStatus(422);
        $this->getJson('/admin/wallets?from='.now()->subDays(30)->toDateString())->assertOk();
    }

    // ------------------------------------------------------------------ N-02

    public function test_the_webhook_path_is_exempt_from_json_trimming_and_other_paths_are_not(): void
    {
        $body = '{"a":"  x  ","b":""}';
        $trim = static fn (string $path): Request => tap(Request::create($path, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body), static function (Request $request): void {
            (new TrimStrings)->handle($request, static fn (): mixed => null);
            (new ConvertEmptyStringsToNull)->handle($request, static fn (): mixed => null);
        });

        $webhook = $trim('/api/v1/payments/razorpay/webhook');
        $this->assertSame('  x  ', $webhook->json('a'));
        $this->assertSame('', $webhook->json('b'));

        $other = $trim('/api/v1/wallet/orders');
        $this->assertSame('x', $other->json('a'));
        $this->assertNull($other->json('b'));
    }

    public function test_an_oversized_malformed_webhook_body_is_refused_with_413_before_anything_decodes_it(): void
    {
        config(['services.razorpay.webhook_max_bytes' => 200]);
        $body = '{"event":"payment.captured","payload":{"padding":"'.str_repeat('x', 500);

        $this->call('POST', '/api/v1/payments/razorpay/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)
            ->assertStatus(413);
        $this->assertSame(0, DB::table('payment_webhook_events')->count());
    }

    // ------------------------------------------------------------------ N-03

    public function test_a_hundred_signature_failures_write_a_bounded_number_of_rows_and_log_lines(): void
    {
        // The order-pause rule would keep up to its own threshold of rows; this test is about the alert rule's bound alone.
        config(['services.razorpay.alerts.signature_failures_1h' => 3, 'services.razorpay.fraud.signature_failures.enabled' => false]);
        [, , $purchase] = $this->orderedPurchase();
        $monitor = app(PaymentAnomalyService::class);

        for ($i = 0; $i < 100; $i++) {
            $monitor->signatureFailed($purchase);
        }

        $this->assertSame(3, DB::table('payment_signature_failures')->where('user_id', $purchase->user_id)->count());
        $this->assertSame(3, substr_count((string) file_get_contents($this->paymentsLog), 'Checkout signature verification failed'));
        // The rule still fires at its threshold.
        $this->assertCount(1, $monitor->detect());
    }

    public function test_unresolved_alerts_are_listed_however_old_and_resolved_ones_are_not(): void
    {
        $make = fn (string $rule, string $status, int $daysAgo) => PaymentAlert::query()->create([
            'user_id' => null, 'rule' => $rule, 'count' => 1, 'window_minutes' => 60, 'status' => $status,
            'first_seen_at' => now()->subDays($daysAgo), 'last_seen_at' => now()->subDays($daysAgo),
        ]);
        $recent = $make('orders_1h', PaymentAlert::OPEN, 1);
        $ancientOpen = $make('orders_1h', PaymentAlert::OPEN, 200);
        $ancientAcknowledged = $make('failed_payments', PaymentAlert::ACKNOWLEDGED, 90);
        $ancientResolved = $make('orders_1h', PaymentAlert::RESOLVED, 3);
        $ancientPinned = $make('captured_after_expiry', PaymentAlert::OPEN, 100);
        $this->loginAs('super-admin');
        $ops = app(RazorpayOpsReportService::class);

        $this->assertSame([$recent->id, $ancientAcknowledged->id, $ancientOpen->id], array_column($ops->alerts(), 'id'), 'Open and acknowledged, newest first, whatever their age.');
        $this->assertSame([$ancientPinned->id], array_column($ops->pinnedAlerts(), 'id'));
        $this->assertSame(['captured_after_expiry' => 1, 'failed_payments' => 1, 'orders_1h' => 2], $ops->alertCounts());
        $this->assertSame(0, $ops->alertsMore());

        // Past the 50 row limit the page says how many more there are, and the newest stay on top.
        for ($i = 0; $i < 55; $i++) {
            $make('orders_1h', PaymentAlert::OPEN, 0);
        }
        $this->assertCount(50, $ops->alerts());
        $this->assertSame(8, $ops->alertsMore());
        $this->assertSame(0, $ops->pinnedAlertsMore());
        $this->get('/admin/payments/webhooks')->assertInertia(fn (Assert $page) => $page->has('alerts', 50)->where('alertsMore', 8)->where('pinnedAlertsMore', 0));
    }

    // ------------------------------------------------------------------ N-04

    public function test_captured_after_expiry_alerts_are_pinned_apart_from_noisy_rules_with_counts_per_rule(): void
    {
        [$user, , $purchase] = $this->orderedPurchase();
        PaymentAlert::query()->create(['user_id' => $user->id, 'coin_purchase_id' => $purchase->id, 'rule' => 'captured_after_expiry', 'count' => 1, 'window_minutes' => 1440, 'first_seen_at' => now()->subDays(3), 'last_seen_at' => now()->subDays(3)]);
        for ($i = 0; $i < 60; $i++) {
            PaymentAlert::query()->create(['user_id' => $user->id, 'rule' => 'orders_1h', 'count' => 12, 'window_minutes' => 60, 'first_seen_at' => now()->subMinutes($i), 'last_seen_at' => now()->subMinutes($i)]);
        }
        $this->loginAs('super-admin');

        $this->get('/admin/payments/webhooks')->assertInertia(fn (Assert $page) => $page
            ->has('alerts', 50)
            ->where('alerts', fn ($alerts): bool => collect($alerts)->every(fn ($alert): bool => $alert['rule'] === 'orders_1h'))
            ->has('pinnedAlerts', 1)
            ->where('pinnedAlerts.0.rule', 'captured_after_expiry')
            ->where('pinnedAlerts.0.purchaseId', $purchase->id)
            ->where('alertCounts.orders_1h', 60)
            ->where('alertCounts.captured_after_expiry', 1));
        $this->assertSame(['captured_after_expiry' => 1, 'orders_1h' => 60], app(RazorpayOpsReportService::class)->alertCounts());
    }

    public function test_the_alert_lists_stay_behind_the_payments_view_permission(): void
    {
        $this->loginWithPermissions(['wallets.view']);

        $this->get('/admin/payments/webhooks')->assertForbidden();
    }

    // ------------------------------------------------------------------ N-05

    public function test_changing_price_or_disabling_a_package_expires_its_open_uncredited_orders_only(): void
    {
        $admin = $this->loginAs('finance-manager');
        [$user, $package, $created] = $this->orderedPurchase();
        $processing = $this->extraPurchase($user, $package, 'k2', 'order_2', CoinPurchase::PROCESSING);
        $failed = $this->extraPurchase($user, $package, 'k3', 'order_3', CoinPurchase::FAILED);
        $paid = $this->extraPurchase($user, $package, 'k4', 'order_4', CoinPurchase::PAID);
        $otherPackage = CoinPackage::query()->create(['code' => 'other', 'name' => 'Other', 'coin_amount' => 10, 'bonus_coins' => 0, 'price_minor' => 500, 'currency_code' => 'INR', 'is_active' => true, 'display_order' => 2]);
        $elsewhere = $this->extraPurchase($user, $otherPackage, 'k5', 'order_5', CoinPurchase::CREATED);
        $payload = [
            'code' => $package->code, 'name' => $package->name, 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000, 'is_active' => true,
            'display_order' => 1, 'reason' => 'Routine edit with no change to the terms.',
        ];

        // A cosmetic edit closes nothing.
        $this->patch('/admin/coin-packages/'.$package->id, [...$payload, 'name' => 'Starter renamed'])->assertRedirect();
        $this->assertSame(CoinPurchase::CREATED, $created->fresh()->status);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'coin_packages.open_orders_expired')->count());

        // A price change closes the open orders (and only those), without moving any money.
        $this->patch('/admin/coin-packages/'.$package->id, [...$payload, 'price_minor' => 2500, 'reason' => 'Price change approved by finance.'])->assertRedirect();

        foreach ([$created, $processing, $failed] as $order) {
            $this->assertSame(CoinPurchase::EXPIRED, $order->fresh()->status);
        }
        $this->assertSame(CoinPurchase::PAID, $paid->fresh()->status);
        $this->assertSame(CoinPurchase::CREATED, $elsewhere->fresh()->status);
        $this->assertSame(0, $this->balance($user));
        $audit = AdminAuditLog::query()->where('action', 'coin_packages.open_orders_expired')->sole();
        $this->assertSame($admin->id, $audit->admin_user_id);
        $this->assertSame(['orders_expired' => 3], $audit->after_values);

        // Disabling a package closes orders opened since.
        $fresh = $this->extraPurchase($user, $package, 'k6', 'order_6', CoinPurchase::CREATED);
        $this->patch('/admin/coin-packages/'.$package->id, [...$payload, 'price_minor' => 2500, 'is_active' => false, 'reason' => 'Package withdrawn from sale.'])->assertRedirect();
        $this->assertSame(CoinPurchase::EXPIRED, $fresh->fresh()->status);
        $this->assertSame(CoinPurchase::CREATED, $elsewhere->fresh()->status);
    }

    // ------------------------------------------------------------------ helpers

    /** @param array<string, mixed> $attributes @return array{0: User, 1: CoinPackage, 2: CoinPurchase} */
    private function orderedPurchase(array $attributes = []): array
    {
        $user = User::factory()->create();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);
        $package = CoinPackage::query()->create([
            'code' => 'starter', 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1,
        ]);
        $createdAt = $attributes['created_at'] ?? null;
        unset($attributes['created_at']);
        $purchase = CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'round-b-key-000001', 'provider' => 'razorpay', 'provider_order_id' => 'order_ABC123', 'status' => CoinPurchase::CREATED,
            'mode' => 'test', 'platform' => 'website',
            ...$attributes,
        ]);
        if ($createdAt !== null) {
            $purchase->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->saveQuietly();
        }

        return [$user, $package, $purchase->fresh()];
    }

    private function extraPurchase(User $user, CoinPackage $package, string $key, string $orderId, string $status): CoinPurchase
    {
        return CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'round-b-'.$key, 'provider' => 'razorpay', 'provider_order_id' => $orderId, 'status' => $status,
            'mode' => 'test', 'platform' => 'website',
        ]);
    }

    /** @return array<string, mixed> */
    private function payment(string $status, CoinPurchase $purchase, ?int $createdAt = null): array
    {
        return ['id' => 'pay_RM1', 'order_id' => $purchase->provider_order_id, 'amount' => 2000, 'currency' => 'INR', 'status' => $status] + ($createdAt === null ? [] : ['created_at' => $createdAt]);
    }

    private function balance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }
}
