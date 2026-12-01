<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\RazorpayWebhookProcessor;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\FinancialMySqlHarness;
use Tests\TestCase;

/**
 * Razorpay coin purchase races on a real MySQL database (separate PHP processes, Http::fake instead of Razorpay).
 * Run only against an explicitly provisioned, migrated, synthetic local MySQL database (see FinancialMySqlHarness).
 */
final class FinancialMySqlRazorpayConcurrencyTest extends TestCase
{
    use FinancialMySqlHarness;

    private const KEY_SECRET = 'mysql_race_key_secret';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinancialMySqlHarness();
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => self::KEY_SECRET, 'webhook_secret' => 'mysql_race_webhook_secret',
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
            'order_expiry_minutes' => 1440,
        ]]);
    }

    public function test_checkout_verify_and_payment_captured_webhook_credit_the_purchase_exactly_once(): void
    {
        [$user, $purchase, $paymentId] = $this->orderedPurchase();

        $results = $this->race([
            ['rzp-verify', $this->gateway($purchase, $paymentId)],
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->capturedBody($purchase, $paymentId)]],
        ]);

        $this->assertSame(['ok:paid', 'ok:credited'], $results);
        $this->assertCreditedOnce($user, $purchase, $paymentId);
    }

    public function test_two_checkout_verify_calls_for_the_same_payment_credit_once(): void
    {
        [$user, $purchase, $paymentId] = $this->orderedPurchase();

        $results = $this->race([
            ['rzp-verify', $this->gateway($purchase, $paymentId)],
            ['rzp-verify', $this->gateway($purchase, $paymentId)],
        ]);

        $this->assertSame(['ok:paid', 'ok:paid'], $results);
        $this->assertCreditedOnce($user, $purchase, $paymentId);
    }

    public function test_payment_captured_and_order_paid_for_the_same_payment_credit_once(): void
    {
        [$user, $purchase, $paymentId] = $this->orderedPurchase();

        $results = $this->race([
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->capturedBody($purchase, $paymentId)]],
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->capturedBody($purchase, $paymentId, 'order.paid')]],
        ]);

        $this->assertSame(['ok:credited', 'ok:credited'], $results);
        $this->assertCreditedOnce($user, $purchase, $paymentId);
        $this->assertSame(2, PaymentWebhookEvent::query()->where('coin_purchase_id', $purchase->id)->whereNotNull('processed_at')->count());
    }

    public function test_the_same_webhook_event_id_delivered_twice_at_once_is_applied_once(): void
    {
        [$user, $purchase, $paymentId] = $this->orderedPurchase();
        $eventId = $this->eventId();
        $worker = ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $eventId, 'body' => $this->capturedBody($purchase, $paymentId)]];

        $results = $this->race([$worker, $worker]);

        sort($results);
        $this->assertSame('ok:credited', $results[0], 'One delivery applies the event.');
        $this->assertContains($results[1], ['ok:credited', 'ok:duplicate'], 'The other is a duplicate (or a harmless no-op replay).');
        $this->assertCreditedOnce($user, $purchase, $paymentId);
        $this->assertSame(1, PaymentWebhookEvent::query()->where('event_id', $eventId)->count());
    }

    public function test_two_authorized_payments_on_one_order_are_never_both_captured(): void
    {
        [$user, $purchase, $paymentA] = $this->orderedPurchase();
        $paymentB = $paymentA.'b';
        $captureLog = sys_get_temp_dir().'/luvzy-rzp-captures-'.bin2hex(random_bytes(8));
        $worker = fn (string $paymentId): array => ['rzp-finalize', $this->gateway($purchase, $paymentId) + ['capture_log' => $captureLog]];

        try {
            $results = $this->race([$worker($paymentA), $worker($paymentB)]);
            $captured = is_file($captureLog) ? array_values(array_filter(explode(PHP_EOL, (string) file_get_contents($captureLog)))) : [];
        } finally {
            @unlink($captureLog);
        }

        sort($results);
        $this->assertSame(['ok:credited', 'ok:duplicate_payment'], $results);
        $this->assertCount(1, $captured, 'Exactly one capture call may reach the gateway: '.implode(',', $captured));
        $purchase = $purchase->fresh();
        $winner = $purchase->provider_payment_id;
        $loser = $winner === $paymentA ? $paymentB : $paymentA;
        $this->assertSame([$winner], $captured, 'Only the credited payment was captured.');
        $this->assertSame([$loser], $purchase->duplicate_payment_ids);
        $this->assertCreditedOnce($user, $purchase, (string) $winner);
    }

    public function test_reconciliation_racing_a_webhook_credits_once(): void
    {
        [$user, $purchase, $paymentId] = $this->orderedPurchase();

        $results = $this->race([
            ['rzp-reconcile', $this->gateway($purchase, $paymentId) + ['purchase_id' => $purchase->id]],
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->capturedBody($purchase, $paymentId)]],
        ]);

        $this->assertSame(['ok:credited', 'ok:credited'], $results);
        $this->assertCreditedOnce($user, $purchase, $paymentId);
    }

    public function test_admin_repair_racing_a_webhook_credits_an_uncredited_captured_purchase_once(): void
    {
        [$user, $purchase, $paymentId] = $this->orderedPurchase();

        $results = $this->race([
            ['rzp-admin-repair', $this->gateway($purchase, $paymentId)],
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->capturedBody($purchase, $paymentId)]],
        ]);

        // Whichever process wins credits it; the other sees the credit under the row lock (the repair reports the ledger as already consistent or credited).
        $this->assertContains($results[0], ['ok:credited', 'ok:already_consistent', 'ok:duplicate_payment']);
        $this->assertSame('ok:credited', $results[1]);
        $this->assertCreditedOnce($user, $purchase, $paymentId);
    }

    public function test_two_refund_processed_deliveries_of_the_same_refund_claw_back_once(): void
    {
        [$user, $purchase, $paymentId] = $this->orderedPurchase();
        $this->credit($purchase, $paymentId);
        $refundId = 'rfnd_'.bin2hex(random_bytes(6));

        $results = $this->race([
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->refundBody($purchase, $paymentId, $refundId, 2000)]],
            ['rzp-webhook', $this->gateway($purchase, $paymentId) + ['event_id' => $this->eventId(), 'body' => $this->refundBody($purchase, $paymentId, $refundId, 2000)]],
        ]);

        sort($results);
        $this->assertSame(['ok:duplicate_refund', 'ok:refunded'], $results);
        $purchase = $purchase->fresh();
        $this->assertSame(CoinPurchase::REFUNDED, $purchase->status);
        $this->assertSame(2000, (int) $purchase->refunded_minor);
        $this->assertSame(110, (int) $purchase->coins_clawed_back);
        $this->assertSame(0, (int) $purchase->clawback_shortfall);
        $this->assertSame([$refundId], $purchase->applied_refund_ids);
        $this->assertSame(0, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund')->where('reference_id', (string) $purchase->id)->count());
        $this->assertLedgerMatchesBalance($user);
    }

    public function test_two_concurrent_create_order_calls_with_the_same_idempotency_key_make_one_purchase(): void
    {
        $user = $this->boy();
        $package = $this->package();
        $key = 'rzp-race-'.bin2hex(random_bytes(8));
        $payload = fn (string $orderId): array => ['user_id' => $user->id, 'package_id' => $package->id, 'key' => $key, 'order_id' => $orderId, 'amount' => 2000];

        $results = $this->race([
            ['rzp-create-order', $payload('order_race_a_'.bin2hex(random_bytes(4)))],
            ['rzp-create-order', $payload('order_race_b_'.bin2hex(random_bytes(4)))],
        ]);

        $this->assertStringStartsWith('ok:', $results[0]);
        $this->assertSame($results[0], $results[1], 'Both callers must get the same purchase and the same attached order.');
        $this->assertSame(1, CoinPurchase::query()->where('user_id', $user->id)->where('idempotency_key', $key)->count());
        $purchase = CoinPurchase::query()->where('user_id', $user->id)->where('idempotency_key', $key)->firstOrFail();
        $this->assertNotNull($purchase->provider_order_id);
        $this->assertSame('ok:'.$purchase->id.':'.$purchase->provider_order_id, $results[0]);
        $this->assertSame('created', $purchase->status);
        $this->assertSame(110, (int) $purchase->total_coins);
        $this->assertSame(2000, (int) $purchase->amount_minor);
    }

    // ---- helpers --------------------------------------------------------------------------------------------------

    /** @return array{0: User, 1: CoinPurchase, 2: string} */
    private function orderedPurchase(): array
    {
        $user = $this->boy();
        $package = $this->package();
        $suffix = bin2hex(random_bytes(6));
        $purchase = CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'rzp-seed-'.$suffix, 'provider' => 'razorpay', 'provider_order_id' => 'order_'.$suffix,
            'mode' => 'test', 'platform' => 'website', 'status' => CoinPurchase::CREATED,
        ]);

        return [$user, $purchase, 'pay_'.$suffix];
    }

    private function package(): CoinPackage
    {
        return CoinPackage::query()->create([
            'code' => 'FIN'.strtoupper(bin2hex(random_bytes(5))), 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 999,
        ]);
    }

    /** @return array<string, mixed> */
    private function gateway(CoinPurchase $purchase, string $paymentId): array
    {
        return ['purchase_id' => $purchase->id, 'payment_id' => $paymentId, 'order_id' => (string) $purchase->provider_order_id, 'amount' => 2000, 'payment_status' => 'captured'];
    }

    private function eventId(): string
    {
        return 'evt_'.bin2hex(random_bytes(8));
    }

    /** @return array<string, mixed> */
    private function capturedBody(CoinPurchase $purchase, string $paymentId, string $event = 'payment.captured'): array
    {
        $payment = ['entity' => ['id' => $paymentId, 'order_id' => $purchase->provider_order_id, 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured']];

        return ['event' => $event, 'payload' => $event === 'order.paid'
            ? ['payment' => $payment, 'order' => ['entity' => ['id' => $purchase->provider_order_id, 'amount' => 2000, 'amount_paid' => 2000, 'currency' => 'INR', 'status' => 'paid']]]
            : ['payment' => $payment]];
    }

    /** @return array<string, mixed> */
    private function refundBody(CoinPurchase $purchase, string $paymentId, string $refundId, int $amount): array
    {
        return ['event' => 'refund.processed', 'payload' => [
            'refund' => ['entity' => ['id' => $refundId, 'payment_id' => $paymentId, 'amount' => $amount, 'currency' => 'INR', 'status' => 'processed']],
            'payment' => ['entity' => ['id' => $paymentId, 'order_id' => $purchase->provider_order_id, 'amount' => 2000, 'currency' => 'INR', 'status' => 'refunded']],
        ]];
    }

    /** Credit the purchase in this process (setup for the refund race) through the real webhook path. */
    private function credit(CoinPurchase $purchase, string $paymentId): void
    {
        Http::fake();
        $this->assertSame('credited', app(RazorpayWebhookProcessor::class)->process($this->eventId(), $this->capturedBody($purchase, $paymentId)));
        $this->assertSame(CoinPurchase::PAID, $purchase->fresh()->status);
    }

    private function assertCreditedOnce(User $user, CoinPurchase $purchase, string $paymentId): void
    {
        $purchase = $purchase->fresh();
        $this->assertSame(CoinPurchase::PAID, $purchase->status);
        $this->assertSame($paymentId, $purchase->provider_payment_id);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->id)->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->where('reference_id', (string) $purchase->id)->count());
        $this->assertSame(110, $this->balance($user));
        $this->assertNotNull($purchase->wallet_ledger_entry_id);
        $this->assertLedgerMatchesBalance($user);
    }

    private function balance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }

    private function assertLedgerMatchesBalance(User $user): void
    {
        $wallet = WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->firstOrFail();
        $net = (int) WalletLedgerEntry::query()->where('wallet_account_id', $wallet->id)->where('direction', 'credit')->sum('units')
            - (int) WalletLedgerEntry::query()->where('wallet_account_id', $wallet->id)->where('direction', 'debit')->sum('units');
        $this->assertSame((int) $wallet->balance_units, $net, 'Ledger credits minus debits must equal the wallet balance.');
        $this->assertGreaterThanOrEqual(0, (int) $wallet->balance_units);
    }
}
