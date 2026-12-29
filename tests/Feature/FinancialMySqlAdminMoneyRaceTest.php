<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalRequest;
use App\Models\WithdrawalStatusHistory;
use App\Services\Admin\WithdrawalReviewService;
use App\Services\HostWithdrawalService;
use App\Services\Wallet\HostEarningsCreditService;
use Illuminate\Http\Request;
use Tests\Feature\Concerns\FinancialMySqlHarness;
use Tests\Feature\Concerns\FinancialMySqlLedger;
use Tests\Feature\Concerns\WithdrawalProofFixtures;
use Tests\TestCase;

/**
 * Welcome-plan order creation, withdrawal settlement and admin coin adjustments on a real MySQL database (separate PHP
 * processes). Run only against an explicitly provisioned, migrated, synthetic local MySQL database (see FinancialMySqlHarness).
 */
final class FinancialMySqlAdminMoneyRaceTest extends TestCase
{
    use FinancialMySqlHarness;
    use FinancialMySqlLedger;
    use WithdrawalProofFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinancialMySqlHarness();
    }

    // ---- 8. welcome plan: two create-order calls with different keys ---------------------------------------------------------

    public function test_two_welcome_orders_with_different_keys_leave_at_most_one_open(): void
    {
        $boy = $this->boy();
        $package = CoinPackage::query()->forceCreate([
            'code' => 'WEL'.strtoupper(bin2hex(random_bytes(5))), 'name' => 'Welcome', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 999, 'is_first_purchase_only' => true,
        ]);
        $payload = fn (): array => ['user_id' => $boy->id, 'package_id' => $package->id, 'key' => 'wel-'.bin2hex(random_bytes(8)),
            'order_id' => 'order_wel_'.bin2hex(random_bytes(5)), 'amount' => 2000];

        $results = $this->race([['rzp-create-order', $payload()], ['rzp-create-order', $payload()]]);

        foreach ($results as $result) {
            $this->assertMatchesRegularExpression('/\A(ok:\d+:order_wel_[0-9a-f]+|order-expired)\z/', $result, json_encode($results));
        }
        $this->assertContains(true, array_map(static fn (string $r): bool => str_starts_with($r, 'ok:'), $results), 'At least one order is usable: '.json_encode($results));
        $orders = CoinPurchase::query()->where('user_id', $boy->id)->where('coin_package_id', $package->id)->orderBy('id')->get();
        $this->assertCount(2, $orders, 'One purchase row per idempotency key.');
        $open = $orders->whereIn('status', [CoinPurchase::CREATED, CoinPurchase::PROCESSING]);
        $this->assertCount(1, $open, 'At most one welcome order stays open: '.json_encode($orders->pluck('status')->all()));
        $this->assertSame(1, $orders->where('status', CoinPurchase::EXPIRED)->count());
        $this->assertSame((int) $orders->last()->id, (int) $open->first()->id, 'The later order replaces the earlier one.');
        $this->assertNotNull($open->first()->provider_order_id);
        $this->assertSame(0, $orders->filter(fn (CoinPurchase $p): bool => $p->isCredited())->count());
        $this->assertSame(0, WalletLedgerEntry::query()->whereIn('wallet_account_id', WalletAccount::query()->where('user_id', $boy->id)->select('id'))->count());
    }

    // ---- 9. withdrawal settlement: completed racing failed -----------------------------------------------------------------

    public function test_completed_racing_failed_settles_the_payout_once(): void
    {
        [$withdrawal, $walletId] = $this->approvedWithdrawal();
        $first = $this->admin('finance-manager');
        $second = $this->admin('finance-manager');
        $reference = 'UTR'.strtoupper(bin2hex(random_bytes(6)));
        $this->assertSame(10000, $this->walletBalance($walletId));
        $historyBefore = WithdrawalStatusHistory::query()->where('withdrawal_request_id', $withdrawal->id)->count();
        $auditBefore = $this->auditCount($withdrawal);

        $results = $this->race([
            ['withdraw-settle', ['withdrawal_id' => $withdrawal->id, 'admin_id' => $first->id, 'to' => 'completed', 'reason' => 'Paid', 'reference' => $reference, 'proof_id' => $this->paymentProof($withdrawal)->id]],
            ['withdraw-settle', ['withdrawal_id' => $withdrawal->id, 'admin_id' => $second->id, 'to' => 'failed', 'reason' => 'Bounced']],
        ]);

        $this->assertSame(1, count(array_keys($results, 'ok', true)), json_encode($results));
        $this->assertSame(1, count(array_keys($results, 'validation:status', true)), json_encode($results));
        $completedWon = $results[0] === 'ok';
        $fresh = $withdrawal->fresh();
        $this->assertSame($completedWon ? 'completed' : 'failed', $fresh->status);
        $this->assertSame($completedWon ? $reference : null, $fresh->settlement_reference);
        $this->assertSame($historyBefore + 1, WithdrawalStatusHistory::query()->where('withdrawal_request_id', $withdrawal->id)->count());
        $this->assertSame($auditBefore + 1, $this->auditCount($withdrawal));
        $releases = WalletLedgerEntry::query()->where('idempotency_key', 'withdrawal:'.$withdrawal->request_reference.':release')->count();
        $this->assertSame($completedWon ? 0 : 1, $releases);
        // Completed: the reserved 50000 paise stay paid out. Failed: the reservation went back exactly once.
        $this->assertSame($completedWon ? 10000 : 60000, $this->walletBalance($walletId));
        $this->assertSame(1, WalletLedgerEntry::query()->where('wallet_account_id', $walletId)->where('reference_type', 'withdrawal_reservation')->count());
    }

    public function test_two_concurrent_paid_settlements_record_one_payment(): void
    {
        [$withdrawal, $walletId] = $this->approvedWithdrawal();
        $first = $this->admin('finance-manager');
        $second = $this->admin('finance-manager');
        $proofId = $this->paymentProof($withdrawal)->id;
        $references = ['UTR'.strtoupper(bin2hex(random_bytes(6))), 'UTR'.strtoupper(bin2hex(random_bytes(6)))];
        $auditBefore = $this->auditCount($withdrawal);

        $results = $this->raceHoldingRowLock('withdrawal_requests', $withdrawal->id, [
            ['withdraw-settle', ['withdrawal_id' => $withdrawal->id, 'admin_id' => $first->id, 'to' => 'completed', 'reason' => 'Paid', 'reference' => $references[0], 'proof_id' => $proofId]],
            ['withdraw-settle', ['withdrawal_id' => $withdrawal->id, 'admin_id' => $second->id, 'to' => 'completed', 'reason' => 'Paid', 'reference' => $references[1], 'proof_id' => $proofId]],
        ]);

        $this->assertSame(1, count(array_keys($results, 'ok', true)), json_encode($results));
        $this->assertSame(1, count(array_keys($results, 'validation:status', true)), json_encode($results));
        $fresh = $withdrawal->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertSame($references[$results[0] === 'ok' ? 0 : 1], $fresh->settlement_reference);
        $this->assertSame($proofId, $fresh->payment_proof_id);
        $this->assertSame($auditBefore + 1, $this->auditCount($withdrawal));
        $this->assertSame(10000, $this->walletBalance($walletId));
    }

    // ---- 10. admin coin debit vs a member spend, and admin idempotency ------------------------------------------------------

    public function test_admin_debit_racing_a_member_spend_never_overdraws(): void
    {
        $boy = $this->boy(100);
        $admin = $this->admin('finance-manager');
        $key = 'adm-'.bin2hex(random_bytes(8));

        $results = $this->race([
            ['admin-adjust', ['admin_id' => $admin->id, 'wallet_id' => $this->walletId($boy), 'direction' => 'debit', 'units' => 100, 'key' => $key, 'reason' => 'Race debit']],
            ['debit', ['wallet_id' => $this->walletId($boy), 'key' => 'spend-'.bin2hex(random_bytes(8)), 'units' => 100]],
        ]);

        $adminWon = str_starts_with($results[0], 'ok:');
        if ($adminWon) {
            $this->assertSame('insufficient', $results[1]);
        } else {
            $this->assertSame('validation:units', $results[0]);
            $this->assertSame('ok', $results[1]);
        }
        $this->assertSame(0, $this->balanceOf($boy));
        $this->assertSame(1, $this->ledgerCount($boy, ['direction' => 'debit']));
        $this->assertSame(100, $this->ledgerSum($boy, ['direction' => 'debit']));
        $this->assertSame($adminWon ? 1 : 0, $this->ledgerCount($boy, ['reference_type' => 'admin_adjustment']));
        $this->assertSame($adminWon ? 1 : 0, $this->adjustmentAudits($boy));
        $this->assertConserved($boy, 100);
    }

    public function test_two_admin_debits_with_different_keys_cannot_both_take_the_same_coins(): void
    {
        $boy = $this->boy(100);
        $first = $this->admin('finance-manager');
        $second = $this->admin('finance-manager');
        $wallet = $this->walletId($boy);

        $results = $this->race([
            ['admin-adjust', ['admin_id' => $first->id, 'wallet_id' => $wallet, 'direction' => 'debit', 'units' => 60, 'key' => 'adm-'.bin2hex(random_bytes(8)), 'reason' => 'A']],
            ['admin-adjust', ['admin_id' => $second->id, 'wallet_id' => $wallet, 'direction' => 'debit', 'units' => 60, 'key' => 'adm-'.bin2hex(random_bytes(8)), 'reason' => 'B']],
        ]);

        $this->assertSame(1, count(array_filter($results, static fn (string $r): bool => str_starts_with($r, 'ok:'))), json_encode($results));
        $this->assertSame(1, count(array_keys($results, 'validation:units', true)), json_encode($results));
        $this->assertSame(40, $this->balanceOf($boy));
        $this->assertSame(1, $this->ledgerCount($boy, ['reference_type' => 'admin_adjustment']));
        $this->assertSame(1, $this->adjustmentAudits($boy));
        $this->assertConserved($boy, 100);
    }

    public function test_the_same_admin_key_twice_makes_one_entry(): void
    {
        $boy = $this->boy(500);
        $admin = $this->admin('finance-manager');
        $payload = ['admin_id' => $admin->id, 'wallet_id' => $this->walletId($boy), 'direction' => 'debit', 'units' => 100, 'key' => 'adm-'.bin2hex(random_bytes(8)), 'reason' => 'Double submit'];

        $results = $this->race([['admin-adjust', $payload], ['admin-adjust', $payload]]);

        $this->assertMatchesRegularExpression('/\Aok:\d+\z/', $results[0], json_encode($results));
        $this->assertSame($results[0], $results[1], 'Both submissions answer with the one entry.');
        $this->assertSame(1, $this->ledgerCount($boy, ['idempotency_key' => $payload['key']]));
        $this->assertSame(1, $this->ledgerCount($boy, ['reference_type' => 'admin_adjustment']));
        $this->assertSame(400, $this->balanceOf($boy));
        $this->assertSame(1, $this->adjustmentAudits($boy));
        $this->assertConserved($boy, 500);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------------

    /** @return array{0: WithdrawalRequest, 1: int} approved 50000 paise withdrawal; wallet balance 10000 */
    private function approvedWithdrawal(): array
    {
        $host = $this->girl($this->plan()->id);
        $key = 'fin-wd-'.bin2hex(random_bytes(8));
        app(HostEarningsCreditService::class)->credit($host, 60000, $key, 'call_minute_earning', $key, 'Synthetic');
        $payout = $this->payoutAccount($host);
        $withdrawal = app(HostWithdrawalService::class)->create($host, '500.00', $payout->id, 'fin-wd-'.bin2hex(random_bytes(8)));
        $approver = $this->admin('finance-manager')->fresh();
        app(WithdrawalReviewService::class)->transition(Request::create('/admin/withdrawals/x', 'PATCH'), $approver, $withdrawal, 'approved', 'Approved for the race');
        $withdrawal = $withdrawal->fresh();
        $this->assertSame('approved', $withdrawal->status);

        return [$withdrawal, (int) WalletAccount::query()->where('user_id', $host->id)->where('asset_type', 'earnings')->value('id')];
    }

    private function walletBalance(int $walletId): int
    {
        return (int) WalletAccount::query()->whereKey($walletId)->value('balance_units');
    }

    private function auditCount(WithdrawalRequest $withdrawal): int
    {
        return AdminAuditLog::query()->where('subject_type', WithdrawalRequest::class)->where('subject_id', (string) $withdrawal->id)->count();
    }

    private function adjustmentAudits(User $user): int
    {
        return AdminAuditLog::query()->where('action', 'wallets.adjustment')->where('subject_type', WalletAccount::class)
            ->where('subject_id', (string) $this->walletId($user))->count();
    }
}
