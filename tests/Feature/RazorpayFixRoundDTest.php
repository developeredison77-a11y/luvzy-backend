<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessRazorpayWebhookEvent;
use App\Models\AdminAuditLog;
use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\PaymentAlert;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\RazorpayClient;
use App\Services\Payments\RazorpayGatewayException;
use App\Services\Payments\RazorpayReconciliationService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Bus\UniqueLock;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

/**
 * Fix round D: provider sweep of Dashboard refunds and disputes, payment time kept on the webhook path, re-queue of
 * events behind an orphaned unique lock. Purchases are 2000 paise / 110 coins; a 500 paise refund claws back 27.
 */
final class RazorpayFixRoundDTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'round_d_webhook_secret';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'round_d_key_secret', 'webhook_secret' => self::WEBHOOK_SECRET,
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

    // ------------------------------------------------------------------ J1 refund sweep

    public function test_a_dashboard_refund_without_a_local_row_is_applied_once_by_the_sweep_and_a_later_webhook_is_a_no_op(): void
    {
        $user = $this->member();
        $purchase = $this->purchase($user, ['mode' => 'test']);
        Http::fake(['*/payments/'.$purchase->provider_payment_id.'/refunds*' => Http::response(['entity' => 'collection', 'count' => 2, 'items' => [
            $this->remoteRefund('rfnd_DASH', $purchase, 500, 'processed'),
            $this->remoteRefund('rfnd_PEND', $purchase, 300, 'pending'),
        ]]), '*/disputes*' => Http::response(['entity' => 'collection', 'count' => 0, 'items' => []])]);

        $this->artisan('payments:sweep-razorpay-refunds-disputes')->assertSuccessful();

        $fresh = $purchase->fresh();
        $this->assertSame(500, $fresh->refunded_minor);
        $this->assertSame(27, $fresh->coins_clawed_back);
        $this->assertSame(['rfnd_DASH'], $fresh->applied_refund_ids);
        $this->assertSame(CoinPurchase::PARTIALLY_REFUNDED, $fresh->status);
        $this->assertSame(83, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id.':refund:rfnd_DASH')->count());
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && str_contains($request->url(), '/payments/'.$purchase->provider_payment_id.'/refunds'));

        // The refund.processed webhook that finally arrives changes nothing.
        $this->webhook($this->refundBody('rfnd_DASH', $purchase, 500), 'evt_dash_late')->assertOk();
        $this->assertSame('duplicate_refund', PaymentWebhookEvent::query()->where('event_id', 'evt_dash_late')->value('result'));
        $this->assertSame(83, $this->balance($user));

        // A second sweep has nothing left to apply.
        $this->artisan('payments:sweep-razorpay-refunds-disputes')->assertSuccessful();
        $this->assertSame(83, $this->balance($user));
        $this->assertSame(500, $purchase->fresh()->refunded_minor);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id.':refund:rfnd_DASH')->count());
    }

    public function test_a_refund_the_webhook_applied_first_is_not_applied_again_by_the_sweep(): void
    {
        $user = $this->member();
        $purchase = $this->purchase($user, ['mode' => 'test']);
        $this->webhook($this->refundBody('rfnd_WH', $purchase, 500), 'evt_wh_first')->assertOk();
        $this->assertSame(83, $this->balance($user));
        Http::fake(['*/payments/'.$purchase->provider_payment_id.'/refunds*' => Http::response(['entity' => 'collection', 'count' => 1, 'items' => [
            $this->remoteRefund('rfnd_WH', $purchase, 500, 'processed'),
        ]])]);

        $this->assertSame([], app(RazorpayReconciliationService::class)->sweepRefunds($purchase->fresh()));

        $this->assertSame(83, $this->balance($user));
        $this->assertSame(['rfnd_WH'], $purchase->fresh()->applied_refund_ids);
    }

    public function test_the_sweep_links_a_failed_refund_to_the_local_row_that_names_it_and_ignores_the_rest(): void
    {
        $purchase = $this->purchase($this->member(), ['mode' => 'test']);
        $local = CoinPurchaseRefund::query()->create(['coin_purchase_id' => $purchase->id, 'idempotency_key' => 'round-d-local-1', 'amount_minor' => 500, 'reason' => 'Test refund reason', 'status' => 'requested']);
        Http::fake(['*/payments/'.$purchase->provider_payment_id.'/refunds*' => Http::response(['entity' => 'collection', 'count' => 2, 'items' => [
            $this->remoteRefund('rfnd_FAIL', $purchase, 500, 'failed', ['local_refund_id' => (string) $local->id]),
            $this->remoteRefund('rfnd_FAIL_OTHER', $purchase, 100, 'failed', ['local_refund_id' => '99999']),
        ]])]);

        $counts = app(RazorpayReconciliationService::class)->sweepRefunds($purchase->fresh());

        $this->assertSame(['refund_failed' => 1], $counts);
        $this->assertSame('failed', $local->fresh()->status);
        $this->assertSame(0, $purchase->fresh()->refunded_minor);
    }

    public function test_the_refund_sweep_skips_a_purchase_of_the_other_mode_and_an_uncredited_one(): void
    {
        $user = $this->member();
        $live = $this->purchase($user, ['mode' => 'live']);
        $unpaid = $this->purchase($this->member('Other', '+919000000002'), ['mode' => 'test', 'status' => CoinPurchase::CREATED, 'paid_at' => null, 'provider_payment_id' => null]);
        Http::fake(['*/disputes*' => Http::response(['entity' => 'collection', 'count' => 0, 'items' => []])]);

        $this->assertSame(['mode_mismatch' => 1], app(RazorpayReconciliationService::class)->sweepRefunds($live));
        $this->assertSame([], app(RazorpayReconciliationService::class)->sweepRefunds($unpaid));
        $this->artisan('payments:sweep-razorpay-refunds-disputes')->assertSuccessful();

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/refunds'));
        $this->assertSame(0, $live->fresh()->refunded_minor);
    }

    public function test_the_sweep_command_honours_the_limit_and_rotates_to_the_purchase_swept_longest_ago(): void
    {
        $first = $this->purchase($this->member('One', '+919000000011'), ['mode' => 'test']);
        $second = $this->purchase($this->member('Two', '+919000000012'), ['mode' => 'test']);
        Http::fake([
            '*/refunds*' => Http::response(['entity' => 'collection', 'count' => 0, 'items' => []]),
            '*/disputes*' => Http::response(['entity' => 'collection', 'count' => 0, 'items' => []]),
        ]);

        $this->artisan('payments:sweep-razorpay-refunds-disputes', ['--limit' => 1])->assertSuccessful();
        $this->artisan('payments:sweep-razorpay-refunds-disputes', ['--limit' => 1])->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/payments/'.$first->provider_payment_id.'/refunds'));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/payments/'.$second->provider_payment_id.'/refunds'));
        $this->assertCount(2, Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/refunds')));
    }

    public function test_admin_reconcile_now_also_sweeps_the_refunds_of_a_credited_purchase(): void
    {
        $user = $this->member();
        $purchase = $this->purchase($user, ['mode' => 'test']);
        $admin = $this->loginAs('finance-manager');
        Http::fake([
            '*/orders/'.$purchase->provider_order_id.'/payments' => Http::response(['entity' => 'collection', 'count' => 1, 'items' => [
                ['id' => $purchase->provider_payment_id, 'order_id' => $purchase->provider_order_id, 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured'],
            ]]),
            '*/payments/'.$purchase->provider_payment_id.'/refunds*' => Http::response(['entity' => 'collection', 'count' => 1, 'items' => [
                $this->remoteRefund('rfnd_ADMIN', $purchase, 500, 'processed'),
            ]]),
        ]);

        $this->post('/admin/payments/'.$purchase->id.'/reconcile')->assertRedirect()->assertSessionHas('success');
        $this->post('/admin/payments/'.$purchase->id.'/reconcile')->assertRedirect();

        $this->assertSame(500, $purchase->fresh()->refunded_minor);
        $this->assertSame(83, $this->balance($user));
        $audit = AdminAuditLog::query()->where('action', 'payments.reconcile')->orderBy('id')->first();
        $this->assertSame($admin->id, $audit->admin_user_id);
        $this->assertSame(['refunded' => 1], $audit->after_values['refunds']);
    }

    // ------------------------------------------------------------------ J1 dispute sweep

    public function test_a_dispute_lost_by_the_sweep_pauses_the_buyer_and_holds_the_hosts_once(): void
    {
        $buyer = $this->member('Buyer', '+919000000021');
        $host = $this->member('Host', '+919000000022');
        $purchase = $this->purchase($buyer, ['mode' => 'test', 'paid_at' => now()->subDay()]);
        $this->callSession($buyer, $host);
        Http::fake(['*/payments/*/refunds*' => Http::response(['entity' => 'collection', 'count' => 0, 'items' => []]), '*/disputes*' => Http::response(['entity' => 'collection', 'count' => 2, 'items' => [
            $this->remoteDispute('disp_LOST', $purchase->provider_payment_id, 'lost'),
            $this->remoteDispute('disp_UNKNOWN', 'pay_NOT_OURS', 'lost'),
        ]])]);

        $this->artisan('payments:sweep-razorpay-refunds-disputes')->assertSuccessful();

        $fresh = $purchase->fresh();
        $this->assertSame('lost', $fresh->dispute_status);
        $this->assertSame('disp_LOST', $fresh->dispute_id);
        $this->assertNotNull($fresh->disputed_at);
        $this->assertNotNull($buyer->fresh()->coin_spending_paused_at);
        $this->assertNotNull($host->fresh()->earnings_held_at);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && str_contains($request->url(), 'https://api.razorpay.com/v1/disputes') && str_contains($request->url(), 'count=100') && str_contains($request->url(), 'skip=0'));

        // An administrator lifts both; a second sweep sees the same state and does not put them back.
        $buyer->forceFill(['coin_spending_paused_at' => null, 'coin_spending_pause_reason' => null])->save();
        $host->forceFill(['earnings_held_at' => null, 'earnings_hold_reason' => null])->save();
        $this->artisan('payments:sweep-razorpay-refunds-disputes')->assertSuccessful();

        $this->assertNull($buyer->fresh()->coin_spending_paused_at);
        $this->assertNull($host->fresh()->earnings_held_at);
        $this->assertSame('lost', $purchase->fresh()->dispute_status);
    }

    public function test_an_open_dispute_pauses_and_a_won_one_resumes_and_a_final_state_is_never_reopened(): void
    {
        $buyer = $this->member('Buyer', '+919000000031');
        $purchase = $this->purchase($buyer, ['mode' => 'test']);
        $reconciliation = app(RazorpayReconciliationService::class);

        $remote = 'under_review';
        Http::fake(['*/disputes*' => function () use (&$remote, $purchase) {
            return Http::response(['entity' => 'collection', 'count' => 1, 'items' => [$this->remoteDispute('disp_W', $purchase->provider_payment_id, $remote)]]);
        }]);
        $this->assertSame(['dispute_recorded' => 1], $reconciliation->sweepDisputes());
        $this->assertSame('under_review', $purchase->fresh()->dispute_status);
        $this->assertNotNull($buyer->fresh()->coin_spending_paused_at);

        $remote = 'won';
        $this->assertSame(['dispute_recorded' => 1], $reconciliation->sweepDisputes());
        $this->assertSame('won', $purchase->fresh()->dispute_status);
        $this->assertNull($buyer->fresh()->coin_spending_paused_at);

        // Running it again, or a stale open answer for the decided dispute, changes nothing.
        $this->assertSame(['dispute_unchanged' => 1], $reconciliation->sweepDisputes());
        $remote = 'open';
        $this->assertSame(['dispute_unchanged' => 1], $reconciliation->sweepDisputes());
        $this->assertSame('won', $purchase->fresh()->dispute_status);
        $this->assertNull($buyer->fresh()->coin_spending_paused_at);
    }

    public function test_the_webhook_and_the_sweep_agree_and_a_dispute_of_the_other_mode_is_skipped(): void
    {
        $buyer = $this->member('Buyer', '+919000000041');
        $purchase = $this->purchase($buyer, ['mode' => 'test']);
        $live = $this->purchase($this->member('Live', '+919000000042'), ['mode' => 'live']);
        $reconciliation = app(RazorpayReconciliationService::class);
        $this->webhook(json_encode(['event' => 'payment.dispute.created', 'payload' => ['dispute' => ['entity' => $this->remoteDispute('disp_H', $purchase->provider_payment_id, 'open')]]], JSON_THROW_ON_ERROR), 'evt_disp_h')->assertOk();
        $this->assertNotNull($buyer->fresh()->coin_spending_paused_at);

        Http::fake(['*/disputes*' => Http::response(['entity' => 'collection', 'count' => 2, 'items' => [
            $this->remoteDispute('disp_H', $purchase->provider_payment_id, 'open'),
            $this->remoteDispute('disp_LIVE', $live->provider_payment_id, 'lost'),
        ]])]);

        $this->assertSame(['dispute_unchanged' => 1, 'mode_mismatch' => 1], $reconciliation->sweepDisputes());
        $this->assertNull($live->fresh()->dispute_status);
        $this->assertNull($live->user->fresh()->coin_spending_paused_at);
    }

    public function test_a_dispute_sweep_that_cannot_reach_razorpay_does_not_fail_the_command(): void
    {
        $this->purchase($this->member(), ['mode' => 'test']);
        Http::fake(['*/disputes*' => Http::response(['error' => ['code' => 'SERVER_ERROR']], 500), '*/refunds*' => Http::response(['entity' => 'collection', 'count' => 0, 'items' => []])]);

        $this->artisan('payments:sweep-razorpay-refunds-disputes')->expectsOutputToContain('could not read Razorpay')->assertSuccessful();
    }

    public function test_the_sweep_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'payments:sweep-razorpay-refunds-disputes'));

        $this->assertNotNull($event);
        $this->assertSame('10 3 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
    }

    // ------------------------------------------------------------------ J2 payment time on the webhook path

    public function test_a_payment_created_before_expiry_but_processed_late_by_a_webhook_raises_no_alert(): void
    {
        $user = $this->member();
        $early = $this->unpaid($user, 'order_EARLY');
        $lateOne = $this->unpaid($this->member('Late', '+919000000051'), 'order_LATE');
        $earlyAt = $early->created_at->copy()->addMinutes(30)->getTimestamp();
        $lateAt = $lateOne->created_at->copy()->addMinutes(1450)->getTimestamp();

        $this->webhook($this->capturedBody('order_EARLY', 'pay_EARLY', $earlyAt), 'evt_early')->assertOk();
        $this->assertSame(CoinPurchase::PAID, $early->fresh()->status);
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(0, PaymentAlert::query()->count());
        $this->assertSame($earlyAt, PaymentWebhookEvent::query()->where('event_id', 'evt_early')->first()->payload['payload']['payment']['entity']['created_at']);

        // The same lateness measured from a payment that really was created after expiry still alerts, once.
        $this->webhook($this->capturedBody('order_LATE', 'pay_LATE', $lateAt), 'evt_late')->assertOk();
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'captured_after_expiry')->where('coin_purchase_id', $lateOne->id)->count());
    }

    // ------------------------------------------------------------------ J3 orphaned unique lock

    public function test_an_event_idle_for_hours_is_requeued_past_an_orphaned_lock_but_a_recent_one_is_not_duplicated(): void
    {
        Queue::fake();
        $idle = $this->event('evt_idle', 180);
        $recent = $this->event('evt_recent', 20);
        foreach ([$idle, $recent] as $event) {
            $this->assertTrue((new UniqueLock(Cache::driver()))->acquire(new ProcessRazorpayWebhookEvent($event->id)));
        }

        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();

        Queue::assertPushed(ProcessRazorpayWebhookEvent::class, 1);
        Queue::assertPushed(ProcessRazorpayWebhookEvent::class, fn (ProcessRazorpayWebhookEvent $job): bool => $job->eventId === $idle->id);

        // The re-dispatch marks the event as recently handled: with the worker still down, the next 5-minute run does
        // not dispatch it again (no queue growth), and attempts are untouched.
        $this->assertTrue($idle->fresh()->updated_at->greaterThan(now()->subMinute()));
        $this->assertSame(3, (int) $idle->fresh()->attempts);
        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();
        Queue::assertPushed(ProcessRazorpayWebhookEvent::class, 1);
    }

    // ------------------------------------------------------------------ helpers

    private function event(string $eventId, int $idleMinutes): PaymentWebhookEvent
    {
        $event = PaymentWebhookEvent::query()->create(['provider' => 'razorpay', 'event_id' => $eventId, 'event_type' => 'payment.captured', 'payload' => ['event' => 'payment.captured', 'payload' => []]]);
        DB::table('payment_webhook_events')->where('id', $event->id)->update(['created_at' => now()->subMinutes($idleMinutes + 5), 'updated_at' => now()->subMinutes($idleMinutes), 'attempts' => 3]);

        return $event->fresh();
    }

    private function unpaid(User $user, string $orderId): CoinPurchase
    {
        $purchase = $this->purchase($user, ['mode' => 'test', 'status' => CoinPurchase::CREATED, 'paid_at' => null, 'provider_payment_id' => null, 'provider_order_id' => $orderId]);
        $purchase->forceFill(['created_at' => now()->subMinutes(1500)])->saveQuietly();

        return $purchase->fresh();
    }

    /**
     * @param  array<string, string>  $notes
     * @return array<string, mixed>
     */
    private function remoteRefund(string $id, CoinPurchase $purchase, int $amount, string $status, array $notes = []): array
    {
        return ['id' => $id, 'entity' => 'refund', 'payment_id' => $purchase->provider_payment_id, 'amount' => $amount, 'currency' => 'INR', 'status' => $status, 'notes' => $notes];
    }

    /** @return array<string, mixed> */
    private function remoteDispute(string $id, ?string $paymentId, string $status): array
    {
        return ['id' => $id, 'entity' => 'dispute', 'payment_id' => $paymentId, 'amount' => 2000, 'currency' => 'INR', 'status' => $status, 'phase' => 'chargeback', 'created_at' => now()->subDays(2)->getTimestamp()];
    }

    private function refundBody(string $refundId, CoinPurchase $purchase, int $amount): string
    {
        return json_encode(['event' => 'refund.processed', 'payload' => [
            'refund' => ['entity' => ['id' => $refundId, 'payment_id' => $purchase->provider_payment_id, 'amount' => $amount, 'currency' => 'INR', 'status' => 'processed']],
            'payment' => ['entity' => ['id' => $purchase->provider_payment_id, 'order_id' => $purchase->provider_order_id, 'amount' => 2000, 'currency' => 'INR', 'status' => 'refunded']],
        ]], JSON_THROW_ON_ERROR);
    }

    private function capturedBody(string $orderId, string $paymentId, int $createdAt): string
    {
        return json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
            'id' => $paymentId, 'order_id' => $orderId, 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured', 'created_at' => $createdAt,
        ]]]], JSON_THROW_ON_ERROR);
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

    private function balance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }

    public function test_an_empty_collection_without_items_is_an_empty_list_and_a_non_collection_is_an_error(): void
    {
        // Real Razorpay test mode answers GET /disputes with no `items` key when there are no disputes.
        Http::fake([
            '*/disputes*' => Http::response(['entity' => 'collection', 'has_more' => false]),
            '*/payments/pay_EMPTY/refunds*' => Http::response(['entity' => 'collection', 'count' => 0, 'items' => []]),
            '*/orders/order_BAD/payments*' => Http::response(['unexpected' => true]),
        ]);
        $client = app(RazorpayClient::class);

        $this->assertSame([], $client->fetchDisputes(now()->subDay()->timestamp, now()->timestamp));
        $this->assertSame([], $client->fetchPaymentRefunds('pay_EMPTY'));
        $this->expectException(RazorpayGatewayException::class);
        $client->fetchOrderPayments('order_BAD');
    }
}
