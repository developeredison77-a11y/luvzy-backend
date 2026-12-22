<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\HostPayoutAccount;
use App\Models\ReferralEarningHold;
use App\Models\ReferralReward;
use App\Models\User;
use App\Models\UserRiskSignal;
use App\Models\WithdrawalRequest;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Referrals\Concerns\ReferralHoldFixtures;
use Tests\TestCase;

/** Admin pages for referral earnings holds: withdrawal detail and list, referral detail, collusion-signal panel. */
final class AdminReferralEarningHoldPagesTest extends TestCase
{
    use ReferralHoldFixtures;
    use RefreshDatabase;

    private const SECRET_HMAC = 'cd';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(CoinRevenueSettingsSeeder::class);
        $this->setUpReferrals();
    }

    /** @return array{0: User, 1: WithdrawalRequest} a verified host with Rs 1000 and a pending Rs 500 request */
    private function hostWithRequest(): array
    {
        $host = User::factory()->acceptedHostTerms()->create();
        $host->forceFill(['is_paid_host' => true, 'is_verified' => true, 'status' => 'active'])->save();
        $host->profile()->create(['account_type' => 'girl']);
        DB::table('wallet_accounts')->insert(['user_id' => $host->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE', 'balance_units' => 100_000, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $payout = HostPayoutAccount::query()->forceCreate([
            'user_id' => $host->id, 'account_holder_name' => 'Verified Host', 'bank_name' => 'Example Bank', 'account_number' => '123456789012',
            'account_number_last4' => '9012', 'ifsc_code' => 'ABCD0123456', 'verification_status' => 'verified', 'verified_at' => now(),
        ]);
        $host = $host->fresh();
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'page-test-000001'])->assertCreated();

        return [$host, WithdrawalRequest::query()->where('user_id', $host->id)->firstOrFail()];
    }

    public function test_withdrawal_show_lists_holds_released_holds_and_the_blocking_summary(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $hold = $this->makeHold($host, 45_000);
        $this->makeHold($host, 1_000, null, ReferralEarningHold::RELEASED);
        $this->loginAs('finance-manager');

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Withdrawals/Show')
            ->where('referralHolds.summary.heldPaise', 45_000)
            ->where('referralHolds.summary.balancePaise', 50_000)
            ->where('referralHolds.summary.requestPaise', 50_000)
            ->where('referralHolds.summary.approvalBlocked', false)
            ->where('referralHolds.summary.uncoveredPaise', 0)
            ->has('referralHolds.holds', 1)
            ->where('referralHolds.holds.0.id', $hold->id)
            ->where('referralHolds.holds.0.heldPaise', 45_000)
            ->where('referralHolds.holds.0.caseStatus', 'open')
            ->where('referralHolds.holds.0.source', fn ($source) => str_starts_with($source, 'Call #77 minute '))
            ->has('referralHolds.released', 1));

        // More held than the wallet keeps: approval is blocked by 100.00 and 100.00 is uncovered.
        $this->makeHold($host, 55_000);
        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(fn (Assert $page) => $page
            ->where('referralHolds.summary.heldPaise', 100_000)->where('referralHolds.summary.approvalBlocked', true)
            ->where('referralHolds.summary.blockingPaise', 50_000)->where('referralHolds.summary.uncoveredPaise', 50_000));
    }

    public function test_withdrawal_show_has_no_hold_panel_without_holds_and_index_shows_the_held_badge_amount(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $this->loginAs('finance-manager');
        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(fn (Assert $page) => $page->where('referralHolds', null));
        $this->get('/admin/withdrawals')->assertInertia(fn (Assert $page) => $page->where('withdrawals.data.0.referralHeldMinor', 0));

        $this->makeHold($host, 12_300);
        $this->makeHold($host, 700, null, ReferralEarningHold::RELEASED);

        $this->get('/admin/withdrawals')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Withdrawals/Index')->where('withdrawals.data.0.referralHeldMinor', 12_300));
    }

    public function test_the_case_link_is_hidden_without_referrals_view(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $hold = $this->makeHold($host, 5_000);
        $caseNumber = $hold->reward->referral_id;
        $this->loginWithPermissions(['withdrawals.review']);

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('referralHolds.holds.0.referralId', null)->where('referralHolds.holds.0.caseNumber', $caseNumber));

        $this->loginWithPermissions(['withdrawals.review', 'referrals.view'], 'viewer@finance.example.test');
        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(fn (Assert $page) => $page
            ->where('referralHolds.holds.0.referralId', $caseNumber));
    }

    public function test_the_referral_page_lists_affected_earnings_and_the_resolve_gate(): void
    {
        [$host] = $this->hostWithRequest();
        $hold = $this->makeHold($host, 45_000);
        $this->makeHold($host, 2_000, $hold->reward, ReferralEarningHold::RELEASED);
        $referralId = $hold->reward->referral_id;
        $this->loginAs('finance-manager');

        $this->get('/admin/referrals/'.$referralId)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Referrals/Show')
            ->where('affectedEarnings.activeCount', 1)->where('affectedEarnings.activeHeldPaise', 45_000)
            ->where('affectedEarnings.activeHostCount', 1)->where('affectedEarnings.releasedCount', 1)
            ->has('affectedEarnings.holds', 2)->where('affectedEarnings.holds.0.referralId', $referralId)
            ->where('can.approveWithdrawals', true));

        $this->loginWithPermissions(['referrals.view', 'referrals.manage'], 'manager@finance.example.test');
        $this->get('/admin/referrals/'.$referralId)->assertInertia(fn (Assert $page) => $page->where('can.approveWithdrawals', false));
    }

    public function test_the_risk_panel_shows_top_payers_and_signal_kinds_only(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $payer = $this->boy('Big Payer');
        $other = $this->boy('Small Payer');
        $callA = $this->callSession($payer, $host);
        $callB = $this->callSession($other, $host);
        $this->ledgerEntry($host, 'earnings', 'credit', 9_000, 'call_minute_earning', (string) $callA->id);
        $this->ledgerEntry($host, 'earnings', 'credit', 3_000, 'call_gift_earning', (string) $callB->id);
        foreach ([$host, $payer] as $user) {
            (new UserRiskSignal)->forceFill(['user_id' => $user->id, 'kind' => 'device', 'value_hmac' => str_repeat(self::SECRET_HMAC, 32), 'first_seen_at' => now(), 'last_seen_at' => now()])->save();
        }
        $referral = $this->referral($payer);
        (new ReferralReward)->forceFill(['referral_id' => $referral->id, 'referrer_user_id' => $payer->id, 'coins' => 500, 'threshold_minor' => 50000, 'qualifying_minor' => 50000, 'status' => 'credited', 'credited_at' => now()->subDays(10)])->save();
        $this->loginAs('finance-manager');

        $response = $this->get('/admin/withdrawals/'.$withdrawal->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('riskPanel.windowDays', 90)->where('riskPanel.totalPaise', 12_000)
            ->where('riskPanel.payers.0.userId', $payer->id)->where('riskPanel.payers.0.paise', 9_000)
            ->where('riskPanel.payers.0.sharePercent', 75)->where('riskPanel.payers.0.sharedSignalKinds', ['device'])
            ->where('riskPanel.payers.0.referralRewardLast90Days', true)
            ->where('riskPanel.payers.1.userId', $other->id)->where('riskPanel.payers.1.sharedSignalKinds', [])
            ->where('riskPanel.payers.1.referralRewardLast90Days', false));
        $content = (string) $response->getContent();
        $this->assertStringNotContainsString(str_repeat(self::SECRET_HMAC, 32), $content);
        $this->assertStringNotContainsString('value_hmac', $content);
    }
}
