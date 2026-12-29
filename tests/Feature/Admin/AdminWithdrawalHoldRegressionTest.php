<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WithdrawalRequest;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

/** Independent regression checks around the earnings-hold confirmation, minimum amount and wallet postings. */
final class AdminWithdrawalHoldRegressionTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(CoinRevenueSettingsSeeder::class);
    }

    public function test_approval_is_still_blocked_while_the_host_is_on_hold(): void
    {
        [$host, $withdrawal] = $this->withdrawal('hold-regress-0000001', 100_000, '500.00');
        $host->forceFill(['earnings_held_at' => now(), 'earnings_hold_reason' => 'Chargeback'])->save();
        $this->loginAs('finance-manager');

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'approved', 'reason' => 'Checked the payout details.'])->assertSessionHasErrors('status');

        $this->assertSame('pending', $withdrawal->fresh()->status);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'like', 'withdrawals.%')->count());
    }

    public function test_a_refused_mark_paid_leaves_wallet_ledger_and_audit_untouched(): void
    {
        [$host, $withdrawal, $wallet] = $this->withdrawal('hold-regress-0000002', 100_000, '500.00');
        DB::table('withdrawal_requests')->where('id', $withdrawal->id)->update(['status' => 'approved', 'reviewed_at' => now()]);
        $host->forceFill(['earnings_held_at' => now(), 'earnings_hold_reason' => 'Chargeback'])->save();
        $this->loginAs('finance-manager');
        $balance = $wallet->fresh()->balance_units;
        $ledger = DB::table('wallet_ledger_entries')->count();
        $audit = AdminAuditLog::query()->count();

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($withdrawal)->id, 'settlement_reference' => 'UTRNOACK01', 'reason' => 'Transferred through the bank portal.', 'acknowledge_earnings_hold' => 'no'])
            ->assertSessionHasErrors('acknowledge_earnings_hold');

        $this->assertSame($balance, $wallet->fresh()->balance_units);
        $this->assertSame($ledger, DB::table('wallet_ledger_entries')->count());
        $this->assertSame($audit, AdminAuditLog::query()->count());
        $this->assertSame('approved', $withdrawal->fresh()->status);
    }

    public function test_the_minimum_is_five_hundred_rupees_exactly(): void
    {
        [$host, , $wallet, $payout] = $this->withdrawal('hold-regress-0000003', 100_000, null);

        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '499.99', 'payout_account_id' => $payout->id, 'idempotency_key' => 'hold-regress-min-499'])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->assertSame(0, WithdrawalRequest::query()->count());
        $this->assertSame(100_000, $wallet->fresh()->balance_units);

        $this->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'hold-regress-min-500'])->assertCreated();
        $this->assertSame(50_000, $wallet->fresh()->balance_units);
        $this->assertSame(1, DB::table('wallet_ledger_entries')->where('wallet_account_id', $wallet->id)->where('reference_type', 'withdrawal_reservation')->where('direction', 'debit')->where('units', 50_000)->count());
    }

    public function test_create_then_failed_settlement_posts_one_debit_and_one_equal_credit(): void
    {
        [, $withdrawal, $wallet] = $this->withdrawal('hold-regress-0000004', 100_000, '500.00');
        DB::table('withdrawal_requests')->where('id', $withdrawal->id)->update(['status' => 'approved', 'reviewed_at' => now()]);
        $this->loginAs('finance-manager');

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'failed', 'reason' => 'The bank returned the transfer.'])->assertSessionHasNoErrors();

        $this->assertSame(100_000, $wallet->fresh()->balance_units);
        $rows = DB::table('wallet_ledger_entries')->where('wallet_account_id', $wallet->id)->whereIn('reference_type', ['withdrawal_reservation', 'withdrawal_release'])->orderBy('id')->get(['direction', 'units', 'reference_type']);
        $this->assertSame([['debit', 50_000, 'withdrawal_reservation'], ['credit', 50_000, 'withdrawal_release']], $rows->map(fn ($r) => [$r->direction, (int) $r->units, $r->reference_type])->all());
    }

    /** @return array{0: User, 1: WithdrawalRequest|null, 2: WalletAccount, 3: HostPayoutAccount} */
    private function withdrawal(string $key, int $balance, ?string $amount): array
    {
        $host = User::factory()->acceptedHostTerms()->create();
        $host->forceFill(['is_paid_host' => true, 'is_verified' => true, 'status' => 'active'])->save();
        $host->profile()->create(['account_type' => 'girl']);
        $wallet = WalletAccount::query()->findOrFail(DB::table('wallet_accounts')->insertGetId([
            'user_id' => $host->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE',
            'balance_units' => $balance, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]));
        $payout = HostPayoutAccount::query()->forceCreate([
            'user_id' => $host->id, 'account_holder_name' => 'Verified Host', 'bank_name' => 'Example Bank',
            'account_number' => '123456789012', 'account_number_last4' => '9012', 'ifsc_code' => 'ABCD0123456',
            'verification_status' => 'verified', 'verified_at' => now(),
        ]);
        $host = $host->fresh();
        $withdrawal = null;
        if ($amount !== null) {
            $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => $amount, 'payout_account_id' => $payout->id, 'idempotency_key' => $key])->assertCreated();
            $withdrawal = WithdrawalRequest::query()->where('user_id', $host->id)->latest('id')->firstOrFail();
        }

        return [$host, $withdrawal, $wallet, $payout];
    }
}
