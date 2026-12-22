<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalRequest;
use App\Models\WithdrawalStatusHistory;
use App\Services\HostWithdrawalService;
use App\Services\Wallet\CallEarningsReceivableService;
use App\Services\Wallet\HostEarningsCreditService;
use Tests\Feature\Concerns\FinancialMySqlHarness;
use Tests\TestCase;

/** Run only against an explicitly provisioned, migrated, synthetic local MySQL database. */
final class FinancialMySqlWithdrawalConcurrencyTest extends TestCase
{
    use FinancialMySqlHarness;

    // ---- T7: earning recovery vs withdrawal request ---------------------------------------------------------------

    /** Host share is credited and the receivable collected while the request waits for the host lock. */
    public function test_withdrawal_waiting_on_host_lock_sees_receivable_recovered_by_concurrent_earning(): void
    {
        [$host, $payout] = $this->hostWithReceivable();
        $walletId = $this->earningsWalletId($host);

        $results = $this->raceHoldingRowLock('users', $host->id, [
            ['withdraw-create', ['host_id' => $host->id, 'amount' => '596.20', 'payout_account_id' => $payout->id, 'key' => $this->key()]],
        ], fn () => $this->creditEarning($host, 240));

        $this->assertRecoveredAndReserved($host, $walletId, $results[0]);
    }

    /** Control for the expected end state of T7a/T7b: the same operations without any concurrency. */
    public function test_sequential_earning_then_withdrawal_reaches_the_expected_state(): void
    {
        [$host, $payout] = $this->hostWithReceivable();
        $walletId = $this->earningsWalletId($host);

        $this->creditEarning($host, 240);
        $withdrawal = app(HostWithdrawalService::class)->create($host, '596.20', $payout->id, $this->key());

        $this->assertRecoveredAndReserved($host, $walletId, 'ok:'.$withdrawal->id);
    }

    public function test_free_race_of_earning_credit_and_withdrawal_ends_in_the_same_state_either_order(): void
    {
        [$host, $payout] = $this->hostWithReceivable();
        $walletId = $this->earningsWalletId($host);

        $results = $this->race([
            ['earning-credit', ['host_id' => $host->id, 'paise' => 240, 'key' => $this->key()]],
            ['withdraw-create', ['host_id' => $host->id, 'amount' => '596.20', 'payout_account_id' => $payout->id, 'key' => $this->key()]],
        ]);

        $this->assertSame('ok', $results[0]);
        $this->assertRecoveredAndReserved($host, $walletId, $results[1]);
    }

    public function test_withdrawal_above_balance_after_recovery_is_always_refused(): void
    {
        [$host, $payout] = $this->hostWithReceivable();
        $walletId = $this->earningsWalletId($host);

        $results = $this->race([
            ['earning-credit', ['host_id' => $host->id, 'paise' => 240, 'key' => $this->key()]],
            ['withdraw-create', ['host_id' => $host->id, 'amount' => '598.61', 'payout_account_id' => $payout->id, 'key' => $this->key()]],
        ]);

        $this->assertSame(['ok', 'validation:amount'], $results);
        $this->assertSame(0, WithdrawalRequest::query()->where('user_id', $host->id)->count());
        $this->assertSame(59860, $this->balance($walletId));
        $this->assertSame(0, app(CallEarningsReceivableService::class)->outstanding($host->id));
    }

    // ---- T8: double withdrawal ------------------------------------------------------------------------------------

    public function test_two_requests_with_distinct_keys_cannot_both_reserve_the_same_funds(): void
    {
        [$host, $payout] = $this->fundedHost();
        $walletId = $this->earningsWalletId($host);

        // Both requests queue on the host lock; the loser takes its first read after the winner commits.
        $results = $this->raceHoldingRowLock('users', $host->id, [
            ['withdraw-create', ['host_id' => $host->id, 'amount' => '500.00', 'payout_account_id' => $payout->id, 'key' => $this->key()]],
            ['withdraw-create', ['host_id' => $host->id, 'amount' => '500.00', 'payout_account_id' => $payout->id, 'key' => $this->key()]],
        ]);

        sort($results);
        $this->assertMatchesRegularExpression('/\Aok:\d+\z/', $results[0]);
        // The loser re-reads the locked wallet: balance 10000 is below the 50000 minimum.
        $this->assertSame('validation:withdrawal', $results[1]);
        $this->assertSingleReservation($host, $walletId, 10000);
    }

    public function test_free_race_of_two_distinct_key_requests_admits_exactly_one(): void
    {
        [$host, $payout] = $this->fundedHost();
        $walletId = $this->earningsWalletId($host);

        $results = $this->race([
            ['withdraw-create', ['host_id' => $host->id, 'amount' => '500.00', 'payout_account_id' => $payout->id, 'key' => $this->key()]],
            ['withdraw-create', ['host_id' => $host->id, 'amount' => '500.00', 'payout_account_id' => $payout->id, 'key' => $this->key()]],
        ]);

        sort($results);
        $this->assertMatchesRegularExpression('/\Aok:\d+\z/', $results[0]);
        // Whichever loses is refused either on the balance check (stale eligibility snapshot) or on minimum balance.
        $this->assertContains($results[1], ['validation:amount', 'validation:withdrawal']);
        $this->assertSingleReservation($host, $walletId, 10000);
    }

    /** Different hosts hold different host locks, so their inserts run concurrently and must not deadlock on the idempotency index. */
    public function test_two_different_hosts_creating_withdrawals_concurrently_do_not_deadlock(): void
    {
        [$hostA, $payoutA] = $this->fundedHost();
        [$hostB, $payoutB] = $this->fundedHost();

        $results = $this->race([
            ['withdraw-create', ['host_id' => $hostA->id, 'amount' => '500.00', 'payout_account_id' => $payoutA->id, 'key' => $this->key()]],
            ['withdraw-create', ['host_id' => $hostB->id, 'amount' => '500.00', 'payout_account_id' => $payoutB->id, 'key' => $this->key()]],
        ]);

        foreach ($results as $result) {
            $this->assertMatchesRegularExpression('/\Aok:\d+\z/', $result, 'Both hosts must succeed: '.json_encode($results));
        }
        $this->assertSingleReservation($hostA, $this->earningsWalletId($hostA), 10000);
        $this->assertSingleReservation($hostB, $this->earningsWalletId($hostB), 10000);
    }

    /** A double submit of the same idempotency key must replay the first request. */
    public function test_same_idempotency_key_submitted_twice_replays_the_first_request(): void
    {
        [$host, $payout] = $this->fundedHost();
        $walletId = $this->earningsWalletId($host);
        $payload = ['host_id' => $host->id, 'amount' => '500.00', 'payout_account_id' => $payout->id, 'key' => $this->key()];

        $results = $this->raceHoldingRowLock('users', $host->id, [['withdraw-create', $payload], ['withdraw-create', $payload]]);

        $this->assertSame($results[0], $results[1], 'Both submissions must replay one request: '.json_encode($results));
        $this->assertMatchesRegularExpression('/\Aok:\d+\z/', $results[0]);
        $this->assertSingleReservation($host, $walletId, 10000);
    }

    // ---- T9: admin approve vs reject ------------------------------------------------------------------------------

    public function test_approve_and_reject_race_leaves_exactly_one_decision(): void
    {
        [$withdrawal, $walletId, $host] = $this->pendingWithdrawal();
        $approver = $this->admin('finance-manager');
        $rejecter = $this->admin('finance-manager');

        $results = $this->race([
            ['withdraw-review', ['withdrawal_id' => $withdrawal->id, 'admin_id' => $approver->id, 'to' => 'approved', 'reason' => 'Looks fine']],
            ['withdraw-review', ['withdrawal_id' => $withdrawal->id, 'admin_id' => $rejecter->id, 'to' => 'rejected', 'reason' => 'Not fine']],
        ]);

        $this->assertCount(1, array_keys($results, 'ok', true), 'Exactly one decision wins: '.json_encode($results));
        $this->assertCount(1, array_keys($results, 'validation:status', true), 'The loser is refused on status: '.json_encode($results));
        $approvedWon = $results[0] === 'ok';
        $this->assertSame($approvedWon ? 'approved' : 'rejected', $withdrawal->fresh()->status);
        $this->assertSame($approvedWon ? $approver->id : $rejecter->id, (int) $withdrawal->fresh()->reviewed_by_admin_id);
        $this->assertSame(2, WithdrawalStatusHistory::query()->where('withdrawal_request_id', $withdrawal->id)->count());
        $this->assertSame(1, $this->auditCount($withdrawal));
        $this->assertSame($approvedWon ? 10000 : 60000, $this->balance($walletId));
        $this->assertSame($approvedWon ? 0 : 1, $this->releaseCount($withdrawal));
    }

    public function test_two_concurrent_rejections_release_the_reservation_once(): void
    {
        [$withdrawal, $walletId] = $this->pendingWithdrawal();
        $first = $this->admin('finance-manager');
        $second = $this->admin('finance-manager');

        $results = $this->race([
            ['withdraw-review', ['withdrawal_id' => $withdrawal->id, 'admin_id' => $first->id, 'to' => 'rejected', 'reason' => 'Duplicate A']],
            ['withdraw-review', ['withdrawal_id' => $withdrawal->id, 'admin_id' => $second->id, 'to' => 'rejected', 'reason' => 'Duplicate B']],
        ]);

        sort($results);
        $this->assertSame(['ok', 'validation:status'], $results);
        $this->assertSame('rejected', $withdrawal->fresh()->status);
        $this->assertSame(2, WithdrawalStatusHistory::query()->where('withdrawal_request_id', $withdrawal->id)->count());
        $this->assertSame(1, $this->auditCount($withdrawal));
        $this->assertSame(1, $this->releaseCount($withdrawal));
        $this->assertSame(60000, $this->balance($walletId));
    }

    // ---- T9b: host cancel vs admin decision / second cancel -------------------------------------------------------

    public function test_cancel_and_reject_race_releases_once(): void
    {
        [$withdrawal, $walletId, $host] = $this->pendingWithdrawal();
        $admin = $this->admin('finance-manager');

        $results = $this->race([
            ['withdraw-cancel', ['withdrawal_id' => $withdrawal->id, 'host_id' => $host->id]],
            ['withdraw-review', ['withdrawal_id' => $withdrawal->id, 'admin_id' => $admin->id, 'to' => 'rejected', 'reason' => 'Not fine']],
        ]);

        $this->assertCount(1, array_keys($results, 'ok', true), 'Exactly one outcome wins: '.json_encode($results));
        $this->assertContains($withdrawal->fresh()->status, ['cancelled', 'rejected']);
        $this->assertSame(2, WithdrawalStatusHistory::query()->where('withdrawal_request_id', $withdrawal->id)->count());
        $this->assertSame(1, $this->releaseCount($withdrawal));
        $this->assertSame(60000, $this->balance($walletId));
    }

    public function test_cancel_and_approve_race_leaves_one_outcome(): void
    {
        [$withdrawal, $walletId, $host] = $this->pendingWithdrawal();
        $admin = $this->admin('finance-manager');

        $results = $this->race([
            ['withdraw-cancel', ['withdrawal_id' => $withdrawal->id, 'host_id' => $host->id]],
            ['withdraw-review', ['withdrawal_id' => $withdrawal->id, 'admin_id' => $admin->id, 'to' => 'approved', 'reason' => 'Looks fine']],
        ]);

        $this->assertCount(1, array_keys($results, 'ok', true), 'Exactly one outcome wins: '.json_encode($results));
        $cancelled = $results[0] === 'ok';
        $this->assertSame($cancelled ? 'cancelled' : 'approved', $withdrawal->fresh()->status);
        $this->assertSame(2, WithdrawalStatusHistory::query()->where('withdrawal_request_id', $withdrawal->id)->count());
        $this->assertSame($cancelled ? 1 : 0, $this->releaseCount($withdrawal));
        $this->assertSame($cancelled ? 60000 : 10000, $this->balance($walletId));
    }

    public function test_two_concurrent_cancels_release_once(): void
    {
        [$withdrawal, $walletId, $host] = $this->pendingWithdrawal();

        $results = $this->race([
            ['withdraw-cancel', ['withdrawal_id' => $withdrawal->id, 'host_id' => $host->id]],
            ['withdraw-cancel', ['withdrawal_id' => $withdrawal->id, 'host_id' => $host->id]],
        ]);

        $this->assertSame(['ok', 'ok'], $results);
        $this->assertSame('cancelled', $withdrawal->fresh()->status);
        $this->assertSame(2, WithdrawalStatusHistory::query()->where('withdrawal_request_id', $withdrawal->id)->count());
        $this->assertSame(1, $this->releaseCount($withdrawal));
        $this->assertSame(60000, $this->balance($walletId));
    }

    // ---- T10: approval vs receivable recovery ---------------------------------------------------------------------

    /** The receivable is recovered by a concurrent earning while approval waits for the earnings wallet lock. */
    public function test_approval_waiting_on_wallet_lock_sees_receivable_recovered_by_concurrent_earning(): void
    {
        [$host, $payout] = $this->fundedHost();
        $withdrawal = app(HostWithdrawalService::class)->create($host, '600.00', $payout->id, $this->key());
        $walletId = $this->earningsWalletId($host);
        $this->assertSame(0, $this->balance($walletId));
        $this->seedReceivable($host, 380);
        $admin = $this->admin('finance-manager');

        $results = $this->raceHoldingRowLock('wallet_accounts', $walletId, [
            ['withdraw-review', ['withdrawal_id' => $withdrawal->id, 'admin_id' => $admin->id, 'to' => 'approved', 'reason' => 'Approve after recovery']],
        ], fn () => $this->creditEarning($host, 400), ['user_id' => $host->id, 'asset_type' => 'earnings']);

        $this->assertSame(['ok'], $results);
        $this->assertSame('approved', $withdrawal->fresh()->status);
        $this->assertSame(0, app(CallEarningsReceivableService::class)->outstanding($host->id));
        $this->assertSame(20, $this->balance($walletId));
    }

    // ---- Helpers --------------------------------------------------------------------------------------------------

    /** @return array{0: User, 1: HostPayoutAccount} host with 60000 paise earnings and a verified payout account */
    private function fundedHost(): array
    {
        $host = $this->girl($this->plan()->id);
        $this->creditEarning($host, 60000);
        $this->assertSame(60000, $this->balance($this->earningsWalletId($host)));

        return [$host, $this->payoutAccount($host)];
    }

    /** @return array{0: User, 1: HostPayoutAccount} funded host that also owes a 380 paise call earning receivable */
    private function hostWithReceivable(): array
    {
        [$host, $payout] = $this->fundedHost();
        $this->seedReceivable($host, 380);
        $this->assertSame(380, app(CallEarningsReceivableService::class)->outstanding($host->id));
        $this->assertSame(60000, $this->balance($this->earningsWalletId($host)));

        return [$host, $payout];
    }

    /** @return array{0: WithdrawalRequest, 1: int, 2: User} pending 50000 paise withdrawal; wallet balance 10000 */
    private function pendingWithdrawal(): array
    {
        [$host, $payout] = $this->fundedHost();
        $withdrawal = app(HostWithdrawalService::class)->create($host, '500.00', $payout->id, $this->key());
        $walletId = $this->earningsWalletId($host);
        $this->assertSame('pending', $withdrawal->status);
        $this->assertSame(10000, $this->balance($walletId));

        return [$withdrawal, $walletId, $host];
    }

    private function creditEarning(User $host, int $paise): void
    {
        $key = $this->key();
        app(HostEarningsCreditService::class)->credit($host, $paise, $key, 'call_minute_earning', $key, 'Synthetic');
    }

    private function key(): string
    {
        return 'fin-wd-'.bin2hex(random_bytes(8));
    }

    private function earningsWalletId(User $host): int
    {
        return (int) WalletAccount::query()->where('user_id', $host->id)->where('asset_type', 'earnings')->value('id');
    }

    private function balance(int $walletId): int
    {
        return (int) WalletAccount::query()->whereKey($walletId)->value('balance_units');
    }

    private function reserveCount(int $walletId): int
    {
        return WalletLedgerEntry::query()->where('wallet_account_id', $walletId)->where('reference_type', 'withdrawal_reservation')->count();
    }

    private function releaseCount(WithdrawalRequest $withdrawal): int
    {
        return WalletLedgerEntry::query()->where('idempotency_key', 'withdrawal:'.$withdrawal->request_reference.':release')->count();
    }

    private function auditCount(WithdrawalRequest $withdrawal): int
    {
        return AdminAuditLog::query()->where('subject_type', WithdrawalRequest::class)->where('subject_id', (string) $withdrawal->id)->count();
    }

    private function assertSingleReservation(User $host, int $walletId, int $expectedBalance): void
    {
        $this->assertSame(1, WithdrawalRequest::query()->where('user_id', $host->id)->count());
        $this->assertSame(1, $this->reserveCount($walletId));
        $this->assertSame($expectedBalance, $this->balance($walletId));
    }

    /** Shared end state of T7a/T7b: recovered 380, reserved 59620, 240 paise left. */
    private function assertRecoveredAndReserved(User $host, int $walletId, string $withdrawToken): void
    {
        $this->assertMatchesRegularExpression('/\Aok:\d+\z/', $withdrawToken);
        $withdrawal = WithdrawalRequest::query()->where('user_id', $host->id)->sole();
        $this->assertSame('ok:'.$withdrawal->id, $withdrawToken);
        $this->assertSame(59620, (int) $withdrawal->amount_minor);
        $this->assertSame(240, $this->balance($walletId));
        $this->assertSame(0, app(CallEarningsReceivableService::class)->outstanding($host->id));
        $this->assertSame(1, $this->reserveCount($walletId));
        $this->assertSame(380, (int) WalletLedgerEntry::query()->where('wallet_account_id', $walletId)
            ->where('reference_type', 'call_earning_receivable_recovery')->sum('units'));
    }
}
