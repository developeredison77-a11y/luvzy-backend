<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\PaymentConsistencyAuditService;
use App\Services\Payments\RazorpayReconciliationService;
use App\Services\Payments\RazorpayWebhookProcessor;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

/** A refund request Razorpay never confirmed must not freeze the member's coins forever (FIN-02). */
final class UnconfirmedRefundReconciliationTest extends TestCase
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

    public function test_a_stuck_refund_with_no_remote_refund_is_failed_after_the_threshold_once(): void
    {
        [$member, $purchase, $local] = $this->stuckRefund('pay_UNC1');
        $this->assertSame(0, $this->balance($member));
        $this->fakeRemoteRefunds('pay_UNC1', []);

        $this->travel(25)->hours();
        $this->assertSame('refund_failed', app(RazorpayReconciliationService::class)->reconcileRefund($local->fresh()));

        $this->assertSame(110, $this->balance($member));
        $fresh = $local->fresh();
        $this->assertSame(CoinPurchaseRefund::FAILED, $fresh->status);
        $this->assertNotNull($fresh->hold_released_at);
        $this->assertFalse($fresh->isReserved($purchase->fresh()));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund_release')->count());

        // A second run changes nothing.
        $this->assertSame('already_settled', app(RazorpayReconciliationService::class)->reconcileRefund($local->fresh()));
        $this->assertSame(110, $this->balance($member));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund_release')->count());
        $this->assertSame([], $this->clawbackMismatches());
    }

    public function test_a_refund_younger_than_the_threshold_is_untouched(): void
    {
        [$member, , $local] = $this->stuckRefund('pay_UNC2');
        $this->fakeRemoteRefunds('pay_UNC2', []);

        $this->travel(23)->hours();

        $this->assertSame('not_found', app(RazorpayReconciliationService::class)->reconcileRefund($local->fresh()));
        $this->assertSame(CoinPurchaseRefund::UNKNOWN, $local->fresh()->status);
        $this->assertSame(0, $this->balance($member));
    }

    public function test_a_full_page_of_non_matching_refunds_does_not_prove_absence(): void
    {
        [$member, , $local] = $this->stuckRefund('pay_UNC5');
        $items = [];
        for ($i = 1; $i <= 100; $i++) {
            $items[] = ['id' => 'rfnd_OTHER'.$i, 'payment_id' => 'pay_UNC5', 'amount' => 100, 'status' => 'processed', 'notes' => ['local_refund_id' => (string) ($local->id + $i)]];
        }
        $this->fakeRemoteRefunds('pay_UNC5', $items);

        $this->travel(48)->hours();

        // The list may be truncated at one page of 100, so the refund may still exist: never auto-fail, keep the hold.
        $this->assertSame('not_found', app(RazorpayReconciliationService::class)->reconcileRefund($local->fresh()));
        $fresh = $local->fresh();
        $this->assertSame(CoinPurchaseRefund::UNKNOWN, $fresh->status);
        $this->assertNull($fresh->hold_released_at);
        $this->assertSame(0, $this->balance($member));
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund_release')->count());
    }

    public function test_the_threshold_is_configurable(): void
    {
        config(['services.razorpay.refund_unconfirmed_fail_hours' => 2]);
        [$member, , $local] = $this->stuckRefund('pay_UNC3');
        $this->fakeRemoteRefunds('pay_UNC3', []);

        $this->travel(3)->hours();

        $this->assertSame('refund_failed', app(RazorpayReconciliationService::class)->reconcileRefund($local->fresh()));
        $this->assertSame(110, $this->balance($member));
    }

    public function test_a_stuck_refund_that_razorpay_does_know_is_not_failed(): void
    {
        [$member, $purchase, $local] = $this->stuckRefund('pay_UNC4');
        $this->fakeRemoteRefunds('pay_UNC4', [[
            'id' => 'rfnd_UNC4', 'payment_id' => 'pay_UNC4', 'amount' => 2000, 'status' => 'processed', 'notes' => ['local_refund_id' => (string) $local->id],
        ]]);

        $this->travel(48)->hours();
        $result = app(RazorpayReconciliationService::class)->reconcileRefund($local->fresh());

        $this->assertSame('refunded', $result);
        $this->assertSame(CoinPurchaseRefund::PROCESSED, $local->fresh()->status);
        $this->assertSame(0, $this->balance($member));
        $this->assertSame(2000, $purchase->fresh()->refunded_minor);
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund_release')->count());
    }

    public function test_a_late_processed_webhook_after_the_auto_fail_claws_back_once_without_double_effect(): void
    {
        [$member, $purchase, $local] = $this->stuckRefund('pay_UNC5');
        $this->fakeRemoteRefunds('pay_UNC5', []);
        $this->travel(25)->hours();
        app(RazorpayReconciliationService::class)->reconcileRefund($local->fresh());
        $this->assertSame(110, $this->balance($member));

        $event = ['event' => 'refund.processed', 'payload' => ['refund' => ['entity' => [
            'id' => 'rfnd_UNC5', 'payment_id' => 'pay_UNC5', 'amount' => 2000, 'currency' => 'INR', 'status' => 'processed', 'notes' => ['local_refund_id' => (string) $local->id],
        ]]]];
        app(RazorpayWebhookProcessor::class)->process('evt_unc5', $event);
        app(RazorpayWebhookProcessor::class)->process('evt_unc5_again', $event);

        // Razorpay did refund the money, so the coins are taken back from the wallet exactly once.
        $fresh = $purchase->fresh();
        $this->assertSame(0, $this->balance($member));
        $this->assertSame(110, $fresh->coins_clawed_back);
        $this->assertSame(0, $fresh->clawback_shortfall);
        $this->assertSame(2000, $fresh->refunded_minor);
        $this->assertSame(CoinPurchaseRefund::PROCESSED, $local->fresh()->status);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund_release')->count());
        // Hold debit, hold release, and one late clawback debit.
        $this->assertSame(3, WalletLedgerEntry::query()->whereIn('reference_type', ['coin_purchase_refund', 'coin_purchase_refund_release'])->count());
        $this->assertSame([], $this->clawbackMismatches());
    }

    /** @return array{0: User, 1: CoinPurchase, 2: CoinPurchaseRefund} an admin refund whose gateway call timed out */
    private function stuckRefund(string $paymentId): array
    {
        $member = $this->member();
        $purchase = $this->purchase($member, ['provider_payment_id' => $paymentId]);
        $this->loginAs('finance-manager');
        Http::fake(['api.razorpay.com/v1/payments/'.$paymentId.'/refund' => Http::response('Bad gateway', 502)]);
        $this->post('/admin/payments/'.$purchase->id.'/refunds', [
            'amount' => 2000, 'reason' => 'Customer asked for a refund after a duplicate charge.', 'idempotency_key' => (string) Str::uuid(),
        ])->assertSessionHas('error');
        $local = CoinPurchaseRefund::query()->firstOrFail();
        $this->assertSame(CoinPurchaseRefund::UNKNOWN, $local->status);

        return [$member, $purchase, $local];
    }

    /** @param list<array<string, mixed>> $items */
    private function fakeRemoteRefunds(string $paymentId, array $items): void
    {
        Http::fake(['api.razorpay.com/v1/payments/'.$paymentId.'/refunds*' => Http::response(['entity' => 'collection', 'count' => count($items), 'items' => $items])]);
    }

    /** @return list<int> */
    private function clawbackMismatches(): array
    {
        return app(PaymentConsistencyAuditService::class)->findings()['refund_clawback_mismatch'] ?? [];
    }

    private function balance(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }
}
