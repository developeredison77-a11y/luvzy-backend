<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Referrals;

use App\Jobs\EvaluateReferral;
use App\Models\AdminAuditLog;
use App\Models\CoinPurchase;
use App\Models\Referral;
use App\Models\ReferralEvent;
use App\Models\ReferralReward;
use App\Models\UserRiskSignal;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Referrals\ReferralActionRejected;
use App\Services\Referrals\ReferralRewardService;
use App\Services\Referrals\UserRiskSignalRecorder;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

/** Owner rule: every referral reward waits for an admin. Nothing is credited before approval; rejection moves no money. */
final class ReferralAdminApprovalTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    private const NOTE = 'Checked the payments and the friend; decision recorded.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->setUpReferrals();
    }

    private function ledgerRewards(): int
    {
        return WalletLedgerEntry::query()->where('reference_type', 'referral_reward')->count();
    }

    /** @return array<string, array{0: list<array{0: string, 1: int}>}> purchases of the friend: provider, paise */
    public static function friendPayments(): array
    {
        return [
            'razorpay only' => [[['razorpay', 50000]]],
            'google play only' => [[['google_play', 50000]]],
            'mixed razorpay and play' => [[['razorpay', 30000], ['google_play', 20000]]],
        ];
    }

    /** @param list<array{0: string, 1: int}> $payments */
    #[DataProvider('friendPayments')]
    public function test_a_clean_friend_always_creates_a_pending_reward_with_the_approval_reason_first_and_credits_nothing(array $payments): void
    {
        $referral = $this->referral();
        $walletBefore = $this->coins($referral->referrer);
        foreach ($payments as [$provider, $paise]) {
            $this->paid($referral->referred, $paise, $provider === 'google_play' ? ['provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY] : []);
        }

        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));

        $reward = $this->reward($referral);
        $this->assertSame(ReferralReward::PENDING_REVIEW, $reward->status);
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL], $reward->hold_reasons);
        $this->assertNull($reward->credited_at);
        $this->assertNull($reward->credit_ledger_entry_id);
        $this->assertSame($walletBefore, $this->coins($referral->referrer));
        $this->assertSame(0, $this->ledgerRewards());
        $this->assertSame(Referral::QUALIFIED, $referral->fresh()->status);
        $held = ReferralEvent::query()->where('referral_id', $referral->id)->where('type', ReferralEvent::REWARD_HELD)->sole();
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL], $held->data['reasons']);
        $this->assertSame(0, ReferralEvent::query()->where('type', ReferralEvent::REWARD_CREDITED)->count());
    }

    public function test_a_flagged_friend_adds_the_risk_reason_after_the_approval_reason(): void
    {
        $referral = $this->referral();
        app(UserRiskSignalRecorder::class)->record($referral->referrer_user_id, UserRiskSignal::DEVICE, 'fid-x');
        app(UserRiskSignalRecorder::class)->record($referral->referred_user_id, UserRiskSignal::DEVICE, 'fid-x');
        $this->paid($referral->referred, 50000);

        $this->evaluate($referral);

        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_STRONG_RISK], $this->reward($referral)->hold_reasons);
        $this->assertSame(0, $this->coins($referral->referrer));
    }

    public function test_the_friends_purchase_is_never_blocked_and_the_evaluation_is_still_queued(): void
    {
        Queue::fake([EvaluateReferral::class]);
        $referral = $this->referral();
        $order = $this->paid($referral->referred, 50000, ['status' => CoinPurchase::CREATED, 'provider_payment_id' => null, 'paid_at' => null]);

        $settled = app(CoinPurchaseService::class)->settle($order, 'pay_APPROVAL1');

        $this->assertSame(CoinPurchase::PAID, $settled->status);
        $this->assertGreaterThan(0, $this->coins($referral->referred), 'the friend still receives the purchased coins');
        Queue::assertPushed(EvaluateReferral::class, fn (EvaluateReferral $job): bool => $job->referralId === $referral->id);
    }

    public function test_approval_credits_once_and_a_second_approval_is_refused(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);
        $this->evaluate($referral);
        $reward = $this->reward($referral);
        $service = app(ReferralRewardService::class);

        $service->approve($reward, $this->admin(), 'First.');
        try {
            $service->approve($reward, $this->admin(), 'Second.');
            $this->fail('A credited reward cannot be approved again.');
        } catch (ReferralActionRejected $rejected) {
            $this->assertSame(ReferralActionRejected::NOT_PENDING_REVIEW, $rejected->reason);
        }

        $this->assertSame(500, $this->coins($referral->referrer));
        $this->assertSame(1, $this->ledgerRewards());
        $this->assertSame(ReferralReward::CREDITED, $reward->fresh()->status);
    }

    public function test_a_refund_while_pending_blocks_approval_shows_the_banner_and_allows_rejection(): void
    {
        $referral = $this->referral();
        $purchase = $this->paid($referral->referred, 50000);
        $this->evaluate($referral);
        $reward = $this->reward($referral);
        $purchase->forceFill(['refunded_minor' => 1000, 'status' => CoinPurchase::PARTIALLY_REFUNDED])->save();
        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($referral));

        $admin = $this->loginAs('finance-manager');
        $this->get('/admin/referrals/'.$referral->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('reward.noLongerQualifies', true)->where('reward.canApprove', true)->where('reward.canVoid', true));

        $this->postJson('/admin/referrals/rewards/'.$reward->id.'/approve', ['note' => self::NOTE])->assertStatus(422)->assertJsonValidationErrors('referral');
        $this->assertSame(0, $this->coins($referral->referrer));
        $refused = AdminAuditLog::query()->where('action', 'referrals.reward.approved')->sole();
        $this->assertSame('failed', $refused->result);
        $this->assertSame(['refused' => 'no_longer_qualifies'], $refused->after_values);
        $this->assertSame($admin->id, $refused->admin_user_id);

        $this->post('/admin/referrals/rewards/'.$reward->id.'/void', ['note' => self::NOTE])->assertRedirect()->assertSessionHas('success');
        $this->assertSame(ReferralReward::VOIDED, $reward->fresh()->status);
        $this->assertSame(0, $this->coins($referral->referrer));
    }

    public function test_rejection_applies_to_pending_rewards_only_moves_no_money_and_is_final(): void
    {
        $pending = $this->referral();
        $this->paid($pending->referred, 50000);
        $this->evaluate($pending);
        $approved = $this->referral();
        $this->paid($approved->referred, 50000);
        $this->evaluateAndApprove($approved);
        $ledgerBefore = WalletLedgerEntry::query()->count();
        $admin = $this->loginAs('finance-manager');

        $this->post('/admin/referrals/rewards/'.$this->reward($pending)->id.'/void', ['note' => self::NOTE])->assertRedirect();
        $this->postJson('/admin/referrals/rewards/'.$this->reward($approved)->id.'/void', ['note' => self::NOTE])->assertStatus(422);
        $this->postJson('/admin/referrals/rewards/'.$this->reward($pending)->id.'/approve', ['note' => self::NOTE])->assertStatus(422);

        $this->assertSame(ReferralReward::VOIDED, $this->reward($pending)->status);
        $this->assertSame($admin->id, $this->reward($pending)->voided_by_admin_id);
        $this->assertSame(ReferralReward::CREDITED, $this->reward($approved)->status);
        $this->assertSame($ledgerBefore, WalletLedgerEntry::query()->count());
        $this->assertSame(0, $this->coins($pending->referrer));
        $this->assertSame(500, $this->coins($approved->referrer));
    }

    public function test_caps_only_warn_the_admin_and_never_block_approval(): void
    {
        $this->settings(['monthly_cap' => 1]);
        $referrer = $this->boy('Referrer');
        $first = $this->referral($referrer, $this->boy('First'));
        $this->paid($first->referred, 50000);
        $this->evaluateAndApprove($first);
        $second = $this->referral($referrer, $this->boy('Second'));
        $this->paid($second->referred, 50000);
        $this->evaluate($second);
        $this->loginAs('finance-manager');

        $this->get('/admin/referrals/'.$second->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('reward.holdReasons', [ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_MONTHLY_CAP])
            ->where('reward.capUsage.month', 1)->where('reward.capUsage.monthlyCap', 1)
            ->where('reward.capUsage.approvalReachesCap', true)->where('reward.capUsage.approvalExceedsCap', true));

        $this->post('/admin/referrals/rewards/'.$this->reward($second)->id.'/approve', ['note' => self::NOTE])->assertRedirect()->assertSessionHas('success');

        $this->assertSame(ReferralReward::CREDITED, $this->reward($second)->status);
        $this->assertSame(1000, $this->coins($referrer));
    }

    public function test_a_reward_below_the_cap_shows_no_cap_warning(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);
        $this->evaluate($referral);
        $this->loginAs('finance-manager');

        $this->get('/admin/referrals/'.$referral->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('reward.capUsage.approvalReachesCap', false)->where('reward.capUsage.approvalExceedsCap', false)->where('reward.noLongerQualifies', false));
    }

    public function test_cap_usage_counts_credited_and_reversed_rewards_of_the_month_and_all_time(): void
    {
        $referrer = $this->boy('Referrer');
        $service = app(ReferralRewardService::class);
        $this->assertSame(['month' => 0, 'lifetime' => 0], $service->capUsage($referrer->id));

        $first = $this->referral($referrer, $this->boy('One'));
        $purchase = $this->paid($first->referred, 50000);
        $this->evaluateAndApprove($first);
        $second = $this->referral($referrer, $this->boy('Two'));
        $this->paid($second->referred, 50000);
        $this->evaluate($second); // pending: not counted
        $this->assertSame(['month' => 1, 'lifetime' => 1], $service->capUsage($referrer->id));

        $this->reward($first)->forceFill(['credited_at' => now()->subMonths(2)])->save();
        $this->assertSame(['month' => 0, 'lifetime' => 1], $service->capUsage($referrer->id));

        $this->refundPurchaseForTest($purchase);
        $this->evaluate($first);
        $this->assertSame(ReferralReward::REVERSED, $this->reward($first)->status);
        $this->assertSame(['month' => 0, 'lifetime' => 1], $service->capUsage($referrer->id));
    }

    private function refundPurchaseForTest(CoinPurchase $purchase): void
    {
        $purchase->forceFill(['refunded_minor' => 50000, 'status' => CoinPurchase::REFUNDED])->save();
    }

    public function test_the_member_sees_under_review_then_earned_or_not_approved_with_the_decision_time(): void
    {
        $referrer = $this->boy('Referrer');
        $a = $this->referral($referrer, $this->boy('Aman Shah'));
        $b = $this->referral($referrer, $this->boy('Bhav Patel'));
        foreach ([$a, $b] as $referral) {
            $this->paid($referral->referred, 50000);
            $this->evaluate($referral);
        }

        $pending = $this->actingAs($referrer)->getJson('/api/v1/referrals')->assertOk();
        $this->assertEqualsCanonicalizing(['under_review', 'under_review'], array_column($pending->json('referrals.data'), 'status'));
        $this->assertSame(0, $pending->json('totals.coins_earned'));
        $this->assertSame(0, $pending->json('totals.qualified'));

        $this->approveReward($a);
        $voided = app(ReferralRewardService::class)->void($this->reward($b), $this->admin(), 'Internal only.');

        $after = $this->actingAs($referrer)->getJson('/api/v1/referrals')->assertOk();
        $statuses = collect($after->json('referrals.data'))->pluck('status', 'name');
        $this->assertSame('reward_earned', $statuses['Aman S.']);
        $this->assertSame('not_eligible', $statuses['Bhav P.']);
        $this->assertSame(500, $after->json('totals.coins_earned'));
        $rewards = collect($after->json('rewards'))->keyBy('name');
        $this->assertSame('voided', $rewards['Bhav P.']['status']);
        $this->assertSame($voided->voided_at->toJSON(), $rewards['Bhav P.']['at']);
        $this->assertSame($this->reward($a)->credited_at->toJSON(), $rewards['Aman S.']['at']);
        $this->assertStringNotContainsString('Internal only', (string) $after->getContent());
    }

    public function test_existing_pending_rewards_are_never_auto_credited_by_the_sweep(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);
        $this->evaluate($referral);

        $this->artisan('referrals:reconcile')->assertExitCode(0);

        $this->assertSame(ReferralReward::PENDING_REVIEW, $this->reward($referral)->status);
        $this->assertSame(0, $this->ledgerRewards());
    }
}
