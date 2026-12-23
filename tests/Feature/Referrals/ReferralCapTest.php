<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\CoinPurchase;
use App\Models\Referral;
use App\Models\ReferralEvent;
use App\Models\ReferralReward;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Referrals\ReferralActionRejected;
use App\Services\Referrals\ReferralRewardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

final class ReferralCapTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReferrals();
    }

    /** A new friend of $referrer who has paid exactly Rs 500, evaluated: the reward waits for admin approval. */
    private function pendingFriend(User $referrer, int $paise = 50000): Referral
    {
        $referral = $this->referral($referrer, $this->boy('Friend'));
        $this->paid($referral->referred, $paise);
        $this->evaluate($referral);

        return $referral;
    }

    /** The same friend, with the reward approved by an admin (credited, counted by the caps). */
    private function qualifiedFriend(User $referrer, int $paise = 50000): Referral
    {
        $referral = $this->pendingFriend($referrer, $paise);
        $this->approveReward($referral);

        return $referral;
    }

    public function test_the_default_monthly_cap_is_twenty_and_the_21st_carries_the_cap_reason(): void
    {
        $referrer = $this->boy('Referrer');
        for ($i = 1; $i <= 20; $i++) {
            $this->assertSame(ReferralReward::CREDITED, $this->reward($this->qualifiedFriend($referrer))->status, "reward {$i}");
        }

        $twentyFirst = $this->pendingFriend($referrer);

        $reward = $this->reward($twentyFirst);
        $this->assertSame(ReferralReward::PENDING_REVIEW, $reward->status);
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_MONTHLY_CAP], $reward->hold_reasons);
        $this->assertSame(10000, $this->coins($referrer));
        $this->assertSame(Referral::QUALIFIED, $twentyFirst->fresh()->status);
        $this->assertContains(ReferralEvent::REWARD_HELD, ReferralEvent::query()->where('referral_id', $twentyFirst->id)->pluck('type')->all());
        $this->assertSame(['month' => 20, 'lifetime' => 20], app(ReferralRewardService::class)->capUsage($referrer->id));
    }

    public function test_a_monthly_cap_of_zero_marks_every_reward_as_over_the_cap(): void
    {
        $this->settings(['monthly_cap' => 0]);
        $referral = $this->pendingFriend($this->boy('Referrer'));

        $this->assertSame(ReferralReward::PENDING_REVIEW, $this->reward($referral)->status);
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_MONTHLY_CAP], $this->reward($referral)->hold_reasons);
        $this->assertSame(0, $this->coins($referral->referrer));
    }

    public function test_the_cap_counts_per_referrer(): void
    {
        $this->settings(['monthly_cap' => 1]);
        [$a, $b] = [$this->boy('A'), $this->boy('B')];

        $this->assertSame(ReferralReward::CREDITED, $this->reward($this->qualifiedFriend($a))->status);
        $this->assertSame(ReferralReward::CREDITED, $this->reward($this->qualifiedFriend($b))->status);
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_MONTHLY_CAP], $this->reward($this->pendingFriend($a))->hold_reasons);
        $this->assertSame(['month' => 1, 'lifetime' => 1], app(ReferralRewardService::class)->capUsage($b->id));
    }

    public function test_a_reversed_reward_still_uses_up_the_months_cap(): void
    {
        $this->settings(['monthly_cap' => 1]);
        $referrer = $this->boy('Referrer');
        $first = $this->qualifiedFriend($referrer);
        CoinPurchase::query()->where('user_id', $first->referred_user_id)->update(['refunded_minor' => 50000, 'status' => CoinPurchase::REFUNDED]);
        $this->assertSame(ReferralRewardService::REVERSED, $this->evaluate($first));

        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_MONTHLY_CAP], $this->reward($this->pendingFriend($referrer))->hold_reasons);
    }

    public function test_the_month_is_the_calendar_month_in_india_not_utc(): void
    {
        $this->settings(['monthly_cap' => 1]);
        $referrer = $this->boy('Referrer');
        $first = $this->qualifiedFriend($referrer);
        // 2026-12-31 20:00 UTC is already 2027-01-01 01:30 in Kolkata.
        $this->reward($first)->forceFill(['credited_at' => Carbon::parse('2026-12-31 20:00:00', 'UTC')])->save();

        Carbon::setTestNow(Carbon::parse('2027-01-01 00:30:00', 'UTC'));
        $this->assertContains(ReferralReward::HOLD_MONTHLY_CAP, $this->reward($this->pendingFriend($referrer))->hold_reasons);

        // The reward from 2026-12-31 18:00 UTC (23:30 Kolkata, still December) does not count in January.
        $this->reward($first)->forceFill(['credited_at' => Carbon::parse('2026-12-31 18:00:00', 'UTC')])->save();
        $this->assertNotContains(ReferralReward::HOLD_MONTHLY_CAP, $this->reward($this->pendingFriend($referrer))->hold_reasons);
        Carbon::setTestNow();
    }

    public function test_the_lifetime_cap(): void
    {
        $this->settings(['lifetime_cap' => 2, 'monthly_cap' => 100]);
        $referrer = $this->boy('Referrer');

        $this->assertSame(ReferralReward::CREDITED, $this->reward($this->qualifiedFriend($referrer))->status);
        $this->assertSame(ReferralReward::CREDITED, $this->reward($this->qualifiedFriend($referrer))->status);
        $third = $this->reward($this->pendingFriend($referrer));

        $this->assertSame(ReferralReward::PENDING_REVIEW, $third->status);
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_LIFETIME_CAP], $third->hold_reasons);
    }

    public function test_both_caps_are_listed_when_both_apply(): void
    {
        $this->settings(['lifetime_cap' => 1, 'monthly_cap' => 1]);
        $referrer = $this->boy('Referrer');
        $this->qualifiedFriend($referrer);

        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_MONTHLY_CAP, ReferralReward::HOLD_LIFETIME_CAP], $this->reward($this->pendingFriend($referrer))->hold_reasons);
    }

    public function test_a_paused_programme_adds_its_reason_but_keeps_counting_progress(): void
    {
        $this->settings(['rewards_enabled' => false]);
        $referral = $this->pendingFriend($this->boy('Referrer'));

        $reward = $this->reward($referral);
        $this->assertSame(ReferralReward::PENDING_REVIEW, $reward->status);
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_PROGRAM_PAUSED], $reward->hold_reasons);
        $this->assertSame(50000, $referral->fresh()->qualifying_minor);
    }

    public function test_an_inactive_referrer_is_held(): void
    {
        $referrer = $this->boy('Referrer');
        $referrer->forceFill(['status' => 'suspended'])->save();

        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_REFERRER_INACTIVE], $this->reward($this->pendingFriend($referrer))->hold_reasons);
    }

    public function test_a_referrer_who_is_no_longer_a_boy_is_held(): void
    {
        $referrer = $this->boy('Referrer');
        $referrer->profile()->update(['account_type' => 'girl']);

        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_REFERRER_INACTIVE], $this->reward($this->pendingFriend($referrer))->hold_reasons);
    }

    public function test_a_friend_who_is_no_longer_a_boy_is_held(): void
    {
        $referral = $this->referral(null, $this->girl('Friend'));
        $this->paid($referral->referred, 50000);
        $this->evaluate($referral);

        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_ACCOUNT_TYPE_CHANGED], $this->reward($referral)->hold_reasons);
    }

    public function test_approving_a_held_reward_credits_it_once_with_the_same_key(): void
    {
        $this->settings(['monthly_cap' => 0]);
        $referral = $this->pendingFriend($this->boy('Referrer'));
        $reward = $this->reward($referral);
        $admin = $this->admin();
        $service = app(ReferralRewardService::class);

        $approved = $service->approve($reward, $admin, 'Looks genuine.');

        $this->assertSame(ReferralReward::CREDITED, $approved->status);
        $this->assertSame($admin->id, $approved->approved_by_admin_id);
        $this->assertNotNull($approved->credited_at);
        $this->assertSame(500, $this->coins($referral->referrer));
        $entry = WalletLedgerEntry::query()->where('idempotency_key', 'referral-reward:'.$reward->id)->sole();
        $this->assertSame('referral_reward', $entry->reference_type);
        $this->assertSame($entry->id, $approved->credit_ledger_entry_id);
        $event = ReferralEvent::query()->where('type', ReferralEvent::REWARD_APPROVED)->sole();
        $this->assertSame($admin->id, $event->actor_admin_id);
        $this->assertSame('Looks genuine.', $event->note);

        // A second approval, and any later evaluation, never credit again.
        try {
            $service->approve($reward, $admin, 'Again.');
            $this->fail('A credited reward cannot be approved again.');
        } catch (ReferralActionRejected $e) {
            $this->assertSame(ReferralActionRejected::NOT_PENDING_REVIEW, $e->reason);
        }
        $this->evaluate($referral);
        $this->assertSame(500, $this->coins($referral->referrer));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'referral_reward')->count());
    }

    public function test_approval_ignores_the_caps(): void
    {
        $this->settings(['monthly_cap' => 0, 'lifetime_cap' => 1]);
        $referral = $this->pendingFriend($this->boy('Referrer'));

        $approved = app(ReferralRewardService::class)->approve($this->reward($referral), $this->admin(), 'OK');

        $this->assertSame(ReferralReward::CREDITED, $approved->status);
    }

    public function test_approval_is_refused_when_the_friend_no_longer_qualifies(): void
    {
        $this->settings(['monthly_cap' => 0]);
        $referral = $this->pendingFriend($this->boy('Referrer'));
        CoinPurchase::query()->where('user_id', $referral->referred_user_id)->update(['refunded_minor' => 1, 'status' => CoinPurchase::PARTIALLY_REFUNDED]);

        try {
            app(ReferralRewardService::class)->approve($this->reward($referral), $this->admin(), 'Try');
            $this->fail('Approval must be refused.');
        } catch (ReferralActionRejected $e) {
            $this->assertSame(ReferralActionRejected::NO_LONGER_QUALIFIES, $e->reason);
        }

        $this->assertSame(ReferralReward::PENDING_REVIEW, $this->reward($referral)->status);
        $this->assertSame(0, $this->coins($referral->referrer));
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'referral_reward')->count());
    }

    public function test_approval_is_refused_when_the_referrer_or_friend_is_not_eligible(): void
    {
        $this->settings(['monthly_cap' => 0]);
        $cases = [
            'referrer suspended' => fn (Referral $r) => $r->referrer->forceFill(['status' => 'suspended'])->save(),
            'referrer girl' => fn (Referral $r) => $r->referrer->profile->forceFill(['account_type' => 'girl'])->save(),
            'friend girl' => fn (Referral $r) => $r->referred->profile->forceFill(['account_type' => 'girl'])->save(),
        ];

        foreach ($cases as $label => $break) {
            $referral = $this->pendingFriend($this->boy('Referrer'));
            $break($referral);

            try {
                app(ReferralRewardService::class)->approve($this->reward($referral), $this->admin(), 'Try');
                $this->fail("Approval must be refused: {$label}.");
            } catch (ReferralActionRejected $e) {
                $this->assertSame(ReferralActionRejected::REFERRER_NOT_ELIGIBLE, $e->reason, $label);
            }
            $this->assertSame(ReferralReward::PENDING_REVIEW, $this->reward($referral)->status, $label);
            $this->assertSame(0, $this->coins($referral->referrer), $label);
        }
    }

    public function test_approval_is_refused_when_a_dispute_is_pending(): void
    {
        $this->settings(['monthly_cap' => 0]);
        $referral = $this->pendingFriend($this->boy('Referrer'));
        CoinPurchase::query()->where('user_id', $referral->referred_user_id)->update(['dispute_status' => 'open']);

        $this->expectException(ReferralActionRejected::class);
        app(ReferralRewardService::class)->approve($this->reward($referral), $this->admin(), 'Try');
    }

    public function test_a_voided_reward_is_final_and_never_credited(): void
    {
        $this->settings(['monthly_cap' => 0]);
        $referral = $this->pendingFriend($this->boy('Referrer'));
        $reward = $this->reward($referral);
        $admin = $this->admin();
        $service = app(ReferralRewardService::class);

        $voided = $service->void($reward, $admin, 'Self referral.');

        $this->assertSame(ReferralReward::VOIDED, $voided->status);
        $this->assertSame($admin->id, $voided->voided_by_admin_id);
        $this->assertNotNull($voided->voided_at);
        $this->assertSame('Self referral.', ReferralEvent::query()->where('type', ReferralEvent::REWARD_VOIDED)->sole()->note);

        $this->settings(['monthly_cap' => 20]);
        $this->paid($referral->referred, 90000);
        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($referral));
        $this->assertSame(ReferralReward::VOIDED, $this->reward($referral)->status);
        $this->assertSame(0, $this->coins($referral->referrer));

        foreach ([fn () => $service->approve($reward, $admin, 'x'), fn () => $service->void($reward, $admin, 'x')] as $action) {
            try {
                $action();
                $this->fail('A voided reward is final.');
            } catch (ReferralActionRejected $e) {
                $this->assertSame(ReferralActionRejected::NOT_PENDING_REVIEW, $e->reason);
            }
        }
    }

    public function test_a_credited_reward_cannot_be_voided(): void
    {
        $referral = $this->qualifiedFriend($this->boy('Referrer'));

        $this->expectException(ReferralActionRejected::class);
        app(ReferralRewardService::class)->void($this->reward($referral), $this->admin(), 'Too late.');
    }
}
