<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CoinPurchaseRefund;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\PaymentConsistencyAuditService;
use App\Services\Payments\RazorpayWebhookProcessor;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

/** An admin refund takes the refunded coins out of the buyer wallet at request time (M2). */
final class RefundCoinHoldTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'test_key_secret_value', 'webhook_secret' => 'test_webhook_secret_value',
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
        ]]);
    }

    public function test_requesting_a_refund_holds_the_coins_so_they_cannot_be_spent_before_razorpay_confirms(): void
    {
        $member = $this->member();
        $purchase = $this->purchase($member, ['provider_payment_id' => 'pay_HOLD1']);
        $this->loginAs('finance-manager');
        Http::fake(['api.razorpay.com/v1/payments/pay_HOLD1/refund' => Http::response(['id' => 'rfnd_HOLD1', 'amount' => 2000, 'status' => 'created'])]);

        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->payload(2000))->assertSessionHas('success');

        $this->assertSame(0, $this->balance($member));
        $this->assertSame(110, CoinPurchaseRefund::query()->firstOrFail()->coins_held);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund')->count());
        // The purchase itself is only updated by the webhook.
        $this->assertSame(0, $purchase->fresh()->refunded_minor);
        $this->assertSame([], $this->clawbackMismatches());

        app(RazorpayWebhookProcessor::class)->process('evt_hold1', $this->event('refund.processed', 'rfnd_HOLD1', 'pay_HOLD1', 2000));
        $this->assertSame(0, $this->balance($member));
        $this->assertSame(110, $purchase->fresh()->coins_clawed_back);
        $this->assertSame(0, $purchase->fresh()->clawback_shortfall);
        $this->assertSame([], $this->clawbackMismatches());
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund')->count());
    }

    public function test_a_gateway_rejection_gives_the_held_coins_back_once(): void
    {
        $member = $this->member();
        $purchase = $this->purchase($member, ['provider_payment_id' => 'pay_HOLD2']);
        $this->loginAs('finance-manager');
        Http::fake(['api.razorpay.com/v1/payments/pay_HOLD2/refund' => Http::response(['error' => ['code' => 'BAD_REQUEST_ERROR', 'description' => 'Rejected.']], 400)]);

        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->payload(2000))->assertSessionHas('error');

        $this->assertSame(110, $this->balance($member));
        $this->assertSame(CoinPurchaseRefund::FAILED, CoinPurchaseRefund::query()->firstOrFail()->status);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund_release')->count());
    }

    public function test_refund_failed_webhook_releases_the_hold_exactly_once(): void
    {
        $member = $this->member();
        $purchase = $this->purchase($member, ['provider_payment_id' => 'pay_HOLD3']);
        $this->loginAs('finance-manager');
        Http::fake(['api.razorpay.com/v1/payments/pay_HOLD3/refund' => Http::response(['id' => 'rfnd_HOLD3', 'amount' => 1000, 'status' => 'created'])]);
        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->payload(1000))->assertSessionHas('success');
        $local = CoinPurchaseRefund::query()->firstOrFail();
        $this->assertSame(55, $local->coins_held);
        $this->assertSame(55, $this->balance($member));

        $failed = $this->event('refund.failed', 'rfnd_HOLD3', 'pay_HOLD3', 1000, ['local_refund_id' => (string) $local->id]);
        app(RazorpayWebhookProcessor::class)->process('evt_hold3', $failed);
        app(RazorpayWebhookProcessor::class)->process('evt_hold3_again', $failed);

        $this->assertSame(110, $this->balance($member));
        $this->assertSame(CoinPurchaseRefund::FAILED, $local->fresh()->status);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund_release')->count());
        $this->assertSame(0, $purchase->fresh()->refunded_minor);
        $this->assertSame([], $this->clawbackMismatches());
    }

    public function test_an_unknown_gateway_outcome_keeps_the_coins_held(): void
    {
        $member = $this->member();
        $purchase = $this->purchase($member, ['provider_payment_id' => 'pay_HOLD4']);
        $this->loginAs('finance-manager');
        Http::fake(['api.razorpay.com/v1/payments/pay_HOLD4/refund' => Http::response('Bad gateway', 502)]);

        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->payload(2000))->assertSessionHas('error');

        $this->assertSame(CoinPurchaseRefund::UNKNOWN, CoinPurchaseRefund::query()->firstOrFail()->status);
        $this->assertSame(0, $this->balance($member));
    }

    public function test_a_buyer_who_already_spent_coins_only_loses_what_is_left_and_the_shortfall_is_recorded(): void
    {
        $member = $this->member();
        $purchase = $this->purchase($member, ['provider_payment_id' => 'pay_HOLD5']);
        WalletAccount::query()->where('user_id', $member->id)->update(['balance_units' => 40]);
        $this->loginAs('finance-manager');
        Http::fake(['api.razorpay.com/v1/payments/pay_HOLD5/refund' => Http::response(['id' => 'rfnd_HOLD5', 'amount' => 2000, 'status' => 'created'])]);

        $this->post('/admin/payments/'.$purchase->id.'/refunds', $this->payload(2000))->assertSessionHas('success');
        $this->assertSame(40, CoinPurchaseRefund::query()->firstOrFail()->coins_held);
        $this->assertSame(0, $this->balance($member));

        app(RazorpayWebhookProcessor::class)->process('evt_hold5', $this->event('refund.processed', 'rfnd_HOLD5', 'pay_HOLD5', 2000));
        $fresh = $purchase->fresh();
        $this->assertSame(40, $fresh->coins_clawed_back);
        $this->assertSame(70, $fresh->clawback_shortfall);
        $this->assertSame(0, $this->balance($member));
    }

    /** @return list<int> purchases whose clawback ledger differs from coins_clawed_back (consistency audit) */
    private function clawbackMismatches(): array
    {
        return app(PaymentConsistencyAuditService::class)->findings()['refund_clawback_mismatch'] ?? [];
    }

    /** @return array<string, mixed> */
    private function payload(int $amount): array
    {
        return ['amount' => $amount, 'reason' => 'Customer asked for a refund after a duplicate charge.', 'idempotency_key' => (string) Str::uuid()];
    }

    /**
     * @param  array<string, string>  $notes
     * @return array<string, mixed>
     */
    private function event(string $type, string $refundId, string $paymentId, int $amount, array $notes = []): array
    {
        return ['event' => $type, 'payload' => ['refund' => ['entity' => [
            'id' => $refundId, 'payment_id' => $paymentId, 'amount' => $amount, 'currency' => 'INR', 'status' => $type === 'refund.failed' ? 'failed' : 'processed', 'notes' => $notes,
        ]]]];
    }

    private function balance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }
}
