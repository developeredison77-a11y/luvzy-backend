<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\HostPayoutAccount;
use App\Models\ReferralEarningHold;
use App\Models\ReferralReward;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WithdrawalPayoutDetails;
use App\Models\WithdrawalRequest;
use App\Services\Fraud\PayoutAccountFingerprintService;
use App\Services\HostWithdrawalService;
use App\Services\Referrals\ReferralEarningsHoldService;
use App\Services\Referrals\ReferralRewardService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Referrals\Concerns\ReferralHoldFixtures;
use Tests\TestCase;

/** Fix round 3, part A: hold engine lock order, hold caps, refunded minutes, withdrawal position, pending refresh, fingerprints. */
final class ReferralEarningHoldRound3Test extends TestCase
{
    use ReferralHoldFixtures;
    use RefreshDatabase;

    private const NOTE = 'Checked the case; closing it for the test.';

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

    private function openDispute($purchase): void
    {
        $purchase->forceFill(['dispute_status' => 'open', 'dispute_id' => 'disp_r3', 'disputed_at' => now()])->save();
    }

    // A1 -----------------------------------------------------------------------------------------------------------

    public function test_a1_approval_of_an_unreserved_request_counts_its_own_amount_as_outstanding(): void
    {
        $host = $this->host();
        $id = DB::table('withdrawal_requests')->insertGetId([
            'request_reference' => (string) Str::uuid(), 'user_id' => $host->id, 'amount_minor' => 100_000, 'currency' => 'INR',
            'status' => 'pending', 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->makeHold($host, 50_000);
        $request = WithdrawalRequest::query()->findOrFail($id);

        $position = app(HostWithdrawalService::class)->referralHoldPosition($host, $request, false);

        // The request has no reservation entry, so its Rs 1000 is still in the balance and leaves nothing to protect the hold.
        $this->assertSame(50_000, $position['held']);
        $this->assertSame(50_000, $position['blocking']);

        $this->loginAs('finance-manager');
        $this->patch('/admin/withdrawals/'.$id.'/status', ['status' => 'approved', 'reason' => 'Eligibility reviewed against current approved evidence.'])
            ->assertSessionHasErrors('status');
        $this->assertSame('pending', $request->fresh()->status);
    }

    // A2 -----------------------------------------------------------------------------------------------------------

    /** @return list<string> */
    private function captureSql(callable $action): array
    {
        $sql = [];
        DB::listen(static function ($query) use (&$sql): void {
            $sql[] = str_replace('`', '"', $query->sql); // MySQL quotes identifiers with backticks; match one form on every engine
        });
        $action();

        return $sql;
    }

    private function firstIndex(array $sql, callable $match): ?int
    {
        foreach ($sql as $i => $statement) {
            if ($match($statement)) {
                return $i;
            }
        }

        return null;
    }

    public function test_a2_every_engine_path_locks_host_wallets_before_it_writes_a_hold_row(): void
    {
        [$referral, $purchase] = $this->workedExample();
        $this->refundPurchase($purchase, 50000);

        $sql = $this->captureSql(fn () => $this->evaluate($referral));

        $wallets = $this->firstIndex($sql, static fn (string $s): bool => str_contains($s, 'from "wallet_accounts" where "user_id" in') && str_contains($s, 'order by "id"'));
        $write = $this->firstIndex($sql, static fn (string $s): bool => str_starts_with($s, 'insert into "referral_earning_holds"'));
        $this->assertNotNull($wallets);
        $this->assertNotNull($write);
        $this->assertLessThan($write, $wallets);

        // Release from an admin resolve: host wallets first, then the hold rows are locked and updated.
        $reward = $this->reward($referral);
        $this->loginAs('finance-manager');
        $sql = $this->captureSql(fn () => $this->post('/admin/referrals/rewards/'.$reward->id.'/resolve-case', ['note' => self::NOTE])->assertRedirect());
        $wallets = $this->firstIndex($sql, static fn (string $s): bool => str_contains($s, 'from "wallet_accounts" where "user_id" in') && str_contains($s, 'order by "id"'));
        $holdWrite = $this->firstIndex($sql, static fn (string $s): bool => str_starts_with($s, 'update "referral_earning_holds"'));
        $holdRead = $this->firstIndex($sql, static fn (string $s): bool => str_contains($s, 'from "referral_earning_holds"') && str_contains($s, '"status" = ?') && str_contains($s, 'order by "id"'));
        $this->assertNotNull($wallets);
        $this->assertLessThan($holdRead, $wallets);
        $this->assertLessThan($holdWrite, $wallets);
    }

    // A3 / REV-7 ---------------------------------------------------------------------------------------------------

    public function test_a3_the_host_foreign_key_is_gone_the_index_stays_and_the_new_indexes_exist(): void
    {
        $this->assertSame([], array_values(array_filter(
            Schema::getForeignKeys('referral_earning_holds'),
            static fn (array $fk): bool => ($fk['columns'] ?? []) === ['host_user_id'],
        )));
        $this->assertTrue(Schema::hasIndex('referral_earning_holds', ['host_user_id', 'status']));
        $this->assertTrue(Schema::hasIndex('wallet_ledger_entries', ['wallet_account_id', 'id']));
        $this->assertTrue(Schema::hasColumns('withdrawal_payout_details', ['account_fingerprint', 'bank_fingerprint']));
        // The other foreign keys are untouched.
        $this->assertNotSame([], array_filter(Schema::getForeignKeys('referral_earning_holds'), static fn (array $fk): bool => ($fk['columns'] ?? []) === ['referral_reward_id']));
    }

    // A4 is test_06 in ReferralEarningHoldTest (refunded minute outside T).

    // A5 -----------------------------------------------------------------------------------------------------------

    public function test_a5_active_holds_of_one_earning_never_exceed_its_amount_across_rewards(): void
    {
        $referrer = $this->boy('Shared Referrer');
        $friendOne = $this->boy('Friend One');
        $friendTwo = $this->boy('Friend Two');
        $one = $this->referral($referrer, $friendOne);
        $two = $this->referral($referrer, $friendTwo);
        $purchaseOne = $this->paid($friendOne, 50000);
        $purchaseTwo = $this->paid($friendTwo, 50000);
        $this->assertSame('credited', $this->evaluate($one));
        $this->assertSame('credited', $this->evaluate($two));
        $host = $this->girl();
        $this->gift($referrer, $host, 1, 1, 1000); // earning 30000 paise, all of the referrer's coins

        $this->refundPurchase($purchaseOne, 50000);
        $this->evaluate($one);
        $earningId = (int) ReferralEarningHold::query()->sole()->earning_ledger_entry_id;
        $this->assertSame(15_000, (int) ReferralEarningHold::query()->sole()->held_paise);

        // Another review already holds 10000 of the same earning.
        (new ReferralEarningHold)->forceFill([
            'referral_reward_id' => $this->reward($one)->id, 'host_user_id' => $host->id, 'basis' => ReferralEarningHold::BASIS_DISPUTE_PENDING,
            'debit_ledger_entry_id' => ReferralEarningHold::query()->sole()->debit_ledger_entry_id, 'earning_ledger_entry_id' => $earningId,
            'attributed_coins' => 100, 'held_paise' => 10_000, 'status' => ReferralEarningHold::ACTIVE,
        ])->save();

        $this->refundPurchase($purchaseTwo, 50000);
        $this->evaluate($two);

        $earningPaise = (int) DB::table('wallet_ledger_entries')->where('id', $earningId)->value('units');
        $this->assertSame(30_000, $earningPaise);
        $this->assertSame(30_000, (int) ReferralEarningHold::query()->where('earning_ledger_entry_id', $earningId)->where('status', 'active')->sum('held_paise'));
        $this->assertSame(5_000, (int) ReferralEarningHold::query()->where('referral_reward_id', $this->reward($two)->id)->sum('held_paise')); // 15000 wanted, 5000 left
        $this->assertLessThanOrEqual($earningPaise, (int) ReferralEarningHold::query()->where('status', 'active')->sum('held_paise'));
    }

    // A7 -----------------------------------------------------------------------------------------------------------

    public function test_a7a_closing_an_open_dispute_case_needs_the_withdrawal_approval_permission_even_without_holds(): void
    {
        [$referral, $purchase] = $this->rewardedReferrer(0);
        $this->openDispute($purchase);
        $this->assertSame(ReferralRewardService::CASE_OPENED, $this->evaluate($referral));
        $this->assertSame(0, ReferralEarningHold::query()->count());
        $reward = $this->reward($referral);
        $this->loginWithPermissions(['referrals.view', 'referrals.manage']);

        $this->postJson('/admin/referrals/rewards/'.$reward->id.'/resolve-case', ['note' => self::NOTE])
            ->assertStatus(422)->assertJsonValidationErrors('referral');
        $this->assertSame(ReferralReward::CASE_OPEN, $reward->fresh()->case_status);

        // Once the dispute is over the same admin may close the case.
        $purchase->forceFill(['dispute_status' => 'won'])->save();
        $this->postJson('/admin/referrals/rewards/'.$reward->id.'/resolve-case', ['note' => self::NOTE])->assertRedirect();
        $this->assertSame(ReferralReward::CASE_RESOLVED, $reward->fresh()->case_status);
    }

    public function test_a7b_a_withdrawal_re_syncs_pending_dispute_holds_before_it_takes_its_locks(): void
    {
        $host = $this->host();
        [$referral, $purchase] = $this->rewardedReferrer(0);
        $this->openDispute($purchase);
        $this->assertSame(ReferralRewardService::CASE_OPENED, $this->evaluate($referral));
        $this->assertSame(0, ReferralEarningHold::query()->count()); // the balance still covers the reward
        // After the case opened the referrer spends 300 of the 500 reward coins on this host: 9000 paise, all of it reward-funded.
        $this->minute($referral->referrer, $host, 90, 1, 300);

        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '1090.00', 'payout_account_id' => $this->payout->id, 'idempotency_key' => 'r3-refresh-0000001'])
            ->assertStatus(422)->assertJsonValidationErrors('amount');

        $hold = ReferralEarningHold::query()->sole();
        $this->assertSame(ReferralEarningHold::BASIS_DISPUTE_PENDING, $hold->basis);
        $this->assertSame(9_000, (int) $hold->held_paise); // all 300 spent coins are reward coins (own coins first)
        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '1000.00', 'payout_account_id' => $this->payout->id, 'idempotency_key' => 'r3-refresh-0000002'])->assertCreated();
        $this->assertSame(9_000, (int) WalletAccount::query()->where('user_id', $host->id)->where('asset_type', 'earnings')->value('balance_units'));
    }

    public function test_a7b_refreshing_is_a_no_op_without_open_dispute_cases(): void
    {
        $host = $this->host();
        $sql = $this->captureSql(fn () => app(ReferralEarningsHoldService::class)->refreshPendingForHost($host->id));

        $this->assertSame(0, ReferralEarningHold::query()->count());
        $this->assertNull($this->firstIndex($sql, static fn (string $s): bool => str_contains($s, 'for update') || str_starts_with($s, 'insert')));
    }

    // A8 -----------------------------------------------------------------------------------------------------------

    public function test_a8_release_returns_exactly_the_ids_it_released(): void
    {
        $host = $this->host();
        $first = $this->makeHold($host, 10_000);
        $reward = $first->reward;
        $second = $this->makeHold($host, 5_000, $reward);
        $this->makeHold($host, 7_000, $reward, ReferralEarningHold::RELEASED);

        $released = app(ReferralEarningsHoldService::class)->release($reward, null, ReferralEarningHold::REASON_CASE_RESOLVED);

        $this->assertSame([$first->id, $second->id], $released);
        $this->assertSame([], app(ReferralEarningsHoldService::class)->release($reward, null, ReferralEarningHold::REASON_CASE_RESOLVED));
    }

    // A9 -----------------------------------------------------------------------------------------------------------

    public function test_a9_the_withdrawal_snapshot_stores_the_payout_fingerprints(): void
    {
        $host = $this->host();

        $this->actingAs($host)->postJson('/api/v1/host/withdrawals', ['amount' => '500.00', 'payout_account_id' => $this->payout->id, 'idempotency_key' => 'r3-fingerprint-0001'])->assertCreated();

        $details = WithdrawalPayoutDetails::query()->sole();
        $this->assertSame(PayoutAccountFingerprintService::fingerprint('123456789012', 'ABCD0123456'), $details->account_fingerprint);
        $this->assertNotNull($details->account_fingerprint);
        if (method_exists(PayoutAccountFingerprintService::class, 'bankFingerprint')) {
            $this->assertSame(PayoutAccountFingerprintService::bankFingerprint('123456789012', 'ABCD0123456'), $details->bank_fingerprint);
        } else {
            $this->assertNull($details->bank_fingerprint);
        }
    }
}
