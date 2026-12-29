<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostPayoutAccount;
use App\Models\PaymentAlert;
use App\Models\ReferralEarningHold;
use App\Models\ReferralReward;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\Admin\WithdrawalReviewService;
use App\Services\Admin\WithdrawalRiskPresenter;
use App\Services\HostWithdrawalService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\WithdrawalProofFixtures;
use Tests\Feature\Referrals\Concerns\ReferralHoldFixtures;
use Tests\TestCase;

/** Fix round 3 (B1 to B4): funding window, dilution, separation of duties, bound acknowledgements, cheap lists. */
final class AdminWithdrawalFraudRound3Test extends TestCase
{
    use ReferralHoldFixtures;
    use RefreshDatabase;
    use WithdrawalProofFixtures;

    private const REASON = 'Eligibility reviewed against current approved evidence.';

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
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'round3-test-0001'])->assertCreated();

        return [$host, WithdrawalRequest::query()->where('user_id', $host->id)->firstOrFail()];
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

    private function alert(User $user): void
    {
        PaymentAlert::query()->create(['user_id' => $user->id, 'rule' => 'pair_coins_24h', 'count' => 5, 'window_minutes' => 60, 'status' => PaymentAlert::OPEN, 'first_seen_at' => now(), 'last_seen_at' => now()]);
    }

    private function approve(WithdrawalRequest $withdrawal, array $extra = [], bool $json = false)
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

    private function flags(User $host): array
    {
        return app(WithdrawalRiskPresenter::class)->panel($host->id)['flags'];
    }

    // ---- B1 ----

    public function test_b1_splitting_a_withdrawal_does_not_move_an_older_flagged_payer_out_of_the_window(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $bad = $this->oldBoy('Bad');
        $good = $this->oldBoy('Good');
        $this->pay($bad, $host, 60_000, now()->subDays(30));
        $this->alert($bad);
        $this->pay($good, $host, 30_000, now()->subDays(2));
        // A small payout since the bad payer paid: the old "since the last payout" window would hide her.
        WithdrawalRequest::query()->forceCreate([
            'request_reference' => 'prior-paid', 'user_id' => $host->id, 'amount_minor' => 10_000, 'currency' => 'INR', 'status' => 'completed',
            'idempotency_key' => 'prior-paid-key-1', 'completed_at' => now()->subDay(),
        ]);
        $this->signIn($this->makeAdmin('b1@round3.example.test'));

        $this->assertSame(['payer_open_alert'], array_column($this->flags($host), 'code'));
        $this->approve($withdrawal, [], true)->assertStatus(422)->assertJsonValidationErrors('acknowledge_funding_risk');
    }

    public function test_b1_a_flagged_payer_with_a_tiny_share_among_many_clean_payers_is_still_flagged(): void
    {
        [$host] = $this->hostWithRequest();
        $bad = $this->oldBoy('Bad');
        $this->pay($bad, $host, 1_000);
        $this->alert($bad);
        foreach (range(1, 9) as $i) {
            $this->pay($this->oldBoy('Clean '.$i), $host, 2_000);
        }

        $flags = $this->flags($host);

        $this->assertSame([['code' => 'payer_open_alert', 'payerUserId' => $bad->id]], array_map(static fn (array $f): array => ['code' => $f['code'], 'payerUserId' => $f['payerUserId']], $flags));
        // 1000 of 19000 paise is 5.3 percent: below the old 10 percent share gate.
        $this->assertLessThan(10.0, round(1_000 * 100 / 19_000, 1));
    }

    public function test_b1_many_new_payer_accounts_together_raise_the_aggregate_flag_without_any_single_flag(): void
    {
        [$host] = $this->hostWithRequest();
        foreach (range(1, 4) as $i) {
            $this->pay($this->boy('New '.$i), $host, 10_000); // each 10 percent, below the single new-account share of 20 percent
        }
        foreach (range(1, 6) as $i) {
            $this->pay($this->oldBoy('Old '.$i), $host, 10_000);
        }

        $this->assertSame(['payers_new_accounts'], array_column($this->flags($host), 'code'));
    }

    public function test_b1_young_payers_below_the_aggregate_share_raise_nothing(): void
    {
        [$host] = $this->hostWithRequest();
        foreach (range(1, 2) as $i) {
            $this->pay($this->boy('New '.$i), $host, 10_000); // 20 percent together
        }
        foreach (range(1, 8) as $i) {
            $this->pay($this->oldBoy('Old '.$i), $host, 10_000);
        }

        $this->assertSame([], $this->flags($host));
    }

    // ---- B2 ----

    /** A released referral hold on this host, released by $admin. */
    private function releasedHoldBy(User $host, AdminUser $admin): ReferralEarningHold
    {
        $hold = $this->makeHold($host, 10_000, null, ReferralEarningHold::RELEASED);
        DB::table('referral_earning_holds')->where('id', $hold->id)->update(['released_by_admin_id' => $admin->id, 'released_at' => now()->subDays(3)]);

        return $hold;
    }

    public function test_b2_the_admin_who_resolved_a_referral_case_that_released_holds_on_this_host_cannot_approve(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $a = $this->signIn($this->makeAdmin('a@round3.example.test'));
        $b = $this->makeAdmin('b@round3.example.test');
        $this->releasedHoldBy($host, $a);

        $this->approve($withdrawal, [], true)->assertStatus(422);
        $this->assertStringContainsString('resolved a referral case', (string) collect($this->approve($withdrawal, [], true)->json('errors.status'))->first());
        $this->assertSame('pending', $withdrawal->fresh()->status);

        $this->signIn($b);
        $this->approve($withdrawal)->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_b2_the_resolve_audit_with_released_paise_on_a_reward_holding_this_host_also_blocks(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $a = $this->signIn($this->makeAdmin('a@round3.example.test'));
        $this->makeAdmin('b@round3.example.test');
        $hold = $this->makeHold($host, 10_000, null, ReferralEarningHold::RELEASED);
        AdminAuditLog::query()->create(['admin_user_id' => $a->id, 'action' => 'referrals.case.resolved', 'subject_type' => ReferralReward::class, 'subject_id' => (string) $hold->referral_reward_id, 'result' => 'succeeded', 'after_values' => ['released_paise' => 10_000]]);

        $this->approve($withdrawal, [], true)->assertStatus(422);
        $this->assertStringContainsString('resolved a referral case', (string) collect($this->approve($withdrawal, [], true)->json('errors.status'))->first());
    }

    public function test_b2_a_release_by_another_admin_or_older_than_90_days_does_not_block(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $a = $this->signIn($this->makeAdmin('a@round3.example.test'));
        $b = $this->makeAdmin('b@round3.example.test');
        $this->releasedHoldBy($host, $b);
        $old = $this->makeHold($host, 5_000, null, ReferralEarningHold::RELEASED);
        DB::table('referral_earning_holds')->where('id', $old->id)->update(['released_by_admin_id' => $a->id, 'released_at' => now()->subDays(91)]);

        $this->approve($withdrawal)->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_b2_the_admin_who_approved_a_referral_reward_for_a_payer_of_this_host_cannot_approve(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $a = $this->signIn($this->makeAdmin('a@round3.example.test'));
        $b = $this->makeAdmin('b@round3.example.test');
        $hold = $this->makeHold($host, 10_000, null, ReferralEarningHold::RELEASED);
        $reward = ReferralReward::query()->findOrFail($hold->referral_reward_id);
        DB::table('referral_rewards')->where('id', $reward->id)->update(['approved_by_admin_id' => $a->id, 'credited_at' => now()->subDays(5)]);
        $this->pay(User::query()->findOrFail($reward->referrer_user_id), $host, 20_000);

        $this->approve($withdrawal, [], true)->assertStatus(422);
        $this->assertStringContainsString('approved a referral reward', (string) collect($this->approve($withdrawal, [], true)->json('errors.status'))->first());

        $this->signIn($b);
        $this->approve($withdrawal, ['acknowledge_funding_risk' => true, 'seen_funding_flags' => app(WithdrawalRiskPresenter::class)->panel($host->id)['flagsHash']])->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_b2_a_coin_credit_older_than_90_days_before_the_payment_is_measured_from_the_payment_date(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $boy = $this->oldBoy();
        $a = $this->signIn($this->makeAdmin('a@round3.example.test'));
        $this->makeAdmin('b@round3.example.test');
        // Credit 95 days ago, payment 10 days ago (85 days after the credit): the old "credit within 90 days" check missed it.
        $entry = $this->ledgerEntry($boy, 'coins', 'credit', 500, 'admin_adjustment', 'manual', now()->subDays(95));
        DB::table('wallet_ledger_entries')->where('id', $entry->id)->update(['admin_user_id' => $a->id]);
        $this->pay($boy, $host, 20_000, now()->subDays(10));

        $this->approve($withdrawal, [], true)->assertStatus(422);
        $this->assertStringContainsString('added coins by hand', (string) collect($this->approve($withdrawal, [], true)->json('errors.status'))->first());
    }

    // ---- B3 ----

    public function test_b3_the_acknowledgement_must_carry_the_warnings_the_admin_saw(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $payer = $this->oldBoy();
        $this->pay($payer, $host, 20_000);
        $this->alert($payer);
        $this->loginAs('finance-manager');

        $seen = '';
        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(function (Assert $page) use (&$seen) {
            $page->where('riskPanel.flagsHash', function ($hash) use (&$seen): bool {
                $seen = $hash;

                return is_string($hash) && strlen($hash) === 64;
            });
        });

        // No hash, a wrong hash: refused.
        $this->approve($withdrawal, ['acknowledge_funding_risk' => true], true)->assertStatus(422)->assertJsonValidationErrors('acknowledge_funding_risk');
        $this->approve($withdrawal, ['acknowledge_funding_risk' => true, 'seen_funding_flags' => str_repeat('a', 64)], true)->assertStatus(422);
        $this->assertStringContainsString('changed after you opened', (string) collect($this->approve($withdrawal, ['acknowledge_funding_risk' => true, 'seen_funding_flags' => str_repeat('a', 64)], true)->json('errors.acknowledge_funding_risk'))->first());
        $this->assertSame('pending', $withdrawal->fresh()->status);

        // A second warning appears after the page was opened: the old acknowledgement no longer covers it.
        $this->alert($this->oldBoy('Second'));
        $this->pay(User::query()->where('name', 'Second')->firstOrFail(), $host, 20_000);
        $this->alert(User::query()->where('name', 'Second')->firstOrFail());
        $this->approve($withdrawal, ['acknowledge_funding_risk' => true, 'seen_funding_flags' => $seen], true)->assertStatus(422);
        $this->assertSame('pending', $withdrawal->fresh()->status);

        $this->approve($withdrawal, ['acknowledge_funding_risk' => true, 'seen_funding_flags' => app(WithdrawalRiskPresenter::class)->panel($host->id)['flagsHash']])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved', $withdrawal->fresh()->status);
    }

    public function test_b3_the_payout_confirmation_must_carry_the_hold_set_the_admin_saw(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $this->loginAs('finance-manager');
        $this->approve($withdrawal)->assertRedirect()->assertSessionHasNoErrors();
        $hold = $this->makeHold($host, 65_000);
        $paid = ['status' => 'completed', 'settlement_reference' => 'UTRREF0301', 'reason' => 'Transferred through the bank portal.', 'acknowledge_referral_hold' => true];
        $paid['payment_proof_id'] = $this->paymentProof($withdrawal)->id;
        $position = app(HostWithdrawalService::class)->referralHoldPosition($host->fresh(), $withdrawal->fresh());
        $this->assertGreaterThan(0, $position['blocking']);
        $held = $position['held'];

        // Right amount, no hash or the hash of a different hold set: refused.
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', $paid + ['expected_referral_held_minor' => $held])->assertSessionHasErrors('acknowledge_referral_hold');
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', $paid + ['expected_referral_held_minor' => $held, 'expected_referral_hold_ids_hash' => hash('sha256', '999')])->assertSessionHasErrors('acknowledge_referral_hold');
        $this->assertSame('approved', $withdrawal->fresh()->status);

        // The page exposes the hash; the matching confirmation passes.
        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertInertia(fn (Assert $page) => $page->where('referralHolds.summary.holdIdsHash', WithdrawalReviewService::holdIdsHash($host->id)));
        $this->assertSame(hash('sha256', (string) $hold->id), WithdrawalReviewService::holdIdsHash($host->id));
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', $paid + ['expected_referral_held_minor' => $held, 'expected_referral_hold_ids_hash' => WithdrawalReviewService::holdIdsHash($host->id)])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('completed', $withdrawal->fresh()->status);
    }

    // ---- B4 ----

    /** @return list<string> the SQL of every reward-coin attribution lookup run while $run executes */
    private function walkQueries(callable $run): array
    {
        $found = [];
        DB::listen(function ($query) use (&$found): void {
            if (str_contains($query->sql, 'credit_ledger_entry_id') && str_contains($query->sql, 'referral_rewards')) {
                $found[] = $query->sql;
            }
        });
        $run();

        return $found;
    }

    public function test_b4_the_cheap_panel_never_walks_the_referral_ledger_and_the_full_panel_does(): void
    {
        [$host] = $this->hostWithRequest();
        $payer = $this->oldBoy();
        $this->pay($payer, $host, 20_000);
        $this->alert($payer);
        [$referral] = $this->rewardedReferrer(0);
        $this->pay($referral->referrer, $host, 5_000);
        $risk = new WithdrawalRiskPresenter;

        $this->assertSame([], $this->walkQueries(fn () => $risk->panel($host->id, false)));
        $this->assertNotSame([], $this->walkQueries(fn () => (new WithdrawalRiskPresenter)->panel($host->id, true)));
        $this->assertNotContains('payer_referral_reward_coins', array_column($risk->panel($host->id, false)['flags'], 'code'));
    }

    public function test_b4_the_panel_is_cached_per_host_for_one_presenter(): void
    {
        [$host] = $this->hostWithRequest();
        $this->pay($this->oldBoy(), $host, 20_000);
        $risk = new WithdrawalRiskPresenter;
        $risk->panel($host->id, false);

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        $risk->panel($host->id, false);

        $this->assertSame(0, $queries);
    }

    public function test_b4_show_exposes_the_partial_marker_and_the_hash(): void
    {
        [, $withdrawal] = $this->hostWithRequest();
        $this->loginAs('finance-manager');

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertOk()->assertInertia(fn (Assert $page) => $page->where('riskPanel.partial', false)->has('riskPanel.flagsHash'));
    }
}
