<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\Wallet\EarningsMaturationService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Concerns\WithdrawalProofFixtures;
use Tests\Support\PayoutAccountFixture;
use Tests\TestCase;

/** The suggested payout date (request + admin days) is informational: shown to admins, never gating a decision. */
final class AdminWithdrawalSuggestedPayoutTest extends TestCase
{
    use RefreshDatabase;
    use WithdrawalProofFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(CoinRevenueSettingsSeeder::class);
        config(['earnings.hold_days' => 7]);
        $admin = AdminUser::query()->create(['name' => 'Finance Manager', 'email' => 'suggested@example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'finance-manager')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);
    }

    public function test_index_and_show_expose_the_suggested_payout_date_and_days(): void
    {
        $withdrawal = $this->withdrawal();
        $expected = $withdrawal->requested_at->copy()->addDays(7)->toISOString();

        $this->get('/admin/withdrawals')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Withdrawals/Index')
            ->where('payoutTargetDays', 7)
            ->where('withdrawals.data.0.suggestedPayoutAt', $expected));
        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Withdrawals/Show')
            ->where('withdrawal.payoutTargetDays', 7)
            ->where('withdrawal.suggestedPayoutAt', $expected)
            ->where('withdrawal.hostEarningsHeldAt', null)
            ->where('withdrawal.hostEarningsHoldReason', null));
    }

    public function test_show_warns_when_the_hosts_earnings_are_on_hold(): void
    {
        $withdrawal = $this->withdrawal();
        $heldAt = now()->subHour()->startOfSecond();
        User::query()->whereKey($withdrawal->user_id)->update(['earnings_held_at' => $heldAt, 'earnings_hold_reason' => 'Chargeback on a coin purchase']);

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Withdrawals/Show')
            ->where('withdrawal.hostEarningsHeldAt', $heldAt->toISOString())
            ->where('withdrawal.hostEarningsHoldReason', 'Chargeback on a coin purchase'));
    }

    public function test_an_existing_request_keeps_its_snapshot_when_the_setting_changes_and_a_new_one_uses_the_new_setting(): void
    {
        $snapshot = now()->addDays(7)->startOfSecond();
        $existing = $this->withdrawal($snapshot);
        $legacy = $this->withdrawal();
        $this->setDays(2);

        $this->get('/admin/withdrawals/'.$existing->id)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('withdrawal.payoutTargetDays', 2)
            ->where('withdrawal.suggestedPayoutAt', $snapshot->toISOString()));
        $this->get('/admin/withdrawals')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('payoutTargetDays', 2)
            ->where('withdrawals.data', fn ($rows) => collect($rows)->firstWhere('id', $existing->id)['suggestedPayoutAt'] === $snapshot->toISOString()));

        // A legacy row without a snapshot falls back to the live setting.
        $this->get('/admin/withdrawals/'.$legacy->id)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('withdrawal.suggestedPayoutAt', $legacy->requested_at->copy()->addDays(2)->toISOString()));

        // A request created now snapshots the new setting.
        $created = $this->newRequestThroughTheApi();
        $this->assertEquals($created->requested_at->copy()->addDays(2), $created->suggested_payout_at);
        $this->setDays(5);
        $this->get('/admin/withdrawals/'.$created->id)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('withdrawal.suggestedPayoutAt', $created->requested_at->copy()->addDays(2)->toISOString()));
    }

    public function test_the_host_api_keeps_the_snapshot_and_falls_back_for_a_legacy_row(): void
    {
        $created = $this->newRequestThroughTheApi();
        $legacy = $this->withdrawal();
        DB::table('withdrawal_requests')->where('id', $legacy->id)->update(['user_id' => $created->user_id]);
        $this->setDays(30);

        $host = User::query()->findOrFail($created->user_id);
        $rows = collect($this->actingAs($host)->getJson('/api/v1/host/withdrawals')->assertOk()->json('data.data'))->keyBy('id');
        $this->assertSame($created->requested_at->copy()->addDays(7)->toIso8601String(), $rows[$created->id]['suggested_payout_at']);
        $this->assertSame($legacy->requested_at->copy()->addDays(30)->toIso8601String(), $rows[$legacy->id]['suggested_payout_at']);
    }

    public function test_approve_and_reject_work_long_before_the_suggested_date(): void
    {
        $approve = $this->withdrawal();
        $reject = $this->withdrawal();

        $this->patch('/admin/withdrawals/'.$approve->id.'/status', ['status' => 'approved', 'reason' => 'Checked well before the suggested payout date.'])->assertRedirect();
        $this->patch('/admin/withdrawals/'.$reject->id.'/status', ['status' => 'rejected', 'reason' => 'Rejected well before the suggested payout date.'])->assertRedirect();

        $this->assertSame('approved', $approve->fresh()->status);
        $this->assertSame('rejected', $reject->fresh()->status);
    }

    public function test_a_request_past_the_suggested_date_is_not_expired_and_can_still_be_approved(): void
    {
        $withdrawal = $this->withdrawal();
        $withdrawal->forceFill(['requested_at' => now()->subDays(30)])->save();

        $this->get('/admin/withdrawals/'.$withdrawal->id)->assertOk();
        $this->assertSame('pending', $withdrawal->fresh()->status);
        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/status', ['status' => 'approved', 'reason' => 'Approved after the suggested payout date.'])->assertRedirect();
        $this->assertSame('approved', $withdrawal->fresh()->status);
    }

    public function test_an_approved_request_can_be_settled_long_after_the_suggested_date(): void
    {
        $withdrawal = $this->withdrawal();
        DB::table('withdrawal_requests')->where('id', $withdrawal->id)->update(['status' => 'approved', 'reviewed_at' => now()->subDays(44), 'requested_at' => now()->subDays(45)]);

        $this->patch('/admin/withdrawals/'.$withdrawal->id.'/settlement', ['status' => 'completed', 'payment_proof_id' => $this->paymentProof($withdrawal)->id, 'settlement_reference' => 'UTRLATE0001', 'reason' => 'Transferred through the bank portal.'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('completed', $withdrawal->fresh()->status);
    }

    private function setDays(int $days): void
    {
        DB::table('coin_revenue_setting_revisions')->insert([
            'setting_key' => EarningsMaturationService::SETTING_DAYS, 'category' => 'host_commission', 'setting_value' => (string) $days,
            'data_type' => 'integer', 'effective_from' => now()->subSecond(), 'is_active' => true, 'updated_by_admin_id' => null, 'change_reason' => 'Test days.', 'created_at' => now(),
        ]);
    }

    private function newRequestThroughTheApi(): WithdrawalRequest
    {
        $host = User::factory()->acceptedHostTerms()->create();
        $host->forceFill(['is_paid_host' => true, 'is_verified' => true, 'status' => 'active'])->save();
        $host->profile()->create(['account_type' => 'girl']);
        DB::table('wallet_accounts')->insert(['user_id' => $host->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE', 'balance_units' => 100_000, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $payout = HostPayoutAccount::query()->forceCreate([
            'user_id' => $host->id, 'account_holder_name' => 'Verified Host', 'bank_name' => 'Example Bank',
            'account_number' => '123456789012', 'account_number_last4' => '9012', 'ifsc_code' => 'ABCD0123456',
            'verification_status' => 'verified', 'verified_at' => now(),
        ]);
        $this->actingAs($host->fresh(), 'web')->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $payout->id, 'idempotency_key' => 'snapshot-key-0000001'])->assertCreated();

        return WithdrawalRequest::query()->where('user_id', $host->id)->firstOrFail();
    }

    private function withdrawal(?\DateTimeInterface $snapshot = null): WithdrawalRequest
    {
        $id = DB::table('withdrawal_requests')->insertGetId([
            'request_reference' => (string) Str::uuid(), 'user_id' => $hostId = User::factory()->create()->id, 'payout_account_id' => PayoutAccountFixture::verifiedFor($hostId), 'amount_minor' => 50_000,
            'currency' => 'INR', 'status' => 'pending', 'requested_at' => now(), 'suggested_payout_at' => $snapshot, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return WithdrawalRequest::query()->findOrFail($id);
    }
}
