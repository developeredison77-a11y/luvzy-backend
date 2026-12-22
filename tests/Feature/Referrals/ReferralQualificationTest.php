<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\User;
use App\Services\Referrals\QualificationResult;
use App\Services\Referrals\ReferralEvaluationDeferred;
use App\Services\Referrals\ReferralQualification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

final class ReferralQualificationTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReferrals();
    }

    private function compute(User $friend): QualificationResult
    {
        return app(ReferralQualification::class)->compute($friend->id);
    }

    public function test_threshold_boundary_is_decided_by_the_amount_paid(): void
    {
        $friend = $this->boy();
        $this->paid($friend, 49999);
        $this->assertSame(49999, $this->compute($friend)->qualifyingMinor);

        $this->paid($friend, 1);
        $result = $this->compute($friend);
        $this->assertSame(50000, $result->qualifyingMinor);
        $this->assertSame(50000, $result->retainedMinor);
        $this->assertCount(2, $result->countedPurchaseIds);
    }

    public function test_demo_orders_do_not_count(): void
    {
        $friend = $this->boy();
        $this->paid($friend, 50000, ['provider' => 'demo', 'mode' => null]);

        $this->assertSame(0, $this->compute($friend)->qualifyingMinor);
    }

    public function test_sideload_test_checkout_orders_do_not_count(): void
    {
        $friend = $this->boy();
        $this->paid($friend, 50000, ['play_report_status' => CoinPurchase::PLAY_REPORT_SIDELOAD_TEST]);

        $this->assertSame(0, $this->compute($friend)->qualifyingMinor);
    }

    public function test_orders_of_the_other_mode_and_legacy_orders_without_a_mode_do_not_count(): void
    {
        $friend = $this->boy();
        $this->paid($friend, 20000, ['mode' => 'live']);
        $this->paid($friend, 20000, ['mode' => null]);
        $this->paid($friend, 10000);

        $this->assertSame(10000, $this->compute($friend)->qualifyingMinor);
    }

    public function test_production_counts_live_payments_only(): void
    {
        $this->app['env'] = 'production';
        $friend = $this->boy();
        $this->paid($friend, 30000, ['mode' => 'test']);
        $this->paid($friend, 20000, ['mode' => 'live']);

        $this->assertSame(20000, $this->compute($friend)->qualifyingMinor);
    }

    public function test_unpaid_and_unconfirmed_orders_do_not_count(): void
    {
        $friend = $this->boy();
        $this->paid($friend, 10000, ['status' => CoinPurchase::CREATED, 'provider_payment_id' => null, 'paid_at' => null]);
        $this->paid($friend, 10000, ['status' => CoinPurchase::FAILED]);
        $this->paid($friend, 10000, ['paid_at' => null]);

        $this->assertSame(0, $this->compute($friend)->qualifyingMinor);
    }

    public function test_refunded_amounts_are_subtracted(): void
    {
        $friend = $this->boy();
        $this->paid($friend, 50000, ['status' => CoinPurchase::PARTIALLY_REFUNDED, 'refunded_minor' => 12000]);
        $this->paid($friend, 10000, ['status' => CoinPurchase::REFUNDED, 'refunded_minor' => 10000]);

        $result = $this->compute($friend);
        $this->assertSame(38000, $result->qualifyingMinor);
        $this->assertSame(38000, $result->retainedMinor);
        $this->assertSame(22000, $result->refundedMinor);
    }

    public function test_pending_admin_refunds_are_reserved_but_failed_ones_are_not(): void
    {
        $friend = $this->boy();
        $purchase = $this->paid($friend, 50000);
        $this->adminRefund($purchase, 10000);
        $this->adminRefund($purchase, 5000, CoinPurchaseRefund::CREATING);
        $this->adminRefund($purchase, 7000, CoinPurchaseRefund::UNKNOWN);
        $this->adminRefund($purchase, 9000, CoinPurchaseRefund::FAILED);
        $this->adminRefund($purchase, 3000, CoinPurchaseRefund::PROCESSED);

        $result = $this->compute($friend);
        $this->assertSame(28000, $result->qualifyingMinor);
        // A reservation is not a refund yet: it does not lower what is retained.
        $this->assertSame(50000, $result->retainedMinor);
    }

    public function test_an_applied_refund_is_not_reserved_twice(): void
    {
        $friend = $this->boy();
        $purchase = $this->paid($friend, 50000, ['status' => CoinPurchase::PARTIALLY_REFUNDED, 'refunded_minor' => 10000, 'applied_refund_ids' => ['rfnd_1']]);
        $this->adminRefund($purchase, 10000)->forceFill(['provider_refund_id' => 'rfnd_1'])->save();

        $this->assertSame(40000, $this->compute($friend)->qualifyingMinor);
    }

    public function test_dispute_states(): void
    {
        $friend = $this->boy();
        $this->paid($friend, 10000, ['dispute_status' => 'open']);
        $this->paid($friend, 10000, ['dispute_status' => 'under_review']);
        $this->paid($friend, 10000, ['dispute_status' => 'action_required']);
        $this->paid($friend, 10000, ['dispute_status' => 'closed']);
        $this->paid($friend, 10000, ['dispute_status' => 'lost']);
        $this->paid($friend, 10000, ['dispute_status' => 'won']);

        $result = $this->compute($friend);
        // Only the undisputed-or-won purchase qualifies; the lost one is not retained either; the others await a decision.
        $this->assertSame(10000, $result->qualifyingMinor);
        $this->assertSame(50000, $result->retainedMinor);
        $this->assertSame(10000, $result->lostDisputeMinor);
        $this->assertTrue($result->hasPendingDispute);
    }

    public function test_a_won_dispute_leaves_no_pending_dispute(): void
    {
        $friend = $this->boy();
        $this->paid($friend, 50000, ['dispute_status' => 'won']);

        $result = $this->compute($friend);
        $this->assertSame(50000, $result->qualifyingMinor);
        $this->assertFalse($result->hasPendingDispute);
    }

    public function test_only_the_friends_own_purchases_count(): void
    {
        [$friend, $other] = [$this->boy(), $this->boy()];
        $this->paid($other, 50000);

        $this->assertSame(0, $this->compute($friend)->qualifyingMinor);
    }

    public function test_evaluation_is_deferred_when_the_payment_mode_is_unknown_outside_production(): void
    {
        config(['services.razorpay.mode' => 'broken']);
        $friend = $this->boy();

        $this->expectException(ReferralEvaluationDeferred::class);
        $this->compute($friend);
    }
}
