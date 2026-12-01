<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class RazorpayCoinPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private const KEY_SECRET = 'test_key_secret_value';

    private const WEBHOOK_SECRET = 'test_webhook_secret_value';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureRazorpay();
    }

    public function test_order_creation_calls_razorpay_once_and_returns_the_checkout_without_secrets(): void
    {
        $user = $this->member(['phone_number' => '+919999999999']);
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_ABC123', 'amount' => 2000, 'currency' => 'INR'])]);

        $response = $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'order-key-0000001'])
            ->assertCreated()
            ->assertJsonPath('data.order.status', 'created')
            ->assertJsonPath('data.order.package_name', 'Starter')
            ->assertJsonPath('data.order.coins', 110)
            ->assertJsonPath('data.order.amount_minor', 2000)
            ->assertJsonPath('data.order.price', '20.00')
            ->assertJsonPath('data.order.currency', 'INR')
            ->assertJsonPath('data.order.paid_at', null)
            ->assertJsonPath('data.checkout.key', 'rzp_test_publicid')
            ->assertJsonPath('data.checkout.order_id', 'order_ABC123')
            ->assertJsonPath('data.checkout.amount', 2000)
            ->assertJsonPath('data.checkout.name', 'Luvzy')
            ->assertJsonPath('data.checkout.description', 'Starter · 110 coins')
            ->assertJsonPath('data.checkout.prefill.name', $user->name)
            ->assertJsonPath('data.checkout.prefill.contact', '+919999999999');
        $purchaseId = $response->json('data.order.id');
        $response->assertJsonPath('data.checkout.notes.purchase_id', (string) $purchaseId);
        $this->assertStringNotContainsString(self::KEY_SECRET, $response->getContent());

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($purchaseId, $user): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.razorpay.com/v1/orders'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('rzp_test_publicid:'.self::KEY_SECRET))
                && $request['amount'] === 2000
                && $request['currency'] === 'INR'
                && $request['receipt'] === 'lvz_cp_'.$purchaseId
                && $request['notes'] === ['purchase_id' => (string) $purchaseId, 'user_id' => (string) $user->id];
        });
        $this->assertDatabaseHas('coin_purchases', ['id' => $purchaseId, 'user_id' => $user->id, 'provider_order_id' => 'order_ABC123', 'total_coins' => 110, 'status' => 'created']);
        $this->assertSame(0, $this->balance($user));
    }

    public function test_replaying_the_same_idempotency_key_returns_the_same_order_without_calling_razorpay_again(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_ABC123', 'amount' => 2000, 'currency' => 'INR'])]);
        $payload = ['package_id' => $package->id, 'idempotency_key' => 'order-key-0000002'];

        $first = $this->actingAs($user)->postJson('/api/v1/wallet/orders', $payload)->assertCreated()->json('data');
        $second = $this->postJson('/api/v1/wallet/orders', $payload)->assertCreated()->json('data');

        $this->assertSame($first['order']['id'], $second['order']['id']);
        $this->assertSame('order_ABC123', $second['checkout']['order_id']);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('coin_purchases', 1);

        $other = $this->package(['code' => 'OTHER', 'name' => 'Other']);
        $this->postJson('/api/v1/wallet/orders', ['package_id' => $other->id, 'idempotency_key' => 'order-key-0000002'])
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        Http::assertSentCount(1);
    }

    public function test_the_same_key_may_be_used_by_different_members(): void
    {
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::sequence()
            ->push(['id' => 'order_ONE', 'amount' => 2000, 'currency' => 'INR'])
            ->push(['id' => 'order_TWO', 'amount' => 2000, 'currency' => 'INR'])]);

        $this->actingAs($this->member())->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'shared-key-0000001'])->assertCreated();
        $this->actingAs($this->member())->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'shared-key-0000001'])->assertCreated();

        $this->assertDatabaseCount('coin_purchases', 2);
    }

    public function test_orders_return_503_when_payments_are_not_configured_and_never_call_razorpay(): void
    {
        config(['services.razorpay.key_id' => '', 'services.razorpay.key_secret' => '']);
        Http::fake();
        $package = $this->package();

        $this->actingAs($this->member())->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'order-key-0000003'])
            ->assertStatus(503)->assertJsonPath('message', 'Payments are not configured yet.');

        Http::assertNothingSent();
        $this->assertDatabaseCount('coin_purchases', 0);
    }

    public function test_gateway_failure_returns_502_marks_the_order_failed_and_a_retry_with_the_same_key_succeeds(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::sequence()
            ->push(['error' => ['code' => 'SERVER_ERROR', 'description' => 'down']], 500)
            ->push(['id' => 'order_RETRY1', 'amount' => 2000, 'currency' => 'INR'])]);
        $payload = ['package_id' => $package->id, 'idempotency_key' => 'order-key-0000004'];

        $this->actingAs($user)->postJson('/api/v1/wallet/orders', $payload)->assertStatus(502);
        $this->assertDatabaseHas('coin_purchases', ['user_id' => $user->id, 'status' => 'failed', 'failure_code' => 'gateway_error', 'provider_order_id' => null]);
        $this->assertSame(0, $this->balance($user));
        $this->assertSame(0, WalletLedgerEntry::query()->count());

        $this->postJson('/api/v1/wallet/orders', $payload)->assertCreated()
            ->assertJsonPath('data.order.status', 'created')
            ->assertJsonPath('data.checkout.order_id', 'order_RETRY1');
        $this->assertDatabaseCount('coin_purchases', 1);
    }

    public function test_inactive_unavailable_or_unknown_packages_are_rejected(): void
    {
        Http::fake();
        $user = $this->member();
        $inactive = $this->package(['code' => 'OFF', 'is_active' => false]);
        $future = $this->package(['code' => 'FUTURE', 'available_from' => now()->addDay()->toDateString()]);
        $expired = $this->package(['code' => 'EXPIRED', 'available_until' => now()->subDay()->toDateString()]);

        foreach ([$inactive->id, $future->id, $expired->id, 9999] as $index => $packageId) {
            $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $packageId, 'idempotency_key' => 'unavailable-key-00'.$index])
                ->assertUnprocessable()->assertJsonValidationErrors('package_id');
        }
        $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $inactive->id])->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $inactive->id, 'idempotency_key' => 'client-price-00001', 'amount' => 1])->assertUnprocessable()->assertJsonValidationErrors('amount');

        Http::assertNothingSent();
        $this->assertDatabaseCount('coin_purchases', 0);
    }

    public function test_zero_negative_huge_and_malformed_package_ids_and_idempotency_keys_are_rejected_before_any_gateway_call(): void
    {
        Http::fake();
        // Validation is under test here, not the order throttle (22 requests would reach it).
        $this->withoutMiddleware(ThrottleRequests::class);
        $user = $this->member();
        $package = $this->package();

        foreach ([0, -1, -9999, PHP_INT_MAX, '99999999999999999999', 'abc', '1; DROP TABLE coin_packages', 1.5, [1], ['id' => 1], null, ''] as $index => $packageId) {
            $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $packageId, 'idempotency_key' => 'bad-package-0000'.$index])
                ->assertUnprocessable()->assertJsonValidationErrors('package_id');
        }

        $badKeys = ['', 'short', str_repeat('k', 15), str_repeat('k', 65), 'has spaces in the key', 'semi;colon-key-0001', "new\nline-key-000001", 'quote\'key-00000001', ['array-key-00000001'], 123456789012345678];
        foreach ($badKeys as $key) {
            $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => $key])
                ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        }

        Http::assertNothingSent();
        $this->assertDatabaseCount('coin_purchases', 0);
    }

    public function test_order_endpoints_require_authentication(): void
    {
        $this->postJson('/api/v1/wallet/orders', [])->assertUnauthorized();
        $this->postJson('/api/v1/wallet/orders/1/verify', [])->assertUnauthorized();
        $this->postJson('/api/v1/wallet/orders/1/failure', [])->assertUnauthorized();
        $this->getJson('/api/v1/wallet/orders')->assertUnauthorized();
    }

    public function test_verify_credits_a_captured_payment_once_even_when_called_twice(): void
    {
        [$user, $purchase] = $this->orderedPurchase();
        Http::fake(['api.razorpay.com/v1/payments/pay_OK1' => Http::response($this->payment('captured'))]);

        $this->actingAs($user)->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase))
            ->assertOk()
            ->assertJsonPath('data.order.status', 'paid')
            ->assertJsonPath('data.wallet.balance', 110);
        $this->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase))
            ->assertOk()->assertJsonPath('data.wallet.balance', 110);

        $this->assertSame(110, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
        $this->assertDatabaseHas('wallet_ledger_entries', ['reference_type' => 'coin_purchase', 'reference_id' => (string) $purchase->id, 'direction' => 'credit', 'units' => 110]);
        $purchase->refresh();
        $this->assertSame('paid', $purchase->status);
        $this->assertSame('pay_OK1', $purchase->provider_payment_id);
        $this->assertNotNull($purchase->paid_at);
        $this->assertNotNull($purchase->wallet_ledger_entry_id);
        Http::assertSentCount(1);
    }

    public function test_verify_captures_an_authorized_payment_before_crediting(): void
    {
        [$user, $purchase] = $this->orderedPurchase();
        Http::fake([
            'api.razorpay.com/v1/payments/pay_OK1/capture' => Http::response($this->payment('captured')),
            'api.razorpay.com/v1/payments/pay_OK1' => Http::response($this->payment('authorized')),
        ]);

        $this->actingAs($user)->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase))
            ->assertOk()->assertJsonPath('data.order.status', 'paid');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.razorpay.com/v1/payments/pay_OK1/capture'
            && $request['amount'] === 2000 && $request['currency'] === 'INR');
        $this->assertSame(110, $this->balance($user));
    }

    public function test_verify_with_a_bad_signature_is_rejected_without_credit_or_gateway_calls(): void
    {
        [$user, $purchase] = $this->orderedPurchase();
        Http::fake();

        $this->actingAs($user)->postJson($this->verifyUrl($purchase), [...$this->verifyPayload($purchase), 'razorpay_signature' => str_repeat('a', 64)])
            ->assertUnprocessable()->assertJsonValidationErrors('razorpay_signature');
        // A valid signature for a different order id is also rejected.
        $this->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase, orderId: 'order_OTHER'))
            ->assertUnprocessable()->assertJsonValidationErrors('razorpay_order_id');

        Http::assertNothingSent();
        $this->assertSame(0, $this->balance($user));
        $this->assertSame('created', $purchase->fresh()->status);
    }

    public function test_verify_rejects_a_payment_whose_amount_currency_or_order_does_not_match(): void
    {
        [$user, $purchase] = $this->orderedPurchase();

        foreach ([['amount' => 100], ['currency' => 'USD'], ['order_id' => 'order_DIFFERENT']] as $override) {
            Http::fake(['api.razorpay.com/v1/payments/pay_OK1' => Http::response([...$this->payment('captured'), ...$override])]);
            $this->actingAs($user)->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase))
                ->assertUnprocessable()->assertJsonValidationErrors('razorpay_payment_id');
        }

        $this->assertSame(0, $this->balance($user));
        $this->assertSame('created', $purchase->fresh()->status);
    }

    public function test_verify_returns_202_while_the_payment_is_not_captured_or_the_gateway_is_unreachable(): void
    {
        [$user, $purchase] = $this->orderedPurchase();
        Http::fake(['api.razorpay.com/v1/payments/pay_OK1' => Http::response($this->payment('created'))]);

        $this->actingAs($user)->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase))
            ->assertStatus(202)->assertJsonPath('data.order.status', 'processing');

        Http::fake(['api.razorpay.com/v1/payments/pay_OK1' => Http::response([], 500)]);
        $this->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase))
            ->assertStatus(202)->assertJsonPath('data.order.status', 'processing');
        $this->assertSame(0, $this->balance($user));
    }

    public function test_another_member_cannot_verify_view_or_fail_someone_elses_order(): void
    {
        [, $purchase] = $this->orderedPurchase();
        $intruder = $this->member();
        Http::fake();

        $this->actingAs($intruder)->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase))->assertNotFound();
        $this->postJson("/api/v1/wallet/orders/{$purchase->id}/failure", ['reason' => 'failed'])->assertNotFound();
        $this->getJson("/api/v1/wallet/orders/{$purchase->id}")->assertNotFound();
        $this->getJson('/api/v1/wallet/orders')->assertOk()->assertJsonCount(0, 'data');

        Http::assertNothingSent();
        $this->assertSame(0, $this->balance($intruder));
    }

    public function test_client_failure_is_recorded_but_the_order_stays_retryable_and_never_overrides_a_paid_order(): void
    {
        [$user, $purchase] = $this->orderedPurchase();

        $this->actingAs($user)->postJson("/api/v1/wallet/orders/{$purchase->id}/failure", [
            'reason' => 'failed', 'code' => 'BAD_REQUEST_ERROR', 'description' => 'Card declined', 'razorpay_payment_id' => null,
        ])->assertOk()->assertJsonPath('data.order.status', 'created')->assertJsonPath('data.order.failure_reason', 'Card declined');
        $this->postJson("/api/v1/wallet/orders/{$purchase->id}/failure", ['reason' => 'cancelled'])
            ->assertOk()->assertJsonPath('data.order.failure_reason', 'Payment was cancelled.');
        $this->postJson("/api/v1/wallet/orders/{$purchase->id}/failure", ['reason' => 'nonsense'])->assertUnprocessable()->assertJsonValidationErrors('reason');

        Http::fake(['api.razorpay.com/v1/payments/pay_OK1' => Http::response($this->payment('captured'))]);
        $this->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase))->assertOk();
        $this->postJson("/api/v1/wallet/orders/{$purchase->id}/failure", ['reason' => 'failed', 'description' => 'late dismissal'])
            ->assertOk()->assertJsonPath('data.order.status', 'paid')->assertJsonPath('data.order.failure_reason', null);
    }

    public function test_webhook_rejects_bad_missing_or_unconfigured_signatures(): void
    {
        [, $purchase] = $this->orderedPurchase();
        $body = $this->capturedBody($purchase);

        $this->webhook($body, 'evt_1', signature: str_repeat('b', 64))->assertStatus(400);
        $this->webhook($body, 'evt_1', signature: '')->assertStatus(400);
        $this->webhook($body, 'evt_1', secret: 'wrong_secret')->assertStatus(400);
        config(['services.razorpay.webhook_secret' => '']);
        $this->webhook($body, 'evt_1', secret: '')->assertStatus(400);

        $this->assertDatabaseCount('payment_webhook_events', 0);
        $this->assertSame('created', $purchase->fresh()->status);
    }

    public function test_webhook_payment_captured_credits_once_even_after_verify_and_duplicate_events_are_ignored(): void
    {
        [$user, $purchase] = $this->orderedPurchase();
        Http::fake(['api.razorpay.com/v1/payments/pay_OK1' => Http::response($this->payment('captured'))]);
        $this->actingAs($user)->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase))->assertOk();
        $body = $this->capturedBody($purchase);

        $this->webhook($body, 'evt_capture_1')->assertOk();
        $this->webhook($body, 'evt_capture_1')->assertOk();
        $this->webhook($body, 'evt_capture_2')->assertOk();

        $this->assertSame(110, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->count());
        // evt_capture_2 carries the identical signed body: it is the same event, so only one row exists.
        $this->assertSame(1, PaymentWebhookEvent::query()->count());
        $this->assertNotNull(PaymentWebhookEvent::query()->where('event_id', 'evt_capture_1')->value('processed_at'));
    }

    public function test_webhook_alone_credits_a_purchase_and_order_paid_uses_the_same_idempotency_key(): void
    {
        [$user, $purchase] = $this->orderedPurchase();

        $this->webhook($this->capturedBody($purchase, event: 'order.paid'), 'evt_order_paid')->assertOk();
        $this->webhook($this->capturedBody($purchase), 'evt_captured_after')->assertOk();

        $this->assertSame(110, $this->balance($user));
        $this->assertSame('paid', $purchase->fresh()->status);
        $this->assertSame('pay_OK1', $purchase->fresh()->provider_payment_id);
    }

    public function test_webhook_with_a_mismatched_amount_or_unknown_order_does_not_credit(): void
    {
        [$user, $purchase] = $this->orderedPurchase();

        $this->webhook($this->capturedBody($purchase, amount: 100), 'evt_bad_amount')->assertOk();
        $unknown = $this->capturedBody($purchase);
        $this->webhook(str_replace('order_ABC123', 'order_UNKNOWN', $unknown), 'evt_unknown')->assertOk();

        $this->assertSame(0, $this->balance($user));
        $this->assertSame('mismatch', PaymentWebhookEvent::query()->where('event_id', 'evt_bad_amount')->value('result'));
        $this->assertSame('unknown_order', PaymentWebhookEvent::query()->where('event_id', 'evt_unknown')->value('result'));
    }

    public function test_webhook_payment_failed_is_recorded_but_cannot_downgrade_a_paid_purchase_and_does_not_store_personal_data(): void
    {
        [$user, $purchase] = $this->orderedPurchase();
        $body = json_encode(['event' => 'payment.failed', 'payload' => ['payment' => ['entity' => [
            'id' => 'pay_FAIL1', 'order_id' => 'order_ABC123', 'amount' => 2000, 'currency' => 'INR', 'status' => 'failed',
            'error_code' => 'BAD_REQUEST_ERROR', 'error_description' => 'Payment failed at bank', 'email' => 'secret@example.com', 'contact' => '+919999999999',
            'card' => ['last4' => '1234', 'network' => 'Visa'], 'notes' => ['purchase_id' => (string) $purchase->id],
        ]]]], JSON_THROW_ON_ERROR);

        $this->webhook($body, 'evt_failed_1')->assertOk();
        $purchase->refresh();
        $this->assertSame('failed', $purchase->status);
        $this->assertSame('BAD_REQUEST_ERROR', $purchase->failure_code);
        $this->assertSame('Payment failed at bank', $purchase->failure_reason);

        $stored = json_encode(PaymentWebhookEvent::query()->where('event_id', 'evt_failed_1')->firstOrFail()->payload);
        $this->assertStringNotContainsString('secret@example.com', $stored);
        $this->assertStringNotContainsString('1234', $stored);
        $this->assertStringNotContainsString('+919999999999', $stored);

        // The member retries the same order and pays: the captured event still credits.
        $this->webhook($this->capturedBody($purchase), 'evt_captured_retry')->assertOk();
        $this->assertSame(110, $this->balance($user));
        $this->webhook($body, 'evt_failed_2')->assertOk();
        $this->assertSame('paid', $purchase->fresh()->status);
        $this->assertNull($purchase->fresh()->failure_reason);
    }

    public function test_full_refund_claws_back_all_coins_once(): void
    {
        [$user, $purchase] = $this->paidPurchase();

        $this->webhook($this->refundBody('rfnd_1', 2000), 'evt_refund_1')->assertOk();
        $this->webhook($this->refundBody('rfnd_1', 2000), 'evt_refund_dup')->assertOk();

        $purchase->refresh();
        $this->assertSame(0, $this->balance($user));
        $this->assertSame('refunded', $purchase->status);
        $this->assertSame(2000, $purchase->refunded_minor);
        $this->assertSame(110, $purchase->coins_clawed_back);
        $this->assertSame(0, $purchase->clawback_shortfall);
        $this->assertDatabaseHas('wallet_ledger_entries', [
            'idempotency_key' => 'coin-purchase:'.$purchase->id.':refund:rfnd_1', 'reference_type' => 'coin_purchase_refund', 'direction' => 'debit', 'units' => 110,
        ]);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund')->count());
    }

    public function test_partial_refunds_claw_back_proportionally_and_cumulatively(): void
    {
        [$user, $purchase] = $this->paidPurchase();

        $this->webhook($this->refundBody('rfnd_a', 500), 'evt_part_1')->assertOk();
        $purchase->refresh();
        // floor(110 * 500 / 2000) = 27
        $this->assertSame('partially_refunded', $purchase->status);
        $this->assertSame(27, $purchase->coins_clawed_back);
        $this->assertSame(83, $this->balance($user));

        $this->webhook($this->refundBody('rfnd_b', 1500), 'evt_part_2')->assertOk();
        $purchase->refresh();
        $this->assertSame('refunded', $purchase->status);
        $this->assertSame(2000, $purchase->refunded_minor);
        $this->assertSame(110, $purchase->coins_clawed_back);
        $this->assertSame(0, $this->balance($user));
    }

    public function test_refund_is_clamped_to_the_available_balance_and_records_the_shortfall(): void
    {
        [$user, $purchase] = $this->paidPurchase();
        WalletAccount::query()->where('user_id', $user->id)->update(['balance_units' => 30]);

        $this->webhook($this->refundBody('rfnd_short', 2000), 'evt_short')->assertOk();

        $purchase->refresh();
        $this->assertSame(0, $this->balance($user));
        $this->assertSame(30, $purchase->coins_clawed_back);
        $this->assertSame(80, $purchase->clawback_shortfall);
        $this->assertSame('refunded', $purchase->status);
        $this->assertDatabaseHas('wallet_ledger_entries', ['reference_type' => 'coin_purchase_refund', 'units' => 30]);
    }

    public function test_the_webhook_is_stateless_and_needs_no_csrf_token_or_session(): void
    {
        [, $purchase] = $this->orderedPurchase();

        $response = $this->webhook($this->capturedBody($purchase), 'evt_stateless')->assertOk();

        $response->assertHeaderMissing('Set-Cookie');
        $middleware = app('router')->getRoutes()->getByName('api.payments.razorpay.webhook')->gatherMiddleware();
        $this->assertNotContains('auth:sanctum', $middleware);
        $this->assertNotContains('web', $middleware);
        $this->assertContains('throttle:600,1,razorpay-webhook', $middleware);
    }

    public function test_order_history_is_paginated_newest_first_and_scoped_to_the_member(): void
    {
        $user = $this->member();
        $package = $this->package();
        foreach (range(1, 3) as $i) {
            $this->purchaseRow($user, $package, 'history-key-00000'.$i);
        }
        $this->purchaseRow($this->member(), $package, 'history-key-other-1');

        $page = $this->actingAs($user)->getJson('/api/v1/wallet/orders?per_page=2')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 2);
        $this->assertGreaterThan($page->json('data.1.id'), $page->json('data.0.id'));
        $this->getJson('/api/v1/wallet/orders?per_page=500')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    }

    /** @return array{0: User, 1: CoinPurchase} */
    private function orderedPurchase(): array
    {
        $user = $this->member();
        $purchase = $this->purchaseRow($user, $this->package(), 'seed-key-000000001', 'order_ABC123');

        return [$user, $purchase];
    }

    /** @return array{0: User, 1: CoinPurchase} */
    private function paidPurchase(): array
    {
        [$user, $purchase] = $this->orderedPurchase();
        $this->webhook($this->capturedBody($purchase), 'evt_seed_capture')->assertOk();
        $this->assertSame(110, $this->balance($user));

        return [$user, $purchase->fresh()];
    }

    private function purchaseRow(User $user, CoinPackage $package, string $key, ?string $orderId = null): CoinPurchase
    {
        return CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => $package->coin_amount, 'bonus_coins' => $package->bonus_coins, 'total_coins' => $package->coin_amount + $package->bonus_coins,
            'amount_minor' => $package->price_minor, 'currency' => 'INR', 'idempotency_key' => $key, 'provider' => 'razorpay',
            'provider_order_id' => $orderId, 'status' => 'created',
        ]);
    }

    private function configureRazorpay(): void
    {
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => self::KEY_SECRET, 'webhook_secret' => self::WEBHOOK_SECRET,
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
        ]]);
    }

    private function member(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function package(array $attributes = []): CoinPackage
    {
        return CoinPackage::query()->create([
            'code' => 'STARTER', 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1, 'promotional_label' => 'Popular',
            ...$attributes,
        ]);
    }

    private function balance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }

    private function verifyUrl(CoinPurchase $purchase): string
    {
        return "/api/v1/wallet/orders/{$purchase->id}/verify";
    }

    /** @return array<string, string> */
    private function verifyPayload(CoinPurchase $purchase, string $paymentId = 'pay_OK1', ?string $orderId = null): array
    {
        $orderId ??= (string) $purchase->provider_order_id;

        return [
            'razorpay_order_id' => $orderId,
            'razorpay_payment_id' => $paymentId,
            'razorpay_signature' => hash_hmac('sha256', $orderId.'|'.$paymentId, self::KEY_SECRET),
        ];
    }

    /** @return array<string, mixed> */
    private function payment(string $status): array
    {
        return ['id' => 'pay_OK1', 'order_id' => 'order_ABC123', 'amount' => 2000, 'currency' => 'INR', 'status' => $status];
    }

    private function capturedBody(CoinPurchase $purchase, string $event = 'payment.captured', int $amount = 2000): string
    {
        return json_encode(['event' => $event, 'payload' => ['payment' => ['entity' => [
            'id' => 'pay_OK1', 'order_id' => $purchase->provider_order_id, 'amount' => $amount, 'currency' => 'INR', 'status' => 'captured',
        ]]]], JSON_THROW_ON_ERROR);
    }

    private function refundBody(string $refundId, int $amount): string
    {
        return json_encode(['event' => 'refund.processed', 'payload' => [
            'refund' => ['entity' => ['id' => $refundId, 'payment_id' => 'pay_OK1', 'amount' => $amount, 'currency' => 'INR', 'status' => 'processed']],
            'payment' => ['entity' => ['id' => 'pay_OK1', 'order_id' => 'order_ABC123', 'amount' => 2000, 'currency' => 'INR', 'status' => 'refunded']],
        ]], JSON_THROW_ON_ERROR);
    }

    private function webhook(string $body, string $eventId, ?string $signature = null, string $secret = self::WEBHOOK_SECRET): TestResponse
    {
        return $this->call('POST', '/api/v1/payments/razorpay/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_RAZORPAY_EVENT_ID' => $eventId,
            'HTTP_X_RAZORPAY_SIGNATURE' => $signature ?? hash_hmac('sha256', $body, $secret),
        ], $body);
    }
}
