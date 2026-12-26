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
use App\Services\Admin\CoinPurchaseReportService;
use App\Services\Admin\RazorpayOpsReportService;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Payments\RazorpayGatewayException;
use App\Services\Payments\RazorpayWebhookProcessor;
use Illuminate\Bus\UniqueLock;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Regression tests for the Razorpay review fixes (mode handling, capture/credit atomicity, queue uniqueness, monitors). */
final class RazorpayReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'review_webhook_secret';

    private const CONFIG = [
        'key_id' => 'rzp_test_publicid', 'key_secret' => 'review_key_secret', 'webhook_secret' => self::WEBHOOK_SECRET,
        'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
        'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
        'order_expiry_minutes' => 1440,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.razorpay' => self::CONFIG]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        WalletAccount::clearBootedModels();
        WalletLedgerEntry::clearBootedModels();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ R1

    public function test_a_refund_while_the_keys_are_unusable_stays_unprocessed_then_a_replay_applies_the_clawback_once(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_R1', ['mode' => 'test']);
        $this->webhook($this->captureBody('pay_R1', 'order_R1'), 'evt_r1_paid')->assertOk();
        $this->assertSame(110, $this->balance($user));

        config(['services.razorpay.key_id' => '', 'services.razorpay.key_secret' => '']);
        $this->webhook($this->refundBody('rfnd_R1', 'pay_R1', 'order_R1', 2000), 'evt_r1_refund')->assertOk();

        $event = PaymentWebhookEvent::query()->where('event_id', 'evt_r1_refund')->firstOrFail();
        $this->assertNull($event->processed_at);
        $this->assertNotSame(RazorpayWebhookProcessor::MODE_MISMATCH, $event->result);
        $this->assertStringStartsWith('App\Services\Payments\PaymentsNotConfigured', (string) $event->last_error);
        $this->assertSame(110, $this->balance($user));

        config(['services.razorpay' => self::CONFIG]);
        app(RazorpayWebhookProcessor::class)->replay($event->fresh());
        app(RazorpayWebhookProcessor::class)->replay($event->fresh());

        $this->assertNotNull($event->fresh()->processed_at);
        $this->assertSame('refunded', $event->fresh()->result);
        $this->assertSame(0, $this->balance($user));
        $this->assertSame(2000, $purchase->fresh()->refunded_minor);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund')->count());
    }

    public function test_a_genuine_mode_mismatch_is_stored_replayable_and_never_retried_automatically(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_R1b', ['mode' => 'live']);
        Http::fake();

        $this->webhook($this->captureBody('pay_R1b', 'order_R1b'), 'evt_r1b')->assertOk();

        $event = PaymentWebhookEvent::query()->where('event_id', 'evt_r1b')->firstOrFail();
        $this->assertSame('mode_mismatch', $event->result);
        $this->assertNull($event->processed_at);
        $this->assertNull($event->failed_at);
        $this->assertSame('pending', CoinPurchaseReportService::webhookState($event));
        $this->assertSame(0, $this->balance($user));

        // Reconciliation leaves it alone, even though it is old.
        $event->forceFill(['created_at' => now()->subHour(), 'updated_at' => now()->subHour()])->save();
        Bus::fake([ProcessRazorpayWebhookEvent::class]);
        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();
        Bus::assertNotDispatched(ProcessRazorpayWebhookEvent::class);

        // After the configuration was fixed (the purchase now matches the mode) an admin replay applies it.
        $purchase->forceFill(['mode' => 'test'])->save();
        app(RazorpayWebhookProcessor::class)->replay($event->fresh());
        app(RazorpayWebhookProcessor::class)->apply($event->id);

        $this->assertSame('credited', $event->fresh()->result);
        $this->assertNotNull($event->fresh()->processed_at);
        $this->assertSame(110, $this->balance($user));
    }

    // ------------------------------------------------------------------ R2

    public function test_a_second_authorized_payment_on_a_credited_order_is_never_captured(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_R2', ['mode' => 'test']);
        Http::fake(function (Request $request) {
            foreach (['pay_R2a', 'pay_R2b'] as $id) {
                if (str_ends_with($request->url(), "/payments/{$id}/capture")) {
                    return Http::response($this->payment($id, 'order_R2', 'captured'));
                }
                if (str_ends_with($request->url(), "/payments/{$id}")) {
                    return Http::response($this->payment($id, 'order_R2', 'authorized'));
                }
            }

            return Http::response([], 404);
        });
        $service = app(CoinPurchaseService::class);

        $first = $service->finalizePayment($purchase, 'pay_R2a');
        $second = $service->finalizePayment($purchase->fresh(), 'pay_R2b');

        $this->assertSame('credited', $first['outcome']);
        $this->assertSame('duplicate_payment', $second['outcome']);
        $captures = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/capture'));
        $this->assertCount(1, $captures);
        $this->assertStringEndsWith('/payments/pay_R2a/capture', $captures->first()[0]->url());
        $fresh = $purchase->fresh();
        $this->assertSame('pay_R2a', $fresh->provider_payment_id);
        $this->assertSame(['pay_R2b'], $fresh->duplicate_payment_ids);
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->count());
    }

    public function test_the_capture_is_credited_in_the_same_transaction_that_captured_it(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_R2c', ['mode' => 'test']);
        $creditedBeforeCaptureReturned = null;
        Http::fake(function (Request $request) use ($purchase, &$creditedBeforeCaptureReturned) {
            if (str_ends_with($request->url(), '/capture')) {
                // Still inside the locked transaction: the purchase must not have been committed as credited yet.
                $creditedBeforeCaptureReturned = $purchase->fresh()->isCredited();

                return Http::response($this->payment('pay_R2c', 'order_R2c', 'captured'));
            }

            return Http::response($this->payment('pay_R2c', 'order_R2c', 'authorized'));
        });

        $result = app(CoinPurchaseService::class)->finalizePayment($purchase, 'pay_R2c');

        $this->assertSame('credited', $result['outcome']);
        $this->assertFalse($creditedBeforeCaptureReturned);
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(CoinPurchase::PAID, $purchase->fresh()->status);
    }

    public function test_a_lost_capture_answer_is_resolved_under_the_lock_with_a_single_capture(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_L1', ['mode' => 'test']);
        $fetches = 0;
        Http::fake(function (Request $request) use (&$fetches) {
            if (str_ends_with($request->url(), '/capture')) {
                return Http::response(['error' => ['description' => 'gateway timeout']], 500);
            }
            $fetches++;

            // The first fetch sees it authorized; after the lost capture answer it is captured.
            return Http::response($this->payment('pay_L1', 'order_L1', $fetches === 1 ? 'authorized' : 'captured'));
        });

        $result = app(CoinPurchaseService::class)->finalizePayment($purchase, 'pay_L1');

        $this->assertSame('credited', $result['outcome']);
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/capture')));
        $this->assertSame(2, $fetches);
        $this->assertSame(CoinPurchase::PAID, $purchase->fresh()->status);
        $this->assertSame('pay_L1', $purchase->fresh()->provider_payment_id);
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->count());
    }

    public function test_a_failed_capture_that_is_still_authorized_rethrows_and_credits_nothing(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_L1b', ['mode' => 'test']);
        Http::fake(fn (Request $request) => str_ends_with($request->url(), '/capture')
            ? Http::response([], 500)
            : Http::response($this->payment('pay_L1b', 'order_L1b', 'authorized')));

        try {
            app(CoinPurchaseService::class)->finalizePayment($purchase, 'pay_L1b');
            $this->fail('Expected a gateway exception.');
        } catch (RazorpayGatewayException) {
            // expected: the queue retries
        }

        $this->assertFalse($purchase->fresh()->isCredited());
        $this->assertSame(0, $this->balance($user));
    }

    public function test_replay_releases_the_unique_lock_so_the_replay_is_queued_and_applies_once(): void
    {
        $user = $this->buyer();
        $this->purchaseRow($user, 'order_L3', ['mode' => 'test']);
        $event = $this->event('evt_l3', [
            'event_type' => 'payment.captured', 'order_id' => 'order_L3', 'payment_id' => 'pay_L3',
            'payload' => json_decode($this->captureBody('pay_L3', 'order_L3'), true),
        ]);
        Queue::fake();
        $processor = app(RazorpayWebhookProcessor::class);

        // A job is backing off: its unique lock is held, so a plain dispatch is dropped.
        $this->assertTrue((new UniqueLock(Cache::driver()))->acquire(new ProcessRazorpayWebhookEvent($event->id)));
        $processor->dispatch($event);
        Queue::assertPushed(ProcessRazorpayWebhookEvent::class, 0);

        $processor->replay($event->fresh());
        Queue::assertPushed(ProcessRazorpayWebhookEvent::class, 1);

        // The replayed job and a stale one both run: the event applies once.
        $processor->apply($event->id);
        $processor->apply($event->id);
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->count());
    }

    public function test_record_returns_the_existing_row_when_the_body_hash_was_stored_under_another_event_id(): void
    {
        $body = $this->captureBody('pay_L4', 'order_L4');
        $hash = hash('sha256', $body);
        $first = $this->event('evt_l4_a', ['body_sha256' => $hash]);

        $second = app(RazorpayWebhookProcessor::class)->record('evt_l4_b', json_decode($body, true), $hash);

        $this->assertTrue($first->is($second));
        $this->assertSame(1, PaymentWebhookEvent::query()->count());

        // The unique index itself rejects a second row for the same body hash.
        $this->expectException(QueryException::class);
        PaymentWebhookEvent::query()->create(['provider' => 'razorpay', 'event_id' => 'evt_l4_c', 'event_type' => 'x', 'body_sha256' => $hash, 'payload' => []]);
    }

    public function test_record_resolves_a_unique_violation_to_the_winning_row(): void
    {
        $body = $this->captureBody('pay_L4b', 'order_L4b');
        $hash = hash('sha256', $body);
        $winner = $this->event('evt_l4b_a', ['body_sha256' => $hash]);

        // Hide the winner from the first two event lookups (pre-check, firstOrCreate select) so the insert hits the unique index.
        $calls = 0;
        PaymentWebhookEvent::addGlobalScope('hide_winner', function ($query) use (&$calls, $winner): void {
            if ($calls++ < 2) {
                $query->where('id', '!=', $winner->id);
            }
        });

        try {
            $row = app(RazorpayWebhookProcessor::class)->record('evt_l4b_b', json_decode($body, true), $hash);
        } finally {
            PaymentWebhookEvent::clearBootedModels();
        }

        $this->assertSame($winner->id, $row->id);
        $this->assertSame(1, PaymentWebhookEvent::query()->count());
    }

    // ------------------------------------------------------------------ R3

    public function test_redispatching_an_event_while_its_job_is_pending_queues_only_one_job(): void
    {
        $event = $this->event('evt_r3');
        Queue::fake();
        $processor = app(RazorpayWebhookProcessor::class);

        $processor->dispatch($event);
        $processor->dispatch($event);
        $processor->dispatch($this->event('evt_r3_other'));

        Queue::assertPushed(ProcessRazorpayWebhookEvent::class, 2);
        $this->assertSame((string) $event->id, (new ProcessRazorpayWebhookEvent($event->id))->uniqueId());
        $job = new ProcessRazorpayWebhookEvent($event->id);
        $this->assertSame(28800, $job->uniqueFor);
        // The lock must cover the whole retry span: every backoff wait across all tries.
        $backoff = $job->backoff();
        $span = 0;
        for ($try = 1; $try < $job->tries; $try++) {
            $span += $backoff[min($try - 1, count($backoff) - 1)];
        }
        $this->assertGreaterThanOrEqual($span, $job->uniqueFor);
    }

    public function test_replay_resets_attempts_and_error_state(): void
    {
        $event = $this->event('evt_r3b', ['attempts' => 12, 'failed_at' => now(), 'last_error' => 'boom']);
        Queue::fake();

        app(RazorpayWebhookProcessor::class)->replay($event);

        $fresh = $event->fresh();
        $this->assertSame(0, $fresh->attempts);
        $this->assertNull($fresh->failed_at);
        $this->assertNull($fresh->last_error);
        Queue::assertPushed(ProcessRazorpayWebhookEvent::class, 1);
    }

    public function test_reconciliation_does_not_requeue_an_event_touched_in_the_last_ten_minutes(): void
    {
        Bus::fake([ProcessRazorpayWebhookEvent::class]);
        $busy = $this->event('evt_busy', ['attempts' => 3]);
        $busy->forceFill(['created_at' => now()->subHour(), 'updated_at' => now()->subMinutes(4)])->save();
        $idle = $this->event('evt_idle');
        $idle->forceFill(['created_at' => now()->subHour(), 'updated_at' => now()->subMinutes(11)])->save();

        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();

        Bus::assertDispatchedTimes(ProcessRazorpayWebhookEvent::class, 1);
        Bus::assertDispatched(ProcessRazorpayWebhookEvent::class, fn (ProcessRazorpayWebhookEvent $job): bool => $job->eventId === $idle->id);
    }

    // ------------------------------------------------------------------ R4

    public function test_reconciliation_bookkeeping_does_not_touch_updated_at(): void
    {
        $purchase = $this->purchaseRow($this->buyer(), 'order_R4', ['mode' => 'test']);
        $purchase->forceFill(['created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(10)])->save();
        $before = $purchase->fresh()->updated_at;
        Http::fake(['*/orders/order_R4/payments' => Http::response(['entity' => 'collection', 'count' => 0, 'items' => []])]);

        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();

        $fresh = $purchase->fresh();
        $this->assertSame(1, $fresh->reconcile_attempts);
        $this->assertNotNull($fresh->reconciled_at);
        $this->assertTrue($before->equalTo($fresh->updated_at));
    }

    public function test_stuck_processing_counts_orders_created_long_ago_even_when_recently_reconciled(): void
    {
        $old = $this->purchaseRow($this->buyer(), 'order_R4_old', ['mode' => 'test', 'status' => CoinPurchase::PROCESSING]);
        $old->forceFill(['created_at' => now()->subMinutes(40), 'updated_at' => now()])->saveQuietly();
        $young = $this->purchaseRow($this->buyer(), 'order_R4_young', ['mode' => 'test', 'status' => CoinPurchase::PROCESSING]);
        $young->forceFill(['created_at' => now()->subMinutes(10), 'updated_at' => now()->subHour()])->saveQuietly();

        $this->assertSame(1, app(RazorpayOpsReportService::class)->monitoring()['stuckProcessing']);
    }

    // ------------------------------------------------------------------ R5

    public function test_a_gateway_failure_never_moves_an_expired_order_to_failed_and_a_late_capture_still_credits(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_R5', ['mode' => 'test', 'status' => CoinPurchase::EXPIRED]);
        $service = app(CoinPurchaseService::class);

        $service->recordFailure($purchase, 'BAD_REQUEST_ERROR', 'Declined');
        $this->assertSame(CoinPurchase::EXPIRED, $purchase->fresh()->status);

        $result = $service->finalizePayment($purchase->fresh(), 'pay_R5', $this->payment('pay_R5', 'order_R5', 'captured'));
        $this->assertSame('credited', $result['outcome']);
        $this->assertSame(CoinPurchase::PAID, $purchase->fresh()->status);
        $this->assertSame(110, $this->balance($user));
    }

    // ------------------------------------------------------------------ R6 / R7

    public function test_reconciliation_includes_legacy_purchases_without_a_mode(): void
    {
        $user = $this->buyer();
        $legacy = $this->purchaseRow($user, 'order_R6', ['mode' => null]);
        $legacy->forceFill(['created_at' => now()->subMinutes(10)])->save();
        Http::fake(['*/orders/order_R6/payments' => Http::response(['entity' => 'collection', 'count' => 1, 'items' => [$this->payment('pay_R6', 'order_R6', 'captured')]])]);

        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();

        $this->assertSame(CoinPurchase::PAID, $legacy->fresh()->status);
        $this->assertSame(110, $this->balance($user));
    }

    public function test_reconciliation_stops_starting_new_purchases_once_the_time_budget_is_spent(): void
    {
        $first = $this->purchaseRow($this->buyer(), 'order_R7a', ['mode' => 'test']);
        $second = $this->purchaseRow($this->buyer(), 'order_R7b', ['mode' => 'test']);
        foreach ([$first, $second] as $purchase) {
            $purchase->forceFill(['created_at' => now()->subMinutes(10)])->save();
        }
        Http::fake(function (Request $request) {
            // The first gateway call is slow: 300 s pass, over the 240 s default budget.
            Carbon::setTestNow(now()->addSeconds(300));

            return Http::response(['entity' => 'collection', 'count' => 0, 'items' => []]);
        });

        $this->artisan('payments:reconcile-razorpay')->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertSame(1, $first->fresh()->reconcile_attempts);
        $this->assertSame(0, $second->fresh()->reconcile_attempts);
    }

    // ------------------------------------------------------------------ S2

    public function test_the_same_signed_body_under_a_new_event_id_is_stored_once(): void
    {
        $user = $this->buyer();
        $this->purchaseRow($user, 'order_S2', ['mode' => 'test']);
        $body = $this->captureBody('pay_S2', 'order_S2');

        $this->webhook($body, 'evt_s2_a')->assertOk()->assertJsonPath('status', 'accepted');
        $this->webhook($body, 'evt_s2_b')->assertOk()->assertJsonPath('status', 'duplicate');

        $this->assertSame(1, PaymentWebhookEvent::query()->count());
        $this->assertSame(hash('sha256', $body), PaymentWebhookEvent::query()->value('body_sha256'));
        $this->assertSame(110, $this->balance($user));
    }

    // ------------------------------------------------------------------ S3

    public function test_an_undecryptable_play_token_never_blocks_crediting(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_S3', ['mode' => 'test', 'platform' => 'android']);
        DB::table('coin_purchases')->where('id', $purchase->id)->update(['play_external_transaction_token' => 'not-a-valid-ciphertext']);

        $settled = app(CoinPurchaseService::class)->settle($purchase->fresh(), 'pay_S3');

        $this->assertSame(CoinPurchase::PAID, $settled->status);
        $this->assertSame('test_mode', $settled->fresh()->play_report_status);
        $this->assertSame(110, $this->balance($user));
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
    private function purchaseRow(User $user, string $orderId, array $extra = []): CoinPurchase
    {
        static $n = 0;
        $n++;
        $package = CoinPackage::query()->first() ?? CoinPackage::query()->create([
            'code' => 'STARTER', 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1, 'promotional_label' => null,
        ]);

        return CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'review-key-'.$n, 'provider' => 'razorpay', 'provider_order_id' => $orderId, 'status' => 'created',
            ...$extra,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function event(string $eventId, array $attributes = []): PaymentWebhookEvent
    {
        $event = PaymentWebhookEvent::query()->create(['provider' => 'razorpay', 'event_id' => $eventId, 'event_type' => 'payment.captured', 'payload' => ['event' => 'payment.captured']]);
        if ($attributes !== []) {
            $event->forceFill($attributes)->save();
        }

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

    private function captureBody(string $paymentId, string $orderId): string
    {
        return json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => $this->payment($paymentId, $orderId, 'captured')]]], JSON_THROW_ON_ERROR);
    }

    private function refundBody(string $refundId, string $paymentId, string $orderId, int $amount): string
    {
        return json_encode(['event' => 'refund.processed', 'payload' => [
            'refund' => ['entity' => ['id' => $refundId, 'payment_id' => $paymentId, 'amount' => $amount, 'currency' => 'INR', 'status' => 'processed']],
            'payment' => ['entity' => $this->payment($paymentId, $orderId, 'refunded')],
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
}
