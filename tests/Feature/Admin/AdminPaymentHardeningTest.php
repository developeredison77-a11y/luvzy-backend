<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\WalletAccount;
use App\Services\Payments\RazorpayWebhookProcessor;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

/** Admin-facing parts of the payment hardening: refund/webhook races (P3), failure labels (P8) and disputes/duplicates (P2, P9). */
final class AdminPaymentHardeningTest extends TestCase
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

    public function test_p3_a_refund_webhook_that_arrives_before_the_gateway_response_is_not_overwritten_or_double_counted(): void
    {
        $member = $this->member();
        $purchase = $this->purchase($member, ['provider_payment_id' => 'pay_RACE']);
        $this->loginAs('finance-manager');
        Http::fake(function () {
            // refund.processed is delivered (with our local id in the notes) while the create-refund call is still open.
            $localId = (string) CoinPurchaseRefund::query()->value('id');
            app(RazorpayWebhookProcessor::class)->process('evt_race', [
                'event' => 'refund.processed',
                'payload' => ['refund' => ['entity' => ['id' => 'rfnd_RACE', 'payment_id' => 'pay_RACE', 'amount' => 500, 'notes' => ['local_refund_id' => $localId]]]],
            ]);

            return Http::response(['id' => 'rfnd_RACE', 'payment_id' => 'pay_RACE', 'amount' => 500, 'status' => 'processed']);
        });

        $this->post('/admin/payments/'.$purchase->id.'/refunds', [
            'amount' => 500, 'reason' => 'Customer asked for a partial refund after a duplicate charge.', 'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect()->assertSessionHas('success');

        $refund = CoinPurchaseRefund::query()->firstOrFail();
        $this->assertSame(CoinPurchaseRefund::PROCESSED, $refund->status);
        $this->assertSame('rfnd_RACE', $refund->provider_refund_id);
        $this->assertSame(500, $purchase->fresh()->refunded_minor);
        $this->get('/admin/payments/'.$purchase->id)->assertInertia(fn (Assert $page) => $page
            ->where('refunds.0.state', 'processed')
            ->where('refundPendingWebhook', false)
            ->where('purchase.refundableMinor', 1500));
    }

    public function test_p8_a_member_reported_failure_is_labelled_apart_from_a_gateway_reported_one(): void
    {
        $member = $this->member();
        $reported = $this->purchase($member, ['status' => CoinPurchase::CREATED, 'provider_payment_id' => null, 'paid_at' => null, 'failure_code' => 'cancelled', 'failure_reason' => 'Payment was cancelled.', 'failure_source' => 'member']);
        $confirmed = $this->purchase($member, ['status' => CoinPurchase::FAILED, 'provider_payment_id' => null, 'paid_at' => null, 'failure_code' => 'BAD_REQUEST_ERROR', 'failure_reason' => 'Card declined', 'failure_source' => 'gateway']);
        $this->loginAs('finance-manager');

        $this->get('/admin/payments/'.$reported->id)->assertInertia(fn (Assert $page) => $page
            ->where('purchase.failureSource', 'member')
            ->where('timeline', fn ($timeline) => collect($timeline)->contains(fn ($item) => $item['label'] === 'Payment failure reported by member' && $item['tone'] === 'warning')
                && ! collect($timeline)->contains(fn ($item) => $item['label'] === 'Payment failure recorded')));
        $this->get('/admin/payments/'.$confirmed->id)->assertInertia(fn (Assert $page) => $page
            ->where('purchase.failureSource', 'gateway')
            ->where('timeline', fn ($timeline) => collect($timeline)->contains(fn ($item) => $item['label'] === 'Payment failure recorded' && $item['tone'] === 'danger')
                && ! collect($timeline)->contains(fn ($item) => $item['label'] === 'Payment failure reported by member')));
    }

    public function test_p9_and_p2_disputes_and_duplicate_payments_are_visible_in_the_admin_detail_and_timeline(): void
    {
        $member = $this->member();
        $purchase = $this->purchase($member, ['provider_order_id' => 'order_ADM', 'provider_payment_id' => 'pay_ADM']);
        $processor = app(RazorpayWebhookProcessor::class);
        $processor->process('evt_dispute', [
            'event' => 'payment.dispute.created',
            'payload' => ['dispute' => ['entity' => ['id' => 'disp_ADM', 'payment_id' => 'pay_ADM', 'amount' => 2000, 'status' => 'open', 'phase' => 'chargeback']]],
        ]);
        $processor->process('evt_dup', [
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => ['id' => 'pay_ADM_2', 'order_id' => 'order_ADM', 'amount' => 2000, 'currency' => 'INR', 'status' => 'captured']]],
        ]);
        $coinsBefore = (int) WalletAccount::query()->where('user_id', $member->id)->value('balance_units');
        $this->loginAs('finance-manager');

        $this->get('/admin/payments/'.$purchase->id)->assertInertia(fn (Assert $page) => $page
            ->where('purchase.disputeStatus', 'open')
            ->where('purchase.disputeId', 'disp_ADM')
            ->where('purchase.disputedAt', fn ($at) => $at !== null)
            ->where('purchase.duplicatePaymentIds', ['pay_ADM_2'])
            ->where('timeline', function ($timeline): bool {
                $labels = collect($timeline)->pluck('label');

                return $labels->contains('Payment dispute · open')
                    && $labels->contains('Additional payment received')
                    && $labels->contains('Webhook · Dispute opened');
            }));
        $this->assertSame($coinsBefore, (int) WalletAccount::query()->where('user_id', $member->id)->value('balance_units'));
        $this->assertSame('paid', $purchase->fresh()->status);
    }
}
