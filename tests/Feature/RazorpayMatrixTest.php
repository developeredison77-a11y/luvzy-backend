<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\RazorpayWebhookProcessor;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Gap-filling cases of the Razorpay test matrix that the focused suites do not already pin down:
 * client-sent money fields, immutable package snapshot, parallel recharges, callback racing webhook (deterministic
 * interleaving), mode/currency isolation, platform spoofing, wallet and ledger consistency, refund shortfall + host hold.
 * One 2000 paise / 110 coin purchase unless stated.
 */
final class RazorpayMatrixTest extends TestCase
{
    use RefreshDatabase;

    private const KEY_SECRET = 'matrix_key_secret';

    private const WEBHOOK_SECRET = 'matrix_webhook_secret';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureRazorpay();
    }

    protected function tearDown(): void
    {
        WalletAccount::clearBootedModels();
        WalletLedgerEntry::clearBootedModels();
        parent::tearDown();
    }

    // ---- client-sent values -----------------------------------------------------------------------------------------

    public function test_client_sent_price_coins_amount_and_status_are_rejected_and_create_nothing(): void
    {
        Http::fake();
        $user = $this->member();
        $package = $this->package();

        foreach (['amount' => 1, 'coins' => 99999, 'price' => '0.01'] as $field => $value) {
            $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'matrix-bad-'.$field.'-0001', $field => $value])
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        Http::assertNothingSent();
        $this->assertDatabaseCount('coin_purchases', 0);
    }

    public function test_client_sent_user_id_status_and_currency_are_ignored_on_order_creation(): void
    {
        $user = $this->member();
        $victim = $this->member();
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_OWN1', 'amount' => 2000, 'currency' => 'INR'])]);

        $response = $this->actingAs($user)->postJson('/api/v1/wallet/orders', [
            'package_id' => $package->id, 'idempotency_key' => 'matrix-owner-0000001',
            'user_id' => $victim->id, 'status' => 'paid', 'currency' => 'USD', 'total_coins' => 1, 'provider_payment_id' => 'pay_FORGED',
        ])->assertCreated();

        $purchase = CoinPurchase::query()->findOrFail($response->json('data.order.id'));
        $this->assertSame($user->id, (int) $purchase->user_id);
        $this->assertSame('created', $purchase->status);
        $this->assertSame('INR', $purchase->currency);
        $this->assertSame(110, (int) $purchase->total_coins);
        $this->assertSame(2000, (int) $purchase->amount_minor);
        $this->assertNull($purchase->provider_payment_id);
        $this->assertSame(0, CoinPurchase::query()->where('user_id', $victim->id)->count());
        $this->assertSame(0, $this->balance($user));
        $this->assertSame(0, $this->balance($victim));
    }

    public function test_the_package_snapshot_is_immutable_a_later_price_or_coin_change_never_alters_the_credit(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_SNAP1', 'amount' => 2000, 'currency' => 'INR'])]);
        $purchaseId = $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'matrix-snapshot-0001'])
            ->assertCreated()->json('data.order.id');

        $package->forceFill(['price_minor' => 50000, 'coin_amount' => 9000, 'bonus_coins' => 900, 'is_active' => false])->save();
        $purchase = CoinPurchase::query()->findOrFail($purchaseId);

        $this->webhook($this->capturedBody($purchase, 'pay_SNAP1', 2000), 'evt_snapshot_ok')->assertOk();
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(110, (int) $purchase->fresh()->total_coins);
    }

    // ---- simultaneous recharge requests ---------------------------------------------------------------------------------

    public function test_parallel_recharges_with_different_keys_are_independent_and_the_same_key_collapses_to_one(): void
    {
        $user = $this->member();
        $package = $this->package();
        Http::fake(['api.razorpay.com/v1/orders' => Http::sequence()
            ->push(['id' => 'order_P1', 'amount' => 2000, 'currency' => 'INR'])
            ->push(['id' => 'order_P2', 'amount' => 2000, 'currency' => 'INR'])
            ->whenEmpty(Http::response(['id' => 'order_UNEXPECTED', 'amount' => 2000, 'currency' => 'INR']))]);

        $a = $this->actingAs($user)->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'matrix-parallel-a-001'])->assertCreated()->json('data.order');
        $b = $this->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'matrix-parallel-b-001'])->assertCreated()->json('data.order');
        $aAgain = $this->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'matrix-parallel-a-001'])->assertCreated()->json('data.order');

        $this->assertNotSame($a['id'], $b['id']);
        $this->assertSame($a['id'], $aAgain['id']);
        $this->assertSame(2, CoinPurchase::query()->where('user_id', $user->id)->count());
        Http::assertSentCount(2);

        // Paying both orders credits each once; paying one of them again changes nothing.
        foreach ([[$a['id'], 'pay_PA'], [$b['id'], 'pay_PB'], [$a['id'], 'pay_PA']] as $n => [$id, $paymentId]) {
            $this->webhook($this->capturedBody(CoinPurchase::query()->findOrFail($id), $paymentId), 'evt_parallel_'.$n)->assertOk();
        }
        $this->assertSame(220, $this->balance($user));
        $this->assertSame(2, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->count());
        $this->assertLedgerMatchesBalance($user);
    }

    // ---- callback racing webhook, deterministic interleaving -------------------------------------------------------------

    public function test_a_webhook_that_lands_while_the_verify_call_is_fetching_the_payment_credits_exactly_once(): void
    {
        $user = $this->member();
        $purchase = $this->purchaseRow($user, 'order_RACE1');
        $webhookResult = null;
        Http::fake(['api.razorpay.com/v1/payments/*' => function (Request $request) use ($purchase, &$webhookResult) {
            // The signed webhook is applied in the middle of verify's server-side fetch.
            $webhookResult = app(RazorpayWebhookProcessor::class)->process('evt_race_mid', json_decode($this->capturedBody($purchase, 'pay_RACE1'), true));

            return Http::response(['id' => 'pay_RACE1', 'order_id' => 'order_RACE1', 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured']);
        }]);

        $this->actingAs($user)->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase, 'pay_RACE1'))
            ->assertOk()->assertJsonPath('data.order.status', 'paid')->assertJsonPath('data.wallet.balance', 110);

        $this->assertSame('credited', $webhookResult);
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
        $this->assertLedgerMatchesBalance($user);
    }

    public function test_a_verify_call_that_lands_while_the_webhook_is_applying_the_event_credits_exactly_once(): void
    {
        $user = $this->member();
        $purchase = $this->purchaseRow($user, 'order_RACE2');
        $this->webhook($this->capturedBody($purchase, 'pay_RACE2'), 'evt_race_first')->assertOk();

        // The browser callback arrives afterwards (and again): same payment, no second credit and no gateway call needed.
        Http::fake();
        foreach ([1, 2] as $ignored) {
            $this->actingAs($user)->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase, 'pay_RACE2'))
                ->assertOk()->assertJsonPath('data.order.status', 'paid');
        }
        Http::assertNothingSent();
        $this->assertSame(110, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->count());
    }

    // ---- cancelled then paid ----------------------------------------------------------------------------------------------

    public function test_a_cancelled_checkout_can_still_be_paid_later_and_then_credits_once(): void
    {
        $user = $this->member();
        $purchase = $this->purchaseRow($user, 'order_CANCEL1');

        $this->actingAs($user)->postJson("/api/v1/wallet/orders/{$purchase->id}/failure", ['reason' => 'cancelled'])->assertOk()
            ->assertJsonPath('data.order.failure_reason', 'Payment was cancelled.')->assertJsonPath('data.order.status', 'created');
        $this->assertSame(0, $this->balance($user));

        $this->webhook($this->capturedBody($purchase, 'pay_CANCEL1'), 'evt_cancel_then_paid')->assertOk();

        $purchase->refresh();
        $this->assertSame('paid', $purchase->status);
        $this->assertNull($purchase->failure_reason);
        $this->assertSame(110, $this->balance($user));
    }

    // ---- amount / currency / mode isolation -----------------------------------------------------------------------------

    public function test_a_webhook_with_a_mismatched_currency_never_credits(): void
    {
        $user = $this->member();
        $purchase = $this->purchaseRow($user, 'order_CUR1');
        $body = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
            'id' => 'pay_CUR1', 'order_id' => 'order_CUR1', 'amount' => 2000, 'currency' => 'USD', 'status' => 'captured',
        ]]]], JSON_THROW_ON_ERROR);

        $this->webhook($body, 'evt_currency')->assertOk();

        $this->assertSame(0, $this->balance($user));
        $this->assertSame('created', $purchase->fresh()->status);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_verify_never_credits_a_purchase_created_in_another_razorpay_mode(): void
    {
        $user = $this->member();
        $purchase = $this->purchaseRow($user, 'order_MODE1');
        $purchase->forceFill(['mode' => 'live'])->save();
        Http::fake(['api.razorpay.com/v1/payments/*' => Http::response(['id' => 'pay_MODE1', 'order_id' => 'order_MODE1', 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured'])]);

        $this->actingAs($user)->postJson($this->verifyUrl($purchase), $this->verifyPayload($purchase, 'pay_MODE1'))
            ->assertStatus(202);

        $this->assertSame(0, $this->balance($user));
        $this->assertNull($purchase->fresh()->paid_at);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    // ---- platform spoofing --------------------------------------------------------------------------------------------------

    public function test_app_tokens_cannot_pose_as_the_website_or_a_disabled_platform_through_the_header(): void
    {
        Http::fake();
        $package = $this->package();
        $token = $this->member()->createToken('luvzy-mobile')->plainTextToken;

        foreach (['website', 'ios', 'IOS', ' ios ', 'android', 'web', '', 'ios,website'] as $n => $header) {
            $this->withToken($token)->withHeader('X-Client-Platform', $header)
                ->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'matrix-spoof-key-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT)])
                ->assertForbidden()->assertJsonPath('reason', 'platform_disabled');
        }

        Http::assertNothingSent();
        $this->assertDatabaseCount('coin_purchases', 0);
    }

    public function test_no_header_variant_opens_the_app_channel_while_either_mobile_gate_is_closed(): void
    {
        Http::fake();
        $package = $this->package();
        $token = $this->member()->createToken('luvzy-mobile')->plainTextToken;

        $n = 0;
        foreach ([
            ['android' => true, 'ios' => false],
            ['android' => false, 'ios' => true],
        ] as $platforms) {
            Cache::flush(); // 8 attempts per gate set stay under the 10-a-minute order throttle
            config(['services.razorpay.platforms' => ['website' => true] + $platforms, 'services.google_play.alternative_billing_enrolled' => true]);
            foreach (['website', 'ios', 'IOS', ' ios ', 'android', 'web', '', 'ios,android'] as $header) {
                $this->withToken($token)->withHeader('X-Client-Platform', $header)
                    ->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'matrix-gate-key-'.str_pad((string) $n++, 4, '0', STR_PAD_LEFT), 'external_transaction_token' => 'play-token'])
                    ->assertForbidden()->assertJsonPath('reason', 'platform_disabled');
            }
        }

        Http::assertNothingSent();
        $this->assertDatabaseCount('coin_purchases', 0);
    }

    public function test_a_website_session_ignores_the_platform_header_in_both_directions(): void
    {
        $package = $this->package();
        $user = $this->member();
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_WEB1', 'amount' => 2000, 'currency' => 'INR'])]);

        // Website on: an iOS header on a session request is still the website.
        $this->actingAs($user)->withHeader('X-Client-Platform', 'ios')
            ->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'matrix-web-header-001'])->assertCreated();
        $this->assertDatabaseHas('coin_purchases', ['user_id' => $user->id, 'platform' => 'website']);

        // Website off, iOS on: the header cannot borrow the iOS flag for a session request.
        config(['services.razorpay.platforms' => ['website' => false, 'android' => false, 'ios' => true]]);
        $this->withHeader('X-Client-Platform', 'ios')
            ->postJson('/api/v1/wallet/orders', ['package_id' => $package->id, 'idempotency_key' => 'matrix-web-header-002'])->assertForbidden();
        $this->assertSame(1, CoinPurchase::query()->where('user_id', $user->id)->count());
    }

    // ---- wallet + ledger consistency, refunds ---------------------------------------------------------------------------

    public function test_wallet_balance_always_equals_the_ledger_through_credit_spend_partial_and_full_refund(): void
    {
        $user = $this->member();
        $purchase = $this->purchaseRow($user, 'order_LEDGER1');

        $this->webhook($this->capturedBody($purchase, 'pay_LEDGER1'), 'evt_ledger_cap')->assertOk();
        $this->assertSame(110, $this->balance($user));
        $this->assertLedgerMatchesBalance($user);

        // Spend 20 coins through the real wallet service.
        $wallets = app(MemberWalletService::class);
        $wallets->debit($wallets->coinWallet($user->id), 20, 'matrix-spend-1', 'matrix_test', 'matrix-spend-1', 'Synthetic spend');
        $this->assertSame(90, $this->balance($user));
        $this->assertLedgerMatchesBalance($user);

        // 25% refund: floor(110 * 500 / 2000) = 27 coins.
        $this->webhook($this->refundBody('rfnd_ledger_1', 500), 'evt_ledger_ref1')->assertOk();
        $this->assertSame(63, $this->balance($user));
        $this->assertLedgerMatchesBalance($user);
        $this->assertSame('partially_refunded', $purchase->fresh()->status);

        // Redelivery of the same refund under a new event id changes nothing.
        $this->webhook($this->refundBody('rfnd_ledger_1', 500), 'evt_ledger_ref1_again')->assertOk();
        $this->assertSame(63, $this->balance($user));

        // Remaining 75%: 83 more coins owed, 63 available => shortfall of 20, balance floors at zero.
        $this->webhook($this->refundBody('rfnd_ledger_2', 1500), 'evt_ledger_ref2')->assertOk();
        $purchase->refresh();
        $this->assertSame(0, $this->balance($user));
        $this->assertSame('refunded', $purchase->status);
        $this->assertSame(2000, (int) $purchase->refunded_minor);
        $this->assertSame(90, (int) $purchase->coins_clawed_back);
        $this->assertSame(20, (int) $purchase->clawback_shortfall);
        $this->assertSame(110, (int) $purchase->coins_clawed_back + (int) $purchase->clawback_shortfall);
        $this->assertLedgerMatchesBalance($user);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->count(), 'The original credit is never deleted or rewritten.');
    }

    public function test_a_refund_shortfall_holds_the_hosts_the_spent_coins_paid_and_never_goes_negative(): void
    {
        $buyer = $this->member();
        $host = User::factory()->create();
        $bystander = User::factory()->create();
        $purchase = $this->purchaseRow($buyer, 'order_HOLD1');
        $this->webhook($this->capturedBody($purchase, 'pay_HOLD1'), 'evt_hold_cap')->assertOk();

        $this->billedCall($buyer, $host);
        WalletAccount::query()->where('user_id', $buyer->id)->update(['balance_units' => 10]);

        $this->webhook($this->refundBody('rfnd_hold_1', 2000), 'evt_hold_ref')->assertOk();

        $purchase->refresh();
        $this->assertSame(0, $this->balance($buyer));
        $this->assertGreaterThan(0, (int) $purchase->clawback_shortfall);
        $this->assertNotNull($host->fresh()->earnings_held_at, 'The host paid with the unrecovered coins is held for admin review.');
        $this->assertNull($bystander->fresh()->earnings_held_at);
        $this->assertSame(10, (int) $purchase->coins_clawed_back);
    }

    public function test_a_refund_that_leaves_no_shortfall_does_not_hold_any_host(): void
    {
        $buyer = $this->member();
        $host = User::factory()->create();
        $purchase = $this->purchaseRow($buyer, 'order_NOHOLD1');
        $this->webhook($this->capturedBody($purchase, 'pay_NOHOLD1'), 'evt_nohold_cap')->assertOk();
        $this->billedCall($buyer, $host);

        $this->webhook($this->refundBody('rfnd_nohold_1', 2000), 'evt_nohold_ref')->assertOk();

        $this->assertSame(0, $this->balance($buyer));
        $this->assertSame(0, (int) $purchase->fresh()->clawback_shortfall);
        $this->assertNull($host->fresh()->earnings_held_at);
    }

    // ---- webhook tampering across the matrix ------------------------------------------------------------------------------

    public function test_a_valid_signature_cannot_be_reused_for_a_modified_body_and_nothing_is_credited(): void
    {
        $user = $this->member();
        $purchase = $this->purchaseRow($user, 'order_TAMPER1');
        $original = $this->capturedBody($purchase, 'pay_TAMPER1', 100);
        $signature = hash_hmac('sha256', $original, self::WEBHOOK_SECRET);
        $tampered = $this->capturedBody($purchase, 'pay_TAMPER1', 2000);

        $this->webhook($tampered, 'evt_tamper', $signature)->assertStatus(400);

        $this->assertSame(0, $this->balance($user));
        $this->assertDatabaseCount('payment_webhook_events', 0);
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------------------

    private function configureRazorpay(): void
    {
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => self::KEY_SECRET, 'webhook_secret' => self::WEBHOOK_SECRET,
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
            'order_expiry_minutes' => 1440,
        ]]);
    }

    private function member(): User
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
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1,
        ]);
    }

    private function purchaseRow(User $user, string $orderId): CoinPurchase
    {
        $package = $this->package();

        return CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'matrix-'.$orderId.'-0001', 'provider' => 'razorpay', 'provider_order_id' => $orderId,
            'mode' => 'test', 'platform' => 'website', 'status' => 'created',
        ]);
    }

    /** A billed call from the buyer to the host, created after the purchase was paid. */
    private function billedCall(User $buyer, User $host): void
    {
        $token = bin2hex(random_bytes(6));
        CallSession::query()->forceCreate([
            'caller_id' => $buyer->id, 'callee_id' => $host->id, 'type' => 'video', 'mode' => 'direct', 'status' => CallSession::STATUS_ENDED,
            'channel_name' => 'matrix-'.$token, 'idempotency_key' => 'matrix-'.$token, 'rate_coins_per_minute' => 40, 'is_billable' => true,
            'commission_percentage' => '30.00', 'coin_value_micro_inr' => 200000, 'billed_minutes' => 1, 'coins_charged' => 40, 'host_earnings_paise' => 560,
            'answered_at' => now()->subMinutes(2), 'ended_at' => now()->subMinute(), 'end_reason' => 'hangup',
        ]);
    }

    private function balance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }

    private function assertLedgerMatchesBalance(User $user): void
    {
        $wallet = WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->firstOrFail();
        $credits = (int) WalletLedgerEntry::query()->where('wallet_account_id', $wallet->id)->where('direction', 'credit')->sum('units');
        $debits = (int) WalletLedgerEntry::query()->where('wallet_account_id', $wallet->id)->where('direction', 'debit')->sum('units');
        $this->assertSame((int) $wallet->balance_units, $credits - $debits, 'Ledger credits minus debits must equal the wallet balance.');
        $this->assertGreaterThanOrEqual(0, (int) $wallet->balance_units);
    }

    private function verifyUrl(CoinPurchase $purchase): string
    {
        return "/api/v1/wallet/orders/{$purchase->id}/verify";
    }

    /** @return array<string, string> */
    private function verifyPayload(CoinPurchase $purchase, string $paymentId): array
    {
        $orderId = (string) $purchase->provider_order_id;

        return [
            'razorpay_order_id' => $orderId,
            'razorpay_payment_id' => $paymentId,
            'razorpay_signature' => hash_hmac('sha256', $orderId.'|'.$paymentId, self::KEY_SECRET),
        ];
    }

    private function capturedBody(CoinPurchase $purchase, string $paymentId, int $amount = 2000): string
    {
        return json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
            'id' => $paymentId, 'order_id' => $purchase->provider_order_id, 'amount' => $amount, 'currency' => 'INR', 'status' => 'captured',
        ]]]], JSON_THROW_ON_ERROR);
    }

    /** Refund of the (single) purchase of the test: payment and order ids follow its `pay_*` / `order_*` naming. */
    private function refundBody(string $refundId, int $amount): string
    {
        $purchase = CoinPurchase::query()->latest('id')->firstOrFail();

        return json_encode(['event' => 'refund.processed', 'payload' => [
            'refund' => ['entity' => ['id' => $refundId, 'payment_id' => $purchase->provider_payment_id, 'amount' => $amount, 'currency' => 'INR', 'status' => 'processed']],
            'payment' => ['entity' => ['id' => $purchase->provider_payment_id, 'order_id' => $purchase->provider_order_id, 'amount' => 2000, 'currency' => 'INR', 'status' => 'refunded']],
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
