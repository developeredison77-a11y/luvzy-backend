<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\CoinPurchase;
use App\Models\Referral;
use App\Models\ReferralReward;
use App\Models\WalletLedgerEntry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

final class ReferralReconcileCommandTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReferrals();
    }

    public function test_it_is_scheduled_daily_without_overlap(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'referrals:reconcile'));

        $this->assertNotNull($event);
        $this->assertSame('30 3 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
    }

    public function test_it_evaluates_pending_referrals_that_have_payments(): void
    {
        $paid = $this->referral();
        $this->paid($paid->referred, 50000);
        $quiet = $this->referral();

        $this->artisan('referrals:reconcile')->assertExitCode(0);

        $this->assertSame(ReferralReward::PENDING_REVIEW, $this->reward($paid)->status);
        $this->assertNull($this->reward($quiet));
        $this->assertNull($quiet->fresh()->last_evaluated_at);
        $this->assertSame(0, $this->coins($paid->referrer));
    }

    public function test_it_also_sweeps_google_play_inr_purchases_but_not_other_currencies(): void
    {
        $play = $this->referral();
        $this->paid($play->referred, 50000, ['provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY, 'currency' => 'INR', 'provider_payment_id' => 'GPA.1111-2222-3333-44444']);
        $usd = $this->referral();
        $this->paid($usd->referred, 50000, ['provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY, 'currency' => 'USD', 'provider_payment_id' => 'GPA.5555-6666-7777-88888']);

        $this->artisan('referrals:reconcile')->assertExitCode(0);

        $this->assertNotNull($play->fresh()->last_evaluated_at);
        $this->assertNull($usd->fresh()->last_evaluated_at);
    }

    public function test_it_catches_up_credited_rewards_whose_payments_were_refunded(): void
    {
        $referral = $this->referral();
        $purchase = $this->paid($referral->referred, 50000);
        $this->evaluateAndApprove($referral);
        $purchase->forceFill(['refunded_minor' => 50000, 'status' => 'refunded'])->save();

        $this->artisan('referrals:reconcile')->assertExitCode(0);

        $this->assertSame(ReferralReward::REVERSED, $this->reward($referral)->status);
        $this->assertSame(0, $this->coins($referral->referrer));
    }

    public function test_running_it_twice_changes_nothing_more(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);

        $this->artisan('referrals:reconcile')->assertExitCode(0);
        $this->approveReward($referral);
        $this->artisan('referrals:reconcile')->assertExitCode(0);

        $this->assertSame(1, ReferralReward::query()->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'referral_reward')->count());
    }

    public function test_one_referral_can_be_selected(): void
    {
        $a = $this->referral();
        $b = $this->referral();
        $this->paid($a->referred, 50000);
        $this->paid($b->referred, 50000);

        $this->artisan('referrals:reconcile', ['--referral' => $b->id])->assertExitCode(0);

        $this->assertNull($this->reward($a));
        $this->assertSame(ReferralReward::PENDING_REVIEW, $this->reward($b)->status);
    }

    public function test_a_credited_reward_without_its_ledger_entry_fails_the_run(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);
        $this->evaluateAndApprove($referral);
        DB::table('wallet_ledger_entries')->where('reference_type', 'referral_reward')->delete();

        $this->artisan('referrals:reconcile')->assertExitCode(1);
    }

    public function test_a_reversal_without_its_debit_fails_the_run(): void
    {
        $referral = $this->referral();
        $purchase = $this->paid($referral->referred, 50000);
        $this->evaluateAndApprove($referral);
        $purchase->forceFill(['refunded_minor' => 50000, 'status' => 'refunded'])->save();
        $this->evaluate($referral);
        DB::table('wallet_ledger_entries')->where('reference_type', 'referral_reward_reversal')->delete();

        $this->artisan('referrals:reconcile')->assertExitCode(1);
    }

    public function test_a_ledger_entry_without_a_reward_fails_the_run(): void
    {
        $referral = $this->referral();
        $this->ledgerEntry($referral->referrer, 'coins', 'credit', 500, 'referral_reward', '987654');

        $this->artisan('referrals:reconcile')->assertExitCode(1);
    }

    public function test_the_ledger_check_changes_nothing(): void
    {
        $referral = $this->referral();
        $this->ledgerEntry($referral->referrer, 'coins', 'credit', 500, 'referral_reward', '987654');
        $before = [WalletLedgerEntry::query()->count(), Referral::query()->count(), ReferralReward::query()->count()];

        $this->artisan('referrals:reconcile')->assertExitCode(1);

        $this->assertSame($before, [WalletLedgerEntry::query()->count(), Referral::query()->count(), ReferralReward::query()->count()]);
    }
}
