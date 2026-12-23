<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Events\MemberPageUpdated;
use App\Models\CoinPurchase;
use App\Models\Referral;
use App\Models\ReferralEvent;
use App\Models\ReferralReward;
use App\Models\ReferralSetting;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Referrals\ReferralRewardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

final class ReferralRewardTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReferrals();
    }

    public function test_499_99_rupees_gives_nothing(): void
    {
        $referral = $this->referral();
        $this->paid(User::query()->findOrFail($referral->referred_user_id), 49999);

        $this->assertSame(ReferralRewardService::PENDING, $this->evaluate($referral));
        $this->assertNull($this->reward($referral));
        $this->assertSame(0, $this->coins($referral->referrer));
        $this->assertSame(49999, $referral->fresh()->qualifying_minor);
        $this->assertSame(Referral::PENDING, $referral->fresh()->status);
    }

    public function test_exactly_500_rupees_creates_a_pending_reward_that_credits_exactly_500_coins_once_on_approval(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);

        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));
        $reward = $this->reward($referral);
        $this->assertSame(ReferralReward::PENDING_REVIEW, $reward->status);
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL], $reward->hold_reasons);
        $this->assertNull($reward->credited_at);
        $this->assertSame(0, $this->coins($referral->referrer));
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'referral_reward')->count());

        $this->approveReward($referral);
        $reward = $this->reward($referral);
        $this->assertSame(ReferralReward::CREDITED, $reward->status);
        $this->assertSame(500, $reward->coins);
        $this->assertSame(50000, $reward->threshold_minor);
        $this->assertNotNull($reward->credited_at);
        $this->assertSame(500, $this->coins($referral->referrer));

        $entry = WalletLedgerEntry::query()->where('idempotency_key', 'referral-reward:'.$reward->id)->sole();
        $this->assertSame('referral_reward', $entry->reference_type);
        $this->assertSame((string) $reward->id, $entry->reference_id);
        $this->assertSame('credit', $entry->direction);
        $this->assertSame(500, $entry->units);
        $this->assertSame($entry->id, $reward->credit_ledger_entry_id);

        $fresh = $referral->fresh();
        $this->assertSame(Referral::QUALIFIED, $fresh->status);
        $this->assertNotNull($fresh->qualified_at);
        $this->assertSame(
            [ReferralEvent::QUALIFIED, ReferralEvent::REWARD_HELD, ReferralEvent::REWARD_APPROVED],
            ReferralEvent::query()->where('referral_id', $referral->id)->orderBy('id')->pluck('type')->all(),
        );
    }

    public function test_repeated_evaluation_never_credits_twice(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);

        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));
        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($referral));
        $this->approveReward($referral);
        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($referral));
        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($referral, 'sweep'));

        $this->assertSame(1, ReferralReward::query()->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'referral_reward')->count());
        $this->assertSame(500, $this->coins($referral->referrer));
    }

    public function test_two_purchases_that_together_cross_the_threshold_give_one_reward(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 30000);
        $this->assertSame(ReferralRewardService::PENDING, $this->evaluate($referral));

        $this->paid($referral->referred, 30000);
        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));
        $this->paid($referral->referred, 30000);
        $this->evaluate($referral);
        $this->approveReward($referral);

        $this->assertSame(1, ReferralReward::query()->count());
        $this->assertSame(500, $this->coins($referral->referrer));
        $this->assertSame(90000, $referral->fresh()->qualifying_minor);
    }

    public function test_a_missing_referral_changes_nothing(): void
    {
        $this->assertSame(ReferralRewardService::UNCHANGED, app(ReferralRewardService::class)->evaluate(999999, 'test'));
    }

    public function test_the_referrer_is_told_to_refresh_referrals_when_pending_and_wallet_too_when_approved(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);
        Event::fake([MemberPageUpdated::class]);

        $this->evaluate($referral);

        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $referral->referrer_user_id && $e->resources === ['referrals']);
        Event::assertNotDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->resources === ['wallet', 'referrals']);

        $this->approveReward($referral);

        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $referral->referrer_user_id && $e->resources === ['wallet', 'referrals']);
        Event::assertNotDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $referral->referred_user_id);
    }

    public function test_progress_alone_only_refreshes_the_referrals_page(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 10000);
        Event::fake([MemberPageUpdated::class]);

        $this->evaluate($referral);

        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $referral->referrer_user_id && $e->resources === ['referrals']);
        $this->assertSame(0, $this->coins($referral->referrer));
    }

    public function test_settling_the_purchase_creates_a_pending_reward_through_the_hook_and_credits_the_friends_coins(): void
    {
        $referral = $this->referral();
        $order = $this->paid($referral->referred, 50000, ['status' => CoinPurchase::CREATED, 'provider_payment_id' => null, 'paid_at' => null]);

        app(CoinPurchaseService::class)->settle($order, 'pay_REF1');

        $this->assertSame(0, $this->coins($referral->referrer));
        $this->assertSame(1, ReferralReward::query()->where('status', ReferralReward::PENDING_REVIEW)->count());
        $this->assertSame(CoinPurchase::PAID, $order->fresh()->status);

        $this->approveReward($referral);

        $this->assertSame(500, $this->coins($referral->referrer));
        $this->assertSame(1, ReferralReward::query()->where('status', ReferralReward::CREDITED)->count());
    }

    public function test_verify_and_webhook_settling_the_same_payment_reward_once(): void
    {
        $referral = $this->referral();
        $order = $this->paid($referral->referred, 50000, ['status' => CoinPurchase::CREATED, 'provider_payment_id' => null, 'paid_at' => null]);
        $service = app(CoinPurchaseService::class);

        $service->settle($order, 'pay_REF2');
        $service->settle($order->fresh(), 'pay_REF2');
        $service->settle($order->fresh(), 'pay_REF2_DUPLICATE');
        $this->approveReward($referral);

        $this->assertSame(1, ReferralReward::query()->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'referral_reward')->count());
        $this->assertSame(500, $this->coins($referral->referrer));
    }

    public function test_a_demo_purchase_never_rewards(): void
    {
        $referral = $this->referral();
        $demo = $this->paid($referral->referred, 50000, ['provider' => 'demo', 'mode' => null, 'status' => CoinPurchase::CREATED, 'provider_payment_id' => null, 'paid_at' => null]);

        app(CoinPurchaseService::class)->settle($demo, 'demo_pay_1');

        $this->assertNull($this->reward($referral));
        $this->assertSame(0, $this->coins($referral->referrer));
    }

    public function test_the_reward_amount_and_threshold_are_snapshotted_from_the_settings(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);
        ReferralSetting::current()->forceFill(['reward_coins' => 700])->save();

        $this->evaluate($referral);
        $this->approveReward($referral);

        $this->assertSame(700, $this->reward($referral)->coins);
        $this->assertSame(700, $this->coins($referral->referrer));
    }

    public function test_a_missing_settings_row_is_recreated_with_the_real_defaults(): void
    {
        ReferralSetting::query()->delete();

        $settings = ReferralSetting::current();

        $this->assertSame(50000, $settings->threshold_minor);
        $this->assertSame(500, $settings->reward_coins);
        $this->assertSame(20, $settings->monthly_cap);
        $this->assertTrue($settings->rewards_enabled);
        $this->assertTrue($settings->hold_on_strong_risk);
        $this->assertNull($settings->lifetime_cap);
        $this->assertSame(1, ReferralSetting::query()->count());
    }

    public function test_broken_settings_never_create_a_reward(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);

        foreach ([['threshold_minor' => 0], ['reward_coins' => 0]] as $broken) {
            ReferralSetting::query()->whereKey(ReferralSetting::ROW_ID)->update($broken);

            $this->assertSame(ReferralRewardService::DEFERRED, $this->evaluate($referral));
            $this->assertNull($this->reward($referral));
            ReferralSetting::query()->whereKey(ReferralSetting::ROW_ID)->update(['threshold_minor' => 50000, 'reward_coins' => 500]);
        }
        $this->assertSame(0, $this->coins($referral->referrer));
    }

    public function test_a_failing_risk_assessment_never_blocks_the_reward_or_its_approval(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);
        Schema::drop('user_risk_signals');

        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));
        $this->approveReward($referral);

        $this->assertSame(500, $this->coins($referral->referrer));
        $this->assertSame(Referral::RISK_NONE, $referral->fresh()->risk_level);
    }

    public function test_evaluation_inside_an_open_transaction_is_deferred_outside_tests(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);

        $original = $this->app['env'];
        $this->app['env'] = 'local';
        try {
            $this->assertSame(ReferralRewardService::DEFERRED, $this->evaluate($referral));
        } finally {
            $this->app['env'] = $original;
        }

        $this->assertNull($this->reward($referral));
        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));
    }

    public function test_the_wallet_history_labels_the_reward_and_its_reversal(): void
    {
        $referral = $this->referral();
        $purchase = $this->paid($referral->referred, 50000);
        $this->evaluateAndApprove($referral);
        $purchase->forceFill(['refunded_minor' => 50000, 'status' => CoinPurchase::REFUNDED])->save();
        $this->evaluate($referral);

        $rows = $this->actingAs($referral->referrer)->getJson('/api/v1/wallet/transactions')->assertOk()->json('data');

        $this->assertSame(
            [['debit', 'adjustment', 'Referral reward reversed'], ['credit', 'adjustment', 'Referral reward']],
            array_map(fn (array $row): array => [$row['direction'], $row['type'], $row['description']], $rows),
        );
    }
}
