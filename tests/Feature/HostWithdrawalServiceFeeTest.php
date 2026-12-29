<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalRequest;
use App\Models\WithdrawalStatusHistory;
use App\Services\HostWithdrawalService;
use App\Services\Wallet\WithdrawalFee;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

final class HostWithdrawalServiceFeeTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoinRevenueSettingsSeeder::class);
        $this->seed(AdminAccessSeeder::class);
        config(['earnings.withdrawal_service_fee' => ['enabled' => true, 'terms_version' => config('legal.host_terms.version'), 'basis_points' => 500, 'handling_charge_minor' => 0]]);
    }

    public function test_the_fee_is_snapshotted_and_the_gross_amount_is_reserved(): void
    {
        [$host, $wallet, $payout] = $this->hostWithFunds(500_000);

        $response = $this->actingAs($host)->postJson('/api/v1/host/withdrawals', [
            'amount' => '4363.23', 'payout_account_id' => $payout->id, 'idempotency_key' => 'fee-snapshot-000001',
            // A client cannot choose its own fee or net amount.
            'service_fee_bps' => 0, 'service_fee_minor' => 0, 'net_payable_minor' => 999_999, 'handling_charge_minor' => 5, 'payment_proof_id' => 1,
        ])->assertCreated()
            ->assertJsonPath('data.amount', '4363.23')
            ->assertJsonPath('data.gross_amount', '4363.23')
            ->assertJsonPath('data.service_fee_percent', '5.00')
            ->assertJsonPath('data.service_fee_amount', '218.16')
            ->assertJsonPath('data.handling_charge_amount', '0.00')
            ->assertJsonPath('data.net_amount', '4145.07')
            ->assertJsonPath('data.fee_applied', true);
        $this->assertStringNotContainsString('proof', $response->getContent());

        $row = WithdrawalRequest::query()->findOrFail($response->json('data.id'));
        $this->assertSame([436_323, 500, 21_816, 0, 414_507, null], [$row->amount_minor, $row->service_fee_bps, $row->service_fee_minor, $row->handling_charge_minor, $row->net_payable_minor, $row->payment_proof_id]);
        $this->assertSame(63_677, $wallet->fresh()->balance_units);
        $this->assertSame(436_323, (int) WalletLedgerEntry::query()->where('reference_type', 'withdrawal_reservation')->sole()->units);
        $this->assertEquals(
            ['gross_minor' => 436_323, 'service_fee_bps' => 500, 'service_fee_minor' => 21_816, 'handling_charge_minor' => 0, 'net_payable_minor' => 414_507],
            WithdrawalStatusHistory::query()->where('withdrawal_request_id', $row->id)->sole()->metadata,
        );
    }

    public function test_eligibility_names_the_fee_terms(): void
    {
        [$host] = $this->hostWithFunds(100_000);

        $this->actingAs($host)->getJson('/api/v1/host/withdrawals/eligibility')->assertOk()
            ->assertJsonPath('data.withdrawal_fee', ['service_fee_basis_points' => 500, 'service_fee_percent' => '5.00', 'handling_charge' => '0.00', 'rounding' => 'half_up_paise']);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function staleFeePreviews(): array
    {
        return [
            'rate' => [['expected_service_fee_basis_points' => 0]],
            'handling charge' => [['expected_handling_charge' => '1.00']],
            'one of two' => [['expected_service_fee_basis_points' => 500, 'expected_handling_charge' => '0.01']],
        ];
    }

    /** @param array<string, mixed> $expected */
    #[DataProvider('staleFeePreviews')]
    public function test_a_stale_fee_preview_is_refused_and_nothing_is_reserved(array $expected): void
    {
        [$host, $wallet, $payout] = $this->hostWithFunds(100_000);
        $entries = WalletLedgerEntry::query()->count();

        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'fee-preview-000000001'] + $expected)
            ->assertUnprocessable()
            ->assertJsonPath('errors.amount.0', 'The withdrawal fee has changed. Review the new amount and submit again.');

        $this->assertSame(0, WithdrawalRequest::query()->count());
        $this->assertSame($entries, WalletLedgerEntry::query()->count());
        $this->assertSame(100_000, $wallet->fresh()->balance_units);
    }

    public function test_a_matching_fee_preview_is_accepted_and_replays(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $body = ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'fee-preview-000000002', 'expected_service_fee_basis_points' => 500, 'expected_handling_charge' => '0.00'];

        $id = $this->actingAs($host)->postJson('/api/v1/host/withdrawals', $body)->assertCreated()->assertJsonPath('data.net_amount', '475.00')->json('data.id');
        // A replay returns the original request, even after the rate changed.
        config(['earnings.withdrawal_service_fee.basis_points' => 600]);
        $this->postJson('/api/v1/host/withdrawals', $body)->assertCreated()->assertJsonPath('data.id', $id)->assertJsonPath('data.net_amount', '475.00');
        $this->assertSame(1, WithdrawalRequest::query()->count());
    }

    public function test_no_fee_when_switched_off(): void
    {
        config(['earnings.withdrawal_service_fee.enabled' => false]);
        [$host, , $payout] = $this->hostWithFunds(100_000);

        $row = $this->withdraw($host, $payout, 'fee-disabled-000001');

        $this->assertSame([0, 0, 0, 50_000], [$row->service_fee_bps, $row->service_fee_minor, $row->handling_charge_minor, $row->net_payable_minor]);
        $this->actingAs($host)->getJson('/api/v1/host/withdrawals')->assertOk()
            ->assertJsonPath('data.data.0.fee_applied', false)
            ->assertJsonPath('data.data.0.net_amount', '500.00');
    }

    public function test_no_fee_for_a_host_who_only_accepted_terms_from_before_the_fee(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        DB::table('user_agreement_acceptances')->where('user_id', $host->id)->update(['version' => '2000-01-01']);

        $row = app(HostWithdrawalService::class)->create($host, '500.00', $payout->id, 'fee-old-terms-000001');

        $this->assertSame([0, 0, 50_000], [$row->service_fee_bps, $row->service_fee_minor, $row->net_payable_minor]);
    }

    /** @return array<string, array{string|null}> */
    public static function unusableTermsVersions(): array
    {
        return ['unset' => [null], 'empty' => [''], 'not a date' => ['latest'], 'impossible date' => ['2026-02-30']];
    }

    #[DataProvider('unusableTermsVersions')]
    public function test_no_fee_without_a_valid_fee_terms_version(?string $version): void
    {
        config(['earnings.withdrawal_service_fee.terms_version' => $version]);
        [$host, , $payout] = $this->hostWithFunds(100_000);

        $row = app(HostWithdrawalService::class)->create($host, '500.00', $payout->id, 'fee-no-version-000001');

        $this->assertSame([0, 0, 50_000], [$row->service_fee_bps, $row->service_fee_minor, $row->net_payable_minor]);
    }

    public function test_a_later_terms_bump_does_not_lift_the_fee_from_a_host_who_accepted_it(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        config(['legal.host_terms.version' => '2999-01-01']);

        $this->assertSame(['bps' => 500, 'handling' => 0], app(WithdrawalFee::class)->ratesFor($host));
    }

    public function test_a_later_config_change_leaves_the_snapshot_and_replays_unchanged(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $row = $this->withdraw($host, $payout, 'fee-frozen-00000001');
        config(['earnings.withdrawal_service_fee.basis_points' => 2000]);

        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'host-withdrawal:fee-frozen-00000001'])
            ->assertSuccessful()->assertJsonPath('data.net_amount', '475.00');
        $this->assertSame(47_500, $row->fresh()->net_payable_minor);
        $this->assertSame(1, WithdrawalRequest::query()->count());
    }

    public function test_the_snapshot_cannot_be_rewritten(): void
    {
        [$host, , $payout] = $this->hostWithFunds(100_000);
        $row = $this->withdraw($host, $payout, 'fee-guard-000000001');

        foreach (['service_fee_bps', 'service_fee_minor', 'handling_charge_minor', 'net_payable_minor'] as $column) {
            try {
                $row->fresh()->forceFill([$column => 1])->save();
                $this->fail($column.' was rewritten');
            } catch (LogicException) {
                $this->assertNotSame(1, $row->fresh()->{$column});
            }
        }
    }

    public function test_a_charge_that_leaves_nothing_to_pay_is_refused_without_touching_the_wallet(): void
    {
        config(['earnings.withdrawal_service_fee.handling_charge_minor' => 60_000]);
        [$host, $wallet, $payout] = $this->hostWithFunds(100_000);

        try {
            app(HostWithdrawalService::class)->create($host, '500.00', $payout->id, 'fee-no-net-000000001');
            $this->fail('A withdrawal with no net amount was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }
        $this->assertSame(100_000, $wallet->fresh()->balance_units);
        $this->assertSame(0, WithdrawalRequest::query()->count());
    }

    public function test_rejected_cancelled_and_failed_requests_return_the_gross_amount_exactly_once(): void
    {
        [$host, $wallet, $payout] = $this->hostWithFunds(100_000);

        $cancelled = $this->withdraw($host, $payout, 'fee-release-0000001');
        app(HostWithdrawalService::class)->cancel($host, $cancelled->id);
        app(HostWithdrawalService::class)->cancel($host, $cancelled->id);
        $this->assertSame(100_000, $wallet->fresh()->balance_units);

        // Both are requested before the admin signs in (signing the host in again would replace the admin session).
        $rejected = $this->withdraw($host, $payout, 'fee-release-0000002');
        $failed = $this->withdraw($host, $payout, 'fee-release-0000003');
        $this->assertSame(0, $wallet->fresh()->balance_units);
        $this->loginAs('finance-manager');

        $this->patch('/admin/withdrawals/'.$rejected->id.'/status', ['status' => 'rejected', 'reason' => 'Rejected.'])->assertSessionHasNoErrors();
        $this->assertSame(50_000, $wallet->fresh()->balance_units);

        $this->patch('/admin/withdrawals/'.$failed->id.'/status', ['status' => 'approved', 'reason' => 'Approved.'])->assertSessionHasNoErrors();
        $this->patch('/admin/withdrawals/'.$failed->id.'/settlement', ['status' => 'failed', 'reason' => 'Bounced.'])->assertSessionHasNoErrors();
        $this->patch('/admin/withdrawals/'.$failed->id.'/settlement', ['status' => 'failed', 'reason' => 'Bounced.'])->assertSessionHasErrors('status');
        $this->assertSame(100_000, $wallet->fresh()->balance_units);

        $releases = WalletLedgerEntry::query()->where('reference_type', 'withdrawal_release')->pluck('units')->map(static fn ($units): int => (int) $units)->all();
        $this->assertSame([50_000, 50_000, 50_000], $releases);
    }

    public function test_paying_posts_no_further_ledger_entry_and_tells_the_host_the_net_amount(): void
    {
        [$host, $wallet, $payout] = $this->hostWithFunds(100_000);
        $row = $this->withdraw($host, $payout, 'fee-paid-0000000001');
        $this->loginAs('finance-manager');
        $this->patch('/admin/withdrawals/'.$row->id.'/status', ['status' => 'approved', 'reason' => 'Approved.'])->assertSessionHasNoErrors();
        $entries = WalletLedgerEntry::query()->count();

        $this->patch('/admin/withdrawals/'.$row->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($row)->id, 'settlement_reference' => 'UTRFEE00001', 'reason' => 'Transferred.'])
            ->assertSessionHasNoErrors();

        $this->assertSame('completed', $row->fresh()->status);
        $this->assertSame($entries, WalletLedgerEntry::query()->count());
        $this->assertSame(50_000, $wallet->fresh()->balance_units);
        $messages = UserNotification::query()->where('user_id', $host->id)->pluck('message')->implode('|');
        $this->assertStringContainsString('INR 475.00 has been paid out', $messages);
        $this->actingAs($host)->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.total_withdrawn', '500.00')
            ->assertJsonPath('data.total_paid_out', '475.00');
    }

    public function test_rows_from_before_the_fee_show_no_fee_and_a_net_equal_to_the_gross(): void
    {
        [$host] = $this->hostWithFunds(100_000);
        DB::table('withdrawal_requests')->insert([
            'request_reference' => (string) Str::uuid(), 'user_id' => $host->id, 'amount_minor' => 40_000, 'currency' => 'INR',
            'status' => 'completed', 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($host)->getJson('/api/v1/host/withdrawals')->assertOk()
            ->assertJsonPath('data.data.0.service_fee_amount', '0.00')
            ->assertJsonPath('data.data.0.net_amount', '400.00')
            ->assertJsonPath('data.data.0.fee_applied', false);
        $this->getJson('/api/v1/host/earnings/overview')->assertOk()->assertJsonPath('data.total_paid_out', '400.00');
        $this->assertNull(WithdrawalRequest::query()->sole()->net_payable_minor);
    }

    /** @return array{0: User, 1: WalletAccount, 2: HostPayoutAccount} */
    private function hostWithFunds(int $paise): array
    {
        $host = User::factory()->acceptedHostTerms()->create();
        $host->forceFill(['is_paid_host' => true, 'is_verified' => true, 'status' => 'active'])->save();
        $host->profile()->create(['account_type' => 'girl']);
        $wallet = WalletAccount::query()->findOrFail(DB::table('wallet_accounts')->insertGetId([
            'user_id' => $host->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE',
            'balance_units' => $paise, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]));
        $payout = HostPayoutAccount::query()->forceCreate([
            'user_id' => $host->id, 'account_holder_name' => 'Verified Host', 'bank_name' => 'Example Bank',
            'account_number' => '123456789012', 'account_number_last4' => '9012', 'ifsc_code' => 'ABCD0123456',
            'verification_status' => 'verified', 'verified_at' => now(),
        ]);

        return [$host->fresh(), $wallet, $payout];
    }

    private function withdraw(User $host, HostPayoutAccount $payout, string $key): WithdrawalRequest
    {
        $id = $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'host-withdrawal:'.$key])
            ->assertCreated()->json('data.id');

        return WithdrawalRequest::query()->findOrFail($id);
    }
}
