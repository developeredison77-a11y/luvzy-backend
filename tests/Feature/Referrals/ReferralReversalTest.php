<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\AdminRole;
use App\Models\CoinPurchase;
use App\Models\Referral;
use App\Models\ReferralEvent;
use App\Models\ReferralReward;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\DisputeSettlementService;
use App\Services\Payments\RefundSettlementService;
use App\Services\Referrals\ReferralActionRejected;
use App\Services\Referrals\ReferralRewardService;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

final class ReferralReversalTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReferrals();
    }

    /** @return array{0: Referral, 1: CoinPurchase} a credited reward for a friend who paid exactly Rs 500 in one purchase */
    private function rewarded(): array
    {
        $referral = $this->referral();
        $purchase = $this->paid($referral->referred, 50000);
        $this->assertSame(ReferralRewardService::CREDITED, $this->evaluate($referral));

        return [$referral, $purchase];
    }

    private function refund(CoinPurchase $purchase, int $amountMinor): void
    {
        $purchase->forceFill([
            'refunded_minor' => $purchase->refunded_minor + $amountMinor,
            'status' => $purchase->refunded_minor + $amountMinor >= $purchase->amount_minor ? CoinPurchase::REFUNDED : CoinPurchase::PARTIALLY_REFUNDED,
        ])->save();
    }

    public function test_a_refund_before_the_threshold_is_reached_gives_nothing(): void
    {
        $referral = $this->referral();
        $purchase = $this->paid($referral->referred, 50000);
        $this->refund($purchase, 1000);

        $this->assertSame(ReferralRewardService::PENDING, $this->evaluate($referral));
        $this->assertNull($this->reward($referral));
        $this->assertSame(0, $this->coins($referral->referrer));
    }

    public function test_a_refund_after_the_credit_takes_the_reward_back(): void
    {
        [$referral, $purchase] = $this->rewarded();
        $hostEarnings = $this->ledgerCount('earnings');
        $before = $purchase->fresh()->getAttributes();

        $this->refund($purchase, 100);

        $this->assertSame(ReferralRewardService::REVERSED, $this->evaluate($referral));
        $reward = $this->reward($referral);
        $this->assertSame(ReferralReward::REVERSED, $reward->status);
        $this->assertSame(500, $reward->reversed_units);
        $this->assertSame(0, $reward->reversal_shortfall);
        $this->assertSame(ReferralReward::REVERSAL_REFUND, $reward->reversal_reason);
        $this->assertSame(ReferralReward::CASE_OPEN, $reward->case_status);
        $this->assertSame(ReferralReward::CASE_REASON_REVERSAL, $reward->case_reason);
        $this->assertNotNull($reward->reversed_at);
        $this->assertSame(0, $this->coins($referral->referrer));

        $entry = WalletLedgerEntry::query()->where('idempotency_key', 'referral-reward:'.$reward->id.':reversal')->sole();
        $this->assertSame('referral_reward_reversal', $entry->reference_type);
        $this->assertSame('debit', $entry->direction);
        $this->assertSame(500, $entry->units);
        $this->assertSame($entry->id, $reward->reversal_ledger_entry_id);

        // Nothing but the reward was touched.
        $after = $purchase->fresh()->getAttributes();
        unset($before['updated_at'], $after['updated_at']);
        $this->assertEquals(array_merge($before, ['refunded_minor' => 100, 'status' => 'partially_refunded']), $after);
        $this->assertSame($hostEarnings, $this->ledgerCount('earnings'));
        $this->assertContains(ReferralEvent::REWARD_REVERSED, ReferralEvent::query()->where('referral_id', $referral->id)->pluck('type')->all());
        $this->assertContains(ReferralEvent::CASE_OPENED, ReferralEvent::query()->where('referral_id', $referral->id)->pluck('type')->all());
    }

    public function test_the_debit_is_capped_at_the_balance_and_the_shortfall_is_recorded(): void
    {
        [$referral, $purchase] = $this->rewarded();
        $wallets = app(MemberWalletService::class);
        $wallets->debit($wallets->coinWallet($referral->referrer_user_id), 380, 'spend-1', 'call_minute', '1', 'Call');
        $this->assertSame(120, $this->coins($referral->referrer));

        $this->refund($purchase, 20000);
        $this->evaluate($referral);

        $reward = $this->reward($referral);
        $this->assertSame(ReferralReward::REVERSED, $reward->status);
        $this->assertSame(120, $reward->reversed_units);
        $this->assertSame(380, $reward->reversal_shortfall);
        $this->assertSame(0, $this->coins($referral->referrer));
        $this->assertSame(120, WalletLedgerEntry::query()->where('reference_type', 'referral_reward_reversal')->value('units'));
    }

    public function test_an_empty_wallet_is_never_pushed_below_zero(): void
    {
        [$referral, $purchase] = $this->rewarded();
        $wallets = app(MemberWalletService::class);
        $wallets->debit($wallets->coinWallet($referral->referrer_user_id), 500, 'spend-2', 'call_minute', '2', 'Call');

        $this->refund($purchase, 50000);
        $this->evaluate($referral);

        $reward = $this->reward($referral);
        $this->assertSame(ReferralReward::REVERSED, $reward->status);
        $this->assertSame(0, $reward->reversed_units);
        $this->assertSame(500, $reward->reversal_shortfall);
        $this->assertNull($reward->reversal_ledger_entry_id);
        $this->assertSame(ReferralReward::CASE_OPEN, $reward->case_status);
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'referral_reward_reversal')->count());
        $this->assertSame(0, $this->coins($referral->referrer));
    }

    public function test_an_inactive_referrer_wallet_still_records_the_reversal_with_the_whole_shortfall(): void
    {
        [$referral, $purchase] = $this->rewarded();
        WalletAccount::query()->where('user_id', $referral->referrer_user_id)->where('asset_type', 'coins')->update(['is_active' => false]);

        $this->refund($purchase, 50000);
        $this->assertSame(ReferralRewardService::REVERSED, $this->evaluate($referral));

        $reward = $this->reward($referral);
        $this->assertSame(ReferralReward::REVERSED, $reward->status);
        $this->assertSame(0, $reward->reversed_units);
        $this->assertSame(500, $reward->reversal_shortfall);
        $this->assertNull($reward->reversal_ledger_entry_id);
        $this->assertSame(ReferralReward::CASE_OPEN, $reward->case_status);
        $this->assertSame(500, $this->coins($referral->referrer));
        $this->assertTrue(ReferralEvent::query()->where('type', ReferralEvent::REWARD_REVERSED)->get()->contains(fn ($e) => ($e->data['wallet_inactive'] ?? false) === true));
    }

    public function test_a_resolved_dispute_case_reopens_when_the_dispute_changes_later(): void
    {
        [$referral, $purchase] = $this->rewarded();
        $purchase->forceFill(['dispute_status' => 'open', 'dispute_id' => 'disp_1', 'disputed_at' => now()])->save();
        $this->assertSame(ReferralRewardService::CASE_OPENED, $this->evaluate($referral));
        $service = app(ReferralRewardService::class);
        // Closing a case whose dispute is still open needs the payout approval permission (its holds are re-synced until the dispute ends).
        $this->seed(AdminAccessSeeder::class);
        $approver = $this->admin()->fresh();
        $approver->roles()->attach(AdminRole::query()->where('slug', 'finance-manager')->value('id'));
        $service->resolveCase($this->reward($referral), $approver, 'Looked at it.');
        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($referral));

        $this->travel(1)->hours();
        $purchase->forceFill(['dispute_status' => 'closed'])->save();

        $this->assertSame(ReferralRewardService::CASE_OPENED, $this->evaluate($referral));
        $reward = $this->reward($referral);
        $this->assertSame(ReferralReward::CASE_OPEN, $reward->case_status);
        $this->assertNull($reward->case_resolved_at);
        $this->assertSame(2, ReferralEvent::query()->where('type', ReferralEvent::CASE_OPENED)->count());
        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($referral));
    }

    public function test_the_reversal_is_final_and_a_new_purchase_never_rewards_again(): void
    {
        [$referral, $purchase] = $this->rewarded();
        $this->refund($purchase, 50000);
        $this->evaluate($referral);

        $this->paid($referral->referred, 80000);

        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($referral));
        $this->assertSame(1, ReferralReward::query()->count());
        $this->assertSame(ReferralReward::REVERSED, $this->reward($referral)->status);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'referral_reward')->count());
        $this->assertSame(0, $this->coins($referral->referrer));
    }

    public function test_repeating_the_evaluation_after_a_reversal_debits_once(): void
    {
        [$referral, $purchase] = $this->rewarded();
        $this->refund($purchase, 50000);

        $this->evaluate($referral);
        $this->evaluate($referral);
        $this->evaluate($referral, 'sweep');

        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'referral_reward_reversal')->count());
    }

    public function test_the_refund_settlement_hook_reverses_the_reward(): void
    {
        [$referral, $purchase] = $this->rewarded();
        $purchase->forceFill(['provider_payment_id' => 'pay_RFND1'])->save();

        $this->assertSame('refunded', app(RefundSettlementService::class)->applyProcessedRefund($purchase->fresh(), 'rfnd_R1', 50000));

        $this->assertSame(ReferralReward::REVERSED, $this->reward($referral)->status);
    }

    public function test_an_open_dispute_opens_a_case_without_taking_money(): void
    {
        [$referral, $purchase] = $this->rewarded();
        $purchase->forceFill(['dispute_status' => 'open'])->save();

        $this->assertSame(ReferralRewardService::CASE_OPENED, $this->evaluate($referral));

        $reward = $this->reward($referral);
        $this->assertSame(ReferralReward::CREDITED, $reward->status);
        $this->assertSame(ReferralReward::CASE_OPEN, $reward->case_status);
        $this->assertSame(ReferralReward::CASE_REASON_DISPUTE_PENDING, $reward->case_reason);
        $this->assertSame(500, $this->coins($referral->referrer));
        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($referral));
    }

    public function test_a_chargeback_after_the_reward_was_spent_debits_nothing_and_records_the_whole_shortfall(): void
    {
        [$referral, $purchase] = $this->rewarded();
        $wallets = app(MemberWalletService::class);
        $wallets->debit($wallets->coinWallet($referral->referrer_user_id), 500, 'spend-chargeback', 'call_minute', '9', 'Call');
        $this->assertSame(0, $this->coins($referral->referrer));
        $hostEarnings = $this->ledgerCount('earnings');

        $purchase->forceFill(['dispute_status' => 'open'])->save();
        $this->evaluate($referral);
        $purchase->forceFill(['dispute_status' => 'lost'])->save();
        $this->assertSame(ReferralRewardService::REVERSED, $this->evaluate($referral));

        $reward = $this->reward($referral);
        $this->assertSame(ReferralReward::REVERSED, $reward->status);
        $this->assertSame(ReferralReward::REVERSAL_DISPUTE_LOST, $reward->reversal_reason);
        $this->assertSame(0, $reward->reversed_units);
        $this->assertSame(500, $reward->reversal_shortfall);
        $this->assertNull($reward->reversal_ledger_entry_id);
        $this->assertSame(ReferralReward::CASE_OPEN, $reward->case_status);
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'referral_reward_reversal')->count());
        $this->assertSame(0, $this->coins($referral->referrer), 'The wallet is never pushed below zero.');
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'referral_reward')->count(), 'History is never edited.');
        $this->assertSame($hostEarnings, $this->ledgerCount('earnings'));
        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($referral));
    }

    public function test_a_lost_dispute_reverses_the_reward(): void
    {
        [$referral, $purchase] = $this->rewarded();
        $purchase->forceFill(['dispute_status' => 'open'])->save();
        $this->evaluate($referral);

        $purchase->forceFill(['dispute_status' => 'lost'])->save();
        $this->assertSame(ReferralRewardService::REVERSED, $this->evaluate($referral));

        $reward = $this->reward($referral);
        $this->assertSame(ReferralReward::REVERSAL_DISPUTE_LOST, $reward->reversal_reason);
        $this->assertSame(500, $reward->reversed_units);
        $this->assertSame(ReferralReward::CASE_OPEN, $reward->case_status);
        $this->assertSame(ReferralReward::CASE_REASON_REVERSAL, $reward->case_reason);
    }

    public function test_a_refund_and_a_lost_dispute_are_both_named(): void
    {
        $referral = $this->referral();
        $a = $this->paid($referral->referred, 30000);
        $b = $this->paid($referral->referred, 30000);
        $this->evaluate($referral);
        $this->refund($a, 1000);
        $b->forceFill(['dispute_status' => 'lost'])->save();

        $this->evaluate($referral);

        $this->assertSame(ReferralReward::REVERSAL_REFUND_AND_DISPUTE, $this->reward($referral)->reversal_reason);
    }

    public function test_a_won_dispute_keeps_the_reward_and_counts(): void
    {
        [$referral, $purchase] = $this->rewarded();
        $purchase->forceFill(['dispute_status' => 'won'])->save();

        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($referral));
        $this->assertSame(ReferralReward::CREDITED, $this->reward($referral)->status);
        $this->assertSame(ReferralReward::CASE_NONE, $this->reward($referral)->case_status);
        $this->assertSame(50000, $referral->fresh()->qualifying_minor);
    }

    public function test_a_closed_dispute_opens_a_case_for_admin_review(): void
    {
        [$referral, $purchase] = $this->rewarded();
        $purchase->forceFill(['dispute_status' => 'closed'])->save();

        $this->assertSame(ReferralRewardService::CASE_OPENED, $this->evaluate($referral));
        $this->assertSame(ReferralReward::CREDITED, $this->reward($referral)->status);
        $this->assertSame(500, $this->coins($referral->referrer));
    }

    public function test_the_dispute_settlement_hook_opens_the_case(): void
    {
        [$referral, $purchase] = $this->rewarded();
        $purchase->forceFill(['provider_payment_id' => 'pay_DISP1'])->save();

        $this->assertSame('dispute_recorded', app(DisputeSettlementService::class)->apply('disp_1', 'pay_DISP1', 'open'));

        $this->assertSame(ReferralReward::CASE_OPEN, $this->reward($referral)->case_status);
    }

    public function test_an_admin_resolves_a_case_once_without_moving_money(): void
    {
        [$referral, $purchase] = $this->rewarded();
        $this->refund($purchase, 50000);
        $this->evaluate($referral);
        $reward = $this->reward($referral);
        $admin = $this->admin();
        $ledger = WalletLedgerEntry::query()->count();

        $resolved = app(ReferralRewardService::class)->resolveCase($reward, $admin, 'Checked with finance.');

        $this->assertSame(ReferralReward::CASE_RESOLVED, $resolved->case_status);
        $this->assertSame($admin->id, $resolved->case_resolved_by_admin_id);
        $this->assertNotNull($resolved->case_resolved_at);
        $this->assertSame(ReferralReward::REVERSED, $resolved->status);
        $this->assertSame($ledger, WalletLedgerEntry::query()->count());
        $event = ReferralEvent::query()->where('type', ReferralEvent::CASE_RESOLVED)->sole();
        $this->assertSame($admin->id, $event->actor_admin_id);
        $this->assertSame('Checked with finance.', $event->note);

        $this->expectException(ReferralActionRejected::class);
        app(ReferralRewardService::class)->resolveCase($reward, $admin, 'Again.');
    }

    public function test_credit_and_reversal_leave_the_payment_consistency_audit_clean(): void
    {
        $referral = $this->referral();
        // The referrer owns a funded wallet like any member (ledger and balance agree).
        $this->paid($referral->referrer, 2000);
        $purchase = $this->paid($referral->referred, 50000, ['provider_payment_id' => 'pay_AUDIT1']);

        $this->evaluate($referral);
        $this->assertSame(100 + 500, $this->coins($referral->referrer));
        $this->artisan('payments:audit-consistency')->assertExitCode(0);

        // A real refund settlement: it claws the coins back from the friend and, through the hook, reverses the reward.
        app(RefundSettlementService::class)->applyProcessedRefund($purchase->fresh(), 'rfnd_AUDIT1', 50000);
        $this->assertSame(ReferralReward::REVERSED, $this->reward($referral)->status);
        $this->assertSame(100, $this->coins($referral->referrer));

        $this->artisan('payments:audit-consistency')->assertExitCode(0);
    }

    private function ledgerCount(string $asset): int
    {
        $ids = WalletAccount::query()->where('asset_type', $asset)->pluck('id');

        return WalletLedgerEntry::query()->whereIn('wallet_account_id', $ids)->count();
    }
}
