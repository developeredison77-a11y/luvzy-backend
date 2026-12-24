<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use Illuminate\Database\Eloquent\Builder;

/**
 * Wallet and ledger assertions for the MySQL race tests. The synthetic boy() wallet is created with an opening balance
 * that has no ledger row, so conservation is: opening + credits - debits = balance, and the balance is never negative.
 */
trait FinancialMySqlLedger
{
    protected function walletId(User $user, string $asset = 'coins'): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', $asset)->value('id');
    }

    protected function balanceOf(User $user, string $asset = 'coins'): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', $asset)->value('balance_units');
    }

    /** Ledger rows of the user's wallet matching the filters (reference_type, direction, reference_id, idempotency_key). */
    protected function ledger(User $user, string $asset = 'coins', array $where = []): Builder
    {
        return WalletLedgerEntry::query()->where('wallet_account_id', $this->walletId($user, $asset))->where($where);
    }

    protected function ledgerCount(User $user, array $where = [], string $asset = 'coins'): int
    {
        return $this->ledger($user, $asset, $where)->count();
    }

    protected function ledgerSum(User $user, array $where = [], string $asset = 'coins'): int
    {
        return (int) $this->ledger($user, $asset, $where)->sum('units');
    }

    protected function assertConserved(User $user, int $opening, string $asset = 'coins'): void
    {
        $balance = $this->balanceOf($user, $asset);
        $net = $this->ledgerSum($user, ['direction' => 'credit'], $asset) - $this->ledgerSum($user, ['direction' => 'debit'], $asset);
        $this->assertSame($balance, $opening + $net, 'Opening balance plus ledger credits minus debits must equal the wallet balance.');
        $this->assertGreaterThanOrEqual(0, $balance, 'A wallet balance must never go negative.');
    }
}
