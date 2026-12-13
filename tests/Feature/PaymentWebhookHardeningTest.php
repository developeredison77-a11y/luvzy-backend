<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessRazorpayWebhookEvent;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\CoinPurchaseRefundService;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Payment hardening (review/security fixes P1-P9): refunds, duplicate payments, deferred refunds, disputes,
 * after-commit notifications and the concurrency fallbacks. Amounts: one 2000 paise / 110 coin purchase.
 */
final class PaymentWebhookHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const KEY_SECRET = 'hardening_key_secret';

    private const WEBHOOK_SECRET = 'hardening_webhook_secret';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(NotificationTemplateSeeder::class);
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => self::KEY_SECRET, 'webhook_secret' => self::WEBHOOK_SECRET,
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
        ]]);
    }

    protected function tearDown(): void
    {
        WalletAccount::clearBootedModels();
        WalletLedgerEntry::clearBootedModels();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ P1

    public function test_p1_a_refund_of_another_payment_on_a_credited_order_never_claws_back_coins(): void
    {
        [$user, $purchase] = $this->paidPurchase('order_P1', 'pay_B');

        // Payment A (failed / late-authorized) on the same order is refunded: it is not the payment that credited the purchase.
        $this->webhook($this->refundBody('rfnd_A', 'pay_A', 'order_P1', 2000), 'evt_p1')->assertOk();

        $fresh = $purchase->fresh();
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(0, $fresh->refunded_minor);
        $this->assertSame(0, $fresh->coins_clawed_back);
        $this->assertSame('paid', $fresh->status);
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund')->count());
        $this->assertSame('refund_of_other_payment', PaymentWebhookEvent::query()->where('event_id', 'evt_p1')->value('result'));
        $this->assertNotNull(PaymentWebhookEvent::query()->where('event_id', 'evt_p1')->value('processed_at'));

        // The refund of the payment that did credit the purchase still claws back.
        $this->webhook($this->refundBody('rfnd_B', 'pay_B', 'order_P1', 2000), 'evt_p1_b')->assertOk();
        $this->assertSame(0, $this->balance($user));
        $this->assertSame('refunded', $purchase->fresh()->status);
    }

    // ------------------------------------------------------------------ P2

    public function test_p2_a_second_payment_for_a_credited_order_is_reported_as_duplicate_payment_not_credited(): void
    {
        [$user, $purchase] = $this->paidPurchase('order_P2', 'pay_FIRST');

        $this->webhook($this->capturedBody('order_P2', 'pay_SECOND'), 'evt_p2')->assertOk();
        // The same duplicate delivered under another event id is recorded once.
        $this->webhook($this->capturedBody('order_P2', 'pay_SECOND', 'order.paid'), 'evt_p2_again')->assertOk();
        // The payment that did credit it keeps reporting `credited`.
        $this->webhook($this->capturedBody('order_P2', 'pay_FIRST', 'order.paid'), 'evt_p2_first')->assertOk();

        $fresh = $purchase->fresh();
        $this->assertSame('duplicate_payment', PaymentWebhookEvent::query()->where('event_id', 'evt_p2')->value('result'));
        $this->assertSame('duplicate_payment', PaymentWebhookEvent::query()->where('event_id', 'evt_p2_again')->value('result'));
        $this->assertSame('credited', PaymentWebhookEvent::query()->where('event_id', 'evt_p2_first')->value('result'));
        $this->assertSame(['pay_SECOND'], $fresh->duplicate_payment_ids);
        $this->assertSame('pay_FIRST', $fresh->provider_payment_id);
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->count());
    }

    public function test_p2_verify_with_a_different_payment_on_a_credited_order_records_it_and_never_calls_razorpay(): void
    {
        [$user, $purchase] = $this->paidPurchase('order_P2V', 'pay_FIRST');
        Http::fake();

        $this->actingAs($user)->postJson("/api/v1/wallet/orders/{$purchase->id}/verify", $this->verifyPayload('order_P2V', 'pay_SECOND'))
            ->assertOk()->assertJsonPath('data.order.status', 'paid')->assertJsonPath('data.wallet.balance', 110);
        // Verifying the very payment that credited it is not a duplicate.
        $this->postJson("/api/v1/wallet/orders/{$purchase->id}/verify", $this->verifyPayload('order_P2V', 'pay_FIRST'))->assertOk();

        Http::assertNothingSent();
        $this->assertSame(['pay_SECOND'], $purchase->fresh()->duplicate_payment_ids);
        $this->assertSame('pay_FIRST', $purchase->fresh()->provider_payment_id);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->count());
    }

    public function test_p2_an_authorized_payment_is_not_captured_when_the_purchase_was_credited_in_the_meantime(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_P2C');
        Http::fake(function (Request $request) use ($purchase) {
            if ($request->method() === 'GET') {
                // The webhook credits the order (with another payment) while verify is still looking at this one.
                $purchase->forceFill(['status' => 'paid', 'provider_payment_id' => 'pay_FIRST', 'paid_at' => now()])->save();

                return Http::response($this->payment('pay_SECOND', 'order_P2C', 'authorized'));
            }

            return Http::response($this->payment('pay_SECOND', 'order_P2C', 'captured'));
        });

        $this->actingAs($user)->postJson("/api/v1/wallet/orders/{$purchase->id}/verify", $this->verifyPayload('order_P2C', 'pay_SECOND'))->assertOk();

        Http::assertSentCount(1); // only the fetch, never the capture
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
        $this->assertSame(['pay_SECOND'], $purchase->fresh()->duplicate_payment_ids);
        $this->assertSame('pay_FIRST', $purchase->fresh()->provider_payment_id);
    }

    public function test_p2_a_payment_id_already_attached_to_another_purchase_answers_200_mismatch_instead_of_a_500(): void
    {
        $this->paidPurchase('order_P2X', 'pay_TAKEN');
        $other = $this->buyer();
        $second = $this->purchaseRow($other, 'order_P2Y');

        $this->webhook($this->capturedBody('order_P2Y', 'pay_TAKEN'), 'evt_p2_taken')->assertOk()->assertJsonPath('status', 'accepted');

        $this->assertSame('mismatch', PaymentWebhookEvent::query()->where('event_id', 'evt_p2_taken')->value('result'));
        $this->assertSame('created', $second->fresh()->status);
        $this->assertNull($second->fresh()->provider_payment_id);
        $this->assertSame(0, $this->balance($other));
    }

    // ------------------------------------------------------------------ P3

    public function test_p3_refund_processed_settles_an_unknown_local_refund_found_by_notes_and_frees_its_reservation(): void
    {
        [, $purchase] = $this->paidPurchase('order_P3', 'pay_P3');
        // The gateway response was lost: no provider refund id is stored and the amount is reserved.
        $local = $this->localRefund($purchase, 500, CoinPurchaseRefund::UNKNOWN);
        $service = app(CoinPurchaseRefundService::class);
        $this->assertSame(1500, $service->refundableMinor($purchase->fresh(), $service->refundsFor($purchase)));

        $this->webhook($this->refundBody('rfnd_P3', 'pay_P3', 'order_P3', 500, ['local_refund_id' => (string) $local->id]), 'evt_p3')->assertOk();

        $fresh = $purchase->fresh();
        $row = $local->fresh();
        $this->assertSame(CoinPurchaseRefund::PROCESSED, $row->status);
        $this->assertSame('rfnd_P3', $row->provider_refund_id);
        $this->assertSame('processed', $row->displayState($fresh));
        $this->assertSame(500, $fresh->refunded_minor);
        // 2000 - 500 settled = 1500: the amount is counted once, not 1000.
        $this->assertSame(1500, $service->refundableMinor($fresh, $service->refundsFor($fresh)));

        // The stored event payload keeps the local id but no other notes.
        $payload = PaymentWebhookEvent::query()->where('event_id', 'evt_p3')->firstOrFail()->payload;
        $this->assertSame($local->id, $payload['payload']['refund']['entity']['local_refund_id']);
        $this->assertArrayNotHasKey('notes', $payload['payload']['refund']['entity']);
    }

    public function test_p3_refund_processed_also_settles_a_requested_row_found_by_the_provider_refund_id(): void
    {
        [, $purchase] = $this->paidPurchase('order_P3B', 'pay_P3B');
        $local = $this->localRefund($purchase, 500, CoinPurchaseRefund::REQUESTED, 'rfnd_P3B');

        $this->webhook($this->refundBody('rfnd_P3B', 'pay_P3B', 'order_P3B', 500), 'evt_p3b')->assertOk();
        $this->webhook($this->refundBody('rfnd_P3B', 'pay_P3B', 'order_P3B', 500), 'evt_p3b_dup')->assertOk();

        $this->assertSame(CoinPurchaseRefund::PROCESSED, $local->fresh()->status);
        $this->assertSame(500, $purchase->fresh()->refunded_minor);
    }

    public function test_p3_refund_failed_fails_the_local_row_releases_the_reservation_and_leaves_coins_alone(): void
    {
        [$user, $purchase] = $this->paidPurchase('order_P3F', 'pay_P3F');
        $local = $this->localRefund($purchase, 500, CoinPurchaseRefund::CREATING);
        $service = app(CoinPurchaseRefundService::class);
        $this->assertSame(1500, $service->refundableMinor($purchase->fresh(), $service->refundsFor($purchase)));

        $this->webhook($this->refundBody('rfnd_P3F', 'pay_P3F', 'order_P3F', 500, ['local_refund_id' => (string) $local->id], 'refund.failed'), 'evt_p3f')->assertOk();

        $row = $local->fresh();
        $fresh = $purchase->fresh();
        $this->assertSame(CoinPurchaseRefund::FAILED, $row->status);
        $this->assertSame('rfnd_P3F', $row->provider_refund_id);
        $this->assertSame('failed', $row->displayState($fresh));
        $this->assertSame(2000, $service->refundableMinor($fresh, $service->refundsFor($fresh)));
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(0, $fresh->refunded_minor);
        $this->assertSame('paid', $fresh->status);
        $this->assertSame('refund_failed', PaymentWebhookEvent::query()->where('event_id', 'evt_p3f')->value('result'));
    }

    public function test_p3_refund_failed_for_an_unknown_refund_or_an_already_applied_one_changes_nothing(): void
    {
        [, $purchase] = $this->paidPurchase('order_P3G', 'pay_P3G');

        $this->webhook($this->refundBody('rfnd_NOPE', 'pay_P3G', 'order_P3G', 500, [], 'refund.failed'), 'evt_p3g_unknown')->assertOk();
        $this->assertSame('unknown_refund', PaymentWebhookEvent::query()->where('event_id', 'evt_p3g_unknown')->value('result'));

        $local = $this->localRefund($purchase, 500, CoinPurchaseRefund::REQUESTED, 'rfnd_DONE');
        $this->webhook($this->refundBody('rfnd_DONE', 'pay_P3G', 'order_P3G', 500), 'evt_p3g_done')->assertOk();
        $this->webhook($this->refundBody('rfnd_DONE', 'pay_P3G', 'order_P3G', 500, [], 'refund.failed'), 'evt_p3g_late_fail')->assertOk();

        $this->assertSame(CoinPurchaseRefund::PROCESSED, $local->fresh()->status);
        $this->assertSame('ignored_refund_already_applied', PaymentWebhookEvent::query()->where('event_id', 'evt_p3g_late_fail')->value('result'));
        $this->assertSame(500, $purchase->fresh()->refunded_minor);
    }

    // ------------------------------------------------------------------ P4

    public function test_p4_a_refund_that_outruns_its_payment_is_not_marked_processed_and_is_retried_later(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, 'order_P4');
        $refund = $this->refundBody('rfnd_P4', 'pay_P4', 'order_P4', 2000);

        $this->webhook($refund, 'evt_p4')->assertOk()->assertJsonPath('status', 'accepted');

        $event = PaymentWebhookEvent::query()->where('event_id', 'evt_p4')->firstOrFail();
        $this->assertNull($event->processed_at);
        $this->assertSame('deferred_not_credited', $event->result);
        $this->assertSame('created', $purchase->fresh()->status);
        $this->assertSame(0, $this->balance($user));

        // The payment is credited, then the released job comes back (a redelivery meanwhile is dropped: the job is still pending).
        $this->webhook($this->capturedBody('order_P4', 'pay_P4'), 'evt_p4_paid')->assertOk();
        $this->assertSame(110, $this->balance($user));
        app()->call([new ProcessRazorpayWebhookEvent($event->id), 'handle']);

        $this->assertNotNull($event->fresh()->processed_at);
        $this->assertSame('refunded', $event->fresh()->result);
        $this->assertSame(0, $this->balance($user));
        $this->assertSame('refunded', $purchase->fresh()->status);
    }

    // ------------------------------------------------------------------ P5

    public function test_p5_the_coins_added_notification_is_written_after_the_webhook_transaction_commits(): void
    {
        $user = $this->buyer();
        $this->purchaseRow($user, 'order_P5');
        $baseline = DB::transactionLevel();
        $levels = [];
        UserNotification::creating(function () use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });

        $this->webhook($this->capturedBody('order_P5', 'pay_P5'), 'evt_p5')->assertOk();

        $this->assertSame([$baseline], $levels, 'exactly one notification, written outside the webhook and settle transactions');
        $this->assertSame(1, UserNotification::query()->where('user_id', $user->id)->where('type', 'wallet.coins_added')->count());
        UserNotification::clearBootedModels();
    }

    // ------------------------------------------------------------------ P6

    public function test_p6_wallet_creation_falls_back_to_the_existing_row_when_the_insert_loses_the_race(): void
    {
        $user = $this->buyer();
        $existing = WalletAccount::query()->forceCreate(['user_id' => $user->id, 'asset_type' => 'coins', 'unit_code' => 'COIN', 'is_active' => true]);
        $hidden = false;
        // The first (non-locking) read misses the row, as a REPEATABLE READ snapshot would; the insert then violates the unique index.
        WalletAccount::addGlobalScope('hide-once', function (Builder $builder) use (&$hidden): void {
            if (! $hidden) {
                $hidden = true;
                $builder->whereRaw('1 = 0');
            }
        });

        $wallet = app(MemberWalletService::class)->coinWallet($user);

        $this->assertSame($existing->id, $wallet->id);
        $this->assertSame(1, WalletAccount::query()->where('user_id', $user->id)->count());
    }

    public function test_p6_a_ledger_posting_that_loses_the_idempotency_race_returns_the_committed_entry(): void
    {
        $user = $this->buyer();
        $wallet = app(MemberWalletService::class)->coinWallet($user);
        $committed = app(MemberWalletService::class)->credit($wallet, 50, 'p6-key', 'test', '1', 'First');
        $hidden = false;
        WalletLedgerEntry::addGlobalScope('hide-once', function (Builder $builder) use (&$hidden): void {
            if (! $hidden) {
                $hidden = true;
                $builder->whereRaw('1 = 0');
            }
        });

        $replayed = app(MemberWalletService::class)->credit($wallet->fresh(), 50, 'p6-key', 'test', '1', 'First');

        $this->assertSame($committed->id, $replayed->id);
        $this->assertSame(1, WalletLedgerEntry::query()->count());
        $this->assertSame(50, $this->balance($user));
    }

    // ------------------------------------------------------------------ P7

    public function test_p7_a_gateway_failure_never_overwrites_an_order_a_concurrent_replay_already_attached(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, null, 'order-key-p7-00000001');
        $package = CoinPackage::query()->firstOrFail();
        Http::fake(function () use ($purchase) {
            // A concurrent replay attached its order while this request was waiting on the gateway.
            $purchase->forceFill(['provider_order_id' => 'order_WINNER', 'status' => 'created'])->save();

            return Http::response(['error' => ['code' => 'SERVER_ERROR']], 500);
        });

        $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'order-key-p7-00000001'])->assertStatus(502);

        $fresh = $purchase->fresh();
        $this->assertSame('order_WINNER', $fresh->provider_order_id);
        $this->assertSame('created', $fresh->status);
        $this->assertNull($fresh->failure_code);
    }

    public function test_p7_a_gateway_failure_on_an_order_less_purchase_is_still_recorded(): void
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, null, 'order-key-p7b-0000001');
        $package = CoinPackage::query()->firstOrFail();
        Http::fake(['*' => Http::response([], 500)]);

        $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'order-key-p7b-0000001'])->assertStatus(502);

        $this->assertSame('failed', $purchase->fresh()->status);
        $this->assertSame('gateway_error', $purchase->fresh()->failure_code);
        $this->assertSame('gateway', $purchase->fresh()->failure_source);
    }

    // ------------------------------------------------------------------ P8 (record side; the admin label is tested in AdminPaymentHardeningTest)

    public function test_p8_failure_source_distinguishes_member_reported_from_gateway_reported_failures(): void
    {
        $user = $this->buyer();
        $member = $this->purchaseRow($user, 'order_P8A');
        $gateway = $this->purchaseRow($user, 'order_P8B');

        $this->actingAs($user)->postJson("/api/v1/wallet/orders/{$member->id}/failure", ['reason' => 'failed', 'description' => 'Card declined'])->assertOk();
        $this->webhook(json_encode(['event' => 'payment.failed', 'payload' => ['payment' => ['entity' => [
            'id' => 'pay_F', 'order_id' => 'order_P8B', 'error_code' => 'BAD_REQUEST_ERROR', 'error_description' => 'Declined',
        ]]]], JSON_THROW_ON_ERROR), 'evt_p8')->assertOk();

        $this->assertSame('member', $member->fresh()->failure_source);
        $this->assertSame('gateway', $gateway->fresh()->failure_source);
    }

    // ------------------------------------------------------------------ P9

    public function test_p9_dispute_events_are_recorded_against_the_purchase_without_moving_coins(): void
    {
        [$user, $purchase] = $this->paidPurchase('order_P9', 'pay_P9');

        $this->webhook($this->disputeBody('payment.dispute.created', 'disp_1', 'pay_P9', 'open'), 'evt_p9_created')->assertOk();
        $opened = $purchase->fresh();
        $this->assertSame('open', $opened->dispute_status);
        $this->assertSame('disp_1', $opened->dispute_id);
        $this->assertNotNull($opened->disputed_at);
        $this->assertSame('dispute_recorded', PaymentWebhookEvent::query()->where('event_id', 'evt_p9_created')->value('result'));

        $this->webhook($this->disputeBody('payment.dispute.lost', 'disp_1', 'pay_P9', 'lost'), 'evt_p9_lost')->assertOk();
        $this->assertSame('lost', $purchase->fresh()->dispute_status);

        // A late `created` never reopens a decided dispute.
        $this->webhook($this->disputeBody('payment.dispute.created', 'disp_1', 'pay_P9', 'open'), 'evt_p9_late')->assertOk();
        $this->assertSame('lost', $purchase->fresh()->dispute_status);

        $won = $this->paidPurchase('order_P9W', 'pay_P9W')[1];
        $this->webhook($this->disputeBody('payment.dispute.won', 'disp_2', 'pay_P9W', 'won'), 'evt_p9_won')->assertOk();
        $this->assertSame('won', $won->fresh()->dispute_status);

        // No coin, ledger or status movement for any of it.
        $this->assertSame(110, $this->balance($user));
        $this->assertSame('paid', $purchase->fresh()->status);
        $this->assertSame(0, $purchase->fresh()->refunded_minor);
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund')->count());
    }

    public function test_p9_a_dispute_for_an_unknown_payment_is_acknowledged_and_changes_nothing(): void
    {
        [, $purchase] = $this->paidPurchase('order_P9U', 'pay_P9U');

        $this->webhook($this->disputeBody('payment.dispute.created', 'disp_9', 'pay_UNKNOWN', 'open'), 'evt_p9_unknown')->assertOk();

        $this->assertSame('unknown_payment', PaymentWebhookEvent::query()->where('event_id', 'evt_p9_unknown')->value('result'));
        $this->assertNull($purchase->fresh()->dispute_status);
    }

    // ================================================================== helpers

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

    private function purchaseRow(User $user, ?string $orderId, ?string $key = null): CoinPurchase
    {
        static $n = 0;
        $n++;
        $package = $this->package();

        return CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => $key ?? 'hardening-key-'.$n, 'provider' => 'razorpay', 'provider_order_id' => $orderId, 'status' => 'created',
        ]);
    }

    /** @return array{0: User, 1: CoinPurchase} Credited through a signed webhook by $paymentId. */
    private function paidPurchase(string $orderId, string $paymentId): array
    {
        $user = $this->buyer();
        $purchase = $this->purchaseRow($user, $orderId);
        $this->webhook($this->capturedBody($orderId, $paymentId), 'evt_seed_'.$orderId)->assertOk();
        $this->assertSame(110, $this->balance($user));

        return [$user, $purchase->fresh()];
    }

    private function localRefund(CoinPurchase $purchase, int $amount, string $status, ?string $providerRefundId = null): CoinPurchaseRefund
    {
        static $n = 0;
        $n++;

        return CoinPurchaseRefund::query()->create([
            'coin_purchase_id' => $purchase->id, 'idempotency_key' => 'local-refund-'.$n, 'amount_minor' => $amount,
            'reason' => 'Test refund reason', 'status' => $status, 'provider_refund_id' => $providerRefundId,
        ]);
    }

    private function balance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }

    /** @return array<string, string> */
    private function verifyPayload(string $orderId, string $paymentId): array
    {
        return [
            'razorpay_order_id' => $orderId,
            'razorpay_payment_id' => $paymentId,
            'razorpay_signature' => hash_hmac('sha256', $orderId.'|'.$paymentId, self::KEY_SECRET),
        ];
    }

    /** @return array<string, mixed> */
    private function payment(string $paymentId, string $orderId, string $status): array
    {
        return ['id' => $paymentId, 'order_id' => $orderId, 'amount' => 2000, 'currency' => 'INR', 'status' => $status];
    }

    private function capturedBody(string $orderId, string $paymentId, string $event = 'payment.captured'): string
    {
        return json_encode(['event' => $event, 'payload' => ['payment' => ['entity' => $this->payment($paymentId, $orderId, 'captured')]]], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, string> $notes */
    private function refundBody(string $refundId, string $paymentId, string $orderId, int $amount, array $notes = [], string $event = 'refund.processed'): string
    {
        return json_encode(['event' => $event, 'payload' => [
            'refund' => ['entity' => ['id' => $refundId, 'payment_id' => $paymentId, 'amount' => $amount, 'currency' => 'INR', 'status' => $event === 'refund.failed' ? 'failed' : 'processed', 'notes' => $notes === [] ? [] : $notes + ['purchase_id' => '1', 'customer' => 'must-not-be-stored']]],
            'payment' => ['entity' => $this->payment($paymentId, $orderId, 'refunded')],
        ]], JSON_THROW_ON_ERROR);
    }

    private function disputeBody(string $event, string $disputeId, string $paymentId, string $status): string
    {
        return json_encode(['event' => $event, 'payload' => [
            'payment' => ['entity' => ['id' => $paymentId, 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured', 'email' => 'private@example.test']],
            'dispute' => ['entity' => ['id' => $disputeId, 'payment_id' => $paymentId, 'amount' => 2000, 'currency' => 'INR', 'status' => $status, 'phase' => 'chargeback', 'reason_code' => 'fraud']],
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
