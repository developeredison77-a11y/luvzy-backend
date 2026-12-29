<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostCallPlan;
use App\Models\HostPayoutAccount;
use App\Models\PaymentAlert;
use App\Models\ReferralEarningHold;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\Admin\CoinRevenueSettingsService;
use App\Services\Admin\WithdrawalReviewService;
use App\Services\Admin\WithdrawalRiskPresenter;
use App\Services\Fraud\CoinMarginGuard;
use App\Services\HostWithdrawalService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinPackageSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use ReflectionProperty;
use Tests\Feature\Concerns\WithdrawalProofFixtures;
use Tests\Feature\Referrals\Concerns\ReferralHoldFixtures;
use Tests\TestCase;

/** Fix round 4, part B: earning-only funding window, stable flag hash, partial flag, acknowledged alerts, 90-day credit rule, default commission, settle refresh. */
final class AdminWithdrawalFraudRound4Test extends TestCase
{
    use ReferralHoldFixtures;
    use RefreshDatabase;
    use WithdrawalProofFixtures;

    private const REASON = 'Eligibility reviewed against current approved evidence.';

    private HostPayoutAccount $payout;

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
        $this->payout = HostPayoutAccount::query()->forceCreate([
            'user_id' => $host->id, 'account_holder_name' => 'Verified Host', 'bank_name' => 'Example Bank', 'account_number' => '123456789012',
            'account_number_last4' => '9012', 'ifsc_code' => 'ABCD0123456', 'verification_status' => 'verified', 'verified_at' => now(),
        ]);
        $host = $host->fresh();

        return [$host, $this->request($host, '500.00', 'round4-test-0001')];
    }

    private function request(User $host, string $amount, string $key): WithdrawalRequest
    {
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => $amount, 'payout_account_id' => $this->payout->id, 'idempotency_key' => $key])->assertCreated();

        return WithdrawalRequest::query()->where('user_id', $host->id)->latest('id')->firstOrFail();
    }

    private function oldBoy(string $name = 'Payer'): User
    {
        $boy = $this->boy($name);
        DB::table('users')->where('id', $boy->id)->update(['created_at' => now()->subDays(60)]);

        return $boy->fresh();
    }

    private function pay(User $payer, User $host, int $paise, ?\DateTimeInterface $at = null): void
    {
        $call = $this->callSession($payer, $host);
        $this->ledgerEntry($host, 'earnings', 'credit', $paise, 'call_gift_earning', (string) $call->id, $at === null ? null : Carbon::instance($at));
    }

    private function alert(User $user, string $status = PaymentAlert::OPEN): void
    {
        PaymentAlert::query()->create(['user_id' => $user->id, 'rule' => 'pair_coins_24h', 'count' => 5, 'window_minutes' => 60, 'status' => $status, 'first_seen_at' => now(), 'last_seen_at' => now()]);
    }

    private function approve(WithdrawalRequest $withdrawal, array $extra = [], bool $json = true)
    {
        $body = ['status' => 'approved', 'reason' => self::REASON] + $extra;
        $url = '/admin/withdrawals/'.$withdrawal->id.'/status';

        return $json ? $this->patchJson($url, $body) : $this->patch($url, $body);
    }

    private function makeAdmin(string $email): AdminUser
    {
        $admin = AdminUser::query()->create(['name' => 'Approver '.$email, 'email' => $email, 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'finance-manager')->value('id'));

        return $admin;
    }

    private function signIn(AdminUser $admin): AdminUser
    {
        $this->post('/admin/logout');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple'])->assertRedirect();

        return $admin;
    }

    private function panel(User $host, ?WithdrawalRiskPresenter $presenter = null): array
    {
        return ($presenter ?? new WithdrawalRiskPresenter)->panel($host->id);
    }

    /** @return list<string> */
    private function codes(User $host): array
    {
        return array_column($this->panel($host)['flags'], 'code');
    }

    /** Older flagged payer 60k (30 days ago) plus a clean newer payer 50k: the Rs 1000 at risk reaches back to the flagged payer only through both. */
    private function fundHostWithFlaggedPayer(User $host): void
    {
        $bad = $this->oldBoy('Bad');
        $this->pay($bad, $host, 60_000, now()->subDays(30));
        $this->alert($bad);
        $this->pay($this->oldBoy('Good'), $host, 50_000, now()->subDays(2));
    }

    // ---- B1 ----

    public function test_b1_cancel_and_request_again_keeps_the_older_flagged_payer_in_the_window(): void
    {
        [$host, $first] = $this->hostWithRequest();
        $this->fundHostWithFlaggedPayer($host);
        $this->signIn($this->makeAdmin('b1a@round4.example.test'));
        $this->assertSame(['payer_open_alert'], $this->codes($host));

        app(HostWithdrawalService::class)->cancel($host, $first->id);
        $this->assertSame(1, DB::table('wallet_ledger_entries')->where('reference_type', 'withdrawal_release')->count());
        $second = $this->request($host, '500.00', 'round4-test-0002');

        $this->assertSame(['payer_open_alert'], $this->codes($host));
        $this->approve($second)->assertStatus(422)->assertJsonValidationErrors('acknowledge_funding_risk');
        $this->assertSame('pending', $second->fresh()->status);
    }

    public function test_b1_a_rejected_earlier_request_behaves_the_same(): void
    {
        [$host, $first] = $this->hostWithRequest();
        $this->fundHostWithFlaggedPayer($host);
        $admin = $this->signIn($this->makeAdmin('b1b@round4.example.test'));

        $this->patchJson('/admin/withdrawals/'.$first->id.'/status', ['status' => 'rejected', 'reason' => self::REASON])->assertRedirect();
        $this->assertSame('rejected', $first->fresh()->status);
        $second = $this->request($host, '500.00', 'round4-test-0003');
        $this->signIn($admin);
        $this->assertSame(['payer_open_alert'], $this->codes($host));
        $this->approve($second)->assertStatus(422)->assertJsonValidationErrors('acknowledge_funding_risk');
    }

    public function test_b1_an_admin_adjustment_credit_does_not_move_the_window_either(): void
    {
        [$host] = $this->hostWithRequest();
        $this->fundHostWithFlaggedPayer($host);
        $this->ledgerEntry($host, 'earnings', 'credit', 80_000, 'admin_adjustment', 'manual', now()->subDay());

        $this->assertSame(['payer_open_alert'], $this->codes($host));
    }

    // ---- B2 ----

    public function test_b2_the_hash_ignores_changing_numbers_in_the_flag_text(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        foreach (range(1, 6) as $i) {
            $this->pay($this->oldBoy('Old '.$i), $host, 10_000, now()->subDays(5));
        }
        foreach (range(1, 4) as $i) {
            $this->pay($this->boy('New '.$i), $host, 10_000, now()->subDay());
        }
        $this->signIn($this->makeAdmin('b2@round4.example.test'));
        $before = $this->panel($host);
        $this->assertSame(['payers_new_accounts'], array_column($before['flags'], 'code'));

        // A small new earning moves the young share from 40 to 38.1 percent but not the flag set.
        $this->pay($this->oldBoy('Late'), $host, 5_000);
        $after = $this->panel($host);

        $this->assertNotSame($before['flags'][0]['text'], $after['flags'][0]['text']);
        $this->assertSame($before['flagsHash'], $after['flagsHash']);
        $this->approve($withdrawal, ['acknowledge_funding_risk' => true, 'seen_funding_flags' => $before['flagsHash']])->assertRedirect();
        $this->assertSame('approved', $withdrawal->fresh()->status);
    }

    public function test_b2_a_different_flag_set_gives_a_different_hash(): void
    {
        $a = WithdrawalRiskPresenter::flagsHash([['code' => 'payer_open_alert', 'payerUserId' => 5, 'text' => 'x']]);
        $b = WithdrawalRiskPresenter::flagsHash([['code' => 'payer_open_alert', 'payerUserId' => 6, 'text' => 'x']]);
        $c = WithdrawalRiskPresenter::flagsHash([['code' => 'payer_open_alert', 'payerUserId' => 5, 'text' => 'other wording']]);

        $this->assertNotSame($a, $b);
        $this->assertSame($a, $c);
    }

    // ---- B3 ----

    private function limit(WithdrawalRiskPresenter $presenter, string $property, int $value): void
    {
        (new ReflectionProperty($presenter, $property))->setValue($presenter, $value);
    }

    public function test_b3_hitting_the_payer_cap_adds_the_review_partial_flag_and_needs_acknowledgement(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $this->pay($this->oldBoy('One'), $host, 60_000);
        $this->pay($this->oldBoy('Two'), $host, 40_000);
        $this->signIn($this->makeAdmin('b3a@round4.example.test'));
        $this->assertSame([], $this->codes($host));

        $presenter = new WithdrawalRiskPresenter;
        $this->limit($presenter, 'maxPayers', 1);
        $panel = $this->panel($host, $presenter);

        $this->assertTrue($panel['partial']);
        $this->assertSame(['review_partial'], array_column($panel['flags'], 'code'));

        app()->instance(WithdrawalRiskPresenter::class, $presenter);
        $this->approve($withdrawal)->assertStatus(422)->assertJsonValidationErrors('acknowledge_funding_risk');
        $this->approve($withdrawal, ['acknowledge_funding_risk' => true, 'seen_funding_flags' => $panel['flagsHash']])->assertRedirect();
    }

    public function test_b3_a_rewarded_payer_the_walk_budget_cannot_reach_marks_the_panel_partial_even_at_exactly_zero(): void
    {
        [$host] = $this->hostWithRequest();
        [$referral] = $this->rewardedReferrer(0);
        DB::table('users')->where('id', $referral->referrer->id)->update(['created_at' => now()->subDays(60)]);
        $this->pay($referral->referrer, $host, 100_000);

        $presenter = new WithdrawalRiskPresenter;
        $this->limit($presenter, 'walkRewards', 0);
        $this->assertSame(['review_partial'], array_column($this->panel($host, $presenter)['flags'], 'code'));

        // With the normal budget the payer is walked and nothing is partial.
        $this->assertFalse($this->panel($host)['partial']);
        $this->assertNotContains('review_partial', $this->codes($host));
    }

    // ---- B4 ----

    public function test_b4_an_acknowledged_alert_still_flags_but_a_resolved_one_does_not(): void
    {
        [$host] = $this->hostWithRequest();
        $acknowledged = $this->oldBoy('Ack');
        $resolved = $this->oldBoy('Resolved');
        $this->pay($acknowledged, $host, 50_000);
        $this->pay($resolved, $host, 50_000);
        $this->alert($acknowledged, PaymentAlert::ACKNOWLEDGED);
        $this->alert($resolved, PaymentAlert::RESOLVED);

        $flags = $this->panel($host)['flags'];

        $this->assertSame([['code' => 'payer_open_alert', 'payerUserId' => $acknowledged->id]], array_map(static fn (array $f): array => ['code' => $f['code'], 'payerUserId' => $f['payerUserId']], $flags));
    }

    public function test_b4_an_acknowledged_host_alert_still_flags_the_host(): void
    {
        [$host] = $this->hostWithRequest();
        $this->pay($this->oldBoy(), $host, 100_000);
        $this->alert($host, PaymentAlert::ACKNOWLEDGED);

        $this->assertSame(['host_open_alert'], $this->codes($host));
    }

    // ---- B5 ----

    private function creditCoins(User $member, AdminUser $admin, int $daysAgo): void
    {
        $entry = $this->ledgerEntry($member, 'coins', 'credit', 500, 'admin_adjustment', 'manual', now()->subDays($daysAgo));
        DB::table('wallet_ledger_entries')->where('id', $entry->id)->update(['admin_user_id' => $admin->id]);
    }

    public function test_b5_a_coin_credit_170_days_before_a_recent_payment_does_not_block(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $boy = $this->oldBoy();
        $a = $this->signIn($this->makeAdmin('a@round4.example.test'));
        $this->makeAdmin('b@round4.example.test');
        $this->creditCoins($boy, $a, 170);
        $this->pay($boy, $host, 100_000, now()->subDay());

        $this->approve($withdrawal)->assertRedirect();
        $this->assertSame('approved', $withdrawal->fresh()->status);
    }

    public function test_b5_a_coin_credit_30_days_before_a_recent_payment_blocks(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $boy = $this->oldBoy();
        $a = $this->signIn($this->makeAdmin('a@round4.example.test'));
        $this->makeAdmin('b@round4.example.test');
        $this->creditCoins($boy, $a, 30);
        $this->pay($boy, $host, 100_000, now()->subDay());

        $this->approve($withdrawal)->assertStatus(422);
        $this->assertStringContainsString('added coins by hand', (string) collect($this->approve($withdrawal)->json('errors.status'))->first());
    }

    public function test_b5_an_old_credit_followed_by_a_payment_within_90_days_blocks_even_when_the_latest_payment_is_later(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $boy = $this->oldBoy();
        $a = $this->signIn($this->makeAdmin('a@round4.example.test'));
        $this->makeAdmin('b@round4.example.test');
        $this->creditCoins($boy, $a, 120);
        $this->pay($boy, $host, 50_000, now()->subDays(60)); // 60 days after the credit, inside the last 90 days
        $this->pay($boy, $host, 50_000, now()->subDay()); // 119 days after the credit

        $this->approve($withdrawal)->assertStatus(422);
        $this->assertStringContainsString('added coins by hand', (string) collect($this->approve($withdrawal)->json('errors.status'))->first());
    }

    // ---- B6 ----

    public function test_b6_the_saved_default_commission_setting_does_not_count_when_a_pack_is_proposed(): void
    {
        $this->seed([HostCallPlanSeeder::class, CoinPackageSeeder::class]);
        HostCallPlan::query()->update(['commission_percentage' => '10.00']); // plans alone: 0.2 x 10 percent = 0.02 per coin
        $admin = AdminUser::query()->create(['name' => 'Finance', 'email' => 'b6@round4.example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        app(CoinRevenueSettingsService::class)->record('finance.default_host_commission_percent', 'host_commission', '40.00', 'decimal', now(), true, $admin->id, 'Test default commission.'); // 0.08 per coin
        $guard = app(CoinMarginGuard::class);
        $cheapPack = ['inr_per_coin' => '0.200000', 'package' => ['id' => null, 'coins' => 1000, 'price_minor' => 7_500, 'active' => true]]; // 0.075 per coin

        $this->assertFalse($guard->evaluate(['inr_per_coin' => '0.200000'])['negative']); // cheapest seeded pack is 0.0909
        $result = $guard->evaluate($cheapPack);

        // Billing never applies the default commission setting (only host plans' commissions), so the 40 percent default is ignored: 0.2 x 10 percent = 0.02 < 0.075.
        $this->assertFalse($result['negative']);
        $this->assertSame(10.0, $result['max_host_share_percent']);
    }

    // ---- B7 ----

    public function test_b7_marking_paid_refreshes_pending_dispute_holds_first_and_a_changed_hold_set_needs_a_reload(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $this->signIn($this->makeAdmin('b7@round4.example.test'));
        $this->approve($withdrawal)->assertRedirect();
        $this->assertSame(0, ReferralEarningHold::query()->count());

        // After approval an open dispute case appears and the referrer spends 300 reward coins on this host: the hold only exists once refreshed.
        [$referral, $purchase] = $this->rewardedReferrer(0);
        $purchase->forceFill(['dispute_status' => 'open', 'dispute_id' => 'disp_b7', 'disputed_at' => now()])->save();
        $this->assertSame('case_opened', $this->evaluate($referral));
        $this->minute($referral->referrer, $host, 90, 1, 300);
        DB::table('wallet_accounts')->where('user_id', $host->id)->where('asset_type', 'earnings')->update(['balance_units' => 0]);
        $this->assertSame(0, ReferralEarningHold::query()->count());

        // The page the admin opened showed no holds; the confirmation carries that.
        $paid = ['status' => 'completed', 'settlement_reference' => 'UTRREF0401', 'reason' => 'Transferred through the bank portal.', 'acknowledge_referral_hold' => true,
            'expected_referral_held_minor' => 0, 'expected_referral_hold_ids_hash' => hash('sha256', '')];
        $paid['payment_proof_id'] = $this->paymentProof($withdrawal)->id;
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', $paid)->assertSessionHasErrors('acknowledge_referral_hold');
        $this->assertSame('approved', $withdrawal->fresh()->status);
        $this->assertSame(9_000, (int) ReferralEarningHold::query()->where('status', 'active')->sum('held_paise'));

        $reloaded = ['expected_referral_held_minor' => 9_000, 'expected_referral_hold_ids_hash' => WithdrawalReviewService::holdIdsHash($host->id)] + $paid;
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', $reloaded)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('completed', $withdrawal->fresh()->status);
    }
}
