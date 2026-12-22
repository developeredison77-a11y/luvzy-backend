<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\PaymentAlert;
use App\Models\PaymentRestriction;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Admin\AdminMfaService;
use App\Services\Payments\PaymentAnomalyService;
use App\Services\Payments\PaymentRestrictionService;
use App\Services\Payments\RefundSettlementService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

/**
 * Temporary order restrictions (signature failures, failed payments, order bursts), the extra monitoring alerts and the admin
 * review actions. No real Razorpay: Http::fake and local rows only.
 */
final class PaymentFraudControlsTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    private const KEY_SECRET = 'fraud_key_secret_value';

    private const WEBHOOK_SECRET = 'fraud_webhook_secret_value';

    private const PAUSED_MESSAGE = 'Coin purchases are temporarily paused on your account. Please try again later.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->configure();
    }

    /** @param array<string, mixed> $fraud */
    private function configure(array $fraud = []): void
    {
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => self::KEY_SECRET, 'webhook_secret' => self::WEBHOOK_SECRET,
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
            'order_expiry_minutes' => 1440, 'fraud' => $fraud,
        ]]);
    }

    // ------------------------------------------------------------------ restrictions

    public function test_signature_failures_pause_new_orders_at_the_threshold_and_not_below(): void
    {
        $this->configure(['signature_failures' => ['enabled' => true, 'threshold' => 3, 'cooldown_minutes' => 60]]);
        $this->fakeOrders();
        $member = $this->orderingMember();
        $package = $this->package();
        $existing = $this->unpaid($member, CoinPurchase::CREATED, ['provider_order_id' => 'order_SIG1']);

        $this->badVerify($member, $existing, 2);
        $this->assertSame(2, DB::table('payment_signature_failures')->where('user_id', $member->id)->count());
        $this->order($member, $package, 'sig-below-key-0001')->assertCreated();
        $this->assertSame(0, PaymentRestriction::query()->count());

        $this->badVerify($member, $existing, 1);
        $response = $this->order($member, $package, 'sig-at-key-00000001')->assertStatus(429)
            ->assertJsonPath('reason', 'payments_paused')->assertJsonPath('message', self::PAUSED_MESSAGE);
        $retryAfter = (int) $response->json('retry_after');
        $this->assertGreaterThan(3500, $retryAfter);
        $this->assertLessThanOrEqual(3600, $retryAfter);
        $this->assertSame((string) $retryAfter, $response->headers->get('Retry-After'));
        $this->assertSame(['message', 'reason', 'retry_after'], array_keys(array_diff_key($response->json(), ['toast' => true])));
        $this->assertStringNotContainsStringIgnoringCase('signature', $response->getContent());

        $restriction = PaymentRestriction::query()->sole();
        $this->assertSame($member->id, (int) $restriction->user_id);
        $this->assertSame('signature_failures', $restriction->rule);
        $this->assertNull($restriction->lifted_at);
        $this->assertNotNull($restriction->payment_alert_id);
        $this->assertSame(PaymentAnomalyService::RULE_SIGNATURE, PaymentAlert::query()->findOrFail($restriction->payment_alert_id)->rule);
        // The rejected order was never created.
        $this->assertSame(0, CoinPurchase::query()->where('idempotency_key', 'sig-at-key-00000001')->count());
    }

    public function test_failed_payments_rule_is_off_by_default_and_pauses_at_its_threshold_when_enabled(): void
    {
        $this->fakeOrders();
        $member = $this->orderingMember();
        $package = $this->package();
        foreach (range(1, 12) as $ignored) {
            $this->unpaid($member, CoinPurchase::FAILED);
        }

        // Default: the rule is off, however many orders failed.
        $this->order($member, $package, 'failed-default-key-01')->assertCreated();
        $this->assertSame(0, PaymentRestriction::query()->count());

        PaymentRestriction::query()->delete();
        CoinPurchase::query()->delete();
        $this->configure(['order_burst' => ['enabled' => false], 'failed_payments' => ['enabled' => true, 'threshold' => 4, 'cooldown_minutes' => 30]]);
        foreach (range(1, 3) as $ignored) {
            $this->unpaid($member, CoinPurchase::FAILED);
        }
        $this->unpaid($member, CoinPurchase::CREATED, ['failure_source' => null, 'failure_code' => null]);
        $this->order($member, $package, 'failed-below-key-01')->assertCreated();

        // Member-reported cancellations count as failures too: the fourth failed or cancelled order reaches the threshold.
        $this->unpaid($member, CoinPurchase::CREATED, ['failure_source' => 'member', 'failure_code' => 'cancelled']);
        $response = $this->order($member, $package, 'failed-at-key-0001')->assertStatus(429)->assertJsonPath('reason', 'payments_paused');
        $this->assertGreaterThan(1700, (int) $response->json('retry_after'));
        $this->assertLessThanOrEqual(1800, (int) $response->json('retry_after'));
        $this->assertSame('failed_payments', PaymentRestriction::query()->sole()->rule);
    }

    public function test_order_burst_pauses_at_the_threshold_ends_after_the_cooldown_and_does_not_recount_old_orders(): void
    {
        $this->configure(['order_burst' => ['enabled' => true, 'threshold' => 4, 'cooldown_minutes' => 30]]);
        $this->fakeOrders();
        $member = $this->orderingMember();
        $package = $this->package();
        foreach (range(1, 3) as $ignored) {
            $this->unpaid($member, CoinPurchase::CREATED);
        }

        $this->order($member, $package, 'burst-below-key-001')->assertCreated(); // 3 existing orders: below 4
        $this->order($member, $package, 'burst-at-key-0000001')->assertStatus(429); // now 4 orders in the hour

        // Still paused while the cooldown runs, with a shrinking Retry-After.
        $this->travel(10)->minutes();
        $response = $this->order($member, $package, 'burst-during-key-01')->assertStatus(429);
        $this->assertLessThanOrEqual(20 * 60, (int) $response->json('retry_after'));
        $this->assertSame(1, PaymentRestriction::query()->count());

        // After the cooldown the same hour of history does not restrict again: only new orders count.
        $this->travel(21)->minutes();
        $this->order($member, $package, 'burst-after-key-0001')->assertCreated();
        $this->assertSame(1, PaymentRestriction::query()->count());
        $this->assertSame(0, PaymentRestriction::query()->active()->count());
    }

    public function test_a_restriction_never_blocks_verify_or_webhook_crediting_or_spending_and_replays_are_not_new_orders(): void
    {
        $this->configure(['order_burst' => ['enabled' => true, 'threshold' => 3, 'cooldown_minutes' => 30]]);
        $this->fakeOrders();
        $member = $this->orderingMember();
        $package = $this->package();
        $replayKey = 'replay-key-0000000001';
        $first = $this->order($member, $package, $replayKey)->assertCreated()->json('data.order.id');
        $verifyOrder = $this->unpaid($member, CoinPurchase::CREATED, ['provider_order_id' => 'order_VERIFY']);
        $webhookOrder = $this->unpaid($member, CoinPurchase::CREATED, ['provider_order_id' => 'order_HOOK']);
        $this->order($member, $package, 'restricted-key-000001')->assertStatus(429);
        $this->assertSame(1, PaymentRestriction::query()->active()->count());

        // A replay of an order created before the pause returns that same order: it is not a new order.
        $this->order($member, $package, $replayKey)->assertCreated()->assertJsonPath('data.order.id', $first);

        // Verify credits the existing order.
        Http::fake(['api.razorpay.com/v1/payments/*' => Http::response(['id' => 'pay_V1', 'order_id' => 'order_VERIFY', 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured'])]);
        $signature = hash_hmac('sha256', 'order_VERIFY|pay_V1', self::KEY_SECRET);
        $this->actingAs($member)->postJson("/api/v1/wallet/orders/{$verifyOrder->id}/verify", [
            'razorpay_order_id' => 'order_VERIFY', 'razorpay_payment_id' => 'pay_V1', 'razorpay_signature' => $signature,
        ])->assertOk()->assertJsonPath('data.order.status', 'paid');
        $this->assertSame(110, $this->balance($member));

        // The captured webhook credits the other existing order.
        $body = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
            'id' => 'pay_H1', 'order_id' => 'order_HOOK', 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured',
        ]]]], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/payments/razorpay/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_fraud_1',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, self::WEBHOOK_SECRET),
        ], $body)->assertOk();
        $this->assertSame(CoinPurchase::PAID, $webhookOrder->fresh()->status);
        $this->assertSame(220, $this->balance($member));

        // The pause is still in force, balances are untouched by it and the wallet still reads normally.
        $this->assertSame(1, PaymentRestriction::query()->active()->count());
        $this->actingAs($member)->getJson('/api/v1/wallet')->assertOk()->assertJsonPath('data.balance', 220);
    }

    public function test_an_admin_can_lift_a_restriction_only_with_the_permission_and_a_recent_mfa_check(): void
    {
        config(['admin.mfa.enforced' => true]);
        $this->configure(['order_burst' => ['enabled' => true, 'threshold' => 2, 'cooldown_minutes' => 30]]);
        $this->fakeOrders();
        $member = $this->orderingMember();
        $package = $this->package();
        $this->unpaid($member, CoinPurchase::CREATED);
        $this->unpaid($member, CoinPurchase::CREATED);
        $this->order($member, $package, 'lift-first-key-00001')->assertStatus(429);
        $restriction = PaymentRestriction::query()->sole();
        $url = "/admin/payments/monitoring/restrictions/{$restriction->id}/lift";
        $reason = 'Customer confirmed the burst was a payment app retry.';

        // Without payments.reconcile: forbidden.
        $viewer = $this->enrolledAdmin('viewer@example.test', ['payments.view']);
        $this->verifiedSession($viewer, 30);
        $this->post($url, ['reason' => $reason])->assertForbidden();
        $this->assertNull($restriction->fresh()->lifted_at);

        // With the permission but a stale MFA check: sent to confirm, nothing lifted.
        $finance = $this->enrolledAdmin('finance@example.test', ['payments.view', 'payments.reconcile']);
        $this->verifiedSession($finance, 11 * 60);
        $this->post($url, ['reason' => $reason])->assertRedirect()->assertRedirectContains('/admin/mfa/confirm');
        $this->assertNull($restriction->fresh()->lifted_at);

        // Recent MFA: a reason is required, then the restriction is lifted and audited.
        $this->verifiedSession($finance, 30);
        $this->post($url, ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertNull($restriction->fresh()->lifted_at);
        $this->post($url, ['reason' => $reason])->assertSessionHasNoErrors();
        $lifted = $restriction->fresh();
        $this->assertNotNull($lifted->lifted_at);
        $this->assertSame($finance->id, (int) $lifted->lifted_by_admin_id);
        $this->assertSame($reason, $lifted->lift_reason);
        $audit = AdminAuditLog::query()->where('action', 'payments.restriction_lift')->sole();
        $this->assertSame($finance->id, (int) $audit->admin_user_id);
        $this->assertSame((string) $restriction->id, $audit->subject_id);
        $this->assertSame($reason, $audit->reason);

        // The member can order again, and the same history does not bring the pause back.
        $this->order($member, $package, 'lift-after-key-000001')->assertCreated();
        $this->assertSame(1, PaymentRestriction::query()->count());

        // Lifting twice is a no-op error.
        $this->verifiedSession($finance, 30);
        $this->post($url, ['reason' => $reason])->assertSessionHas('error');
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'payments.restriction_lift')->count());
    }

    public function test_every_review_action_route_needs_a_recent_mfa_check(): void
    {
        config(['admin.mfa.enforced' => true]);
        $finance = $this->enrolledAdmin('stepup@example.test', ['payments.view', 'payments.reconcile']);
        $routes = [
            '/admin/payments/monitoring/alerts/999/acknowledge', '/admin/payments/monitoring/alerts/999/resolve',
            '/admin/payments/monitoring/restrictions/999/lift', '/admin/payments/monitoring/discrepancies/999/acknowledge',
            '/admin/payments/monitoring/discrepancies/999/resolve', '/admin/payments/monitoring/discrepancies/999/repair',
        ];
        foreach ($routes as $uri) {
            $this->verifiedSession($finance, 11 * 60);
            $this->json('POST', $uri)->assertStatus(423);
            $this->verifiedSession($finance, 30);
            $this->assertNotSame(423, $this->json('POST', $uri)->getStatusCode(), $uri);
        }
    }

    // ------------------------------------------------------------------ monitoring alerts

    public function test_abnormal_recharge_frequency_raises_an_alert_at_the_threshold_only(): void
    {
        $this->configure(['recharge_frequency_24h' => ['enabled' => true, 'threshold' => 3]]);
        $busy = $this->member('Busy', '+919111111111');
        $calm = $this->member('Calm', '+919222222222');
        foreach (range(1, 3) as $ignored) {
            $this->purchase($busy);
        }
        $this->purchase($calm);
        $this->purchase($calm);
        // An old credit does not count.
        $this->purchase($calm, ['paid_at' => now()->subDays(2)]);

        $this->artisan('payments:detect-anomalies')->assertSuccessful();

        $alert = PaymentAlert::query()->sole();
        $this->assertSame(PaymentAnomalyService::RULE_RECHARGE_FREQUENCY, $alert->rule);
        $this->assertSame($busy->id, (int) $alert->user_id);
        $this->assertSame(3, $alert->count);
        $this->assertSame('open', $alert->status);
    }

    public function test_spending_right_after_a_large_credit_raises_an_alert_but_not_when_slow_or_small(): void
    {
        $this->configure(['spend_after_large_credit' => ['enabled' => true, 'large_credit_coins' => 100, 'window_minutes' => 15, 'spend_percent' => 80]]);
        $fast = $this->member('Fast', '+919333333333');
        $slow = $this->member('Slow', '+919444444444');
        $small = $this->member('Small', '+919555555555');

        $this->purchase($fast); // 110 coins credited now
        $this->ledgerEntry($fast, 'coins', 'debit', 100, 'call_minute', '1', now()->addMinutes(5));
        $this->purchase($slow);
        $this->ledgerEntry($slow, 'coins', 'debit', 100, 'call_minute', '2', now()->addMinutes(40));
        $this->purchase($small, ['total_coins' => 50, 'coin_amount' => 50, 'bonus_coins' => 0]);
        $this->ledgerEntry($small, 'coins', 'debit', 50, 'call_minute', '3', now()->addMinutes(1));
        // A refund clawback is not spending.
        $clawback = $this->member('Clawback', '+919666666666');
        $this->purchase($clawback);
        $this->ledgerEntry($clawback, 'coins', 'debit', 110, 'coin_purchase_refund', '4', now()->addMinutes(1));
        // A referral reward reversal is a clawback too, not spending.
        $reversal = $this->member('Reversal', '+919666666667');
        $this->purchase($reversal);
        $this->ledgerEntry($reversal, 'coins', 'debit', 110, 'referral_reward_reversal', '5', now()->addMinutes(1));

        $this->artisan('payments:detect-anomalies')->assertSuccessful();

        $alert = PaymentAlert::query()->where('rule', PaymentAnomalyService::RULE_SPEND_AFTER_CREDIT)->sole();
        $this->assertSame($fast->id, (int) $alert->user_id);
        $this->assertSame(100, $alert->count);
        $this->assertSame(15, $alert->window_minutes);
    }

    public function test_repeated_refunds_or_disputes_in_ninety_days_raise_an_alert(): void
    {
        $this->configure(['refunds_disputes_90d' => ['enabled' => true, 'threshold' => 3]]);
        $repeat = $this->member('Repeat', '+919777777777');
        $once = $this->member('Once', '+919888888888');
        $this->refundRow($this->purchase($repeat, ['status' => CoinPurchase::PARTIALLY_REFUNDED, 'refunded_minor' => 500]), CoinPurchaseRefund::PROCESSED, now());
        $this->refundRow($this->purchase($repeat, ['status' => CoinPurchase::REFUNDED, 'refunded_minor' => 2000]), CoinPurchaseRefund::PROCESSED, now());
        $this->purchase($repeat, ['disputed_at' => now(), 'dispute_status' => 'open', 'dispute_id' => 'disp_1']);
        $this->refundRow($this->purchase($once, ['status' => CoinPurchase::REFUNDED, 'refunded_minor' => 2000]), CoinPurchaseRefund::PROCESSED, now());
        $this->purchase($once);

        $this->artisan('payments:detect-anomalies')->assertSuccessful();

        $alert = PaymentAlert::query()->where('rule', PaymentAnomalyService::RULE_REFUNDS_DISPUTES)->sole();
        $this->assertSame($repeat->id, (int) $alert->user_id);
        $this->assertSame(3, $alert->count);
        $this->assertSame(129600, $alert->window_minutes);
    }

    public function test_unusual_admin_adjustments_alert_with_the_acting_admin_for_volume_and_for_a_single_large_one(): void
    {
        $this->configure(['admin_adjustment_volume' => ['enabled' => true, 'threshold' => 3], 'admin_adjustment_large' => ['enabled' => true, 'threshold_units' => 500]]);
        $busyAdmin = AdminUser::query()->create(['name' => 'Busy Admin', 'email' => 'busy@example.test', 'password' => Hash::make('x-correct-horse-1')]);
        $quietAdmin = AdminUser::query()->create(['name' => 'Quiet Admin', 'email' => 'quiet@example.test', 'password' => Hash::make('x-correct-horse-1')]);
        $member = $this->member('Adjusted', '+919121212121');
        foreach (range(1, 3) as $index) {
            $this->adjustment($member, $busyAdmin, 10, 'vol-'.$index);
        }
        $this->adjustment($member, $quietAdmin, 600, 'big-1');
        $this->adjustment($member, $quietAdmin, 20, 'small-1');

        $this->artisan('payments:detect-anomalies')->assertSuccessful();

        $volume = PaymentAlert::query()->where('rule', PaymentAnomalyService::RULE_ADMIN_VOLUME)->sole();
        $this->assertSame($busyAdmin->id, (int) $volume->admin_user_id);
        $this->assertNull($volume->user_id);
        $this->assertSame(3, $volume->count);
        $large = PaymentAlert::query()->where('rule', PaymentAnomalyService::RULE_ADMIN_LARGE)->sole();
        $this->assertSame($quietAdmin->id, (int) $large->admin_user_id);
        $this->assertSame($member->id, (int) $large->user_id);
        $this->assertSame(600, $large->count);
    }

    public function test_a_rule_can_be_switched_off(): void
    {
        $this->configure([
            'recharge_frequency_24h' => ['enabled' => false, 'threshold' => 1], 'refunds_disputes_90d' => ['enabled' => false, 'threshold' => 1],
            'spend_after_large_credit' => ['enabled' => false], 'admin_adjustment_volume' => ['enabled' => false, 'threshold' => 1], 'admin_adjustment_large' => ['enabled' => false, 'threshold_units' => 1],
        ]);
        $member = $this->member('Off', '+919131313131');
        $this->purchase($member, ['status' => CoinPurchase::REFUNDED, 'refunded_minor' => 2000]);
        $admin = AdminUser::query()->create(['name' => 'Any Admin', 'email' => 'any@example.test', 'password' => Hash::make('x-correct-horse-1')]);
        $this->adjustment($member, $admin, 900, 'off-1');

        $this->artisan('payments:detect-anomalies')->assertSuccessful();

        $this->assertSame(0, PaymentAlert::query()->count());
    }

    public function test_acknowledging_and_resolving_an_alert_is_audited_and_a_resolved_alert_does_not_come_back_unless_it_gets_worse(): void
    {
        $this->configure(['recharge_frequency_24h' => ['enabled' => true, 'threshold' => 2]]);
        $member = $this->member('Alerted', '+919141414141');
        $this->purchase($member);
        $this->purchase($member);
        $this->artisan('payments:detect-anomalies')->assertSuccessful();
        $alert = PaymentAlert::query()->sole();
        $finance = $this->loginWithPermissions(['payments.view', 'payments.reconcile'], 'alerts@finance.example.test');

        $this->post("/admin/payments/monitoring/alerts/{$alert->id}/acknowledge")->assertSessionHas('success');
        $fresh = $alert->fresh();
        $this->assertSame('acknowledged', $fresh->status);
        $this->assertSame($finance->id, (int) $fresh->acknowledged_by_admin_id);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'payments.alert_acknowledge')->where('admin_user_id', $finance->id)->count());

        $this->post("/admin/payments/monitoring/alerts/{$alert->id}/resolve", ['note' => ''])->assertSessionHasErrors('note');
        $this->assertSame('acknowledged', $alert->fresh()->status);
        $this->post("/admin/payments/monitoring/alerts/{$alert->id}/resolve", ['note' => 'Two top-ups for a family account, verified by phone.'])->assertSessionHas('success');
        $resolved = $alert->fresh();
        $this->assertSame('resolved', $resolved->status);
        $this->assertSame($finance->id, (int) $resolved->resolved_by_admin_id);
        $this->assertNotNull($resolved->resolved_at);
        $this->assertSame('Two top-ups for a family account, verified by phone.', $resolved->resolution_note);
        $log = AdminAuditLog::query()->where('action', 'payments.alert_resolve')->sole();
        $this->assertSame($finance->id, (int) $log->admin_user_id);
        $this->assertSame('Two top-ups for a family account, verified by phone.', $log->reason);

        // Resolved alerts leave the monitor, and the same situation does not raise a new one.
        $this->artisan('payments:detect-anomalies')->assertSuccessful();
        $this->assertSame(1, PaymentAlert::query()->count());
        $this->get('/admin/payments/webhooks')->assertOk()->assertInertia(fn ($page) => $page->where('alerts', []));
        // Acting on it twice fails safely.
        $this->post("/admin/payments/monitoring/alerts/{$alert->id}/resolve", ['note' => 'Second try for the same alert.'])->assertSessionHas('error');
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'payments.alert_resolve')->count());
        // It gets worse: a new alert opens.
        $this->purchase($member);
        $this->artisan('payments:detect-anomalies')->assertSuccessful();
        $this->assertSame(2, PaymentAlert::query()->count());
        $this->assertSame('open', PaymentAlert::query()->latest('id')->first()->status);
    }

    public function test_the_monitor_page_lists_alerts_and_active_restrictions_for_admins_only_and_members_see_no_alert_detail(): void
    {
        $this->configure(['order_burst' => ['enabled' => true, 'threshold' => 2, 'cooldown_minutes' => 30]]);
        $member = $this->orderingMember();
        $package = $this->package();
        $this->unpaid($member, CoinPurchase::CREATED);
        $this->unpaid($member, CoinPurchase::CREATED);
        $paused = $this->order($member, $package, 'monitor-key-0000001')->assertStatus(429);
        $this->assertStringNotContainsString('order_burst', $paused->getContent());
        $this->assertStringNotContainsString('alert', strtolower($paused->getContent()));

        $this->loginWithPermissions(['payments.view', 'payments.reconcile'], 'monitor@finance.example.test');
        $this->get('/admin/payments/webhooks')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Payments/Webhooks')
            ->has('restrictions', 1)
            ->where('restrictions.0.userId', $member->id)->where('restrictions.0.rule', 'order_burst')
            ->has('alerts', 1)->where('alerts.0.status', 'open')->where('alerts.0.rule', 'orders_1h')
            ->where('can.review', true));
    }

    public function test_one_large_credit_raises_at_most_one_spend_alert_across_hourly_runs_and_a_resolved_one_stays_resolved(): void
    {
        $this->configure(['spend_after_large_credit' => ['enabled' => true, 'large_credit_coins' => 100, 'window_minutes' => 15, 'spend_percent' => 80]]);
        $member = $this->member('Fast', '+919323232323');
        $this->purchase($member);
        $this->ledgerEntry($member, 'coins', 'debit', 100, 'call_minute', '1', now()->addMinutes(5));

        $this->artisan('payments:detect-anomalies')->assertSuccessful();
        $alert = PaymentAlert::query()->where('rule', PaymentAnomalyService::RULE_SPEND_AFTER_CREDIT)->sole();
        $this->assertNotNull($alert->coin_purchase_id);

        // The credit is still inside the 24 hour scan an hour later (past the 15 minute rule window): still one alert.
        $this->travel(1)->hours();
        $this->artisan('payments:detect-anomalies')->assertSuccessful();
        $this->assertSame(1, PaymentAlert::query()->where('rule', PaymentAnomalyService::RULE_SPEND_AFTER_CREDIT)->count());

        // Resolved, it stays resolved for that credit on the following runs.
        $alert->forceFill(['status' => PaymentAlert::RESOLVED, 'resolved_at' => now(), 'resolution_note' => 'Checked with the member.'])->save();
        $this->travel(1)->hours();
        $this->artisan('payments:detect-anomalies')->assertSuccessful();
        $this->assertSame(1, PaymentAlert::query()->where('rule', PaymentAnomalyService::RULE_SPEND_AFTER_CREDIT)->count());
        $this->assertSame('resolved', $alert->fresh()->status);

        // A different credit is its own case.
        $this->purchase($member);
        $this->ledgerEntry($member, 'coins', 'debit', 100, 'call_minute', '2', now()->addMinutes(5));
        $this->artisan('payments:detect-anomalies')->assertSuccessful();
        $this->assertSame(2, PaymentAlert::query()->where('rule', PaymentAnomalyService::RULE_SPEND_AFTER_CREDIT)->count());
    }

    public function test_refunds_and_disputes_are_counted_by_when_they_happened_not_by_the_last_update_of_the_purchase(): void
    {
        $this->configure(['refunds_disputes_90d' => ['enabled' => true, 'threshold' => 3]]);
        $member = $this->member('Old refunds', '+919454545454');
        // Three refunded purchases whose refunds were processed long ago, but whose rows were touched just now (updated_at is fresh).
        foreach (range(1, 3) as $ignored) {
            $purchase = $this->purchase($member, ['status' => CoinPurchase::REFUNDED, 'refunded_minor' => 2000]);
            $this->refundRow($purchase, CoinPurchaseRefund::PROCESSED, now()->subDays(120));
        }
        $this->artisan('payments:detect-anomalies')->assertSuccessful();
        $this->assertSame(0, PaymentAlert::query()->where('rule', PaymentAnomalyService::RULE_REFUNDS_DISPUTES)->count());

        // A refund that was only requested is not a processed refund; an old dispute does not count either.
        $this->refundRow($this->purchase($member, ['status' => CoinPurchase::PARTIALLY_REFUNDED, 'refunded_minor' => 500]), CoinPurchaseRefund::REQUESTED, now());
        $this->purchase($member, ['disputed_at' => now()->subDays(100), 'dispute_status' => 'lost', 'dispute_id' => 'disp_old']);
        $this->artisan('payments:detect-anomalies')->assertSuccessful();
        $this->assertSame(0, PaymentAlert::query()->where('rule', PaymentAnomalyService::RULE_REFUNDS_DISPUTES)->count());

        // Recent processed refunds and a recent dispute do.
        $this->refundRow($this->purchase($member, ['status' => CoinPurchase::REFUNDED, 'refunded_minor' => 2000]), CoinPurchaseRefund::PROCESSED, now()->subDays(10));
        $this->refundRow($this->purchase($member, ['status' => CoinPurchase::REFUNDED, 'refunded_minor' => 2000]), CoinPurchaseRefund::PROCESSED, now()->subDays(5));
        $this->purchase($member, ['disputed_at' => now()->subDays(2), 'dispute_status' => 'open', 'dispute_id' => 'disp_new']);
        $this->artisan('payments:detect-anomalies')->assertSuccessful();
        $this->assertSame(3, PaymentAlert::query()->where('rule', PaymentAnomalyService::RULE_REFUNDS_DISPUTES)->sole()->count);
    }

    public function test_refunds_made_in_the_razorpay_dashboard_without_a_local_refund_row_are_counted(): void
    {
        $this->configure(['refunds_disputes_90d' => ['enabled' => true, 'threshold' => 3]]);
        $member = $this->member('Dashboard refunds', '+919323232323');
        $refunds = app(RefundSettlementService::class);

        // A Dashboard refund claws coins back (a ledger debit) and stamps the purchase; neither has a coin_purchase_refunds row.
        $withDebit = $this->purchase($member);
        $this->assertSame('refunded', $refunds->applyProcessedRefund($withDebit, 'rfnd_dash_1', 500));
        $this->assertNotNull($withDebit->fresh()->last_refund_at);
        $this->assertSame(0, CoinPurchaseRefund::query()->count());

        // Spent coins: the whole clawback is a shortfall, so there is no debit at all, only last_refund_at.
        WalletAccount::query()->where('user_id', $member->id)->update(['balance_units' => 0]);
        $shortfallOnly = $this->purchase($member);
        WalletAccount::query()->where('user_id', $member->id)->update(['balance_units' => 0]);
        $this->assertSame('refunded_with_shortfall', $refunds->applyProcessedRefund($shortfallOnly, 'rfnd_dash_2', 500));
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund')->where('reference_id', (string) $shortfallOnly->id)->count());
        $this->assertNotNull($shortfallOnly->fresh()->last_refund_at);

        // A refund applied before last_refund_at existed shows only as its clawback debit.
        $legacy = $this->purchase($member);
        $this->ledgerEntry($member, 'coins', 'debit', 10, 'coin_purchase_refund', (string) $legacy->id, now()->subDays(3));

        // A refund from long ago is outside the 90 day window by either measure.
        $old = $this->purchase($member);
        $old->forceFill(['last_refund_at' => now()->subDays(120)])->save();
        $this->ledgerEntry($member, 'coins', 'debit', 10, 'coin_purchase_refund', (string) $old->id, now()->subDays(120));

        $this->artisan('payments:detect-anomalies')->assertSuccessful();

        $alert = PaymentAlert::query()->where('rule', PaymentAnomalyService::RULE_REFUNDS_DISPUTES)->sole();
        $this->assertSame($member->id, (int) $alert->user_id);
        $this->assertSame(3, $alert->count, 'Dashboard refunds with a debit, with only a shortfall, and with only a legacy debit all count; the old one does not.');
    }

    public function test_pruning_removes_only_resolved_alerts_older_than_thirty_days_and_their_own_window(): void
    {
        $make = fn (string $status, int $daysOld, int $window, string $rule = 'orders_1h') => PaymentAlert::query()->create([
            'user_id' => null, 'rule' => $rule, 'count' => 1, 'window_minutes' => $window, 'status' => $status,
            'first_seen_at' => now()->subDays($daysOld), 'last_seen_at' => now()->subDays($daysOld),
        ]);
        $oldResolved = $make(PaymentAlert::RESOLVED, 40, 60);
        $longWindowResolved = $make(PaymentAlert::RESOLVED, 40, 129600, 'refunds_disputes_90d');
        $oldOpen = $make(PaymentAlert::OPEN, 200, 60);
        $oldAcknowledged = $make(PaymentAlert::ACKNOWLEDGED, 200, 60);
        $pinned = $make(PaymentAlert::OPEN, 45, 60, 'captured_after_expiry');
        $recentResolved = $make(PaymentAlert::RESOLVED, 5, 60);
        $ancientLongWindow = $make(PaymentAlert::RESOLVED, 100, 129600, 'refunds_disputes_90d');

        $this->artisan('payments:detect-anomalies')->assertSuccessful();

        $this->assertNull(PaymentAlert::query()->find($oldResolved->id), 'resolved and older than 30 days: pruned');
        $this->assertNull(PaymentAlert::query()->find($ancientLongWindow->id), 'resolved and older than its 90 day window: pruned');
        foreach ([$longWindowResolved, $oldOpen, $oldAcknowledged, $pinned, $recentResolved] as $kept) {
            $this->assertNotNull(PaymentAlert::query()->find($kept->id), 'kept: '.$kept->rule.' '.$kept->status);
        }
    }

    public function test_a_lifted_restriction_does_not_let_another_rule_fire_from_the_same_history(): void
    {
        $this->configure([
            'failed_payments' => ['enabled' => true, 'threshold' => 2, 'cooldown_minutes' => 30],
            'order_burst' => ['enabled' => true, 'threshold' => 2, 'cooldown_minutes' => 30],
        ]);
        $this->fakeOrders();
        $member = $this->orderingMember();
        $package = $this->package();
        $this->unpaid($member, CoinPurchase::FAILED);
        $this->unpaid($member, CoinPurchase::FAILED);

        // Both rules are at their threshold from the same two orders; the first one pauses the member.
        $this->order($member, $package, 'cross-rule-first-key-1')->assertStatus(429);
        $restriction = PaymentRestriction::query()->sole();
        $this->travel(2)->seconds();
        $admin = $this->loginWithPermissions(['payments.view', 'payments.reconcile'], 'crossrule@finance.example.test');
        $this->assertTrue(app(PaymentRestrictionService::class)->lift($restriction, $admin, 'Customer confirmed the payments were retries.'));

        // The other rule counts only what happens after the lift, so the same history does not pause the member again.
        $this->order($member, $package, 'cross-rule-second-key-')->assertCreated();
        $this->assertSame(1, PaymentRestriction::query()->count());
    }

    // ------------------------------------------------------------------ helpers

    /** A refund request row with an explicit creation time (the rules judge by it). */
    private function refundRow(CoinPurchase $purchase, string $status, Carbon $createdAt): void
    {
        static $sequence = 0;
        $sequence++;
        DB::table('coin_purchase_refunds')->insert([
            'coin_purchase_id' => $purchase->id, 'idempotency_key' => 'fixture-refund-'.$sequence, 'amount_minor' => 500, 'reason' => 'Fixture refund',
            'status' => $status, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
    }

    private function fakeOrders(): void
    {
        Http::fake(['api.razorpay.com/v1/orders' => static fn () => Http::response(['id' => 'order_'.bin2hex(random_bytes(6)), 'amount' => 2000, 'currency' => 'INR'])]);
    }

    private function orderingMember(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_verified' => true])->save();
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

    private function order(User $user, CoinPackage $package, string $key): TestResponse
    {
        // The per-minute order throttle is not under test here.
        $this->withoutMiddleware(ThrottleRequests::class);

        return $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => $key]);
    }

    private function badVerify(User $member, CoinPurchase $purchase, int $times): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        foreach (range(1, $times) as $attempt) {
            $this->actingAs($member)->postJson("/api/v1/wallet/orders/{$purchase->id}/verify", [
                'razorpay_order_id' => $purchase->provider_order_id, 'razorpay_payment_id' => 'pay_BAD', 'razorpay_signature' => str_repeat((string) ($attempt % 10), 64),
            ])->assertStatus(422);
        }
    }

    /** @param array<string, mixed> $extra */
    private function unpaid(User $user, string $status, array $extra = []): CoinPurchase
    {
        return $this->purchase($user, $extra + ['status' => $status, 'provider_payment_id' => null, 'paid_at' => null]);
    }

    private function adjustment(User $member, AdminUser $admin, int $units, string $key): WalletLedgerEntry
    {
        $wallet = WalletAccount::query()->firstOrCreate(['user_id' => $member->id, 'asset_type' => 'coins'], ['unit_code' => 'COIN', 'is_active' => true]);

        return WalletLedgerEntry::query()->forceCreate([
            'wallet_account_id' => $wallet->id, 'direction' => 'credit', 'units' => $units, 'balance_after' => 0, 'idempotency_key' => 'adj-'.$key,
            'reference_type' => 'admin_adjustment', 'reference_id' => $key, 'admin_user_id' => $admin->id, 'reason' => 'Test adjustment', 'created_at' => now(),
        ]);
    }

    private function balance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }

    /** @param list<string> $permissions */
    private function enrolledAdmin(string $email, array $permissions): AdminUser
    {
        $role = AdminRole::query()->create(['name' => 'Role '.$email, 'slug' => 'role-'.md5($email)]);
        $role->permissions()->sync(AdminPermission::query()->whereIn('slug', [...$permissions, 'dashboard.view'])->pluck('id'));
        $admin = AdminUser::query()->create(['name' => 'Test Administrator', 'email' => $email, 'password' => Hash::make('correct-horse-battery-1'), 'is_active' => true]);
        $admin->roles()->attach($role->id);
        $admin->forceFill(['two_factor_secret' => (new Google2FA)->generateSecretKey(32)])->save();
        app(AdminMfaService::class)->confirmEnrolment($admin);

        return $admin->fresh();
    }

    private function verifiedSession(AdminUser $admin, int $secondsAgo): void
    {
        $this->actingAsAdmin($admin->fresh())->withSession([
            AdminMfaService::SESSION_VERIFIED_AT => time() - $secondsAgo,
            AdminMfaService::SESSION_EPOCH => AdminMfaService::epochOf($admin->fresh()),
        ]);
    }
}
