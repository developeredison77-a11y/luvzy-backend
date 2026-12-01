<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Jobs\ProcessRazorpayWebhookEvent;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Payments\RazorpayGatewayException;
use App\Services\Payments\RazorpayWebhookProcessor;
use App\Services\Wallet\EarningsHoldService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/** Queued webhook processing: stored first, applied by a job, replayable, idempotent. One 2000 paise / 110 coin purchase. */
final class RazorpayWebhookQueueTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'queue_webhook_secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'queue_key_secret', 'webhook_secret' => self::WEBHOOK_SECRET,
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

    public function test_payment_authorized_captures_and_credits_once(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_A');
        Http::fake([
            '*/payments/pay_A/capture' => Http::response($this->payment('pay_A', 'order_A', 'captured')),
            '*/payments/pay_A' => Http::response($this->payment('pay_A', 'order_A', 'authorized')),
        ]);

        $this->webhook($this->body('payment.authorized', 'pay_A', 'order_A', 'authorized'), 'evt_a1')->assertOk()->assertJsonPath('status', 'accepted');
        // The identical signed body under a new event id is the same event: stored once, never captured or credited again.
        $this->webhook($this->body('payment.authorized', 'pay_A', 'order_A', 'authorized'), 'evt_a2')->assertOk();

        $this->assertSame(110, $this->balance($user));
        $this->assertSame('paid', $purchase->fresh()->status);
        $this->assertSame('pay_A', $purchase->fresh()->provider_payment_id);
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/capture')));
        $this->assertSame('credited', PaymentWebhookEvent::query()->where('event_id', 'evt_a1')->value('result'));
        $this->assertNull(PaymentWebhookEvent::query()->where('event_id', 'evt_a2')->first());
        $this->assertSame(1, PaymentWebhookEvent::query()->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->count());
    }

    public function test_an_authorized_payment_after_the_purchase_was_credited_is_never_captured(): void
    {
        $user = $this->buyer();
        $this->purchaseRow($user, 'order_B');
        $this->webhook($this->body('payment.captured', 'pay_B1', 'order_B', 'captured'), 'evt_b1')->assertOk();
        $this->assertSame(110, $this->balance($user));

        Http::fake();
        $this->webhook($this->body('payment.authorized', 'pay_B2', 'order_B', 'authorized'), 'evt_b2')->assertOk();

        Http::assertNothingSent();
        $this->assertSame(110, $this->balance($user));
        $this->assertSame('duplicate_payment', PaymentWebhookEvent::query()->where('event_id', 'evt_b2')->value('result'));
    }

    public function test_order_paid_and_payment_captured_for_the_same_payment_credit_once(): void
    {
        $user = $this->buyer();
        $this->purchaseRow($user, 'order_C');

        $this->webhook($this->body('order.paid', 'pay_C', 'order_C', 'captured'), 'evt_c1')->assertOk();
        $this->webhook($this->body('payment.captured', 'pay_C', 'order_C', 'captured'), 'evt_c2')->assertOk();

        $this->assertSame(110, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->count());
        $this->assertSame('credited', PaymentWebhookEvent::query()->where('event_id', 'evt_c1')->value('result'));
        $this->assertSame('credited', PaymentWebhookEvent::query()->where('event_id', 'evt_c2')->value('result'));
    }

    public function test_a_redelivered_event_id_answers_duplicate_once_it_was_applied(): void
    {
        $user = $this->buyer();
        $this->purchaseRow($user, 'order_D');
        $body = $this->body('payment.captured', 'pay_D', 'order_D', 'captured');

        $this->webhook($body, 'evt_d')->assertOk()->assertJsonPath('status', 'accepted');
        $this->webhook($body, 'evt_d')->assertOk()->assertJsonPath('status', 'duplicate');

        $this->assertSame(110, $this->balance($user));
        $this->assertSame(1, PaymentWebhookEvent::query()->where('event_id', 'evt_d')->count());
    }

    public function test_an_invalid_signature_or_a_modified_payload_is_rejected_and_nothing_is_stored(): void
    {
        $user = $this->buyer();
        $this->purchaseRow($user, 'order_E');
        $original = $this->body('payment.captured', 'pay_E', 'order_E', 'captured');
        $signature = hash_hmac('sha256', $original, self::WEBHOOK_SECRET);

        $this->webhook($original, 'evt_e_bad', 'not-the-signature')->assertStatus(400);
        // Valid signature over the original body, but the body was changed afterwards.
        $this->webhook(str_replace('"amount":2000', '"amount":1', $original), 'evt_e_mod', $signature)->assertStatus(400);

        $this->assertSame(0, PaymentWebhookEvent::query()->count());
        $this->assertSame(0, $this->balance($user));
    }

    public function test_the_stored_payload_keeps_no_email_contact_or_notes(): void
    {
        $user = $this->buyer();
        $this->purchaseRow($user, 'order_F');
        $payment = $this->payment('pay_F', 'order_F', 'captured') + [
            'email' => 'private@example.test', 'contact' => '+919999999999', 'notes' => ['purchase_id' => '1', 'secret' => 'must-not-be-stored'],
            'card' => ['last4' => '4242'], 'vpa' => 'someone@upi',
        ];

        $this->webhook(json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => $payment]]], JSON_THROW_ON_ERROR), 'evt_f')->assertOk();

        $event = PaymentWebhookEvent::query()->where('event_id', 'evt_f')->firstOrFail();
        $stored = json_encode($event->payload, JSON_THROW_ON_ERROR);
        foreach (['private@example.test', '+919999999999', 'must-not-be-stored', '4242', 'someone@upi', 'notes'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $stored);
        }
        $this->assertSame('pay_F', $event->payload['payload']['payment']['entity']['id']);
        $this->assertSame('order_F', $event->order_id);
        $this->assertSame('pay_F', $event->payment_id);
    }

    public function test_a_failing_job_records_the_error_and_a_failed_job_marks_the_event_then_replay_applies_it(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_G');
        $gatewayDown = true;
        Http::fake(function (Request $request) use (&$gatewayDown) {
            if ($gatewayDown) {
                return Http::response(['error' => ['description' => 'secret gateway detail']], 500);
            }

            return str_ends_with($request->url(), '/capture')
                ? Http::response($this->payment('pay_G', 'order_G', 'captured'))
                : Http::response($this->payment('pay_G', 'order_G', 'authorized'));
        });

        // The webhook still answers 200: the event is stored and the job failure is only reported.
        $this->webhook($this->body('payment.authorized', 'pay_G', 'order_G', 'authorized'), 'evt_g')->assertOk()->assertJsonPath('status', 'accepted');

        $event = PaymentWebhookEvent::query()->where('event_id', 'evt_g')->firstOrFail();
        $this->assertSame($purchase->id, $event->coin_purchase_id);
        $this->assertNull($event->processed_at);
        $this->assertSame(1, $event->attempts);
        $this->assertStringStartsWith(RazorpayGatewayException::class, (string) $event->last_error);
        $this->assertLessThanOrEqual(255, strlen((string) $event->last_error));
        $this->assertStringNotContainsString('secret gateway detail', (string) $event->last_error);

        // The queue gave up on it.
        (new ProcessRazorpayWebhookEvent($event->id))->failed(new RuntimeException('boom'));
        $this->assertNotNull($event->fresh()->failed_at);
        $this->assertSame(0, $this->balance($user));

        $gatewayDown = false;
        app(RazorpayWebhookProcessor::class)->replay($event->fresh());

        $fresh = $event->fresh();
        $this->assertNull($fresh->failed_at);
        $this->assertNotNull($fresh->processed_at);
        $this->assertSame('credited', $fresh->result);
        $this->assertNull($fresh->last_error);
        $this->assertSame(110, $this->balance($user));

        // Replaying an event that already applied changes nothing.
        app(RazorpayWebhookProcessor::class)->replay($fresh);
        $this->assertSame(110, $this->balance($user));
        $this->assertNotNull($event->fresh()->processed_at);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->count());
    }

    public function test_the_job_propagates_exceptions_so_the_queue_retries(): void
    {
        $this->purchaseRow($this->buyer(), 'order_H');
        $event = app(RazorpayWebhookProcessor::class)->record('evt_h', json_decode($this->body('payment.authorized', 'pay_H', 'order_H', 'authorized'), true));
        Http::fake(['*' => Http::response([], 503)]);

        try {
            app()->call([new ProcessRazorpayWebhookEvent($event->id), 'handle']);
            $this->fail('The gateway error must reach the queue.');
        } catch (RazorpayGatewayException) {
            $this->assertNotNull($event->fresh()->last_error);
            $this->assertNull($event->fresh()->processed_at);
        }
    }

    public function test_a_deferred_event_stays_unprocessed_and_is_released_without_an_error(): void
    {
        $this->purchaseRow($this->buyer(), 'order_I');
        $event = app(RazorpayWebhookProcessor::class)->record('evt_i', json_decode($this->refundBody('refund.processed', 'rfnd_I', 'pay_I', 'order_I', 2000), true));

        $fake = new class extends SyncJob
        {
            public ?int $releasedWith = null;

            public function __construct() {}

            public function release($delay = 0): void
            {
                $this->releasedWith = (int) $delay;
            }

            public function attempts(): int
            {
                return 1;
            }
        };
        $job = (new ProcessRazorpayWebhookEvent($event->id))->setJob($fake);
        app()->call([$job, 'handle']);

        $fresh = $event->fresh();
        $this->assertNull($fresh->processed_at);
        $this->assertSame(RazorpayWebhookProcessor::DEFERRED, $fresh->result);
        $this->assertNull($fresh->last_error);
        $this->assertSame(60, $fake->releasedWith);
    }

    public function test_refund_created_links_the_local_row_but_never_regresses_a_finished_one(): void
    {
        [$user, $purchase] = $this->paidPurchase('order_J', 'pay_J');
        $local = $this->localRefund($purchase, 500, CoinPurchaseRefund::UNKNOWN);

        $this->webhook($this->refundBody('refund.created', 'rfnd_J', 'pay_J', 'order_J', 500, ['local_refund_id' => (string) $local->id]), 'evt_j1')->assertOk();

        $row = $local->fresh();
        $this->assertSame('rfnd_J', $row->provider_refund_id);
        $this->assertSame('created', $row->provider_status);
        $this->assertSame(CoinPurchaseRefund::UNKNOWN, $row->status);
        $this->assertSame('refund_linked', PaymentWebhookEvent::query()->where('event_id', 'evt_j1')->value('result'));
        // No coin movement for refund.created.
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(0, $purchase->fresh()->refunded_minor);

        $this->webhook($this->refundBody('refund.processed', 'rfnd_J', 'pay_J', 'order_J', 500), 'evt_j2')->assertOk();
        $this->assertSame(CoinPurchaseRefund::PROCESSED, $local->fresh()->status);

        // A late refund.created never moves a processed row back.
        $this->webhook($this->refundBody('refund.created', 'rfnd_J', 'pay_J', 'order_J', 501, ['local_refund_id' => (string) $local->id]), 'evt_j3')->assertOk();
        $this->assertSame(CoinPurchaseRefund::PROCESSED, $local->fresh()->status);
        $this->assertSame('processed', $local->fresh()->provider_status);
        $this->assertSame('ignored_refund_already_final', PaymentWebhookEvent::query()->where('event_id', 'evt_j3')->value('result'));
    }

    public function test_dispute_states_pause_spending_and_a_closed_dispute_is_never_reopened_by_a_late_event(): void
    {
        [$user, $purchase] = $this->paidPurchase('order_K', 'pay_K');
        $holds = app(EarningsHoldService::class);

        foreach ([['payment.dispute.created', 'open'], ['payment.dispute.under_review', 'under_review'], ['payment.dispute.action_required', 'action_required']] as $n => [$event, $expected]) {
            $this->webhook($this->disputeBody($event, 'disp_K', 'pay_K'), 'evt_k'.$n)->assertOk();
            $this->assertSame($expected, $purchase->fresh()->dispute_status);
            $this->assertTrue($holds->spendingPaused($user));
        }

        $this->webhook($this->disputeBody('payment.dispute.closed', 'disp_K', 'pay_K'), 'evt_k_closed')->assertOk();
        $this->assertSame('closed', $purchase->fresh()->dispute_status);
        // Closed means admin review: spending is not resumed automatically.
        $this->assertTrue($holds->spendingPaused($user));

        foreach ([['payment.dispute.created', 'evt_k_late1'], ['payment.dispute.under_review', 'evt_k_late2'], ['payment.dispute.action_required', 'evt_k_late3']] as [$event, $id]) {
            $this->webhook($this->disputeBody($event, 'disp_K', 'pay_K'), $id)->assertOk();
            $this->assertSame('closed', $purchase->fresh()->dispute_status);
        }
        $this->assertSame(110, $this->balance($user));
    }

    public function test_a_purchase_from_another_razorpay_mode_is_never_touched(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_L', ['mode' => 'live']);
        Http::fake();

        $this->webhook($this->body('payment.captured', 'pay_L', 'order_L', 'captured'), 'evt_l1')->assertOk();
        $this->webhook($this->body('payment.authorized', 'pay_L', 'order_L', 'authorized'), 'evt_l2')->assertOk();
        $this->webhook($this->body('payment.failed', 'pay_L', 'order_L', 'failed'), 'evt_l3')->assertOk();

        Http::assertNothingSent();
        $this->assertSame(0, $this->balance($user));
        $this->assertSame('created', $purchase->fresh()->status);
        foreach (['evt_l1', 'evt_l2', 'evt_l3'] as $id) {
            $this->assertSame('mode_mismatch', PaymentWebhookEvent::query()->where('event_id', $id)->value('result'));
        }
    }

    public function test_the_member_page_update_is_broadcast_after_the_credit_commits_and_not_when_it_rolls_back(): void
    {
        Event::fake([MemberPageUpdated::class]);
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_M');

        try {
            DB::transaction(function () use ($purchase): void {
                app(CoinPurchaseService::class)->settle($purchase, 'pay_M_rolled_back');
                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }
        $this->assertCount(0, $this->walletUpdates());
        $this->assertSame(0, $this->balance($user));

        $this->webhook($this->body('payment.captured', 'pay_M', 'order_M', 'captured'), 'evt_m')->assertOk();

        // The notification service sends its own update; exactly one wallet update comes from the credit.
        $updates = $this->walletUpdates();
        $this->assertCount(1, $updates);
        $this->assertSame($user->id, $updates->first()[0]->userId);
        $this->assertSame(['wallet', 'notifications'], $updates->first()[0]->resources);
    }

    // ------------------------------------------------------------------ helpers

    /** @return Collection<int, array<int, MemberPageUpdated>> */
    private function walletUpdates(): Collection
    {
        return Event::dispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => in_array('wallet', $event->resources, true));
    }

    private function buyer(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true])->save();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user->fresh();
    }

    private function package(): CoinPackage
    {
        return CoinPackage::query()->first() ?? CoinPackage::query()->create([
            'code' => 'STARTER', 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1, 'promotional_label' => null,
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function purchaseRow(User $user, string $orderId, array $extra = []): CoinPurchase
    {
        static $n = 0;
        $n++;
        $package = $this->package();

        return CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'queue-key-'.$n, 'provider' => 'razorpay', 'provider_order_id' => $orderId, 'status' => 'created',
            ...$extra,
        ]);
    }

    /** @return array{0: User, 1: CoinPurchase} */
    private function paidPurchase(string $orderId, string $paymentId): array
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, $orderId);
        $this->webhook($this->body('payment.captured', $paymentId, $orderId, 'captured'), 'evt_seed_'.$orderId)->assertOk();
        $this->assertSame(110, $this->balance($user));

        return [$user, $purchase->fresh()];
    }

    private function localRefund(CoinPurchase $purchase, int $amount, string $status): CoinPurchaseRefund
    {
        return CoinPurchaseRefund::query()->create([
            'coin_purchase_id' => $purchase->id, 'idempotency_key' => 'queue-refund-'.$purchase->id, 'amount_minor' => $amount,
            'reason' => 'Test refund reason', 'status' => $status,
        ]);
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

    private function body(string $event, string $paymentId, string $orderId, string $status): string
    {
        $payload = ['payment' => ['entity' => $this->payment($paymentId, $orderId, $status)]];
        if ($event === 'order.paid') {
            $payload['order'] = ['entity' => ['id' => $orderId, 'amount' => 2000, 'amount_paid' => 2000, 'currency' => 'INR', 'status' => 'paid']];
        }

        return json_encode(['event' => $event, 'payload' => $payload], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, string> $notes */
    private function refundBody(string $event, string $refundId, string $paymentId, string $orderId, int $amount, array $notes = []): string
    {
        return json_encode(['event' => $event, 'payload' => [
            'refund' => ['entity' => ['id' => $refundId, 'payment_id' => $paymentId, 'amount' => $amount, 'currency' => 'INR', 'status' => 'processed', 'notes' => $notes]],
            'payment' => ['entity' => $this->payment($paymentId, $orderId, 'refunded')],
        ]], JSON_THROW_ON_ERROR);
    }

    private function disputeBody(string $event, string $disputeId, string $paymentId): string
    {
        return json_encode(['event' => $event, 'payload' => [
            'payment' => ['entity' => ['id' => $paymentId, 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured']],
            'dispute' => ['entity' => ['id' => $disputeId, 'payment_id' => $paymentId, 'amount' => 2000, 'currency' => 'INR', 'status' => 'open', 'phase' => 'chargeback', 'reason_code' => 'fraud']],
        ]], JSON_THROW_ON_ERROR);
    }

    private function webhook(string $body, string $eventId, ?string $signature = null): TestResponse
    {
        return $this->call('POST', '/api/v1/payments/razorpay/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_RAZORPAY_EVENT_ID' => $eventId,
            'HTTP_X_RAZORPAY_SIGNATURE' => $signature ?? hash_hmac('sha256', $body, self::WEBHOOK_SECRET),
        ], $body);
    }
}
