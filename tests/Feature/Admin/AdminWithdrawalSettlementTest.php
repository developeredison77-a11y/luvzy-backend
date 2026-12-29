<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalPayoutDetails;
use App\Models\WithdrawalRequest;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

/** Payout account verification (M3) and approved -> paid / failed withdrawal settlement (M5). */
final class AdminWithdrawalSettlementTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(CoinRevenueSettingsSeeder::class);
    }

    public function test_verifying_a_payout_account_needs_permission_and_a_reason_and_is_audited(): void
    {
        [$host, $wallet, $payout] = $this->hostWithAccount('pending');
        $this->loginWithPermissions(['withdrawals.review'], 'review-only@finance.example.test');
        $this->patch('/admin/users/'.$host->id.'/payout-account/verification', ['verification_status' => 'verified', 'reason' => 'Bank statement matched the account.', 'expected_updated_at' => $this->stamp($payout)])->assertForbidden();
        $this->assertSame('pending', $payout->fresh()->verification_status);

        $this->post('/admin/logout');
        $admin = $this->loginAs('finance-manager');
        $this->patch('/admin/users/'.$host->id.'/payout-account/verification', ['verification_status' => 'verified', 'reason' => '', 'expected_updated_at' => $this->stamp($payout)])->assertSessionHasErrors('reason');
        $this->assertSame('pending', $payout->fresh()->verification_status);

        $this->patch('/admin/users/'.$host->id.'/payout-account/verification', ['verification_status' => 'verified', 'reason' => 'Bank statement matched the account.', 'expected_updated_at' => $this->stamp($payout)])->assertRedirect();
        $fresh = $payout->fresh();
        $this->assertSame('verified', $fresh->verification_status);
        $this->assertNotNull($fresh->verified_at);
        $this->assertSame($admin->id, (int) $fresh->verified_by_admin_id);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'payout_accounts.verified', 'admin_user_id' => $admin->id, 'subject_id' => (string) $payout->id, 'reason' => 'Bank statement matched the account.']);
        $this->assertDatabaseHas('host_payout_account_audits', ['host_payout_account_id' => $payout->id, 'action' => 'verified', 'admin_user_id' => $admin->id, 'reason' => 'Bank statement matched the account.']);

        // Same state again is refused; withdrawing the verification works and is audited too.
        $this->patch('/admin/users/'.$host->id.'/payout-account/verification', ['verification_status' => 'verified', 'reason' => 'Bank statement matched the account.', 'expected_updated_at' => $this->stamp($payout)])->assertSessionHasErrors('verification_status');
        $this->patch('/admin/users/'.$host->id.'/payout-account/verification', ['verification_status' => 'pending', 'reason' => 'Account holder name looks wrong.', 'expected_updated_at' => $this->stamp($payout)])->assertRedirect();
        $this->assertSame('pending', $payout->fresh()->verification_status);
        $this->assertNull($payout->fresh()->verified_by_admin_id);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'payout_accounts.unverified']);
    }

    public function test_verification_is_refused_when_the_account_changed_after_it_was_reviewed(): void
    {
        [$host, , $payout] = $this->hostWithAccount('pending');
        $this->loginAs('finance-manager');
        $reviewed = $this->stamp($payout);
        $this->travel(5)->seconds();
        $payout->forceFill(['bank_name' => 'Other Bank'])->save();

        $this->patch('/admin/users/'.$host->id.'/payout-account/verification', ['verification_status' => 'verified', 'reason' => 'Bank statement matched the account.', 'expected_updated_at' => $reviewed])
            ->assertSessionHasErrors('expected_updated_at');
        $this->assertSame('pending', $payout->fresh()->verification_status);
        $this->patch('/admin/users/'.$host->id.'/payout-account/verification', ['verification_status' => 'verified', 'reason' => 'Bank statement matched the account.'])
            ->assertSessionHasErrors('expected_updated_at');
        $this->patch('/admin/users/'.$host->id.'/payout-account/verification', ['verification_status' => 'verified', 'reason' => 'Bank statement matched the account.', 'expected_updated_at' => $this->stamp($payout)])->assertRedirect();
    }

    public function test_settlement_reference_is_normalised_so_spacing_and_case_cannot_reuse_it(): void
    {
        $other = $this->approvedWithdrawal($this->hostWithAccount('verified')[0], null, 'norm-flow-00000002');
        [$host, , $payout] = $this->hostWithAccount('verified');
        $withdrawal = $this->approvedWithdrawal($host, $payout, 'norm-flow-00000001');
        $this->loginAs('finance-manager');

        $this->patch('/admin/withdrawals/'.$other->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($other)->id, 'settlement_reference' => 'utr 123-456', 'reason' => 'Transferred through the bank portal.'])->assertRedirect();
        $this->assertSame('UTR123456', $other->fresh()->settlement_reference);
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($withdrawal)->id, 'settlement_reference' => 'UTR123456', 'reason' => 'Second operator reusing the reference.'])->assertSessionHasErrors('settlement_reference');
        $this->assertSame('approved', $withdrawal->fresh()->status);
    }

    public function test_the_admin_who_verified_the_account_cannot_approve_unless_he_is_the_only_approver(): void
    {
        [$host, , $payout] = $this->hostWithAccount('pending');
        $this->actingAs($host);
        $verifier = $this->loginAs('finance-manager');
        $this->patch('/admin/users/'.$host->id.'/payout-account/verification', ['verification_status' => 'verified', 'reason' => 'Bank statement matched the account.', 'expected_updated_at' => $this->stamp($payout)])->assertRedirect();
        $this->post('/admin/logout');
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'sod-approval-0000001'])->assertCreated();
        $withdrawal = WithdrawalRequest::query()->firstOrFail();

        // A second active approver exists: the verifier is refused.
        $second = AdminUser::query()->create(['name' => 'Second Approver', 'email' => 'second-approver@finance.example.test', 'password' => bcrypt('correct-horse-battery-staple')]);
        $second->roles()->attach(AdminRole::query()->where('slug', 'finance-manager')->value('id'));
        $this->post('/admin/login', ['email' => $verifier->email, 'password' => 'correct-horse-battery-staple']);
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'approved', 'reason' => 'Eligibility reviewed against evidence.'])->assertSessionHasErrors('status');
        $this->assertSame('pending', $withdrawal->fresh()->status);

        // The other approver is deactivated: the verifier may approve and the exception is audited.
        $second->forceFill(['is_active' => false])->save();
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'approved', 'reason' => 'Eligibility reviewed against evidence.'])->assertRedirect();
        $this->assertSame('approved', $withdrawal->fresh()->status);
        $log = AdminAuditLog::query()->where('action', 'withdrawals.approved')->latest('id')->firstOrFail();
        $this->assertStringContainsString('separation_of_duties_exception', json_encode($log->after_values));
    }

    public function test_a_host_can_withdraw_only_after_an_admin_verifies_the_account(): void
    {
        [$host, $wallet, $payout] = $this->hostWithAccount('pending');
        $body = ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'verify-then-withdraw-001'];

        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', $body)->assertUnprocessable();
        $this->assertSame(0, WithdrawalRequest::query()->count());

        $this->loginAs('finance-manager');
        $this->patch('/admin/users/'.$host->id.'/payout-account/verification', ['verification_status' => 'verified', 'reason' => 'Bank statement matched the account.', 'expected_updated_at' => $this->stamp($payout)])->assertRedirect();

        $this->post('/admin/logout');
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', $body)->assertCreated();
        $this->assertSame(1, WithdrawalRequest::query()->count());
    }

    public function test_an_approved_withdrawal_is_marked_paid_once_with_a_unique_reference(): void
    {
        [$host, $wallet, $payout] = $this->hostWithAccount('verified');
        $other = $this->approvedWithdrawal($this->hostWithAccount('verified')[0], null, 'paid-flow-0000002');
        $withdrawal = $this->approvedWithdrawal($host, $payout, 'paid-flow-0000001');
        $admin = $this->loginAs('finance-manager');

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'completed', 'reason' => 'Transferred through the bank portal.'])
            ->assertSessionHasErrors('settlement_reference');
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($withdrawal)->id, 'settlement_reference' => 'UTR1234567890', 'reason' => 'Transferred through the bank portal.'])->assertRedirect();

        $fresh = $withdrawal->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertSame('UTR1234567890', $fresh->settlement_reference);
        $this->assertNotNull($fresh->completed_at);
        $this->assertDatabaseHas('withdrawal_status_histories', ['withdrawal_request_id' => $withdrawal->id, 'from_status' => 'approved', 'to_status' => 'completed', 'admin_user_id' => $admin->id]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'withdrawals.paid', 'admin_user_id' => $admin->id, 'subject_id' => (string) $withdrawal->id]);
        // The held amount stays debited: it was paid out.
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'withdrawal_release')->count());

        // Second payout or failure of the same request is refused, and the reference cannot be reused.
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($withdrawal)->id, 'settlement_reference' => 'UTR1234567891', 'reason' => 'A second operator paid it again.'])->assertSessionHasErrors('status');
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'failed', 'reason' => 'Trying to fail a paid withdrawal.'])->assertSessionHasErrors('status');
        $this->patch('/admin/withdrawals/'.$other->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($other)->id, 'settlement_reference' => 'UTR1234567890', 'reason' => 'Reusing the same bank reference.'])->assertSessionHasErrors('settlement_reference');
        $this->assertSame('approved', $other->fresh()->status);

        // The host sees it as paid and total_withdrawn counts it.
        $this->post('/admin/logout');
        $this->actingAs($host)->getJson('/api/v1/host/earnings/overview')->assertOk()->assertJsonPath('data.total_withdrawn', '500.00');
        $this->assertDatabaseHas('withdrawal_requests', ['id' => $withdrawal->id, 'status' => 'completed', 'settlement_reference' => 'UTR1234567890']);
    }

    public function test_a_reference_taken_between_the_check_and_the_save_is_a_validation_error_not_a_500(): void
    {
        $withdrawal = $this->approvedWithdrawal($this->hostWithAccount('verified')[0], null, 'race-flow-00000001');
        $other = $this->approvedWithdrawal($this->hostWithAccount('verified')[0], null, 'race-flow-00000002');
        $this->loginAs('finance-manager');

        // Simulates the race: the other operator's row gets the reference after our exists() pre-check passed.
        $fired = false;
        WithdrawalRequest::saving(function (WithdrawalRequest $saving) use ($withdrawal, $other, &$fired): void {
            if (! $fired && $saving->getKey() === $withdrawal->getKey()) {
                $fired = true;
                DB::table('withdrawal_requests')->where('id', $other->id)->update(['settlement_reference' => 'UTRRACE0001']);
            }
        });

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($withdrawal)->id, 'settlement_reference' => 'UTRRACE0001', 'reason' => 'Two operators paid with one reference.'])
            ->assertSessionHasErrors('settlement_reference');
        $this->assertTrue($fired);
        $this->assertSame('approved', $withdrawal->fresh()->status);
        $this->assertNull($withdrawal->fresh()->settlement_reference);
    }

    public function test_payout_details_load_for_pending_and_approved_requests_only(): void
    {
        $withdrawal = $this->approvedWithdrawal($this->hostWithAccount('verified')[0], null, 'details-flow-000001');
        $expected = WithdrawalPayoutDetails::query()->where('withdrawal_request_id', $withdrawal->id)->firstOrFail()->account_number;
        $this->loginAs('finance-manager');
        $url = '/admin/withdrawals/'.$withdrawal->id.'/payout-details';

        $this->getJson($url)->assertOk()->assertJsonPath('payoutDetails.accountNumber', $expected);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'withdrawals.payout_details_viewed', 'subject_id' => (string) $withdrawal->id]);

        foreach (['completed', 'rejected', 'failed'] as $status) {
            DB::table('withdrawal_requests')->where('id', $withdrawal->id)->update(['status' => $status]);
            $this->getJson($url)->assertStatus(409);
        }
        DB::table('withdrawal_requests')->where('id', $withdrawal->id)->update(['status' => 'pending']);
        $this->getJson($url)->assertOk();
    }

    public function test_a_failed_payout_releases_the_held_funds_exactly_once(): void
    {
        [$host, $wallet, $payout] = $this->hostWithAccount('verified');
        $withdrawal = $this->approvedWithdrawal($host, $payout, 'failed-flow-000001');
        $this->assertSame(50_000, $wallet->fresh()->balance_units);
        $this->loginAs('finance-manager');

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'failed', 'reason' => 'The bank returned the transfer.'])->assertRedirect();

        $this->assertSame('failed', $withdrawal->fresh()->status);
        $this->assertNull($withdrawal->fresh()->completed_at);
        $this->assertSame(100_000, $wallet->fresh()->balance_units);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'withdrawal_release')->where('units', 50_000)->count());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'withdrawals.payout_failed', 'subject_id' => (string) $withdrawal->id]);

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'failed', 'reason' => 'Trying to release the funds twice.'])->assertSessionHasErrors('status');
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($withdrawal)->id, 'settlement_reference' => 'UTR99999999', 'reason' => 'Trying to pay a failed payout.'])->assertSessionHasErrors('status');
        $this->assertSame(100_000, $wallet->fresh()->balance_units);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'withdrawal_release')->count());
    }

    public function test_only_approved_requests_settle_and_the_permission_is_required(): void
    {
        [$host, $wallet, $payout] = $this->hostWithAccount('verified');
        $pending = $this->approvedWithdrawal($host, $payout, 'settle-guards-00001');
        DB::table('withdrawal_requests')->where('id', $pending->id)->update(['status' => 'pending']);

        $this->loginWithPermissions(['withdrawals.review'], 'review-only2@finance.example.test');
        $this->patch('/admin/withdrawals/'.$pending->id.'/settlement', ['status' => 'failed', 'reason' => 'Review-only admins cannot settle.'])->assertForbidden();

        $this->post('/admin/logout');
        $this->loginAs('finance-manager');
        $this->patch('/admin/withdrawals/'.$pending->id.'/settlement', ['status' => 'failed', 'reason' => 'A pending request is not settled yet.'])->assertSessionHasErrors('status');
        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertSame(50_000, $wallet->fresh()->balance_units);
    }

    public function test_approval_is_refused_for_a_suspended_host_or_an_unverified_account(): void
    {
        [$host, $wallet, $payout] = $this->hostWithAccount('verified');
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'approve-guards-000001'])->assertCreated();
        $withdrawal = WithdrawalRequest::query()->firstOrFail();
        $this->loginAs('finance-manager');

        $host->forceFill(['status' => 'suspended'])->save();
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'approved', 'reason' => 'Eligibility reviewed against evidence.'])->assertSessionHasErrors('status');
        $host->forceFill(['status' => 'active'])->save();

        $payout->forceFill(['verification_status' => 'pending', 'verified_at' => null])->save();
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'approved', 'reason' => 'Eligibility reviewed against evidence.'])->assertSessionHasErrors('status');
        $this->assertSame('pending', $withdrawal->fresh()->status);

        $payout->forceFill(['verification_status' => 'verified', 'verified_at' => now()])->save();
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'approved', 'reason' => 'Eligibility reviewed against evidence.'])->assertRedirect();
        $this->assertSame('approved', $withdrawal->fresh()->status);
    }

    private function stamp(HostPayoutAccount $payout): string
    {
        return $payout->fresh()->updated_at->toISOString();
    }

    /** @return array{0: User, 1: WalletAccount, 2: HostPayoutAccount} */
    private function hostWithAccount(string $verification): array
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
            'verification_status' => $verification, 'verified_at' => $verification === 'verified' ? now() : null,
        ]);

        return [$host->fresh(), $wallet, $payout];
    }

    /** A 500.00 withdrawal requested through the API and approved by finance (the account is verified at that point). */
    private function approvedWithdrawal(User $host, ?HostPayoutAccount $payout, string $key): WithdrawalRequest
    {
        $payout ??= HostPayoutAccount::query()->where('user_id', $host->id)->firstOrFail();
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => $key])->assertCreated();
        $withdrawal = WithdrawalRequest::query()->where('user_id', $host->id)->latest('id')->firstOrFail();
        $withdrawal->forceFill([])->save();
        DB::table('withdrawal_requests')->where('id', $withdrawal->id)->update(['status' => 'approved', 'reviewed_at' => now()]);

        return $withdrawal->fresh();
    }
}
