<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostPayoutAccount;
use App\Models\PaymentAlert;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\Admin\WithdrawalRiskPresenter;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use ReflectionProperty;
use Tests\Feature\Referrals\Concerns\ReferralHoldFixtures;
use Tests\TestCase;

/** Fix round 5: refunded minutes and manual debits in the funding window, detail in the flag hash, review_partial only when really cut short. */
final class AdminWithdrawalFraudRound5Test extends TestCase
{
    use ReferralHoldFixtures;
    use RefreshDatabase;

    private const REASON = 'Eligibility reviewed against current approved evidence.';

    private HostPayoutAccount $payout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(CoinRevenueSettingsSeeder::class);
        $this->setUpReferrals();
    }

    /** @return array{0: User, 1: WithdrawalRequest} a verified host with Rs 1000 at risk (Rs 500 balance and a pending Rs 500 request) */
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
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $this->payout->id, 'idempotency_key' => 'round5-test-0001'])->assertCreated();

        return [$host, WithdrawalRequest::query()->where('user_id', $host->id)->latest('id')->firstOrFail()];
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

    /** One call by $payer with $minutes prepaid-minute earnings of $paise each; the first $refunded minutes were refunded to the payer. */
    private function payMinutes(User $payer, User $host, int $minutes, int $paise, int $refunded, \DateTimeInterface $at, bool $receivable = false): void
    {
        $call = $this->callSession($payer, $host);
        $walletId = (int) DB::table('wallet_accounts')->where('user_id', $host->id)->where('asset_type', 'earnings')->value('id');
        foreach (range(1, $minutes) as $minute) {
            DB::table('wallet_ledger_entries')->insert([
                'wallet_account_id' => $walletId, 'direction' => 'credit', 'units' => $paise, 'balance_after' => 0,
                'idempotency_key' => "call:{$call->id}:minute:{$minute}:earning", 'reference_type' => 'call_minute_earning', 'reference_id' => (string) $call->id,
                'reason' => 'Minute share', 'created_at' => Carbon::instance($at),
            ]);
            if ($minute <= $refunded) {
                DB::table('call_minute_reversals')->insert([
                    'call_session_id' => $call->id, 'host_user_id' => $host->id, 'minute' => $minute, 'coins' => 50, 'host_paise' => $paise,
                    'receivable_paise' => $receivable && $minute % 2 === 0 ? $paise : 0, 'recovered_paise' => 0, 'created_at' => Carbon::instance($at),
                ]);
            }
        }
    }

    private function alert(User $user, string $rule = 'pair_coins_24h'): void
    {
        PaymentAlert::query()->create(['user_id' => $user->id, 'rule' => $rule, 'count' => 5, 'window_minutes' => 60, 'status' => PaymentAlert::OPEN, 'first_seen_at' => now(), 'last_seen_at' => now()]);
    }

    private function signIn(): void
    {
        $admin = AdminUser::query()->create(['name' => 'Approver', 'email' => 'r5@round5.example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'finance-manager')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple'])->assertRedirect();
    }

    private function panel(User $host): array
    {
        return (new WithdrawalRiskPresenter)->panel($host->id);
    }

    /** @return list<string> */
    private function codes(User $host): array
    {
        return array_column($this->panel($host)['flags'], 'code');
    }

    private function limit(WithdrawalRiskPresenter $presenter, string $property, int $value): void
    {
        (new ReflectionProperty($presenter, $property))->setValue($presenter, $value);
    }

    // ---- R5-1 ----

    public function test_refunded_minutes_do_not_fill_the_window_and_push_a_flagged_payer_out(): void
    {
        [$host, $withdrawal] = $this->hostWithRequest();
        $bad = $this->oldBoy('Bad');
        $this->pay($bad, $host, 60_000, now()->subDays(30));
        $this->alert($bad);
        $this->pay($this->oldBoy('Good'), $host, 50_000, now()->subDays(2));
        $this->signIn();
        $this->assertSame(['payer_open_alert'], $this->codes($host));

        // A colluder's 12 minutes of Rs 100 an hour ago, all refunded to him, would fill the Rs 1000 target on their own.
        $this->payMinutes($this->oldBoy('Colluder'), $host, 12, 10_000, 12, now()->subHour());

        $this->assertSame(['payer_open_alert'], $this->codes($host));
        $this->patchJson('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'approved', 'reason' => self::REASON])
            ->assertStatus(422)->assertJsonValidationErrors('acknowledge_funding_risk');
        $this->assertSame('pending', $withdrawal->fresh()->status);
    }

    public function test_a_refunded_minute_does_not_count_in_the_payer_share_but_a_kept_one_does(): void
    {
        [$host] = $this->hostWithRequest();
        $colluder = $this->oldBoy('Colluder');
        $this->payMinutes($colluder, $host, 10, 10_000, 4, now()->subHour(), true);

        $totals = (new WithdrawalRiskPresenter)->payerTotals($host->id, now()->subDay());

        $this->assertSame(60_000, $totals[$colluder->id]['paise']);
    }

    public function test_an_admin_debit_of_the_earnings_wallet_does_not_shorten_the_window(): void
    {
        [$host] = $this->hostWithRequest();
        $bad = $this->oldBoy('Bad');
        $this->pay($bad, $host, 40_000, now()->subDays(30));
        $this->alert($bad);
        $this->pay($this->oldBoy('Mid'), $host, 60_000, now()->subDays(10));
        $this->pay($this->oldBoy('New'), $host, 40_000, now()->subDays(2));
        $this->assertSame([], $this->codes($host)); // Rs 1000 is reached at the 10-day payer

        $this->ledgerEntry($host, 'earnings', 'debit', 20_000, 'admin_adjustment', 'manual', now()->subDay());

        $this->assertSame(['payer_open_alert'], $this->codes($host)); // the debit lowered what the earnings cover: the walk reaches further back
    }

    // ---- R5-2 ----

    public function test_a_new_host_alert_rule_after_the_page_loaded_changes_the_hash(): void
    {
        [$host] = $this->hostWithRequest();
        $this->pay($this->oldBoy(), $host, 100_000);
        $this->alert($host, 'rule_a');
        $before = $this->panel($host)['flagsHash'];

        $this->alert($host, 'rule_b');

        $this->assertNotSame($before, $this->panel($host)['flagsHash']);
    }

    public function test_a_new_alert_rule_on_an_already_flagged_payer_changes_the_hash_but_a_changed_share_does_not(): void
    {
        [$host] = $this->hostWithRequest();
        $bad = $this->oldBoy('Bad');
        $this->pay($bad, $host, 50_000, now()->subDays(3));
        $this->pay($this->oldBoy('Good'), $host, 50_000, now()->subDays(2));
        $this->alert($bad, 'rule_a');
        $before = $this->panel($host);
        $this->assertSame(['payer_open_alert'], array_column($before['flags'], 'code'));

        // More money from the same payer moves his share, not the flag set.
        $this->pay($bad, $host, 20_000);
        $this->assertSame($before['flagsHash'], $this->panel($host)['flagsHash']);

        $this->alert($bad, 'rule_b');
        $this->assertNotSame($before['flagsHash'], $this->panel($host)['flagsHash']);
    }

    public function test_the_hash_uses_the_stable_detail_and_never_the_text(): void
    {
        $flag = ['code' => 'host_shared_payout_account', 'payerUserId' => null, 'text' => 'hosts #7 (12.5%)', 'hashDetail' => '7'];

        $this->assertSame(WithdrawalRiskPresenter::flagsHash([$flag]), WithdrawalRiskPresenter::flagsHash([['text' => 'other 99%'] + $flag]));
        $this->assertNotSame(WithdrawalRiskPresenter::flagsHash([$flag]), WithdrawalRiskPresenter::flagsHash([['hashDetail' => '7,9'] + $flag]));
    }

    // ---- R5-3 ----

    /** A rewarded payer (500 coins) who paid the host, then spent $spend coins and made five later top-ups; the walk holds at most 3 entries. */
    private function rewardedPayerPanelFlags(int $spend): array
    {
        [$host] = $this->hostWithRequest();
        [$referral] = $this->rewardedReferrer(0);
        $payer = $referral->referrer;
        DB::table('users')->where('id', $payer->id)->update(['created_at' => now()->subDays(60)]);
        $this->pay($payer, $host, 100_000);
        $this->spotlight($payer, $spend);
        foreach (range(1, 5) as $i) {
            $this->topUp($payer, 10);
        }

        $presenter = new WithdrawalRiskPresenter;
        $this->limit($presenter, 'walkEntries', 3);

        return array_column($presenter->panel($host->id)['flags'], 'code');
    }

    public function test_no_review_partial_when_the_reward_coins_were_used_up_before_the_walk_bound(): void
    {
        $this->assertNotContains('review_partial', $this->rewardedPayerPanelFlags(500));
    }

    public function test_review_partial_when_the_walk_is_cut_short_with_reward_coins_left(): void
    {
        $this->assertContains('review_partial', $this->rewardedPayerPanelFlags(100));
    }
}
