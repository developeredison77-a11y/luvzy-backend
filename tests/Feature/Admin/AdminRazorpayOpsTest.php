<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\CoinPurchaseController;
use App\Jobs\ProcessRazorpayWebhookEvent;
use App\Models\AdminAuditLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\CoinPurchase;
use App\Models\PaymentWebhookEvent;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

/** Admin operations around Razorpay: CSV export, reconcile now, webhook monitor and replay. */
final class AdminRazorpayOpsTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'whsec_UNIQUE_MARKER_9f31c';

    private const KEY_SECRET = 'keysecret_UNIQUE_MARKER_77ab';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => self::KEY_SECRET, 'webhook_secret' => self::WEBHOOK_SECRET,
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

    public function test_seeder_grants_reconcile_permission_to_finance_roles_only(): void
    {
        $roles = fn (string $slug): array => AdminRole::query()->where('slug', $slug)->firstOrFail()->permissions()->pluck('slug')->all();
        $this->assertSame('finance', AdminPermission::query()->where('slug', 'payments.reconcile')->value('module'));
        $this->assertContains('payments.reconcile', $roles('super-admin'));
        $this->assertContains('payments.reconcile', $roles('finance-manager'));
        $this->assertNotContains('payments.reconcile', $roles('customer-support'));
        $this->assertNotContains('payments.reconcile', $roles('operations-admin'));
    }

    public function test_routes_are_gated_by_their_permissions(): void
    {
        $purchase = $this->purchase($this->member(), ['status' => CoinPurchase::PROCESSING, 'mode' => 'test']);
        $event = $this->event('evt_gate', failed: true);
        $this->loginWithPermissions(['payments.view']);
        Http::fake();
        Queue::fake();

        $this->post('/admin/payments/export', ['reason' => 'Monthly finance reconciliation'])->assertForbidden();
        $this->post('/admin/payments/'.$purchase->id.'/reconcile')->assertForbidden();
        $this->post('/admin/payments/webhooks/'.$event->id.'/replay')->assertForbidden();
        $this->get('/admin/payments/webhooks')->assertOk();
        Http::assertNothingSent();
        Queue::assertNothingPushed();

        $this->post('/admin/logout');
        $this->loginWithPermissions(['exports.create'], 'exportonly@finance.example.test');
        $this->get('/admin/payments/webhooks')->assertForbidden();
        $this->post('/admin/payments/export', ['reason' => 'Monthly finance reconciliation'])->assertForbidden();
    }

    public function test_viewer_without_ops_permissions_sees_no_ops_actions(): void
    {
        $this->loginWithPermissions(['payments.view']);

        $this->get('/admin/payments')->assertInertia(fn (Assert $page) => $page->where('can.export', false)->where('can.reconcile', false));
        $this->get('/admin/payments/webhooks')->assertInertia(fn (Assert $page) => $page->where('can.replay', false));
    }

    public function test_export_writes_a_neutralised_csv_and_an_audit_row(): void
    {
        $member = $this->member();
        $this->purchase($member, ['package_name' => '=HYPERLINK("http://evil.test")', 'provider_order_id' => '@order_x', 'mode' => 'test', 'platform' => 'website', 'dispute_status' => 'won']);
        $this->purchase($member, ['package_name' => "\tTabbed", 'provider_payment_id' => '-pay_x', 'mode' => 'live', 'platform' => 'android']);
        $admin = $this->loginAs('super-admin');

        $response = $this->post('/admin/payments/export', ['reason' => 'Monthly finance reconciliation', 'mode' => 'test']);

        $response->assertOk();
        $csv = $response->streamedContent();
        $lines = preg_split('/\r\n/', trim($csv));
        $this->assertSame('id,created_at,paid_at,status,mode,platform,user_id,package_name,total_coins,amount_minor,currency,refunded_minor,provider_order_id,provider_payment_id,dispute_status', $lines[0]);
        $this->assertCount(2, $lines);
        $this->assertStringContainsString("'=HYPERLINK", $lines[1]);
        $this->assertStringContainsString("'@order_x", $lines[1]);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
        $this->assertStringNotContainsString('Tabbed', $csv);

        $audit = AdminAuditLog::query()->where('action', 'payments.export')->sole();
        $this->assertSame($admin->id, $audit->admin_user_id);
        $this->assertSame(1, $audit->after_values['row_count']);
        $this->assertSame('Monthly finance reconciliation', $audit->reason);

        $all = $this->post('/admin/payments/export', ['reason' => 'Second export of everything'])->streamedContent();
        $this->assertStringContainsString("'\tTabbed", $all);
        $this->assertStringContainsString("'-pay_x", $all);
    }

    public function test_export_requires_a_reason(): void
    {
        $this->loginAs('super-admin');

        $this->post('/admin/payments/export', [])->assertSessionHasErrors('reason');
        $this->post('/admin/payments/export', ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'payments.export')->count());
    }

    public function test_export_over_the_row_cap_is_refused_without_an_audit_row(): void
    {
        $member = $this->member();
        $total = CoinPurchaseController::EXPORT_ROW_CAP + 1;
        for ($start = 0; $start < $total; $start += 500) {
            $chunk = [];
            for ($i = $start; $i < min($start + 500, $total); $i++) {
                $chunk[] = [
                    'user_id' => $member->id, 'package_name' => 'Bulk', 'package_code' => 'BULK', 'coin_amount' => 1, 'bonus_coins' => 0, 'total_coins' => 1,
                    'amount_minor' => 100, 'currency' => 'INR', 'idempotency_key' => 'bulk-'.$i, 'provider' => 'razorpay', 'status' => 'created',
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
            DB::table('coin_purchases')->insert($chunk);
        }
        $this->loginAs('super-admin');

        $this->post('/admin/payments/export', ['reason' => 'Monthly finance reconciliation'])->assertStatus(413);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'payments.export')->count());
    }

    public function test_index_filters_by_mode_platform_and_expired_status(): void
    {
        $member = $this->member();
        $web = $this->purchase($member, ['mode' => 'test', 'platform' => 'website']);
        $android = $this->purchase($member, ['mode' => 'live', 'platform' => 'android']);
        $expired = $this->purchase($member, ['status' => CoinPurchase::EXPIRED, 'paid_at' => null, 'provider_payment_id' => null, 'mode' => 'test', 'platform' => 'ios']);
        $this->loginAs('finance-manager');

        $ids = fn (string $query): array => collect($this->get('/admin/payments?'.$query)->assertOk()->viewData('page')['props']['purchases']['data'])->pluck('id')->all();
        $this->assertSame([$android->id], $ids('mode=live'));
        $this->assertEqualsCanonicalizing([$web->id, $expired->id], $ids('mode=test'));
        $this->assertSame([$android->id], $ids('platform=android'));
        $this->assertSame([$expired->id], $ids('status=expired'));
        $this->get('/admin/payments?mode=sandbox')->assertSessionHasErrors('mode');
        $this->get('/admin/payments?platform=web')->assertSessionHasErrors('platform');
    }

    public function test_detail_shows_ops_fields_and_webhook_events_without_payloads(): void
    {
        $purchase = $this->purchase($this->member(), [
            'mode' => 'test', 'platform' => 'android', 'play_report_status' => 'pending', 'reconcile_attempts' => 2, 'reconciled_at' => now(),
            'dispute_status' => 'under_review', 'dispute_id' => 'disp_1', 'disputed_at' => now(),
        ]);
        $this->event('evt_detail', purchase: $purchase, processed: true, attempts: 1, payload: ['payment' => ['id' => $purchase->provider_payment_id, 'error_description' => 'LEAKY_PAYLOAD_TEXT']]);
        $this->loginAs('finance-manager');

        $response = $this->get('/admin/payments/'.$purchase->id);

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('purchase.mode', 'test')
            ->where('purchase.platform', 'android')
            ->where('purchase.playReportStatus', 'pending')
            ->where('purchase.reconcileAttempts', 2)
            ->where('purchase.disputeLabel', 'Under review')
            ->has('webhookEvents', 1)
            ->where('webhookEvents.0.state', 'processed')
            ->where('webhookEvents.0.attempts', 1)
            ->where('can.reconcile', true)
            ->where('can.reconcileAvailable', true));
        $this->assertStringNotContainsString('LEAKY_PAYLOAD_TEXT', $response->getContent());
    }

    public function test_reconcile_now_asks_razorpay_and_audits_the_status_change(): void
    {
        $member = $this->member();
        $purchase = $this->purchase($member, ['status' => CoinPurchase::PROCESSING, 'mode' => 'test', 'provider_payment_id' => null, 'paid_at' => null, 'provider_order_id' => 'order_RECON']);
        $admin = $this->loginAs('finance-manager');
        Http::fake([
            '*/orders/order_RECON/payments' => Http::response(['entity' => 'collection', 'count' => 1, 'items' => [
                ['id' => 'pay_RECON', 'order_id' => 'order_RECON', 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured'],
            ]]),
            // The credited purchase's refunds are swept too (none here).
            '*/payments/pay_RECON/refunds*' => Http::response(['entity' => 'collection', 'count' => 0, 'items' => []]),
        ]);

        $this->post('/admin/payments/'.$purchase->id.'/reconcile')->assertRedirect()->assertSessionHas('success');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/orders/order_RECON/payments'));
        $this->assertSame(CoinPurchase::PAID, $purchase->fresh()->status);
        $audit = AdminAuditLog::query()->where('action', 'payments.reconcile')->sole();
        $this->assertSame($admin->id, $audit->admin_user_id);
        $this->assertSame('processing', $audit->before_values['status']);
        $this->assertSame('paid', $audit->after_values['status']);
        $this->assertSame('credited', $audit->after_values['outcome']);
    }

    public function test_reconcile_now_is_refused_when_unconfigured_or_in_another_mode(): void
    {
        $purchase = $this->purchase($this->member(), ['status' => CoinPurchase::PROCESSING, 'mode' => 'live', 'paid_at' => null, 'provider_payment_id' => null]);
        $this->loginAs('finance-manager');
        Http::fake();

        $this->post('/admin/payments/'.$purchase->id.'/reconcile')->assertRedirect()->assertSessionHas('error');

        config(['services.razorpay.key_id' => '']);
        $test = $this->purchase($this->member('Other', '+919000000001'), ['status' => CoinPurchase::PROCESSING, 'mode' => 'test', 'paid_at' => null, 'provider_payment_id' => null]);
        $this->post('/admin/payments/'.$test->id.'/reconcile')->assertRedirect()->assertSessionHas('error');

        Http::assertNothingSent();
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'payments.reconcile')->count());
        $this->assertSame(CoinPurchase::PROCESSING, $purchase->fresh()->status);
    }

    public function test_replay_requeues_a_failed_event_and_audits(): void
    {
        $event = $this->event('evt_failed', failed: true, attempts: 12);
        $admin = $this->loginAs('finance-manager');
        Queue::fake();

        $this->post('/admin/payments/webhooks/'.$event->id.'/replay')->assertRedirect()->assertSessionHas('success');

        Queue::assertPushed(ProcessRazorpayWebhookEvent::class, fn (ProcessRazorpayWebhookEvent $job): bool => $job->eventId === $event->id);
        $this->assertNull($event->fresh()->failed_at);
        $audit = AdminAuditLog::query()->where('action', 'payments.webhook_replay')->sole();
        $this->assertSame($admin->id, $audit->admin_user_id);
        $this->assertSame((string) $event->id, $audit->subject_id);
        $this->assertSame('failed', $audit->before_values['state']);
    }

    public function test_replay_of_a_mode_mismatch_event_is_allowed_but_refused_while_razorpay_is_not_configured(): void
    {
        $event = $this->event('evt_mismatch', result: 'mode_mismatch');
        $this->loginAs('finance-manager');
        Queue::fake();

        config(['services.razorpay.key_id' => '']);
        $this->post('/admin/payments/webhooks/'.$event->id.'/replay')->assertRedirect()->assertSessionHas('error');
        Queue::assertNothingPushed();

        config(['services.razorpay.key_id' => 'rzp_test_publicid']);
        $this->post('/admin/payments/webhooks/'.$event->id.'/replay')->assertRedirect()->assertSessionHas('success');
        Queue::assertPushed(ProcessRazorpayWebhookEvent::class, 1);
    }

    public function test_replay_is_refused_for_a_processed_event(): void
    {
        $event = $this->event('evt_done', processed: true);
        $this->loginAs('finance-manager');
        Queue::fake();

        $this->post('/admin/payments/webhooks/'.$event->id.'/replay')->assertRedirect()->assertSessionHas('error');

        Queue::assertNothingPushed();
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'payments.webhook_replay')->count());
        $this->assertNotNull($event->fresh()->processed_at);
    }

    public function test_webhook_monitor_filters_cards_and_never_exposes_secrets(): void
    {
        // Pin the clock to midday so the back-dated fixtures never cross midnight and match the "yesterday" filter.
        $this->travelTo(now()->setTime(12, 0));
        $purchase = $this->purchase($this->member(), ['status' => CoinPurchase::PROCESSING, 'mode' => 'test', 'paid_at' => null, 'provider_payment_id' => null]);
        $purchase->forceFill(['created_at' => now()->subHour()])->saveQuietly();
        $this->purchase($this->member('Live', '+919000000002'), ['status' => CoinPurchase::PROCESSING, 'mode' => 'live', 'paid_at' => null, 'provider_payment_id' => null])
            ->forceFill(['created_at' => now()->subHour()])->saveQuietly();
        $this->purchase($this->member('Exp', '+919000000003'), ['status' => CoinPurchase::EXPIRED, 'paid_at' => null, 'provider_payment_id' => null]);
        $done = $this->event('evt_done', processed: true, orderId: 'order_DONE', type: 'payment.captured');
        $failed = $this->event('evt_fail', failed: true, attempts: 12, paymentId: 'pay_FAIL', type: 'payment.failed', error: str_repeat('E', 300));
        $deferred = $this->event('evt_defer', result: 'deferred_not_credited', refundId: 'rfnd_DEFER', type: 'refund.processed');
        $stale = $this->event('evt_stale', type: 'order.paid');
        $stale->forceFill(['created_at' => now()->subMinutes(20)])->saveQuietly();
        $this->loginAs('finance-manager');

        $response = $this->get('/admin/payments/webhooks');

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Payments/Webhooks')
            ->has('events.data', 4)
            ->where('monitoring.pendingOverFiveMinutes', 1)
            ->where('monitoring.failedEvents', 1)
            ->where('monitoring.stuckProcessing', 1)
            ->where('monitoring.expiredLast24h', 1)
            ->whereNot('monitoring.lastWebhookAt', null)
            ->where('configuration.enabled', true)
            ->where('configuration.configured', true)
            ->where('configuration.webhookSecretConfigured', true)
            ->where('configuration.platforms.0.accepting', true)
            ->where('configuration.platforms.1.reason', 'platform_disabled')
            ->where('can.replay', true));
        $content = $response->getContent();
        $this->assertStringNotContainsString(self::WEBHOOK_SECRET, $content);
        $this->assertStringNotContainsString(self::KEY_SECRET, $content);
        $this->assertStringNotContainsString(str_repeat('E', 200), $content);

        $ids = fn (string $query): array => collect($this->get('/admin/payments/webhooks?'.$query)->assertOk()->viewData('page')['props']['events']['data'])->pluck('id')->all();
        $this->assertSame([$failed->id], $ids('state=failed'));
        $this->assertSame([$deferred->id], $ids('state=deferred'));
        $this->assertSame([$stale->id], $ids('state=pending'));
        $this->assertSame([$done->id], $ids('state=processed'));
        $this->assertSame([$done->id], $ids('type=payment.captured'));
        $this->assertSame([$done->id], $ids('search=order_DONE'));
        $this->assertSame([$failed->id], $ids('search=pay_FAIL'));
        $this->assertSame([$deferred->id], $ids('search=rfnd_DEFER'));
        $this->assertSame([$stale->id], $ids('search=evt_stale'));
        $this->assertSame([$stale->id], $ids('to='.now()->subDays(0)->toDateString().'&state=pending'));
        $this->assertSame([], $ids('from='.now()->subDay()->toDateString().'&to='.now()->subDay()->toDateString()));
        $this->get('/admin/payments/webhooks?state=bogus')->assertSessionHasErrors('state');
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function event(
        string $eventId,
        bool $failed = false,
        bool $processed = false,
        int $attempts = 0,
        ?string $result = null,
        ?string $orderId = null,
        ?string $paymentId = null,
        ?string $refundId = null,
        string $type = 'payment.captured',
        ?string $error = null,
        ?CoinPurchase $purchase = null,
        ?array $payload = null,
    ): PaymentWebhookEvent {
        $event = PaymentWebhookEvent::query()->create([
            'provider' => 'razorpay', 'event_id' => $eventId, 'event_type' => $type, 'payload' => $payload ?? ['payment' => ['id' => $paymentId]],
            'coin_purchase_id' => $purchase?->id, 'order_id' => $orderId ?? $purchase?->provider_order_id, 'payment_id' => $paymentId ?? $purchase?->provider_payment_id, 'refund_id' => $refundId,
        ]);
        $event->forceFill([
            'attempts' => $attempts, 'result' => $result ?? ($processed ? 'credited' : null), 'last_error' => $error,
            'processed_at' => $processed ? now() : null, 'failed_at' => $failed ? now() : null,
        ])->save();

        return $event;
    }
}
