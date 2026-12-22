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

/** Fresh host earnings are withdrawable at once; the admin day setting is only an informational suggested payout window. */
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

    public function test_fresh_earnings_are_immediately_withdrawable_and_pending_is_zero(): void
    {
        [$host, $wallet, $payout] = $this->hostWithEarnings(0);
        $this->earn($wallet, 40_000, now()->subMinutes(3));
        $this->earn($wallet, 60_000, now()->subDays(8));

        $this->actingAs($host)->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.pending_earnings', '0.00')
            ->assertJsonPath('data.pending_next_release_at', null)
            ->assertJsonPath('data.available_balance', '1000.00')
            ->assertJsonPath('data.withdrawable_balance', '1000.00')
            ->assertJsonPath('data.earnings_hold_days', 7)
            ->assertJsonPath('data.payout_target_days', 7);
        $this->getJson('/api/v1/host/withdrawals/eligibility')->assertOk()
            ->assertJsonPath('data.is_eligible', true)
            ->assertJsonPath('data.pending_balance', '0.00')->assertJsonPath('data.pending_next_release_at', null)
            ->assertJsonPath('data.payout_target_days', 7)->assertJsonPath('data.maximum_withdrawal', '1000.00');

        $this->postJson('/api/v1/host/withdrawals', ['amount' => '1000.01', 'payout_account_id' => $payout->id, 'idempotency_key' => 'hold-withdraw-over-0001'])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson('/api/v1/host/withdrawals', ['amount' => '1000.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'hold-withdraw-ok-00001'])
            ->assertCreated();

        $this->assertSame(1, WithdrawalRequest::query()->count());
        $this->getJson('/api/v1/host/earnings/overview')->assertOk()->assertJsonPath('data.available_balance', '0.00');
    }

    public function test_earnings_minutes_old_can_be_withdrawn_without_waiting(): void
    {
        [$host, $wallet, $payout] = $this->hostWithEarnings(0);
        $this->earn($wallet, 70_000, now()->subMinutes(2));

        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'hold-instant-0000001'])
            ->assertCreated();
    }

    public function test_a_request_below_the_minimum_is_still_rejected(): void
    {
        [$host, $wallet, $payout] = $this->hostWithEarnings(0);
        $this->earn($wallet, 5_000, now()->subMinutes(2));

        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '50.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'hold-below-min-00001'])
            ->assertUnprocessable();
        $this->assertSame(0, WithdrawalRequest::query()->count());
    }

    public function test_an_amount_below_the_minimum_is_refused_even_when_the_balance_is_enough(): void
    {
        [$host, $wallet, $payout] = $this->hostWithEarnings(0);
        $this->earn($wallet, 70_000, now()->subMinutes(2));

        // Eligible (₹700 fresh earnings, minimum ₹500), but the amount asked for is below the minimum.
        $this->actingAs($host)->getJson('/api/v1/host/withdrawals/eligibility')->assertOk()->assertJsonPath('data.is_eligible', true);
        $this->postJson('/api/v1/host/withdrawals', ['amount' => '100.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'hold-amount-below-min-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');
        $this->assertSame(0, WithdrawalRequest::query()->count());
        $this->assertSame(70_000, (int) $wallet->fresh()->balance_units);
    }

    public function test_the_refund_hold_still_blocks_withdrawals(): void
    {
        [$host, $wallet, $payout] = $this->hostWithEarnings(0);
        $this->earn($wallet, 70_000, now()->subMinutes(2));
        $host->forceFill(['earnings_held_at' => now(), 'earnings_hold_reason' => 'Chargeback'])->save();

        $this->actingAs($host->fresh())->getJson('/api/v1/host/withdrawals/eligibility')->assertOk()->assertJsonPath('data.is_eligible', false);
        $this->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'hold-refund-block-001'])
            ->assertUnprocessable();
        $this->assertSame(0, WithdrawalRequest::query()->count());
    }

    public function test_suggested_payout_at_is_snapshotted_at_creation_and_ignores_later_setting_changes(): void
    {
        [$host, $wallet, $payout] = $this->hostWithEarnings(0);
        $this->earn($wallet, 70_000, now()->subMinutes(2));

        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'hold-suggested-00001'])
            ->assertCreated();
        $row = WithdrawalRequest::query()->firstOrFail();

        $list = $this->getJson('/api/v1/host/withdrawals')->assertOk();
        $this->assertSame($row->requested_at->copy()->addDays(7)->toIso8601String(), $list->json('data.data.0.suggested_payout_at'));

        $this->setHoldDays(3);
        $list = $this->getJson('/api/v1/host/withdrawals')->assertOk();
        $this->assertSame($row->requested_at->copy()->addDays(7)->toIso8601String(), $list->json('data.data.0.suggested_payout_at'));
        $this->getJson('/api/v1/host/earnings/overview')->assertJsonPath('data.payout_target_days', 3);
    }

    public function test_a_clawback_reduces_the_withdrawable_balance_directly(): void
    {
        [$host, $wallet] = $this->hostWithEarnings(0);
        $this->earn($wallet, 60_000, now()->subDays(10));
        $this->earn($wallet, 40_000, now()->subDays(1));
        $this->recover($wallet, 30_000, now());

        $this->actingAs($host)->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.pending_earnings', '0.00')
            ->assertJsonPath('data.available_balance', '700.00');
    }

    public function test_the_hold_days_setting_only_changes_the_informational_days(): void
    {
        [$host, $wallet] = $this->hostWithEarnings(0);
        $this->earn($wallet, 50_000, now()->subHours(1));
        $this->setHoldDays(0);

        $this->actingAs($host)->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.pending_earnings', '0.00')->assertJsonPath('data.available_balance', '500.00')->assertJsonPath('data.earnings_hold_days', 0)->assertJsonPath('data.payout_target_days', 0);

        $this->setHoldDays(2);
        $this->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.pending_earnings', '0.00')->assertJsonPath('data.available_balance', '500.00')->assertJsonPath('data.earnings_hold_days', 2)->assertJsonPath('data.payout_target_days', 2);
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
