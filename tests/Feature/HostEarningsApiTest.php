<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalRequest;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class HostEarningsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoinRevenueSettingsSeeder::class);
    }

    public function test_host_can_only_read_own_wallet_and_new_hosts_report_real_zero_earnings(): void
    {
        $host = $this->makeHost();
        $otherHost = $this->makeHost();
        $wallet = $this->makeEarningsWallet($host, 125_075);
        $this->makeEarningsWallet($otherHost, 999_999);

        $overview = $this->actingAs($host)->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.available_balance', '1250.75')
            ->assertJsonPath('data.lifetime_earnings', '0.00')
            ->assertJsonPath('data.pending_earnings', '0.00')
            ->assertJsonPath('data.coin_display', null)
            ->assertJsonPath('data.earnings_data_available', true);
        $this->assertStringContainsString('no-store', (string) $overview->headers->get('Cache-Control'));
        $this->getJson('/api/v1/host/earnings/statistics')->assertOk()
            ->assertJsonPath('data.today.status', 'available')
            ->assertJsonPath('data.today.amount', '0.00')
            ->assertJsonPath('data.today.growth_percentage', null);
        $this->getJson('/api/v1/host/earnings/chart?period=7d')->assertOk()
            ->assertJsonCount(7, 'data.points')
            ->assertJsonPath('data.points.0.earnings_amount', '0.00')
            ->assertJsonPath('data.total_earnings', '0.00');

        $customer = User::factory()->create();
        $customer->profile()->create(['account_type' => 'boy']);
        $this->actingAs($customer)->getJson('/api/v1/host/earnings/overview')->assertForbidden();

        $this->actingAs($otherHost)->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.available_balance', '9999.99');
        $this->assertSame($host->id, $wallet->user_id);
    }

    public function test_chart_periods_include_each_local_date_and_query_period_is_validated(): void
    {
        $host = $this->makeHost();
        $this->actingAs($host)->getJson('/api/v1/host/earnings/chart?period=30d')->assertOk()->assertJsonCount(30, 'data.points');
        $this->getJson('/api/v1/host/earnings/chart?period=month')->assertOk()
            ->assertJsonCount(now('Asia/Kolkata')->day, 'data.points')
            ->assertJsonPath('data.points.0.date', now('Asia/Kolkata')->startOfMonth()->toDateString())
            ->assertJsonPath('data.points.'.(now('Asia/Kolkata')->day - 1).'.date', now('Asia/Kolkata')->toDateString());
        $this->getJson('/api/v1/host/earnings/chart?period=year')->assertUnprocessable()->assertJsonValidationErrors('period');
    }

    public function test_growth_compares_with_the_previous_period_up_to_the_same_time(): void
    {
        // Saturday 12 Dec 2026, 05:41 in Asia/Kolkata (00:11 UTC): today has only just started.
        $this->travelTo(Carbon::parse('2026-12-12 00:11:00', 'UTC'));
        $host = $this->makeHost();
        $wallet = $this->makeEarningsWallet($host, 0);

        $entries = [
            ['2026-12-11 22:00:00', 150],  // 03:30 IST today
            ['2026-12-10 21:30:00', 100],  // 03:00 IST yesterday: before the same time
            ['2026-12-11 10:00:00', 900],  // 15:30 IST yesterday: after the same time
        ];
        foreach ($entries as $index => [$at, $units]) {
            DB::table('wallet_ledger_entries')->insert([
                'wallet_account_id' => $wallet->id, 'direction' => 'credit', 'units' => $units, 'balance_after' => 0,
                'idempotency_key' => "growth-test-{$index}", 'reference_type' => 'call_minute_earning', 'reference_id' => '7',
                'reason' => 'Test entry', 'created_at' => $at,
            ]);
        }

        $this->actingAs($host)->getJson('/api/v1/host/earnings/statistics')->assertOk()
            ->assertJsonPath('data.today.amount', '1.50')
            ->assertJsonPath('data.today.previous_period_amount', '1.00')
            ->assertJsonPath('data.today.growth_percentage', 50);

        // Nothing earned yet today: compared with yesterday up to 05:41, not all of yesterday.
        DB::table('wallet_ledger_entries')->where('idempotency_key', 'growth-test-0')->delete();
        $this->getJson('/api/v1/host/earnings/statistics')->assertOk()
            ->assertJsonPath('data.today.amount', '0.00')
            ->assertJsonPath('data.today.previous_period_amount', '1.00')
            ->assertJsonPath('data.today.growth_percentage', -100);
        DB::table('wallet_ledger_entries')->where('idempotency_key', 'growth-test-1')->delete();
        $this->getJson('/api/v1/host/earnings/statistics')->assertOk()
            ->assertJsonPath('data.today.previous_period_amount', '0.00')
            ->assertJsonPath('data.today.growth_percentage', null);
    }

    public function test_statistics_chart_and_transactions_aggregate_ledger_earnings_in_india_time(): void
    {
        // Thursday 19 Nov 2026, 12:00 in Asia/Kolkata (06:30 UTC).
        $this->travelTo(Carbon::parse('2026-11-19 06:30:00', 'UTC'));
        $host = $this->makeHost();
        $wallet = $this->makeEarningsWallet($host, 0);
        $other = $this->makeEarningsWallet($this->makeHost(), 0);

        $entries = [
            ['2026-11-19 05:00:00', 'credit', 240, 'call_minute_earning', '7'],
            ['2026-11-18 19:00:00', 'credit', 100, 'chat_extension_earning', '3'], // 00:30 IST on the 19th
            ['2026-11-18 17:00:00', 'credit', 200, 'call_minute_earning', '7'],     // 22:30 IST on the 18th
            ['2026-11-16 04:00:00', 'credit', 300, 'call_minute_earning', '7'],     // Monday of this week
            ['2026-11-10 04:00:00', 'credit', 400, 'call_minute_earning', '7'],     // last week
            ['2026-10-20 04:00:00', 'credit', 1_000, 'call_minute_earning', '7'],   // last month
            ['2026-11-19 05:30:00', 'credit', 5_000, 'admin_adjustment', 'audit'],  // not an interaction earning
            ['2026-11-19 05:40:00', 'debit', 100, 'withdrawal_reservation', '1'],   // not an interaction earning
        ];
        foreach ($entries as $index => [$at, $direction, $units, $reference, $referenceId]) {
            DB::table('wallet_ledger_entries')->insert([
                'wallet_account_id' => $wallet->id, 'direction' => $direction, 'units' => $units, 'balance_after' => 0,
                'idempotency_key' => "ledger-test-{$index}", 'reference_type' => $reference, 'reference_id' => $referenceId,
                'reason' => 'Test entry', 'created_at' => $at,
            ]);
        }
        DB::table('wallet_ledger_entries')->insert([
            'wallet_account_id' => $other->id, 'direction' => 'credit', 'units' => 99_999, 'balance_after' => 0,
            'idempotency_key' => 'ledger-test-other', 'reference_type' => 'call_minute_earning', 'reference_id' => '9',
            'reason' => 'Another host', 'created_at' => '2026-11-19 05:00:00',
        ]);

        $this->actingAs($host)->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.lifetime_earnings', '22.40');

        $this->getJson('/api/v1/host/earnings/statistics')->assertOk()
            ->assertJsonPath('data.basis', 'finalized host interaction earnings')
            ->assertJsonPath('data.today.amount', '3.40')
            // Like-for-like: yesterday until 12:00 IST had no earnings (the 22:30 one is later).
            ->assertJsonPath('data.today.previous_period_amount', '0.00')
            ->assertJsonPath('data.today.growth_percentage', null)
            ->assertJsonPath('data.this_week.amount', '8.40')
            ->assertJsonPath('data.this_week.previous_period_amount', '4.00')
            ->assertJsonPath('data.this_week.growth_percentage', 110)
            ->assertJsonPath('data.this_month.amount', '12.40')
            // October until the 19th, 12:00 IST: the 20 October earning is later.
            ->assertJsonPath('data.this_month.previous_period_amount', '0.00')
            ->assertJsonPath('data.this_month.growth_percentage', null);

        $week = $this->getJson('/api/v1/host/earnings/chart?period=7d')->assertOk()
            ->assertJsonPath('data.total_earnings', '8.40')->assertJsonCount(7, 'data.points');
        $byDate = collect($week->json('data.points'))->pluck('earnings_amount', 'date');
        $this->assertSame('3.40', $byDate['2026-11-19']);
        $this->assertSame('2.00', $byDate['2026-11-18']);
        $this->assertSame('3.00', $byDate['2026-11-16']);
        $this->assertSame('0.00', $byDate['2026-11-17']);
        $this->assertSame('0.00', $byDate['2026-11-13']);
        $this->getJson('/api/v1/host/earnings/chart?period=month')->assertOk()
            ->assertJsonPath('data.total_earnings', '12.40')->assertJsonCount(19, 'data.points');
        $this->getJson('/api/v1/host/earnings/chart?period=30d')->assertOk()
            ->assertJsonPath('data.total_earnings', '12.40'); // 20 Oct falls outside the 30-day window

        $all = $this->getJson('/api/v1/host/earnings/transactions?per_page=3')->assertOk()
            ->assertJsonPath('data.total', 7)->assertJsonCount(3, 'data.data');
        $this->assertSame('adjustment', $all->json('data.data.0.type'));
        $this->assertSame(5_000, $all->json('data.data.0.finalized_amount'));
        $this->assertSame('call', $all->json('data.data.1.type'), 'Call entries whose session is unknown still list as calls.');
        $this->assertSame(240, $all->json('data.data.1.host_earnings'));
        $this->assertSame('call:7', $all->json('data.data.1.interaction_reference'));
        $this->assertSame('chat', $all->json('data.data.2.type'));
        $this->assertSame('chat-extension:3', $all->json('data.data.2.interaction_reference'));
        $this->assertSame(100, $all->json('data.data.2.host_earnings'));

        $this->getJson('/api/v1/host/earnings/transactions?type=chat')->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/api/v1/host/earnings/transactions?type=call')->assertOk()->assertJsonPath('data.total', 5);
        $this->getJson('/api/v1/host/earnings/transactions?type=adjustment')->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/api/v1/host/earnings/transactions?type=bogus')->assertUnprocessable();
        $this->getJson('/api/v1/host/earnings/transactions?type=call&date_from=2026-11-19&date_to=2026-11-19')->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.host_earnings', 240);
    }

    public function test_host_endpoints_require_authentication(): void
    {
        $unauthorized = $this->getJson('/api/v1/host/earnings/overview')->assertUnauthorized()
            ->assertHeader('Pragma', 'no-cache');
        $this->assertStringContainsString('no-store', (string) $unauthorized->headers->get('Cache-Control'));
        $this->postJson('/api/v1/host/withdrawals', [])->assertUnauthorized();
        $host = $this->makeHost();
        $validation = $this->actingAs($host)->getJson('/api/v1/host/earnings/chart?period=invalid')->assertUnprocessable();
        $this->assertStringContainsString('no-store', (string) $validation->headers->get('Cache-Control'));
    }

    public function test_payout_account_is_encrypted_masked_and_unverified_until_manual_review(): void
    {
        $host = $this->makeHost(verified: true);
        $response = $this->actingAs($host)->postJson('/api/v1/host/payout-account', [
            'account_holder_name' => 'Host Account Holder',
            'bank_name' => 'Example Bank',
            'account_number' => '123456789012',
            'ifsc_code' => 'ABCD0123456',
        ])->assertCreated()->assertJsonPath('data.payout_account.masked_account_number', '••••9012')
            ->assertJsonPath('data.payout_account.verification_status', 'pending')
            ->assertJsonMissing(['account_number' => '123456789012']);

        $account = HostPayoutAccount::query()->firstOrFail();
        $stored = DB::table('host_payout_accounts')->where('id', $account->id)->first();
        $this->assertNotSame('123456789012', $stored->account_number);
        $this->assertDatabaseHas('host_payout_account_audits', ['user_id' => $host->id, 'action' => 'created']);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $this->getJson('/api/v1/host/withdrawals/eligibility')->assertOk()
            ->assertJsonPath('data.is_eligible', false)
            ->assertJsonPath('data.checks.3.passed', false);

        $account->forceFill(['verification_status' => 'verified', 'verified_at' => now()])->save();
        $this->postJson('/api/v1/host/payout-account', [
            'account_holder_name' => 'Host Account Holder',
            'bank_name' => 'Example Bank',
            'account_number' => '123456789012',
            'ifsc_code' => 'ABCD0123456',
        ])->assertCreated()->assertJsonPath('data.payout_account.verification_status', 'verified');
        $this->postJson('/api/v1/host/payout-account', [
            'account_holder_name' => 'Host Account Holder',
            'bank_name' => 'Changed Bank',
            'account_number' => '123456789012',
            'ifsc_code' => 'ABCD0123456',
        ])->assertCreated()->assertJsonPath('data.payout_account.verification_status', 'pending');
    }

    public function test_withdrawal_reserves_atomically_is_idempotent_and_rejection_releases_once(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $host = $this->makeHost(verified: true);
        $wallet = $this->makeEarningsWallet($host, 100_000);
        $payout = $this->makeVerifiedPayoutAccount($host);
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', $this->withdrawalPayload($payout, 'host-withdrawal:unique-key-0001'))
            ->assertCreated()->assertJsonPath('data.amount', '500.00')->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.payout_method.masked_account_number', '••••9012');

        $withdrawal = WithdrawalRequest::query()->firstOrFail();
        $this->assertSame(50_000, $wallet->fresh()->balance_units);
        $this->assertDatabaseHas('wallet_ledger_entries', ['reference_type' => 'withdrawal_reservation', 'units' => 50_000]);

        $this->postJson('/api/v1/host/payout-account', [
            'account_holder_name' => 'Verified Host', 'bank_name' => 'Changed Bank',
            'account_number' => '555555555555', 'ifsc_code' => 'WXYZ0123456',
        ])->assertCreated();
        $this->getJson('/api/v1/host/withdrawals')->assertOk()
            ->assertJsonPath('data.data.0.payout_method.bank_name', 'Example Bank')
            ->assertJsonPath('data.data.0.payout_method.masked_account_number', '••••9012');

        $this->postJson('/api/v1/host/withdrawals', $this->withdrawalPayload($payout, 'host-withdrawal:unique-key-0001'))
            ->assertCreated()->assertJsonPath('data.id', $withdrawal->id);
        $this->assertSame(50_000, $wallet->fresh()->balance_units);
        $this->postJson('/api/v1/host/withdrawals', [
            ...$this->withdrawalPayload($payout, 'host-withdrawal:unique-key-0001'), 'amount' => '550.00',
        ])->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');

        $this->loginFinanceManager();
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', [
            'status' => 'rejected',
            'reason' => 'Manual payout eligibility review failed.',
        ])->assertRedirect();
        $this->assertSame('rejected', $withdrawal->fresh()->status);
        $this->assertSame(100_000, $wallet->fresh()->balance_units);
        $this->assertDatabaseCount('wallet_ledger_entries', 2);
        $this->assertDatabaseHas('wallet_ledger_entries', ['reference_type' => 'withdrawal_release', 'units' => 50_000]);

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', [
            'status' => 'rejected',
            'reason' => 'Duplicate status attempt must not re-credit.',
        ])->assertSessionHasErrors('status');
        $this->assertSame(100_000, $wallet->fresh()->balance_units);
    }

    public function test_approval_keeps_reservation_and_does_not_claim_or_initiate_a_payout(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $host = $this->makeHost(verified: true);
        $wallet = $this->makeEarningsWallet($host, 80_000);
        $payout = $this->makeVerifiedPayoutAccount($host);
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', $this->withdrawalPayload($payout, 'host-withdrawal:approved-test-0001'))
            ->assertCreated();
        $withdrawal = WithdrawalRequest::query()->firstOrFail();
        $this->loginFinanceManager();

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', [
            'status' => 'approved',
            'reason' => 'Manual review approved; transfer remains a separate operation.',
        ])->assertRedirect();
        $this->assertSame('approved', $withdrawal->fresh()->status);
        $this->assertSame(30_000, $wallet->fresh()->balance_units);
        $this->assertNull($withdrawal->fresh()->completed_at);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'withdrawal_reservation')->count());
    }

    public function test_missing_payout_verification_and_insufficient_balance_prevent_withdrawal(): void
    {
        $host = $this->makeHost(verified: true);
        $this->makeEarningsWallet($host, 100_000);
        $payout = $this->makeVerifiedPayoutAccount($host);
        $host->hostPayoutAccount->forceFill(['verification_status' => 'pending', 'verified_at' => null])->save();
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', $this->withdrawalPayload($payout, 'host-withdrawal:pending-key-0001'))
            ->assertUnprocessable()->assertJsonValidationErrors('withdrawal');

        $host->hostPayoutAccount->forceFill(['verification_status' => 'verified', 'verified_at' => now()])->save();
        DB::table('wallet_accounts')->where('user_id', $host->id)->update(['balance_units' => 60_000]);
        $this->postJson('/api/v1/host/withdrawals', [
            ...$this->withdrawalPayload($payout, 'host-withdrawal:insufficient-001'), 'amount' => '700.00',
        ])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->assertSame(0, WithdrawalRequest::query()->count());
    }

    public function test_withdrawal_history_and_adjustment_history_are_scoped_and_paginated(): void
    {
        $host = $this->makeHost(verified: true);
        $wallet = $this->makeEarningsWallet($host, 20_000);
        WalletLedgerEntry::query()->create([
            'wallet_account_id' => $wallet->id, 'direction' => 'credit', 'units' => 20_000,
            'balance_after' => 20_000, 'idempotency_key' => 'test-adjustment-host-'.$host->id,
            'reference_type' => 'admin_adjustment', 'reference_id' => 'audit-only', 'reason' => 'Test audit adjustment',
        ]);

        $this->actingAs($host)->getJson('/api/v1/host/earnings/transactions?type=adjustment&per_page=1')->assertOk()
            ->assertJsonPath('data.data.0.type', 'adjustment')->assertJsonPath('data.data.0.finalized_amount', 20_000);
        $otherHost = $this->makeHost(verified: true);
        $otherWallet = $this->makeEarningsWallet($otherHost, 30_000);
        WalletLedgerEntry::query()->create([
            'wallet_account_id' => $otherWallet->id, 'direction' => 'credit', 'units' => 30_000,
            'balance_after' => 30_000, 'idempotency_key' => 'test-adjustment-host-'.$otherHost->id,
            'reference_type' => 'admin_adjustment', 'reference_id' => 'other-host', 'reason' => 'Other host adjustment',
        ]);
        $this->getJson('/api/v1/host/earnings/transactions?type=adjustment')->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.finalized_amount', 20_000);
        $this->getJson('/api/v1/host/withdrawals?per_page=3')->assertOk()->assertJsonPath('data.per_page', 3);
        DB::table('withdrawal_requests')->insert([
            'request_reference' => (string) Str::uuid(), 'user_id' => $otherHost->id,
            'amount_minor' => 2_000, 'currency' => 'INR', 'status' => 'pending',
            'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->getJson('/api/v1/host/withdrawals')->assertJsonCount(0, 'data.data');
        $this->getJson('/api/v1/host/earnings/transactions?date_from=2026-11-16&date_to=2026-11-01')
            ->assertUnprocessable()->assertJsonValidationErrors('date_to');
    }

    public function test_legacy_pending_withdrawals_without_ledger_reservation_reduce_new_available_balance(): void
    {
        $host = $this->makeHost(verified: true);
        $this->makeEarningsWallet($host, 100_000);
        $payout = $this->makeVerifiedPayoutAccount($host);
        foreach ([['pending', 40_000], ['approved', 25_000], ['processing', 10_000]] as [$status, $amount]) {
            DB::table('withdrawal_requests')->insert([
                'request_reference' => (string) Str::uuid(),
                'user_id' => $host->id,
                'amount_minor' => $amount,
                'currency' => 'INR',
                'status' => $status,
                'requested_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->actingAs($host)->getJson('/api/v1/host/withdrawals/eligibility')->assertOk()
            ->assertJsonPath('data.withdrawable_balance', '250.00')
            ->assertJsonPath('data.is_eligible', false);
        $this->postJson('/api/v1/host/withdrawals', $this->withdrawalPayload($payout, 'host-withdrawal:legacy-pending'))
            ->assertUnprocessable()->assertJsonValidationErrors('withdrawal');
    }

    public function test_withdrawals_with_the_same_request_time_list_newest_id_first(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $host = $this->makeHost(verified: true);
        $this->makeEarningsWallet($host, 100_000);
        $payout = $this->makeVerifiedPayoutAccount($host);
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', $this->withdrawalPayload($payout, 'host-withdrawal:unique-key-0001'))->assertCreated();
        $this->postJson('/api/v1/host/withdrawals', $this->withdrawalPayload($payout, 'host-withdrawal:unique-key-0002'))->assertCreated();
        WithdrawalRequest::query()->update(['requested_at' => now()->startOfSecond()]);

        $ids = collect($this->getJson('/api/v1/host/withdrawals')->assertOk()->json('data.data'))->pluck('id')->all();

        $this->assertCount(2, $ids);
        $this->assertSame($ids, collect($ids)->sortDesc()->values()->all());
    }

    private function makeHost(bool $verified = true): User
    {
        $host = User::factory()->acceptedHostTerms()->create();
        $host->forceFill(['is_paid_host' => true, 'is_verified' => $verified])->save();
        $host->profile()->create(['account_type' => 'girl']);

        return $host->fresh();
    }

    private function makeEarningsWallet(User $host, int $balance): WalletAccount
    {
        $id = DB::table('wallet_accounts')->insertGetId([
            'user_id' => $host->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE',
            'balance_units' => $balance, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return WalletAccount::query()->findOrFail($id);
    }

    private function makeVerifiedPayoutAccount(User $host): HostPayoutAccount
    {
        return HostPayoutAccount::query()->forceCreate([
            'user_id' => $host->id, 'account_holder_name' => 'Verified Host', 'bank_name' => 'Example Bank',
            'account_number' => '123456789012', 'account_number_last4' => '9012', 'ifsc_code' => 'ABCD0123456',
            'verification_status' => 'verified', 'verified_at' => now(),
        ]);
    }

    private function withdrawalPayload(HostPayoutAccount $payout, string $key): array
    {
        return ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => $key];
    }

    private function loginFinanceManager(): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Finance Manager', 'email' => 'withdrawal-manager@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'finance-manager')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
