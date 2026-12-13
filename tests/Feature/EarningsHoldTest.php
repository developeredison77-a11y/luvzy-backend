<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WithdrawalRequest;
use App\Services\Wallet\EarningsMaturationService;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** New host earnings stay pending for the hold period (default 7 days) before they can be withdrawn (M4). */
final class EarningsHoldTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoinRevenueSettingsSeeder::class);
        // phpunit.xml disables the hold for the rest of the suite; these tests run with the production default.
        config(['earnings.hold_days' => 7]);
    }

    public function test_fresh_earnings_are_pending_and_cannot_be_withdrawn_until_they_mature(): void
    {
        [$host, $wallet, $payout] = $this->hostWithEarnings(0);
        $this->earn($wallet, 40_000, now()->subDays(2));
        $this->earn($wallet, 60_000, now()->subDays(8));

        $this->actingAs($host)->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.pending_earnings', '400.00')
            ->assertJsonPath('data.available_balance', '600.00')
            ->assertJsonPath('data.withdrawable_balance', '600.00')
            ->assertJsonPath('data.earnings_hold_days', 7);
        $this->assertNotNull($this->getJson('/api/v1/host/earnings/overview')->json('data.pending_next_release_at'));
        $this->getJson('/api/v1/host/withdrawals/eligibility')->assertOk()
            ->assertJsonPath('data.pending_balance', '400.00')->assertJsonPath('data.maximum_withdrawal', '600.00');

        $this->postJson('/api/v1/host/withdrawals', ['amount' => '600.01', 'payout_account_id' => $payout->id, 'idempotency_key' => 'hold-withdraw-over-0001'])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson('/api/v1/host/withdrawals', ['amount' => '600.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'hold-withdraw-ok-00001'])
            ->assertCreated();

        $this->assertSame(1, WithdrawalRequest::query()->count());
        $this->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.pending_earnings', '400.00')->assertJsonPath('data.available_balance', '0.00');
    }

    public function test_earnings_become_withdrawable_after_the_hold_period(): void
    {
        [$host, $wallet, $payout] = $this->hostWithEarnings(0);
        $this->earn($wallet, 70_000, now()->subDays(1));

        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'hold-too-early-00001'])
            ->assertUnprocessable()->assertJsonValidationErrors('withdrawal');

        $this->travel(7)->days();
        $this->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'hold-matured-000001'])
            ->assertCreated();
    }

    public function test_a_chargeback_clawback_within_the_hold_recovers_from_pending_first(): void
    {
        [$host, $wallet] = $this->hostWithEarnings(0);
        $this->earn($wallet, 60_000, now()->subDays(10));
        $this->earn($wallet, 40_000, now()->subDays(1));
        // A refunded payment is clawed back out of the earnings wallet: 30.00 of the young earnings.
        $this->recover($wallet, 30_000, now());

        $this->actingAs($host)->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.pending_earnings', '100.00')
            ->assertJsonPath('data.available_balance', '600.00');
    }

    public function test_earnings_that_predate_the_hold_count_as_matured(): void
    {
        [$host, $wallet] = $this->hostWithEarnings(0);
        $this->earn($wallet, 50_000, now()->subHours(3));
        DB::table('coin_revenue_setting_revisions')->insert([
            'setting_key' => EarningsMaturationService::SETTING_STARTED_AT, 'category' => 'host_commission', 'setting_value' => now()->subHour()->toIso8601String(),
            'data_type' => 'string', 'effective_from' => now()->subHour(), 'is_active' => true, 'updated_by_admin_id' => null, 'change_reason' => 'Hold introduced.', 'created_at' => now(),
        ]);
        $this->earn($wallet, 20_000, now()->subMinutes(5));

        $this->actingAs($host)->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.pending_earnings', '200.00')
            ->assertJsonPath('data.available_balance', '500.00');
    }

    public function test_the_hold_days_setting_overrides_the_default_and_zero_disables_the_hold(): void
    {
        [$host, $wallet] = $this->hostWithEarnings(0);
        $this->earn($wallet, 50_000, now()->subHours(1));
        $this->setHoldDays(0);

        $this->actingAs($host)->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.pending_earnings', '0.00')->assertJsonPath('data.available_balance', '500.00')->assertJsonPath('data.earnings_hold_days', 0);

        $this->setHoldDays(2);
        $this->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.pending_earnings', '500.00')->assertJsonPath('data.available_balance', '0.00')->assertJsonPath('data.earnings_hold_days', 2);
    }

    private function setHoldDays(int $days): void
    {
        DB::table('coin_revenue_setting_revisions')->insert([
            'setting_key' => EarningsMaturationService::SETTING_DAYS, 'category' => 'host_commission', 'setting_value' => (string) $days,
            'data_type' => 'integer', 'effective_from' => now()->subSeconds(1), 'is_active' => true, 'updated_by_admin_id' => null, 'change_reason' => 'Test hold.', 'created_at' => now(),
        ]);
        // Same-second revisions order by id, so the newest insert wins.
    }

    /** @return array{0: User, 1: WalletAccount, 2: HostPayoutAccount} */
    private function hostWithEarnings(int $balance): array
    {
        $host = User::factory()->acceptedHostTerms()->create();
        $host->forceFill(['is_paid_host' => true, 'is_verified' => true])->save();
        $host->profile()->create(['account_type' => 'girl']);
        $wallet = WalletAccount::query()->findOrFail(DB::table('wallet_accounts')->insertGetId([
            'user_id' => $host->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE',
            'balance_units' => $balance, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]));
        $payout = HostPayoutAccount::query()->forceCreate([
            'user_id' => $host->id, 'account_holder_name' => 'Host', 'bank_name' => 'Example Bank',
            'account_number' => '123456789012', 'account_number_last4' => '9012', 'ifsc_code' => 'ABCD0123456',
            'verification_status' => 'verified', 'verified_at' => now(),
        ]);

        return [$host->fresh(), $wallet, $payout];
    }

    private function earn(WalletAccount $wallet, int $paise, \DateTimeInterface $at): void
    {
        $this->ledger($wallet, 'credit', $paise, 'call_minute_earning', $at);
    }

    private function recover(WalletAccount $wallet, int $paise, \DateTimeInterface $at): void
    {
        $this->ledger($wallet, 'debit', $paise, 'call_earning_recovery', $at);
    }

    private function ledger(WalletAccount $wallet, string $direction, int $paise, string $type, \DateTimeInterface $at): void
    {
        $balance = (int) DB::table('wallet_accounts')->where('id', $wallet->id)->value('balance_units');
        $after = $direction === 'credit' ? $balance + $paise : $balance - $paise;
        DB::table('wallet_accounts')->where('id', $wallet->id)->update(['balance_units' => $after]);
        DB::table('wallet_ledger_entries')->insert([
            'wallet_account_id' => $wallet->id, 'direction' => $direction, 'units' => $paise, 'balance_after' => $after,
            'idempotency_key' => 'hold-test:'.$type.':'.bin2hex(random_bytes(6)), 'reference_type' => $type, 'reference_id' => '1',
            'reason' => 'Test posting.', 'created_at' => $at,
        ]);
    }
}
