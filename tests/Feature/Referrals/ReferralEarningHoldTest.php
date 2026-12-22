<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\AdminAuditLog;
use App\Models\ReferralEarningHold;
use App\Models\ReferralEvent;
use App\Models\ReferralReward;
use App\Services\Referrals\ReferralEarningsHoldService;
use App\Services\Referrals\ReferralRewardService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Referrals\Concerns\ReferralHoldFixtures;
use Tests\TestCase;

/** Referral-funded host earnings holds: attribution (own_coins_first_v1), lifecycle, release and audit. */
final class ReferralEarningHoldTest extends TestCase
{
    use ReferralHoldFixtures;
    use RefreshDatabase;

    private const NOTE = 'Checked the case; releasing the held earnings.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->setUpReferrals();
    }

    private function holds(): ReferralEarningsHoldService
    {
        return app(ReferralEarningsHoldService::class);
    }

    private function openDispute($purchase): void
    {
        $purchase->forceFill(['dispute_status' => 'open', 'dispute_id' => 'disp_h', 'disputed_at' => now()])->save();
    }

    public function test_01_no_hold_when_the_referrers_own_coins_fund_the_spend(): void
    {
        [$referral, $purchase] = $this->rewardedReferrer(1000);
        $host = $this->girl();
        $this->minute($referral->referrer, $host, 1, 1, 300);
        $this->refundPurchase($purchase, 50000);

        $this->assertSame(ReferralRewardService::REVERSED, $this->evaluate($referral));

        $this->assertSame(0, $this->reward($referral)->reversal_shortfall);
        $this->assertSame(0, ReferralEarningHold::query()->count());
        $this->assertSame(0, ReferralEvent::query()->where('type', ReferralEvent::EARNINGS_HELD)->count());
    }

    public function test_02_the_worked_example_holds_h2_9000_h1_3000_and_h3_nothing(): void
    {
        [$referral, $purchase, $hosts] = $this->workedExample();
        $this->refundPurchase($purchase, 50000);

        $this->assertSame(ReferralRewardService::REVERSED, $this->evaluate($referral));

        $reward = $this->reward($referral);
        $this->assertSame(100, $reward->reversed_units);
        $this->assertSame(400, $reward->reversal_shortfall);
        $held = $this->heldByHost($reward);
        $this->assertSame([$hosts['h1']->id => 3000, $hosts['h2']->id => 9000], $held);
        $this->assertArrayNotHasKey($hosts['h3']->id, $held);
        $this->assertSame(12000, array_sum($held)); // 400 coins x 30 paise
        $this->assertSame(4, ReferralEarningHold::query()->where('basis', 'reversal')->count());
        $event = ReferralEvent::query()->where('type', ReferralEvent::EARNINGS_HELD)->sole();
        $this->assertSame('own_coins_first_v1', $event->data['rule']);
        $this->assertSame(400, $event->data['consumed']);
        $this->assertSame(400, $event->data['shortfall']);
        $this->assertSame(12000, $event->data['total']);
    }

    public function test_03_full_recovery_creates_no_holds(): void
    {
        [$referral, $purchase] = $this->rewardedReferrer(0);
        $host = $this->girl();
        $this->minute($referral->referrer, $host, 1, 1, 300);
        $this->topUp($referral->referrer, 1000);
        $this->refundPurchase($purchase, 50000);

        $this->evaluate($referral);

        $this->assertSame(0, $this->reward($referral)->reversal_shortfall);
        $this->assertSame(0, ReferralEarningHold::query()->count());
    }

    public function test_04_a_partial_shortfall_is_pro_rata_and_never_above_the_shortfall_value(): void
    {
        [$referral, $purchase, $hosts] = $this->workedExample(true);
        $this->refundPurchase($purchase, 50000);

        $this->evaluate($referral);

        $reward = $this->reward($referral);
        $this->assertSame(300, $reward->reversed_units);
        $this->assertSame(200, $reward->reversal_shortfall);
        $held = $this->heldByHost($reward);
        $this->assertSame([$hosts['h1']->id => 1500, $hosts['h2']->id => 4500], $held);
        $this->assertLessThanOrEqual(200 * 30, array_sum($held));
    }

    public function test_05_spending_after_the_reversal_is_never_attributed(): void
    {
        [$referral, $purchase, $hosts] = $this->workedExample();
        $this->refundPurchase($purchase, 50000);
        $this->evaluate($referral);
        $before = $this->heldByHost($this->reward($referral));

        $late = $this->girl('Late');
        $this->topUp($referral->referrer, 800);
        $this->minute($referral->referrer, $late, 50, 1, 300);
        $this->evaluate($referral);
        $this->holds()->backfillReversal($referral->id);

        $this->assertSame($before, $this->heldByHost($this->reward($referral)));
        $this->assertArrayNotHasKey($late->id, $this->heldByHost());
    }

    public function test_06_a_reversed_minute_is_not_held_and_a_later_reversal_releases_its_hold(): void
    {
        [$referral, $purchase] = $this->rewardedReferrer(0);
        $host = $this->girl();
        $boy = $referral->referrer;
        $this->minute($boy, $host, 5, 1, 100);
        $this->minute($boy, $host, 5, 2, 100);
        // Minute 1 is refunded to the referrer before the reward is reversed.
        $this->wallets()->credit($this->wallets()->coinWallet($boy), 100, 'call:5:minute:1:reversal', 'call_minute_reversal', '5', 'Refund');
        $this->refundPurchase($purchase, 50000);

        $this->evaluate($referral);

        $reward = $this->reward($referral);
        $this->assertSame(100, $reward->reversal_shortfall);
        $hold = ReferralEarningHold::query()->sole();
        $this->assertSame(3000, (int) $hold->held_paise); // minute 2 only: the refunded minute 1 is outside T, so 3000 x 100 x min(100,100) / (100 x 100)
        $this->assertStringContainsString(':minute:2', (string) DB::table('wallet_ledger_entries')->where('id', $hold->debit_ledger_entry_id)->value('idempotency_key'));

        // Minute 2 is refunded later: the reconcile pass releases that hold as source_reversed.
        $this->wallets()->credit($this->wallets()->coinWallet($boy), 100, 'call:5:minute:2:reversal', 'call_minute_reversal', '5', 'Refund');
        $this->holds()->backfillReversal($referral->id);

        $hold->refresh();
        $this->assertSame(ReferralEarningHold::RELEASED, $hold->status);
        $this->assertSame(ReferralEarningHold::REASON_SOURCE_REVERSED, $hold->release_reason);
    }

    public function test_07_spotlight_spending_absorbs_taint_but_holds_nobody(): void
    {
        [$referral, $purchase] = $this->rewardedReferrer(0);
        $host = $this->girl();
        $this->spotlight($referral->referrer, 300);
        $this->minute($referral->referrer, $host, 8, 1, 100);
        $this->refundPurchase($purchase, 50000);

        $this->evaluate($referral);

        $this->assertSame(400, $this->reward($referral)->reversal_shortfall);
        $this->assertSame([$host->id => 3000], $this->heldByHost());
    }

    public function test_08_pending_holds_exist_only_when_the_balance_cannot_cover_the_reward(): void
    {
        [$covered, $coveredPurchase] = $this->rewardedReferrer(1000);
        $this->minute($covered->referrer, $this->girl(), 1, 1, 300);
        $this->openDispute($coveredPurchase);
        $this->assertSame(ReferralRewardService::CASE_OPENED, $this->evaluate($covered));
        $this->assertSame(0, ReferralEarningHold::query()->count());

        [$referral, $purchase, $hosts] = $this->workedExample();
        $this->openDispute($purchase);
        $this->assertSame(ReferralRewardService::CASE_OPENED, $this->evaluate($referral));

        $reward = $this->reward($referral);
        $this->assertSame(ReferralReward::CREDITED, $reward->status);
        $this->assertSame('dispute_pending', ReferralEarningHold::query()->first()->basis);
        $this->assertSame([$hosts['h1']->id => 3000, $hosts['h2']->id => 9000], $this->heldByHost($reward));
        $this->assertSame(0, $this->coins($referral->referrer) - 100);
    }

    public function test_09_a_won_dispute_releases_the_holds_once(): void
    {
        [$referral, $purchase] = $this->workedExample();
        $this->openDispute($purchase);
        $this->evaluate($referral);
        $this->assertNotSame([], $this->heldByHost());

        $purchase->forceFill(['dispute_status' => 'won'])->save();
        $this->evaluate($referral);
        $this->evaluate($referral);

        $this->assertSame([], $this->heldByHost());
        $this->assertSame(4, ReferralEarningHold::query()->where('release_reason', 'dispute_cleared')->count());
        $this->assertSame(1, ReferralEvent::query()->where('type', ReferralEvent::EARNINGS_RELEASED)->count());
    }

    public function test_10_a_lost_dispute_supersedes_the_pending_holds_with_reversal_holds(): void
    {
        [$referral, $purchase, $hosts] = $this->workedExample();
        $this->openDispute($purchase);
        $this->evaluate($referral);

        $purchase->forceFill(['dispute_status' => 'lost'])->save();
        $this->assertSame(ReferralRewardService::REVERSED, $this->evaluate($referral));

        $this->assertSame(4, ReferralEarningHold::query()->where('basis', 'dispute_pending')->where('release_reason', 'superseded_by_reversal')->count());
        $this->assertSame([$hosts['h1']->id => 3000, $hosts['h2']->id => 9000], $this->heldByHost($this->reward($referral)));
        $this->assertSame(4, ReferralEarningHold::query()->where('basis', 'reversal')->where('status', 'active')->count());
    }

    public function test_11_repeating_the_evaluation_creates_no_duplicate_holds(): void
    {
        [$referral, $purchase] = $this->workedExample();
        $this->openDispute($purchase);
        $this->evaluate($referral);
        $this->evaluate($referral);
        $this->evaluate($referral, 'sweep');
        $this->assertSame(4, ReferralEarningHold::query()->count());
        $this->assertSame(1, ReferralEvent::query()->where('type', ReferralEvent::EARNINGS_HELD)->count());

        $purchase->forceFill(['dispute_status' => 'lost'])->save();
        $this->evaluate($referral);
        $this->evaluate($referral);
        $this->holds()->backfillReversal($referral->id);

        $this->assertSame(8, ReferralEarningHold::query()->count());
        $this->assertSame(2, ReferralEvent::query()->where('type', ReferralEvent::EARNINGS_HELD)->count());
    }

    public function test_12_an_admin_resolve_releases_once_and_audits_the_hold_ids(): void
    {
        [$referral, $purchase] = $this->workedExample();
        $this->refundPurchase($purchase, 50000);
        $this->evaluate($referral);
        $reward = $this->reward($referral);
        $ids = ReferralEarningHold::query()->orderBy('id')->pluck('id')->all();
        $admin = $this->loginAs('finance-manager');

        $this->post('/admin/referrals/rewards/'.$reward->id.'/resolve-case', ['note' => self::NOTE])->assertRedirect()->assertSessionHas('success');

        $this->assertSame([], $this->heldByHost());
        $released = ReferralEarningHold::query()->get();
        $this->assertCount(4, $released);
        $this->assertSame([$admin->id], $released->pluck('released_by_admin_id')->unique()->all());
        $this->assertSame(['case_resolved'], $released->pluck('release_reason')->unique()->all());
        $audit = AdminAuditLog::query()->where('action', 'referrals.case.resolved')->sole();
        $this->assertSame($ids, $audit->before_values['active_hold_ids']);
        $this->assertSame(12000, $audit->before_values['active_held_paise']);
        $this->assertSame($ids, $audit->after_values['released_hold_ids']);
        $this->assertSame(12000, $audit->after_values['released_paise']);
        $event = ReferralEvent::query()->where('type', ReferralEvent::EARNINGS_RELEASED)->sole();
        $this->assertSame($admin->id, $event->actor_admin_id);
        $this->postJson('/admin/referrals/rewards/'.$reward->id.'/resolve-case', ['note' => self::NOTE])->assertStatus(422);
        $this->assertSame(1, ReferralEvent::query()->where('type', ReferralEvent::EARNINGS_RELEASED)->count());
    }

    public function test_13_resolving_a_case_with_active_holds_needs_the_withdrawal_approval_permission(): void
    {
        [$referral, $purchase] = $this->workedExample();
        $this->refundPurchase($purchase, 50000);
        $this->evaluate($referral);
        $reward = $this->reward($referral);
        $this->loginWithPermissions(['referrals.view', 'referrals.manage']);

        $this->postJson('/admin/referrals/rewards/'.$reward->id.'/resolve-case', ['note' => self::NOTE])
            ->assertStatus(422)->assertJsonValidationErrors('referral');

        $this->assertSame(ReferralReward::CASE_OPEN, $reward->fresh()->case_status);
        $this->assertSame(4, ReferralEarningHold::query()->where('status', 'active')->count());
        $this->assertSame(0, ReferralEvent::query()->where('type', ReferralEvent::EARNINGS_RELEASED)->count());
    }

    public function test_14_a_released_pending_hold_is_not_replaced_when_the_case_reopens(): void
    {
        [$referral, $purchase] = $this->workedExample();
        $this->openDispute($purchase);
        $this->evaluate($referral);
        $reward = $this->reward($referral);
        $this->loginAs('finance-manager');
        $this->post('/admin/referrals/rewards/'.$reward->id.'/resolve-case', ['note' => self::NOTE])->assertRedirect();
        $this->assertSame([], $this->heldByHost());

        $this->travel(1)->hours();
        $purchase->forceFill(['dispute_status' => 'closed'])->save();
        $this->assertSame(ReferralRewardService::CASE_OPENED, $this->evaluate($referral));

        $this->assertSame([], $this->heldByHost());
        $this->assertSame(4, ReferralEarningHold::query()->count());
    }

    public function test_15_holds_and_releases_never_change_a_balance_or_the_ledger(): void
    {
        [$referral, $purchase] = $this->workedExample();
        $before = $this->moneySnapshot();

        $this->openDispute($purchase);
        $this->evaluate($referral);
        $this->assertNotSame([], $this->heldByHost());
        $this->assertSame($before, $this->moneySnapshot());

        $purchase->forceFill(['dispute_status' => 'won'])->save();
        $this->evaluate($referral);
        $this->assertSame($before, $this->moneySnapshot());

        $purchase->forceFill(['dispute_status' => null, 'refunded_minor' => 50000, 'status' => 'refunded'])->save();
        $this->evaluate($referral);
        $afterReversal = $this->moneySnapshot();
        // Only the reversal debit (100 coins) is new; nothing was posted for any hold.
        $this->assertSame($before['ledger'] + 1, $afterReversal['ledger']);
        $this->assertNotSame([], $this->heldByHost());
        $this->holds()->release($this->reward($referral), null, 'case_resolved');
        $this->assertSame($afterReversal, $this->moneySnapshot());
    }

    public function test_16_the_reconcile_backfill_is_idempotent(): void
    {
        [$referral, $purchase] = $this->workedExample();
        $this->refundPurchase($purchase, 50000);
        $this->evaluate($referral);
        // A case opened before this feature existed: no holds yet.
        DB::table('referral_events')->where('type', ReferralEvent::EARNINGS_HELD)->delete();
        DB::table('referral_earning_holds')->delete();
        $this->assertSame(0, ReferralEarningHold::query()->count());

        Artisan::call('referrals:reconcile');
        $first = $this->heldByHost();
        Artisan::call('referrals:reconcile');
        Artisan::call('referrals:reconcile', ['--referral' => $referral->id]);

        $this->assertSame(12000, array_sum($first));
        $this->assertSame($first, $this->heldByHost());
        $this->assertSame(4, ReferralEarningHold::query()->count());
        $this->assertSame(1, ReferralEvent::query()->where('type', ReferralEvent::EARNINGS_HELD)->count());
    }
}
