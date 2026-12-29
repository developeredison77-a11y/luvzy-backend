<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalRequest;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

/** Mark Paid is not blocked during an earnings hold: it needs an explicit, audited confirmation. */
final class AdminWithdrawalHoldConfirmationTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    private const HOLD_REASON = 'Chargeback on a coin purchase';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(CoinRevenueSettingsSeeder::class);
    }

    public function test_mark_paid_on_a_held_host_needs_confirmation_and_changes_nothing_without_it(): void
    {
        [$host, $withdrawal] = $this->approvedWithdrawal('hold-confirm-0000001');
        $heldAt = $this->hold($host);
        $this->loginAs('finance-manager');
        $paid = ['status' => 'completed', 'settlement_reference' => 'UTRHOLD0001', 'reason' => 'Transferred through the bank portal.'];
        $paid['payment_proof_id'] = $this->paymentProof($withdrawal)->id;

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', $paid)->assertSessionHasErrors('acknowledge_earnings_hold');
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', $paid + ['acknowledge_earnings_hold' => false])->assertSessionHasErrors('acknowledge_earnings_hold');

        $fresh = $withdrawal->fresh();
        $this->assertSame('approved', $fresh->status);
        $this->assertNull($fresh->settlement_reference);
        $this->assertNull($fresh->completed_at);
        $this->assertDatabaseMissing('withdrawal_status_histories', ['withdrawal_request_id' => $withdrawal->id, 'to_status' => 'completed']);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'withdrawals.paid')->count());

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', $paid + ['acknowledge_earnings_hold' => true, 'expected_earnings_held_at' => $heldAt])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('completed', $withdrawal->fresh()->status);
        $this->assertSame('UTRHOLD0001', $withdrawal->fresh()->settlement_reference);
        $log = AdminAuditLog::query()->where('action', 'withdrawals.paid')->firstOrFail();
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'withdrawals.paid')->count());
        $after = $this->values($log->after_values);
        $before = $this->values($log->before_values);
        $this->assertTrue($after['earnings_hold_acknowledged']);
        $this->assertSame($heldAt, $after['earnings_held_at']);
        $this->assertSame(self::HOLD_REASON, $after['earnings_hold_reason']);
        $this->assertSame($heldAt, $before['earnings_held_at']);
    }

    public function test_a_confirmation_only_covers_the_hold_the_admin_saw(): void
    {
        [$host, $withdrawal] = $this->approvedWithdrawal('hold-confirm-0000004');
        $seenHold = $this->hold($host);
        $this->loginAs('finance-manager');
        $paid = ['status' => 'completed', 'settlement_reference' => 'UTRHOLD0004', 'reason' => 'Transferred through the bank portal.', 'acknowledge_earnings_hold' => true];
        $paid['payment_proof_id'] = $this->paymentProof($withdrawal)->id;

        // No hold time sent with the confirmation: refused.
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', $paid)->assertSessionHasErrors('acknowledge_earnings_hold');
        // The hold was released and a new one placed after the page loaded: the old confirmation no longer counts.
        User::query()->whereKey($host->id)->update(['earnings_held_at' => now()->startOfSecond(), 'earnings_hold_reason' => 'Second chargeback']);
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', $paid + ['expected_earnings_held_at' => $seenHold])->assertSessionHasErrors('acknowledge_earnings_hold');
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', $paid + ['expected_earnings_held_at' => 'not-a-date'])->assertSessionHasErrors('acknowledge_earnings_hold');

        $this->assertSame('approved', $withdrawal->fresh()->status);
        $this->assertNull($withdrawal->fresh()->settlement_reference);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'withdrawals.paid')->count());

        // Confirming the current hold works and the audit records that hold.
        $current = User::query()->findOrFail($host->id)->earnings_held_at->toISOString();
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', $paid + ['expected_earnings_held_at' => $current])->assertRedirect()->assertSessionHasNoErrors();
        $after = $this->values(AdminAuditLog::query()->where('action', 'withdrawals.paid')->firstOrFail()->after_values);
        $this->assertSame($current, $after['earnings_held_at']);
        $this->assertSame('Second chargeback', $after['earnings_hold_reason']);
    }

    public function test_mark_paid_on_a_host_without_a_hold_works_without_confirmation_as_before(): void
    {
        [, $withdrawal] = $this->approvedWithdrawal('hold-confirm-0000002');
        $this->loginAs('finance-manager');

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($withdrawal)->id, 'settlement_reference' => 'UTRFREE0001', 'reason' => 'Transferred through the bank portal.'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('completed', $withdrawal->fresh()->status);
        $after = $this->values(AdminAuditLog::query()->where('action', 'withdrawals.paid')->firstOrFail()->after_values);
        $this->assertArrayNotHasKey('earnings_hold_acknowledged', $after);
        $this->assertArrayNotHasKey('earnings_held_at', $after);
    }

    public function test_a_failed_payout_on_a_held_host_needs_no_confirmation_and_releases_once(): void
    {
        [$host, $withdrawal, $wallet] = $this->approvedWithdrawal('hold-confirm-0000003');
        $this->hold($host);
        $this->loginAs('finance-manager');

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'failed', 'reason' => 'The bank returned the transfer.'])->assertRedirect()->assertSessionHasNoErrors();
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'failed', 'reason' => 'Trying to release the funds twice.'])->assertSessionHasErrors('status');

        $this->assertSame('failed', $withdrawal->fresh()->status);
        $this->assertSame(100_000, $wallet->fresh()->balance_units);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'withdrawal_release')->count());
    }

    /** @return array<string, mixed> */
    private function values(mixed $value): array
    {
        return is_array($value) ? $value : (array) json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);
    }

    private function hold(User $host): string
    {
        $heldAt = now()->subHour()->startOfSecond();
        User::query()->whereKey($host->id)->update(['earnings_held_at' => $heldAt, 'earnings_hold_reason' => self::HOLD_REASON]);

        return $heldAt->toISOString();
    }

    /** @return array{0: User, 1: WithdrawalRequest, 2: WalletAccount} A 500.00 request made through the API, then approved. */
    private function approvedWithdrawal(string $key): array
    {
        $host = User::factory()->acceptedHostTerms()->create();
        $host->forceFill(['is_paid_host' => true, 'is_verified' => true, 'status' => 'active'])->save();
        $host->profile()->create(['account_type' => 'girl']);
        $wallet = WalletAccount::query()->findOrFail(DB::table('wallet_accounts')->insertGetId([
            'user_id' => $host->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE',
            'balance_units' => 100_000, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]));
        $payout = HostPayoutAccount::query()->forceCreate([
            'user_id' => $host->id, 'account_holder_name' => 'Verified Host', 'bank_name' => 'Example Bank',
            'account_number' => '123456789012', 'account_number_last4' => '9012', 'ifsc_code' => 'ABCD0123456',
            'verification_status' => 'verified', 'verified_at' => now(),
        ]);
        $host = $host->fresh();
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => $key])->assertCreated();
        $withdrawal = WithdrawalRequest::query()->where('user_id', $host->id)->latest('id')->firstOrFail();
        DB::table('withdrawal_requests')->where('id', $withdrawal->id)->update(['status' => 'approved', 'reviewed_at' => now()]);

        return [$host, $withdrawal->fresh(), $wallet];
    }
}
