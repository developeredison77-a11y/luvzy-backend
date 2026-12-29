<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\HostPayoutAccount;
use App\Models\ReferralEarningHold;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalRequest;
use App\Services\Admin\WithdrawalReviewService;
use App\Services\Referrals\ReferralEarningsHoldService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\WithdrawalProofFixtures;
use Tests\Feature\Referrals\Concerns\ReferralHoldFixtures;
use Tests\TestCase;

/** Withdrawals respect referral earnings holds: only the held paise stay put, approval and payout are guarded. */
final class ReferralEarningHoldWithdrawalTest extends TestCase
{
    use ReferralHoldFixtures;
    use RefreshDatabase;
    use WithdrawalProofFixtures;

    private HostPayoutAccount $payout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(CoinRevenueSettingsSeeder::class);
        $this->setUpReferrals();
    }

    /** A verified host whose earnings wallet holds Rs 1000. */
    private function host(): User
    {
        $host = User::factory()->acceptedHostTerms()->create();
        $host->forceFill(['is_paid_host' => true, 'is_verified' => true, 'status' => 'active'])->save();
        $host->profile()->create(['account_type' => 'girl']);
        DB::table('wallet_accounts')->insert([
            'user_id' => $host->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE',
            'balance_units' => 100_000, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->payout = HostPayoutAccount::query()->forceCreate([
            'user_id' => $host->id, 'account_holder_name' => 'Verified Host', 'bank_name' => 'Example Bank',
            'account_number' => '123456789012', 'account_number_last4' => '9012', 'ifsc_code' => 'ABCD0123456',
            'verification_status' => 'verified', 'verified_at' => now(),
        ]);

        return $host->fresh();
    }

    private function request(User $host, string $amount, string $key): ?WithdrawalRequest
    {
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => $amount, 'payout_account_id' => $this->payout->id, 'idempotency_key' => $key]);

        return WithdrawalRequest::query()->where('user_id', $host->id)->latest('id')->first();
    }

    private function approve(WithdrawalRequest $withdrawal): void
    {
        DB::table('withdrawal_requests')->where('id', $withdrawal->id)->update(['status' => 'approved', 'reviewed_at' => now()]);
    }

    public function test_1_held_paise_leave_the_withdrawable_balance_and_are_reported_to_the_host(): void
    {
        $host = $this->host();
        $this->makeHold($host, 30_000);

        $json = $this->actingAs($host)->getJson('/api/v1/host/withdrawals/eligibility')->assertOk()->json('data');
        $this->assertSame('300.00', $json['referral_review_balance']);
        $this->assertSame('700.00', $json['withdrawable_balance']);

        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '800.00', 'payout_account_id' => $this->payout->id, 'idempotency_key' => 'rh-too-much-0001'])
            ->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '700.00', 'payout_account_id' => $this->payout->id, 'idempotency_key' => 'rh-fits-00000001'])->assertCreated();
        $this->assertSame(30_000, WalletAccount::query()->where('user_id', $host->id)->where('asset_type', 'earnings')->value('balance_units'));
    }

    public function test_2_approval_is_refused_when_it_would_pay_held_paise_and_nothing_changes(): void
    {
        $host = $this->host();
        $withdrawal = $this->request($host, '700.00', 'rh-block-0000001');
        $this->makeHold($host, 45_000); // 300.00 remains in the wallet, 450.00 is held: 150.00 would be paid
        $this->loginAs('finance-manager');
        $ledger = WalletLedgerEntry::query()->count();

        $response = $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'approved', 'reason' => 'Eligibility reviewed against current approved evidence.']);

        $response->assertSessionHasErrors('status');
        $message = session('errors')->first('status');
        $this->assertStringContainsString('₹450.00', $message);
        $this->assertStringContainsString('₹150.00', $message);
        $this->assertSame('pending', $withdrawal->fresh()->status);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'withdrawals.approved')->count());
        $this->assertSame($ledger, WalletLedgerEntry::query()->count());
    }

    public function test_3_approval_is_allowed_when_the_remaining_balance_covers_the_hold_and_is_audited(): void
    {
        $host = $this->host();
        $withdrawal = $this->request($host, '700.00', 'rh-allow-0000001');
        $this->makeHold($host, 30_000);
        $this->loginAs('finance-manager');

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'approved', 'reason' => 'Eligibility reviewed against current approved evidence.'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('approved', $withdrawal->fresh()->status);
        $after = AdminAuditLog::query()->where('action', 'withdrawals.approved')->sole()->after_values;
        $this->assertSame(30_000, $after['referral_held_paise']);
        $this->assertSame(0, $after['referral_blocking_paise']);
    }

    public function test_4_paying_a_blocking_hold_needs_an_acknowledgement_of_the_current_amount(): void
    {
        $host = $this->host();
        $withdrawal = $this->request($host, '700.00', 'rh-pay-0000000001');
        $this->approve($withdrawal);
        $this->makeHold($host, 45_000);
        $this->loginAs('finance-manager');
        $paid = ['status' => 'completed', 'settlement_reference' => 'UTRREF0001', 'reason' => 'Transferred through the bank portal.'];
        $paid['payment_proof_id'] = $this->paymentProof($withdrawal)->id;

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', $paid)->assertSessionHasErrors('acknowledge_referral_hold');
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', $paid + ['acknowledge_referral_hold' => true, 'expected_referral_held_minor' => 30_000])->assertSessionHasErrors('acknowledge_referral_hold');
        $this->assertStringContainsString('changed', session('errors')->first('acknowledge_referral_hold'));
        $this->assertSame('approved', $withdrawal->fresh()->status);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'withdrawals.paid')->count());

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', $paid + ['acknowledge_referral_hold' => true, 'expected_referral_held_minor' => 45_000, 'expected_referral_hold_ids_hash' => WithdrawalReviewService::holdIdsHash($host->id)])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('completed', $withdrawal->fresh()->status);
        $after = AdminAuditLog::query()->where('action', 'withdrawals.paid')->sole()->after_values;
        $this->assertTrue($after['referral_hold_acknowledged']);
        $this->assertSame(45_000, $after['referral_held_paise']);
        $this->assertSame(15_000, $after['referral_blocking_paise']);
    }

    public function test_5_a_hold_covered_by_the_remaining_balance_needs_no_acknowledgement(): void
    {
        $host = $this->host();
        $withdrawal = $this->request($host, '700.00', 'rh-cover-0000001');
        $this->approve($withdrawal);
        $this->makeHold($host, 30_000);
        $this->loginAs('finance-manager');

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($withdrawal)->id, 'settlement_reference' => 'UTRREF0005', 'reason' => 'Transferred through the bank portal.'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('completed', $withdrawal->fresh()->status);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'withdrawals.paid')->sole()->after_values['referral_blocking_paise']);
    }

    public function test_6_rejecting_and_cancelling_are_never_blocked_by_a_hold(): void
    {
        $host = $this->host();
        $first = $this->request($host, '500.00', 'rh-reject-000001');
        $second = $this->request($host, '500.00', 'rh-cancel-000001');
        $this->makeHold($host, 45_000);

        $this->actingAs($host)->postJson('/api/v1/host/withdrawals/'.$second->id.'/cancel')->assertOk();
        $this->loginAs('finance-manager');
        $this->patch('/admin/withdrawals/'.$first->id.'/status', ['status' => 'rejected', 'reason' => 'Not paying this request right now.'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $second->fresh()->status);
        $this->assertSame('rejected', $first->fresh()->status);
        $this->assertSame(100_000, WalletAccount::query()->where('user_id', $host->id)->where('asset_type', 'earnings')->value('balance_units'));
    }

    public function test_7_releasing_the_hold_unblocks_approval(): void
    {
        $host = $this->host();
        $withdrawal = $this->request($host, '700.00', 'rh-release-00001');
        $hold = $this->makeHold($host, 45_000);
        $this->loginAs('finance-manager');
        $review = ['status' => 'approved', 'reason' => 'Eligibility reviewed against current approved evidence.'];
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', $review)->assertSessionHasErrors('status');

        $this->assertSame([$hold->id], app(ReferralEarningsHoldService::class)->release($hold->reward, null, ReferralEarningHold::REASON_CASE_RESOLVED));
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', $review)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('approved', $withdrawal->fresh()->status);
    }
}
