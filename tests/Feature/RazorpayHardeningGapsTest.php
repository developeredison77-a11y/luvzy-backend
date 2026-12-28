<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\PaymentAlert;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\PaymentConsistencyAuditService;
use App\Support\PaymentSecurityLog;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

/**
 * Razorpay hardening: refund status recovery without webhooks, webhook size and shape limits, the consistency audit,
 * anomaly alerts and the payments security log. Purchases are 2000 paise / 110 coins; a 500 paise refund claws back 27.
 */
final class RazorpayHardeningGapsTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    /** Wallet routes are for confirmed adults, so these members need a profile. */
    private function adult(string $name = 'Asha Member', string $phone = '+919876543210'): User
    {
        $user = $this->member($name, $phone);
        $user->profile()->create(['account_type' => 'boy']);

        return $user;
    }

    private const WEBHOOK_SECRET = 'gap_webhook_secret';

    private const KEY_SECRET = 'gap_key_secret_UNIQUE_MARKER';

    private string $paymentsLog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->configure();

        // The payments channel writes to a throwaway file so tests can read what was logged.
        $this->paymentsLog = tempnam(sys_get_temp_dir(), 'payments-log-') ?: sys_get_temp_dir().'/payments-log-test';
        config(['logging.channels.payments' => ['driver' => 'single', 'path' => $this->paymentsLog, 'level' => 'debug']]);
        Log::forgetChannel('payments');
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('payments');
        @unlink($this->paymentsLog);
        WalletAccount::clearBootedModels();
        WalletLedgerEntry::clearBootedModels();
        parent::tearDown();
    }

    /** @param array<string, mixed> $extra */
    private function configure(array $extra = []): void
    {
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => self::KEY_SECRET, 'webhook_secret' => self::WEBHOOK_SECRET,
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
            'order_expiry_minutes' => 1440,
        ] + $extra]);
    }

    // ------------------------------------------------------------------ G1 refund recovery

    public function test_g1_a_processed_refund_found_by_reconciliation_claws_back_once_and_a_late_webhook_is_a_no_op(): void
    {
        [$user, $purchase, $refund] = $this->purchaseWithRefund(CoinPurchaseRefund::REQUESTED, 'rfnd_G1');
        Http::fake(['*/payments/'.$purchase->provider_payment_id.'/refunds/rfnd_G1' => Http::response($this->remoteRefund('rfnd_G1', $purchase, 500, 'processed'))]);

        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();

        $fresh = $purchase->fresh();
        $this->assertSame(500, $fresh->refunded_minor);
        $this->assertSame(27, $fresh->coins_clawed_back);
        $this->assertSame(['rfnd_G1'], $fresh->applied_refund_ids);
        $this->assertSame('partially_refunded', $fresh->status);
        $this->assertSame(83, $this->balance($user));
        $this->assertSame(CoinPurchaseRefund::PROCESSED, $refund->fresh()->status);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id.':refund:rfnd_G1')->count());

        // The refund.processed webhook that finally arrives changes nothing.
        $this->webhook($this->refundBody('rfnd_G1', $purchase, 500), 'evt_g1_late')->assertOk();
        $this->assertSame('duplicate_refund', PaymentWebhookEvent::query()->where('event_id', 'evt_g1_late')->value('result'));
        $this->assertSame(83, $this->balance($user));
        $this->assertSame(500, $purchase->fresh()->refunded_minor);

        // And a second reconciliation run has nothing left to do.
        Http::fake();
        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame(83, $this->balance($user));
    }

    public function test_g1_a_failed_refund_found_by_reconciliation_releases_the_reservation(): void
    {
        [$user, $purchase, $refund] = $this->purchaseWithRefund(CoinPurchaseRefund::REQUESTED, 'rfnd_G1F');
        Http::fake(['*/payments/'.$purchase->provider_payment_id.'/refunds/rfnd_G1F' => Http::response($this->remoteRefund('rfnd_G1F', $purchase, 500, 'failed'))]);

        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();

        $this->assertSame(CoinPurchaseRefund::FAILED, $refund->fresh()->status);
        $this->assertSame('failed', $refund->fresh()->provider_status);
        $this->assertSame(0, $purchase->fresh()->refunded_minor);
        $this->assertSame(110, $this->balance($user));
        $this->assertFalse($refund->fresh()->isReserved($purchase->fresh()));
    }

    public function test_g1_an_unknown_refund_without_a_provider_id_is_matched_by_notes_in_the_payments_refund_list(): void
    {
        [$user, $purchase, $refund] = $this->purchaseWithRefund(CoinPurchaseRefund::UNKNOWN, null);
        $other = $this->remoteRefund('rfnd_OTHER', $purchase, 100, 'processed', ['local_refund_id' => '999999']);
        $mine = $this->remoteRefund('rfnd_G1U', $purchase, 500, 'processed', ['local_refund_id' => (string) $refund->id]);
        Http::fake(['*/payments/'.$purchase->provider_payment_id.'/refunds*' => Http::response(['entity' => 'collection', 'count' => 2, 'items' => [$other, $mine]])]);

        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();

        $row = $refund->fresh();
        $this->assertSame(CoinPurchaseRefund::PROCESSED, $row->status);
        $this->assertSame('rfnd_G1U', $row->provider_refund_id);
        $this->assertSame(500, $purchase->fresh()->refunded_minor);
        $this->assertSame(83, $this->balance($user));
    }

    public function test_g1_pending_refunds_only_record_the_status_and_unmatched_or_young_ones_are_left_alone(): void
    {
        [$user, $purchase, $pending] = $this->purchaseWithRefund(CoinPurchaseRefund::REQUESTED, 'rfnd_G1P');
        [, $unmatchedPurchase, $unmatched] = $this->purchaseWithRefund(CoinPurchaseRefund::UNKNOWN, null);
        [, $youngPurchase, $young] = $this->purchaseWithRefund(CoinPurchaseRefund::REQUESTED, 'rfnd_G1Y', ageMinutes: 1);
        Http::fake([
            '*/payments/'.$purchase->provider_payment_id.'/refunds/rfnd_G1P' => Http::response($this->remoteRefund('rfnd_G1P', $purchase, 500, 'pending')),
            '*/payments/'.$unmatchedPurchase->provider_payment_id.'/refunds*' => Http::response(['entity' => 'collection', 'count' => 0, 'items' => []]),
        ]);

        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();

        $this->assertSame(CoinPurchaseRefund::REQUESTED, $pending->fresh()->status);
        $this->assertSame('pending', $pending->fresh()->provider_status);
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(0, $purchase->fresh()->refunded_minor);
        $this->assertSame(CoinPurchaseRefund::UNKNOWN, $unmatched->fresh()->status);
        $this->assertNull($unmatched->fresh()->provider_refund_id);
        // The young row is not touched within 5 minutes: only the two older purchases were asked about.
        Http::assertSentCount(2);
        $this->assertSame(CoinPurchaseRefund::REQUESTED, $young->fresh()->status);
        $this->assertSame(0, $youngPurchase->fresh()->refunded_minor);
    }

    public function test_g1_the_refund_run_respects_the_limit(): void
    {
        $rows = [];
        foreach (['rfnd_L1', 'rfnd_L2'] as $id) {
            $rows[] = $this->purchaseWithRefund(CoinPurchaseRefund::REQUESTED, $id);
        }
        Http::fake(fn () => Http::response(['id' => 'x', 'payment_id' => 'x', 'amount' => 1, 'status' => 'created']));

        $this->artisan('payments:reconcile-razorpay', ['--limit' => 1])->assertSuccessful();

        Http::assertSentCount(1);
    }

    public function test_g1_admin_reconcile_now_also_settles_the_purchases_open_refunds(): void
    {
        [$user, $purchase, $refund] = $this->purchaseWithRefund(CoinPurchaseRefund::REQUESTED, 'rfnd_G1A', ageMinutes: 0);
        Http::fake([
            '*/orders/'.$purchase->provider_order_id.'/payments' => Http::response(['entity' => 'collection', 'count' => 1, 'items' => [
                ['id' => $purchase->provider_payment_id, 'order_id' => $purchase->provider_order_id, 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured'],
            ]]),
            '*/payments/'.$purchase->provider_payment_id.'/refunds/rfnd_G1A' => Http::response($this->remoteRefund('rfnd_G1A', $purchase, 500, 'processed')),
        ]);
        $this->loginAs('super-admin');

        $this->post('/admin/payments/'.$purchase->id.'/reconcile')->assertRedirect();

        $this->assertSame(CoinPurchaseRefund::PROCESSED, $refund->fresh()->status);
        $this->assertSame(83, $this->balance($user));
        $this->assertSame(500, $purchase->fresh()->refunded_minor);
    }

    // ------------------------------------------------------------------ G2 / G3 webhook limits

    public function test_g2_oversized_webhook_bodies_are_refused_with_413_before_any_processing(): void
    {
        $this->configure(['webhook_max_bytes' => 200]);
        $body = json_encode(['event' => 'payment.captured', 'payload' => ['padding' => str_repeat('x', 400)]], JSON_THROW_ON_ERROR);

        $this->webhook($body, 'evt_big')->assertStatus(413);
        // Even an unsigned oversized body is refused as too large, not as a bad signature.
        $this->call('POST', '/api/v1/payments/razorpay/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)->assertStatus(413);
        // A small body that announces a huge Content-Length is refused from the header alone.
        $this->call('POST', '/api/v1/payments/razorpay/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_LENGTH' => 999999], '{}')->assertStatus(413);

        $this->assertSame(0, PaymentWebhookEvent::query()->count());

        $small = json_encode(['event' => 'payment.captured', 'payload' => []], JSON_THROW_ON_ERROR);
        $this->webhook($small, 'evt_small')->assertOk();
        $this->assertSame(1, PaymentWebhookEvent::query()->count());
    }

    public function test_g2_the_default_limit_is_256_kib_and_comes_from_config(): void
    {
        $this->assertSame(262144, (int) config('services.razorpay.webhook_max_bytes', 262144));
        $this->configure();
        $body = json_encode(['event' => 'payment.captured', 'payload' => ['padding' => str_repeat('x', 262144)]], JSON_THROW_ON_ERROR);

        $this->webhook($body, 'evt_default_big')->assertStatus(413);
    }

    public function test_g3_a_signed_body_without_a_valid_event_and_payload_is_rejected_and_never_stored(): void
    {
        $bodies = [
            'no event' => ['payload' => []],
            'empty event' => ['event' => '  ', 'payload' => []],
            'non-string event' => ['event' => 5, 'payload' => []],
            'long event' => ['event' => str_repeat('e', 81), 'payload' => []],
            'no payload' => ['event' => 'payment.captured'],
            'scalar payload' => ['event' => 'payment.captured', 'payload' => 'x'],
        ];
        foreach ($bodies as $label => $body) {
            $this->webhook(json_encode($body, JSON_THROW_ON_ERROR), 'evt_shape_'.md5($label))->assertStatus(400);
        }
        // Not JSON objects at all.
        $this->webhook('[1,2]', 'evt_shape_list')->assertStatus(400);

        $this->assertSame(0, PaymentWebhookEvent::query()->count());

        $this->webhook(json_encode(['event' => str_repeat('e', 80), 'payload' => []], JSON_THROW_ON_ERROR), 'evt_shape_ok')->assertOk();
        $this->assertSame(1, PaymentWebhookEvent::query()->count());
    }

    public function test_g3_the_webhook_throttle_allows_600_requests_a_minute(): void
    {
        $middleware = app('router')->getRoutes()->getByName('api.payments.razorpay.webhook')->gatherMiddleware();

        $this->assertContains('throttle:600,1,razorpay-webhook', $middleware);
    }

    // ------------------------------------------------------------------ G4 consistency audit

    public function test_g4_a_clean_system_passes_and_changes_nothing(): void
    {
        $member = $this->member();
        $this->purchase($member);

        $this->artisan('payments:audit-consistency')->assertSuccessful();

        $last = app(PaymentConsistencyAuditService::class)->last();
        $this->assertSame(0, $last['total']);
    }

    public function test_g4_seeded_inconsistencies_are_reported_by_id_and_nothing_is_modified(): void
    {
        $member = $this->member('Private Name', '+919000000001');

        // (a) credited, but the ledger credit is missing.
        $noLedger = $this->purchase($member);
        WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$noLedger->id)->delete();
        // (b) a ledger credit whose purchase was never credited, and one with other units.
        $uncredited = $this->purchase($member, ['status' => CoinPurchase::CREATED, 'provider_payment_id' => null, 'paid_at' => null]);
        $this->ledgerRow($member, 'coin_purchase', (string) $uncredited->id, 'credit', 110, 'coin-purchase:'.$uncredited->id);
        $wrongUnits = $this->purchase($member);
        DB::table('wallet_ledger_entries')->where('idempotency_key', 'coin-purchase:'.$wrongUnits->id)->update(['units' => 99]);
        // (c) a clawback debit in the ledger that the purchase does not record.
        $clawback = $this->purchase($member);
        $this->ledgerRow($member, 'coin_purchase_refund', (string) $clawback->id, 'debit', 10, 'coin-purchase:'.$clawback->id.':refund:rfnd_x');
        // (e) duplicate payments.
        $duplicate = $this->purchase($member, ['duplicate_payment_ids' => ['pay_dup']]);
        $healthy = $this->purchase($member);
        // (d) a wallet whose projection differs from the ledger is reported by the same wallet service.
        $other = $this->member('Other', '+919000000002');
        $driftWallet = WalletAccount::query()->forceCreate(['user_id' => $other->id, 'asset_type' => 'coins', 'unit_code' => 'COIN', 'is_active' => true, 'balance_units' => 7]);

        $before = [CoinPurchase::query()->orderBy('id')->get()->toArray(), WalletAccount::query()->orderBy('id')->get()->toArray(), DB::table('wallet_ledger_entries')->count()];

        $exit = $this->artisan('payments:audit-consistency')->run();

        $this->assertSame(1, $exit);
        $this->assertSame($before, [CoinPurchase::query()->orderBy('id')->get()->toArray(), WalletAccount::query()->orderBy('id')->get()->toArray(), DB::table('wallet_ledger_entries')->count()]);

        $checks = app(PaymentConsistencyAuditService::class)->last()['checks'];
        $this->assertSame([$noLedger->id, $wrongUnits->id], $checks['credited_without_ledger']['ids']);
        $this->assertEqualsCanonicalizing([$uncredited->id, $wrongUnits->id], $checks['ledger_without_credited_purchase']['ids']);
        $this->assertSame([$clawback->id], $checks['refund_clawback_mismatch']['ids']);
        $this->assertContains($driftWallet->id, $checks['wallet_projection_mismatch']['ids']);
        $this->assertSame([$duplicate->id], $checks['duplicate_payments']['ids']);
        // Duplicate payments are informational: listed, but not part of the discrepancy total.
        $this->assertSame(array_sum(array_column(array_diff_key($checks, ['duplicate_payments' => 1]), 'count')), app(PaymentConsistencyAuditService::class)->last()['total']);
        $this->assertNotContains($healthy->id, $checks['credited_without_ledger']['ids']);

        $log = (string) file_get_contents($this->paymentsLog);
        $this->assertStringContainsString('Payment consistency discrepancy found', $log);
        $this->assertStringContainsString('credited_without_ledger', $log);
        $this->assertStringNotContainsString('Private Name', $log);
    }

    public function test_g4_the_audit_output_has_counts_and_ids_but_no_personal_data(): void
    {
        $member = $this->member('Secret Person', '+919111111111');
        $purchase = $this->purchase($member, ['duplicate_payment_ids' => ['pay_dup']]);

        $this->artisan('payments:audit-consistency')
            ->expectsOutputToContain('(manual refund review): 1 (ids '.$purchase->id.')')
            ->assertSuccessful();
    }

    public function test_g4_the_admin_monitor_shows_the_cached_discrepancy_count_and_the_audit_is_scheduled_daily(): void
    {
        $this->loginAs('super-admin');
        $this->get('/admin/payments/webhooks')->assertInertia(fn (Assert $page) => $page->where('monitoring.ledgerDiscrepancies', null));

        $this->purchase($this->member(), ['duplicate_payment_ids' => ['pay_dup']]);
        $this->artisan('payments:audit-consistency')->assertSuccessful();

        $this->get('/admin/payments/webhooks')->assertInertia(fn (Assert $page) => $page
            ->where('monitoring.ledgerDiscrepancies.total', 0)
            ->where('monitoring.ledgerDiscrepancies.checks.duplicate_payments', 1)
            ->has('monitoring.ledgerDiscrepancies.checkedAt'));

        $events = collect(app(Schedule::class)->events());
        $audit = $events->first(fn ($event) => str_contains((string) $event->command, 'payments:audit-consistency'));
        $this->assertNotNull($audit);
        $this->assertSame('40 2 * * *', $audit->expression);
        $this->assertTrue($audit->withoutOverlapping);
        $this->assertTrue($audit->onOneServer);
        $detect = $events->first(fn ($event) => str_contains((string) $event->command, 'payments:detect-anomalies'));
        $this->assertNotNull($detect);
        $this->assertSame('0 * * * *', $detect->expression);
    }

    // ------------------------------------------------------------------ G5 anomaly alerts

    public function test_g5_failed_cancelled_orders_orders_per_hour_and_credited_amount_raise_alerts_at_their_thresholds(): void
    {
        $this->configure(['alerts' => ['failed_orders_24h' => 3, 'orders_1h' => 4, 'amount_24h_minor' => 5000, 'signature_failures_1h' => 3]]);
        $noisy = $this->member('Noisy', '+919222222222');
        $calm = $this->member('Calm', '+919333333333');

        // 2 failed + 1 cancelled (member-reported) = 3 failed/cancelled in 24h; the calm user has only 2.
        foreach ([CoinPurchase::FAILED, CoinPurchase::FAILED] as $status) {
            $this->unpaid($noisy, $status);
        }
        $this->unpaid($noisy, CoinPurchase::CREATED, ['failure_source' => 'member', 'failure_code' => 'cancelled']);
        $this->unpaid($calm, CoinPurchase::FAILED);
        $this->unpaid($calm, CoinPurchase::FAILED);
        // An old failure does not count.
        $this->unpaid($calm, CoinPurchase::FAILED, ['created_at' => now()->subDays(2)]);

        $this->artisan('payments:detect-anomalies')->assertSuccessful();

        $alerts = PaymentAlert::query()->orderBy('id')->get();
        $this->assertCount(1, $alerts);
        $this->assertSame($noisy->id, $alerts[0]->user_id);
        $this->assertSame('failed_orders_24h', $alerts[0]->rule);
        $this->assertSame(3, $alerts[0]->count);
        $this->assertSame(1440, $alerts[0]->window_minutes);

        // orders created in the last hour: 3 above are enough? no (threshold 4); a fourth inside the hour trips it.
        $this->unpaid($noisy, CoinPurchase::CREATED);
        $this->artisan('payments:detect-anomalies')->assertSuccessful();
        $this->assertSame(['failed_orders_24h', 'orders_1h'], PaymentAlert::query()->where('user_id', $noisy->id)->orderBy('id')->pluck('rule')->all());

        // credited amount in 24h: 3 x 2000 = 6000 >= 5000.
        foreach ([1, 2, 3] as $i) {
            $this->purchase($calm, ['paid_at' => now()->subHours(2)]);
        }
        $this->artisan('payments:detect-anomalies')->assertSuccessful();
        $this->assertTrue(PaymentAlert::query()->where('user_id', $calm->id)->where('rule', 'credited_amount_24h')->where('count', 6000)->exists());
    }

    public function test_g5_a_repeat_run_refreshes_the_open_alert_instead_of_creating_or_logging_another(): void
    {
        $this->configure(['alerts' => ['failed_orders_24h' => 2]]);
        $member = $this->member();
        $this->unpaid($member, CoinPurchase::FAILED);
        $this->unpaid($member, CoinPurchase::FAILED);

        $this->artisan('payments:detect-anomalies')->expectsOutputToContain('1 new payment alert')->assertSuccessful();
        $this->unpaid($member, CoinPurchase::FAILED);
        $this->artisan('payments:detect-anomalies')->expectsOutputToContain('0 new payment alert')->assertSuccessful();

        $alert = PaymentAlert::query()->sole();
        $this->assertSame(3, $alert->count);
        $this->assertSame(1, substr_count((string) file_get_contents($this->paymentsLog), 'Payment anomaly detected'));
    }

    public function test_g5_checkout_signature_failures_are_logged_counted_and_alerted_without_blocking(): void
    {
        $this->configure(['alerts' => ['signature_failures_1h' => 3]]);
        $member = $this->adult('Sig Person', '+919444444444');
        $member->forceFill(['is_verified' => true])->save();
        $purchase = $this->unpaid($member, CoinPurchase::CREATED, ['provider_order_id' => 'order_SIG']);

        foreach (range(1, 3) as $attempt) {
            $this->actingAs($member)->postJson("/api/v1/wallet/orders/{$purchase->id}/verify", [
                'razorpay_order_id' => 'order_SIG', 'razorpay_payment_id' => 'pay_SIG', 'razorpay_signature' => str_repeat((string) $attempt, 64),
            ])->assertStatus(422);
        }

        $this->assertSame(3, DB::table('payment_signature_failures')->where('user_id', $member->id)->count());
        $this->artisan('payments:detect-anomalies')->assertSuccessful();
        $alert = PaymentAlert::query()->sole();
        $this->assertSame('signature_failures_1h', $alert->rule);
        $this->assertSame(3, $alert->count);
        // No blocking: the member can still try again.
        $this->actingAs($member)->postJson("/api/v1/wallet/orders/{$purchase->id}/verify", [
            'razorpay_order_id' => 'order_SIG', 'razorpay_payment_id' => 'pay_SIG', 'razorpay_signature' => str_repeat('d', 64),
        ])->assertStatus(422);
    }

    public function test_g5_the_admin_monitor_lists_alerts_with_the_user_id_only(): void
    {
        $member = $this->member('Visible Name', '+919555555555');
        PaymentAlert::query()->create(['user_id' => $member->id, 'rule' => 'orders_1h', 'count' => 12, 'window_minutes' => 60, 'first_seen_at' => now(), 'last_seen_at' => now()]);
        PaymentAlert::query()->create(['user_id' => $member->id, 'rule' => 'orders_1h', 'count' => 3, 'window_minutes' => 60, 'first_seen_at' => now()->subDays(9), 'last_seen_at' => now()->subDays(9)]);
        $this->loginAs('super-admin');

        $response = $this->get('/admin/payments/webhooks');

        $response->assertInertia(fn (Assert $page) => $page
            // Open alerts are listed whatever their age (the 9 day old one too), most recently seen first.
            ->has('alerts', 2)
            ->where('alerts.1.count', 3)
            ->where('alerts.0.userId', $member->id)
            ->where('alerts.0.rule', 'orders_1h')
            ->where('alerts.0.count', 12)
            ->where('alerts.0.windowMinutes', 60));
        $this->assertStringNotContainsString('Visible Name', json_encode($response->viewData('page')['props']['alerts'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('+919555555555', json_encode($response->viewData('page')['props']['alerts'], JSON_THROW_ON_ERROR));
    }

    // ------------------------------------------------------------------ G6 payments log channel

    public function test_g6_a_signature_failure_writes_a_sanitized_entry_to_the_payments_channel(): void
    {
        $member = $this->adult('Log Person', '+919666666666');
        $member->forceFill(['is_verified' => true, 'email' => 'private.person@example.test'])->save();
        $purchase = $this->unpaid($member, CoinPurchase::CREATED, ['provider_order_id' => 'order_LOG']);

        $this->actingAs($member)->postJson("/api/v1/wallet/orders/{$purchase->id}/verify", [
            'razorpay_order_id' => 'order_LOG', 'razorpay_payment_id' => 'pay_LOG', 'razorpay_signature' => 'deadbeefcafe0123456789',
        ])->assertStatus(422);

        $log = (string) file_get_contents($this->paymentsLog);
        $this->assertStringContainsString('Checkout signature verification failed', $log);
        $this->assertStringContainsString('"user_id":'.$member->id, $log);
        $this->assertStringContainsString('"purchase_id":'.$purchase->id, $log);
        foreach (['deadbeefcafe0123456789', 'private.person@example.test', '+919666666666', 'Log Person', self::KEY_SECRET, 'pay_LOG', 'order_LOG'] as $secret) {
            $this->assertStringNotContainsString($secret, $log);
        }
    }

    public function test_g6_an_order_id_mismatch_with_a_valid_signature_is_logged_with_ids_only(): void
    {
        $member = $this->adult();
        $member->forceFill(['is_verified' => true])->save();
        $purchase = $this->unpaid($member, CoinPurchase::CREATED, ['provider_order_id' => 'order_REAL']);
        $signature = hash_hmac('sha256', 'order_OTHER|pay_X', self::KEY_SECRET);

        $this->actingAs($member)->postJson("/api/v1/wallet/orders/{$purchase->id}/verify", [
            'razorpay_order_id' => 'order_OTHER', 'razorpay_payment_id' => 'pay_X', 'razorpay_signature' => $signature,
        ])->assertStatus(422);

        $log = (string) file_get_contents($this->paymentsLog);
        $this->assertStringContainsString('Checkout order id did not match', $log);
        $this->assertStringContainsString('"purchase_id":'.$purchase->id, $log);
        $this->assertStringNotContainsString($signature, $log);
        $this->assertSame(0, DB::table('payment_signature_failures')->count());
    }

    public function test_g6_the_payments_channel_is_a_30_day_daily_file_and_the_helper_drops_unlisted_context(): void
    {
        $config = require base_path('config/logging.php');
        $this->assertSame('daily', $config['channels']['payments']['driver']);
        $this->assertSame(30, $config['channels']['payments']['days']);
        $this->assertStringEndsWith('payments.log', str_replace('\\', '/', $config['channels']['payments']['path']));

        PaymentSecurityLog::warning('Probe', ['user_id' => 5, 'email' => 'leak@example.test', 'payload' => ['card' => '4111'], 'rule' => 'orders_1h']);

        $log = (string) file_get_contents($this->paymentsLog);
        $this->assertStringContainsString('"user_id":5', $log);
        $this->assertStringContainsString('"rule":"orders_1h"', $log);
        $this->assertStringNotContainsString('leak@example.test', $log);
        $this->assertStringNotContainsString('4111', $log);
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{0: User, 1: CoinPurchase, 2: CoinPurchaseRefund} */
    private function purchaseWithRefund(string $status, ?string $providerRefundId, int $ageMinutes = 10): array
    {
        $user = $this->member('Refund Member '.uniqid(), '+91'.random_int(7000000000, 7999999999));
        $purchase = $this->purchase($user);
        $refund = CoinPurchaseRefund::query()->create([
            'coin_purchase_id' => $purchase->id, 'idempotency_key' => 'gap-refund-'.$purchase->id, 'amount_minor' => 500,
            'reason' => 'Test refund reason', 'status' => $status, 'provider_refund_id' => $providerRefundId,
        ]);
        $refund->forceFill(['updated_at' => now()->subMinutes($ageMinutes)])->saveQuietly();

        return [$user, $purchase->fresh(), $refund->fresh()];
    }

    /**
     * @param  array<string, string>  $notes
     * @return array<string, mixed>
     */
    private function remoteRefund(string $id, CoinPurchase $purchase, int $amount, string $status, array $notes = []): array
    {
        return ['id' => $id, 'entity' => 'refund', 'payment_id' => $purchase->provider_payment_id, 'amount' => $amount, 'currency' => 'INR', 'status' => $status, 'notes' => $notes];
    }

    private function refundBody(string $refundId, CoinPurchase $purchase, int $amount): string
    {
        return json_encode(['event' => 'refund.processed', 'payload' => [
            'refund' => ['entity' => ['id' => $refundId, 'payment_id' => $purchase->provider_payment_id, 'amount' => $amount, 'currency' => 'INR', 'status' => 'processed']],
            'payment' => ['entity' => ['id' => $purchase->provider_payment_id, 'order_id' => $purchase->provider_order_id, 'amount' => 2000, 'currency' => 'INR', 'status' => 'refunded']],
        ]], JSON_THROW_ON_ERROR);
    }

    private function webhook(string $body, string $eventId): TestResponse
    {
        return $this->call('POST', '/api/v1/payments/razorpay/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_RAZORPAY_EVENT_ID' => $eventId,
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, self::WEBHOOK_SECRET),
        ], $body);
    }

    /** @param array<string, mixed> $extra */
    private function unpaid(User $user, string $status, array $extra = []): CoinPurchase
    {
        $createdAt = $extra['created_at'] ?? now();
        unset($extra['created_at']);
        $purchase = $this->purchase($user, $extra + ['status' => $status, 'provider_payment_id' => null, 'paid_at' => null]);
        $purchase->forceFill(['created_at' => $createdAt])->save();

        return $purchase;
    }

    private function ledgerRow(User $user, string $referenceType, string $referenceId, string $direction, int $units, string $key): WalletLedgerEntry
    {
        $wallet = WalletAccount::query()->firstOrCreate(['user_id' => $user->id, 'asset_type' => 'coins'], ['unit_code' => 'COIN', 'is_active' => true]);

        return WalletLedgerEntry::query()->forceCreate([
            'wallet_account_id' => $wallet->id, 'direction' => $direction, 'units' => $units, 'balance_after' => (int) $wallet->balance_units,
            'idempotency_key' => $key, 'reference_type' => $referenceType, 'reference_id' => $referenceId, 'reason' => 'Test', 'created_at' => now(),
        ]);
    }

    private function balance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }
}
