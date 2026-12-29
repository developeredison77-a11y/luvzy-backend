<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\CallSession;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WithdrawalRequest;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** What an age-locked member can still do with money already paid or earned, and what stays closed. */
final class AgeLockMoneyTest extends TestCase
{
    use AdminFinanceFixtures;
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_a_locked_member_reads_the_wallet_but_starts_no_new_purchase(): void
    {
        foreach ([null, now()->subYears(17)->toDateString()] as $birthDate) {
            $boy = $this->boy(500);
            $boy->profile()->first()->update(['date_of_birth' => $birthDate]);
            $code = $birthDate === null ? 'date_of_birth_required' : 'age_restricted';
            $this->actingAs($boy->fresh());

            foreach (['/api/v1/wallet', '/api/v1/wallet/packages', '/api/v1/wallet/transactions', '/api/v1/wallet/orders'] as $path) {
                $this->getJson($path)->assertOk();
            }
            foreach (['/api/v1/wallet/orders', '/api/v1/wallet/demo-purchases', '/api/v1/wallet/play/orders'] as $path) {
                $this->postJson($path, [])->assertForbidden()->assertJsonPath('code', $code);
            }
        }
    }

    public function test_a_new_withdrawal_waits_while_earnings_and_payout_details_stay_visible(): void
    {
        [$host, $wallet, $payout] = $this->hostWithFunds();
        $body = ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'age-hold-withdrawal-01'];

        foreach ([[now()->subYears(17)->toDateString(), 'withdrawal_on_hold_age_review'], [null, 'date_of_birth_required']] as [$birthDate, $code]) {
            $host->profile()->first()->update(['date_of_birth' => $birthDate]);
            $this->actingAs($host->fresh());

            foreach (['/api/v1', '/api/mobile/v1'] as $prefix) {
                $this->postJson($prefix.'/host/withdrawals', $body)->assertForbidden()->assertJsonPath('code', $code);
            }
            foreach (['/api/v1/host/earnings/overview', '/api/v1/host/withdrawals/eligibility', '/api/v1/host/withdrawals', '/api/v1/host/payout-account'] as $path) {
                $this->getJson($path)->assertOk();
            }
        }
        $this->assertSame(0, WithdrawalRequest::query()->count());
        $this->assertSame(100_000, $wallet->fresh()->balance_units);
    }

    public function test_a_locked_host_can_cancel_her_pending_request(): void
    {
        [$host, $wallet, $payout] = $this->hostWithFunds();
        $withdrawal = $this->requestedWithdrawal($host, $payout);
        $host->profile()->first()->update(['date_of_birth' => null]);

        $this->actingAs($host->fresh())->postJson("/api/v1/host/withdrawals/{$withdrawal->id}/cancel")->assertOk();
        $this->assertSame(100_000, $wallet->fresh()->balance_units);
    }

    public function test_an_age_locked_host_is_not_approved_but_can_be_rejected(): void
    {
        [$host, $wallet, $payout] = $this->hostWithFunds();
        $withdrawal = $this->requestedWithdrawal($host, $payout);
        $host->profile()->first()->update(['date_of_birth' => now()->subYears(17)->toDateString()]);
        $this->loginAs('finance-manager');

        $this->patch("/admin/withdrawals/{$withdrawal->id}/status", ['status' => 'approved', 'reason' => 'Eligibility reviewed against evidence.'])
            ->assertSessionHasErrors(['status' => "This withdrawal is on hold: the host's date of birth must be confirmed as 18+ (age compliance review)."]);
        $this->assertSame('pending', $withdrawal->fresh()->status);
        $this->assertSame(50_000, $wallet->fresh()->balance_units);

        $this->patch("/admin/withdrawals/{$withdrawal->id}/status", ['status' => 'rejected', 'reason' => 'Age compliance review.'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $withdrawal->fresh()->status);
        $this->assertSame(100_000, $wallet->fresh()->balance_units);
    }

    public function test_an_approved_request_of_an_age_locked_host_is_not_paid_but_can_fail(): void
    {
        [$host, $wallet, $payout] = $this->hostWithFunds();
        $withdrawal = $this->requestedWithdrawal($host, $payout);
        DB::table('withdrawal_requests')->where('id', $withdrawal->id)->update(['status' => 'approved', 'reviewed_at' => now()]);
        DB::table('user_profiles')->where('user_id', $host->id)->update(['date_of_birth_confirmed_at' => null]);
        $this->loginAs('finance-manager');

        $this->patch("/admin/withdrawals/{$withdrawal->id}/settlement", ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($withdrawal)->id, 'settlement_reference' => 'UTR123456', 'reason' => 'Transferred through the bank portal.'])
            ->assertSessionHasErrors('acknowledge_age_hold');
        $this->assertSame('approved', $withdrawal->fresh()->status);
        $this->assertSame(50_000, $wallet->fresh()->balance_units);

        $this->patch("/admin/withdrawals/{$withdrawal->id}/settlement", ['status' => 'failed', 'reason' => 'Returned for the age review.'])->assertSessionHasNoErrors();
        $this->assertSame('failed', $withdrawal->fresh()->status);
        $this->assertSame(100_000, $wallet->fresh()->balance_units);
    }

    public function test_a_sent_transfer_of_an_age_locked_host_is_recorded_with_an_audited_acknowledgement(): void
    {
        [$host, $wallet, $payout] = $this->hostWithFunds();
        $withdrawal = $this->requestedWithdrawal($host, $payout);
        DB::table('withdrawal_requests')->where('id', $withdrawal->id)->update(['status' => 'approved', 'reviewed_at' => now()]);
        $host->profile()->first()->update(['date_of_birth' => now()->subYears(17)->toDateString()]);
        $this->loginAs('finance-manager');

        $this->get("/admin/withdrawals/{$withdrawal->id}")->assertInertia(fn ($page) => $page->where('withdrawal.hostAgeHold', true));
        $this->patch("/admin/withdrawals/{$withdrawal->id}/settlement", ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($withdrawal)->id, 'settlement_reference' => 'UTR123456', 'reason' => 'Transferred through the bank portal.', 'acknowledge_age_hold' => true])
            ->assertSessionHasNoErrors();

        $this->assertSame('completed', $withdrawal->fresh()->status);
        $this->assertSame(50_000, $wallet->fresh()->balance_units);
        $this->assertTrue(AdminAuditLog::query()->where('action', 'withdrawals.paid')->sole()->after_values['age_hold_acknowledged']);
    }

    public function test_an_age_locked_host_earns_no_new_gift_during_an_ongoing_call(): void
    {
        [$boy, $girl] = [$this->boy(1000), $this->girl()];
        $call = $this->answeredCall($boy, $girl);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['gift_id' => $this->giftFor(100)->id])->assertSuccessful();
        $pending = CallGiftRequest::query()->sole();
        $this->travel(5)->seconds();
        $girl->profile()->first()->update(['date_of_birth' => null]);
        $coins = $this->coinBalance($boy);
        $earnings = $this->earningsBalance($girl);
        $this->actingAs($boy);

        $this->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $this->giftFor(50)->id, 'idempotency_key' => 'age-gift-key-0001'])->assertStatus(409);
        $this->postJson("/api/v1/calls/{$call->id}/gift-requests/{$pending->id}/accept", ['idempotency_key' => 'age-gift-key-0002'])->assertStatus(409);

        $this->assertSame(0, CallGift::query()->count());
        $this->assertSame($coins, $this->coinBalance($boy));
        $this->assertSame($earnings, $this->earningsBalance($girl));
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
    }

    /** @return array{User, WalletAccount, HostPayoutAccount} */
    private function hostWithFunds(): array
    {
        $host = $this->girl();
        $wallet = WalletAccount::query()->findOrFail(DB::table('wallet_accounts')->insertGetId([
            'user_id' => $host->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE',
            'balance_units' => 100_000, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]));
        $payout = HostPayoutAccount::query()->forceCreate([
            'user_id' => $host->id, 'account_holder_name' => 'Verified Host', 'bank_name' => 'Example Bank',
            'account_number' => '123456789012', 'account_number_last4' => '9012', 'ifsc_code' => 'ABCD0123456',
            'verification_status' => 'verified', 'verified_at' => now(),
        ]);

        return [$host, $wallet, $payout];
    }

    private function requestedWithdrawal(User $host, HostPayoutAccount $payout): WithdrawalRequest
    {
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'age-money-withdrawal-1'])->assertCreated();

        return WithdrawalRequest::query()->sole();
    }
}
