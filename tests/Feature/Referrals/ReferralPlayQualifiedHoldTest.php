<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Jobs\EvaluateReferral;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\Referral;
use App\Models\ReferralEvent;
use App\Models\ReferralReward;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\GooglePlay\Contracts\PlayAccessTokenProvider;
use App\Services\Payments\GooglePlay\GooglePlayClient;
use App\Services\Payments\GooglePlay\GooglePlayPurchaseService;
use App\Services\Referrals\ReferralActionRejected;
use App\Services\Referrals\ReferralQualification;
use App\Services\Referrals\ReferralRewardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\Support\FakeGooglePlay;
use Tests\TestCase;

/** Owner rule: from the 4th Play-qualified friend of a referrer on, the reward waits for an admin. Never blocks the friend's purchase. */
final class ReferralPlayQualifiedHoldTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReferrals();
    }

    /** A new friend of $referrer with Razorpay $razorpay paise plus Google Play $play paise, evaluated. */
    private function friend(User $referrer, int $play, int $razorpay = 0): Referral
    {
        $referral = $this->referral($referrer, $this->boy('Friend'));
        if ($razorpay > 0) {
            $this->paid($referral->referred, $razorpay);
        }
        if ($play > 0) {
            $this->paid($referral->referred, $play, ['provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY]);
        }
        $this->evaluate($referral);

        return $referral;
    }

    /** The same kind of friend, with the reward approved by an admin (credited). */
    private function rewardedFriend(User $referrer, int $play, int $razorpay = 0): Referral
    {
        $referral = $this->friend($referrer, $play, $razorpay);
        $this->approveReward($referral);

        return $referral;
    }

    /** @return list<string> */
    private function eventTypes(Referral $referral): array
    {
        return ReferralEvent::query()->where('referral_id', $referral->id)->pluck('type')->all();
    }

    // Matrix 1
    public function test_compute_reports_only_counted_play_purchases(): void
    {
        $friend = $this->boy();
        $this->paid($friend, 20000);
        $this->paid($friend, 30000, ['provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY]);
        $this->paid($friend, 10000, ['provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY, 'dispute_status' => 'lost']);
        $this->paid($friend, 10000, ['provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY, 'status' => CoinPurchase::REFUNDED, 'refunded_minor' => 10000]);
        $this->paid($friend, 10000, ['provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY, 'currency' => 'USD']);

        $result = app(ReferralQualification::class)->compute($friend->id);

        $this->assertSame(50000, $result->qualifyingMinor);
        $this->assertSame(30000, $result->playQualifyingMinor);
    }

    // Matrix 2
    public function test_play_qualified_means_razorpay_alone_would_not_have_reached_the_threshold(): void
    {
        $referrer = $this->boy('Referrer');

        $this->assertTrue($this->reward($this->friend($referrer, 20000, 30000))->play_qualified);
        $this->assertFalse($this->reward($this->friend($referrer, 20000, 50000))->play_qualified);
        $this->assertTrue($this->reward($this->friend($referrer, 50000))->play_qualified);
        $this->assertFalse($this->reward($this->friend($referrer, 0, 50000))->play_qualified);
    }

    // Matrix 3
    public function test_the_first_three_play_friends_only_need_approval_and_the_next_ones_also_carry_the_play_limit_reason(): void
    {
        $referrer = $this->boy('Referrer');
        for ($i = 1; $i <= 3; $i++) {
            $reward = $this->reward($this->rewardedFriend($referrer, 50000));
            $this->assertSame(ReferralReward::CREDITED, $reward->status, "friend {$i}");
            $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL], $reward->hold_reasons, "friend {$i}");
        }

        foreach ([4, 5] as $i) {
            $referral = $this->friend($referrer, 50000);
            $reward = $this->reward($referral);
            $this->assertSame(ReferralReward::PENDING_REVIEW, $reward->status, "friend {$i}");
            $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_PLAY_QUALIFIED_LIMIT], $reward->hold_reasons);
            $this->assertNull($reward->credited_at);
            $this->assertSame(Referral::QUALIFIED, $referral->fresh()->status);
        }
        $this->assertSame(1500, $this->coins($referrer));
    }

    // Matrix 4
    public function test_a_razorpay_only_friend_never_carries_the_play_limit_reason(): void
    {
        $referrer = $this->boy('Referrer');
        for ($i = 0; $i < 3; $i++) {
            $this->rewardedFriend($referrer, 50000);
        }

        $reward = $this->reward($this->rewardedFriend($referrer, 0, 50000));

        $this->assertSame(ReferralReward::CREDITED, $reward->status);
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL], $reward->hold_reasons);
        $this->assertFalse($reward->play_qualified);
        $this->assertSame(2000, $this->coins($referrer));
    }

    // Matrix 5
    public function test_a_razorpay_only_referrer_never_gets_the_play_limit_reason(): void
    {
        $referrer = $this->boy('Referrer');
        for ($i = 0; $i < 10; $i++) {
            $reward = $this->reward($this->rewardedFriend($referrer, 0, 50000));
            $this->assertSame(ReferralReward::CREDITED, $reward->status);
            $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL], $reward->hold_reasons);
        }

        $this->assertSame(5000, $this->coins($referrer));
    }

    // Matrix 6
    public function test_reversed_and_voided_play_rewards_still_count_toward_the_limit(): void
    {
        $referrer = $this->boy('Referrer');
        $first = $this->referral($referrer, $this->boy('Friend'));
        $purchase = $this->paid($first->referred, 50000, ['provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY]);
        $this->evaluateAndApprove($first);
        $this->friend($referrer, 50000);
        $this->friend($referrer, 50000);
        $purchase->forceFill(['refunded_minor' => 100, 'status' => CoinPurchase::PARTIALLY_REFUNDED])->save();
        $this->assertSame(ReferralRewardService::REVERSED, $this->evaluate($first));

        $this->assertContains(ReferralReward::HOLD_PLAY_QUALIFIED_LIMIT, $this->reward($this->friend($referrer, 50000))->hold_reasons);

        // Voided: limit of 1, then the held second reward is voided and the third still carries the limit reason.
        config(['referrals.play_qualified_review_after' => 1]);
        $other = $this->boy('Other referrer');
        $this->assertSame(ReferralReward::CREDITED, $this->reward($this->rewardedFriend($other, 50000))->status);
        $held = $this->friend($other, 50000);
        app(ReferralRewardService::class)->void($this->reward($held), $this->admin(), 'Not a real friend.');
        $this->assertSame(ReferralReward::VOIDED, $this->reward($held)->status);

        $this->assertContains(ReferralReward::HOLD_PLAY_QUALIFIED_LIMIT, $this->reward($this->friend($other, 50000))->hold_reasons);
    }

    // Matrix 7
    public function test_a_held_reward_stays_unchanged_on_re_evaluation(): void
    {
        $referrer = $this->boy('Referrer');
        for ($i = 0; $i < 3; $i++) {
            $this->rewardedFriend($referrer, 50000);
        }
        $held = $this->friend($referrer, 50000);

        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($held, 'sweep'));
        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($held, 'settled'));

        $this->assertSame(ReferralReward::PENDING_REVIEW, $this->reward($held)->status);
        $this->assertSame(1500, $this->coins($referrer));
    }

    // Matrix 8
    public function test_a_held_reward_with_a_refund_cannot_be_approved_but_can_be_voided(): void
    {
        $referrer = $this->boy('Referrer');
        for ($i = 0; $i < 3; $i++) {
            $this->rewardedFriend($referrer, 50000);
        }
        $held = $this->friend($referrer, 50000);
        CoinPurchase::query()->where('user_id', $held->referred_user_id)->update(['refunded_minor' => 100, 'status' => CoinPurchase::PARTIALLY_REFUNDED]);

        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($held));
        try {
            app(ReferralRewardService::class)->approve($this->reward($held), $this->admin(), 'Looks fine.');
            $this->fail('Approve must be refused.');
        } catch (ReferralActionRejected $rejected) {
            $this->assertSame(ReferralActionRejected::NO_LONGER_QUALIFIES, $rejected->reason);
        }
        $this->assertSame(1500, $this->coins($referrer));

        app(ReferralRewardService::class)->void($this->reward($held), $this->admin(), 'Refunded.');
        $this->assertSame(ReferralReward::VOIDED, $this->reward($held)->status);
    }

    // Matrix 9
    public function test_approve_credits_once_and_void_is_final(): void
    {
        $referrer = $this->boy('Referrer');
        for ($i = 0; $i < 3; $i++) {
            $this->rewardedFriend($referrer, 50000);
        }
        $approved = $this->friend($referrer, 50000);
        $voided = $this->friend($referrer, 50000);
        $service = app(ReferralRewardService::class);

        $service->approve($this->reward($approved), $this->admin(), 'Verified by call.');
        try {
            $service->approve($this->reward($approved), $this->admin(), 'Again.');
            $this->fail('Second approve must be refused.');
        } catch (ReferralActionRejected $rejected) {
            $this->assertSame(ReferralActionRejected::NOT_PENDING_REVIEW, $rejected->reason);
        }
        $reward = $this->reward($approved);
        $this->assertSame(ReferralReward::CREDITED, $reward->status);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'referral-reward:'.$reward->id)->count());
        $this->assertSame(2000, $this->coins($referrer));

        $service->void($this->reward($voided), $this->admin(), 'Suspicious.');
        $this->expectException(ReferralActionRejected::class);
        try {
            $service->approve($this->reward($voided), $this->admin(), 'Changed my mind.');
        } finally {
            $this->assertSame(ReferralReward::VOIDED, $this->reward($voided)->status);
            $this->assertSame(2000, $this->coins($referrer));
        }
    }

    // Matrix 10
    public function test_another_referrer_is_unaffected(): void
    {
        $a = $this->boy('Referrer A');
        $b = $this->boy('Referrer B');
        for ($i = 0; $i < 4; $i++) {
            $this->friend($a, 50000);
        }

        $reward = $this->reward($this->rewardedFriend($b, 50000));
        $this->assertSame(ReferralReward::CREDITED, $reward->status);
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL], $reward->hold_reasons);
        $this->assertSame(500, $this->coins($b));
    }

    // Matrix 11
    public function test_a_limit_of_zero_holds_every_play_qualified_reward(): void
    {
        config(['referrals.play_qualified_review_after' => 0]);
        $referrer = $this->boy('Referrer');

        $play = $this->reward($this->friend($referrer, 50000));
        $razorpay = $this->reward($this->friend($referrer, 0, 50000));

        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_PLAY_QUALIFIED_LIMIT], $play->hold_reasons);
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL], $razorpay->hold_reasons);
    }

    // Matrix 12
    public function test_the_monthly_cap_and_the_play_limit_are_both_listed(): void
    {
        config(['referrals.play_qualified_review_after' => 0]);
        $this->settings(['monthly_cap' => 0]);

        $reward = $this->reward($this->friend($this->boy('Referrer'), 50000));

        $this->assertSame(ReferralReward::HOLD_ADMIN_APPROVAL, $reward->hold_reasons[0]);
        $this->assertEqualsCanonicalizing([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_MONTHLY_CAP, ReferralReward::HOLD_PLAY_QUALIFIED_LIMIT], $reward->hold_reasons);
    }

    // Matrix 13
    public function test_event_data_records_the_play_facts(): void
    {
        $referrer = $this->boy('Referrer');
        $credited = $this->friend($referrer, 20000, 30000);
        $this->friend($referrer, 50000);
        $this->friend($referrer, 50000);
        $held = $this->friend($referrer, 50000);

        $qualified = ReferralEvent::query()->where('referral_id', $credited->id)->where('type', ReferralEvent::QUALIFIED)->first();
        $this->assertTrue($qualified->data['play_qualified']);
        $this->assertSame(20000, $qualified->data['play_minor']);
        $heldEvent = ReferralEvent::query()->where('referral_id', $held->id)->where('type', ReferralEvent::REWARD_HELD)->first();
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_PLAY_QUALIFIED_LIMIT], $heldEvent->data['reasons']);
        $this->assertSame(3, $heldEvent->data['play_qualified_count']);
        $this->assertContains(ReferralEvent::REWARD_HELD, $this->eventTypes($held));
    }

    // Matrix 16 (lives here: PlayPurchaseVerificationTest belongs to another change)
    public function test_a_friends_play_purchase_is_credited_and_queues_evaluation_when_the_referrer_is_at_the_limit(): void
    {
        config([
            'services.google_play.package_name' => 'in.luvzy.app',
            'services.google_play.base_url' => 'https://androidpublisher.googleapis.com/androidpublisher/v3',
            'services.google_play.billing_enabled' => true,
            'services.google_play.accept_test_purchases' => true,
        ]);
        $this->app->instance(PlayAccessTokenProvider::class, new class implements PlayAccessTokenProvider
        {
            public function token(): string
            {
                return 'bearer-abc';
            }

            public function forget(): void {}
        });
        $this->app->forgetInstance(GooglePlayClient::class);
        $google = new FakeGooglePlay;
        $google->register();

        $referrer = $this->boy('Referrer');
        for ($i = 0; $i < 3; $i++) {
            $this->rewardedFriend($referrer, 50000);
        }
        $referral = $this->referral($referrer, $this->boy('Friend'));
        $friend = $referral->referred;
        $package = CoinPackage::query()->create([
            'code' => 'starter-pack', 'name' => 'Starter', 'coin_amount' => 50, 'bonus_coins' => 5, 'price_minor' => 50000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1,
        ]);
        $row = (new CoinPurchase)->forceFill([
            'user_id' => $friend->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 50, 'bonus_coins' => 5, 'total_coins' => 55, 'amount_minor' => 50000, 'currency' => 'INR',
            'idempotency_key' => 'play-row-0000000001', 'provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY, 'mode' => null,
            'platform' => 'android', 'status' => CoinPurchase::CREATED,
        ]);
        $row->save();
        $google->product = FakeGooglePlay::purchase($friend, $row);
        $google->order = FakeGooglePlay::orderTotal('500');
        Queue::fake();

        $result = $this->app->make(GooglePlayPurchaseService::class)->verify($friend, 'SECRET.play/token+0001', 'coins_starter_pack');

        $this->assertSame('credited', $result['outcome']);
        $this->assertSame(CoinPurchase::PAID, $row->fresh()->status);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$row->id)->count());
        Queue::assertPushed(EvaluateReferral::class, fn (EvaluateReferral $job): bool => $job->referralId === $referral->id);
        $this->assertSame(1500, $this->coins($referrer));
        $this->assertSame(0, DB::table('referral_rewards')->where('referral_id', $referral->id)->count());
    }
}
