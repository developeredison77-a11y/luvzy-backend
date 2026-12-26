<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\CoinPurchase;
use App\Models\ReferralReward;
use App\Models\User;
use App\Services\Referrals\QualificationResult;
use App\Services\Referrals\ReferralQualification;
use App\Services\Referrals\ReferralRewardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

final class ReferralGooglePlayQualificationTest extends TestCase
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

    /** @param array<string, mixed> $attributes */
    private function play(User $friend, int $amountMinor, array $attributes = []): CoinPurchase
    {
        return $this->paid($friend, $amountMinor, $attributes + ['provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY]);
    }

    public function test_a_verified_play_purchase_of_500_rupees_qualifies_the_referral(): void
    {
        $referral = $this->referral();
        $this->play($referral->referred, 50000);

        $this->assertSame(50000, $this->compute($referral->referred)->qualifyingMinor);
        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL], $this->reward($referral)->hold_reasons);
        $this->assertSame(0, $this->coins($referral->referrer));
        $this->approveReward($referral);
        $this->assertSame(500, $this->coins($referral->referrer));
    }

    public function test_a_play_refund_below_500_rupees_stops_the_qualification_and_reverses_a_credited_reward(): void
    {
        $referral = $this->referral();
        $purchase = $this->play($referral->referred, 50000);
        $this->evaluateAndApprove($referral);

        $purchase->forceFill(['refunded_minor' => 100, 'status' => CoinPurchase::PARTIALLY_REFUNDED])->save();

        $this->assertSame(49900, $this->compute($referral->referred)->qualifyingMinor);
        $this->assertSame(ReferralRewardService::REVERSED, $this->evaluate($referral));
        $this->assertSame(ReferralReward::REVERSED, $this->reward($referral)->status);
        $this->assertSame(0, $this->coins($referral->referrer));
    }

    public function test_a_fully_refunded_play_purchase_counts_nothing(): void
    {
        $friend = $this->boy();
        $this->play($friend, 50000, ['status' => CoinPurchase::REFUNDED, 'refunded_minor' => 50000]);

        $result = $this->compute($friend);
        $this->assertSame(0, $result->qualifyingMinor);
        $this->assertSame(50000, $result->refundedMinor);
    }

    public function test_play_test_mode_purchases_do_not_count_in_production(): void
    {
        $this->app['env'] = 'production';
        $friend = $this->boy();
        $this->play($friend, 30000, ['mode' => 'test']);
        $this->play($friend, 20000, ['mode' => 'live']);

        $this->assertSame(20000, $this->compute($friend)->qualifyingMinor);
    }

    public function test_play_purchases_in_other_currencies_do_not_count(): void
    {
        $friend = $this->boy();
        $this->play($friend, 50000, ['currency' => 'USD']);

        $this->assertSame(0, $this->compute($friend)->qualifyingMinor);
    }

    public function test_razorpay_and_play_purchases_add_up(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 30000);
        $this->play($referral->referred, 20000);

        $result = $this->compute($referral->referred);
        $this->assertSame(50000, $result->qualifyingMinor);
        $this->assertCount(2, $result->countedPurchaseIds);
        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));
    }

    public function test_other_providers_still_do_not_count(): void
    {
        $friend = $this->boy();
        $this->paid($friend, 50000, ['provider' => 'demo']);

        $this->assertSame(0, $this->compute($friend)->qualifyingMinor);
    }
}
