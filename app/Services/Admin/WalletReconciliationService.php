<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class WalletReconciliationService
{
    /** @return list<array{walletId:int, assetType:string, projected:int, ledger:int}> */
    public function mismatches(): array
    {
        $candidates = [];

        WalletAccount::query()->orderBy('id')->chunkById(500, function ($accounts) use (&$candidates): void {
            $totals = WalletLedgerEntry::query()
                ->whereIn('wallet_account_id', $accounts->pluck('id'))
                ->select('wallet_account_id')
                ->selectRaw('SUM(CASE WHEN direction = ? THEN units ELSE -units END) as ledger_balance', ['credit'])
                ->groupBy('wallet_account_id')
                ->pluck('ledger_balance', 'wallet_account_id');

            foreach ($accounts as $account) {
                $ledger = (int) ($totals[$account->id] ?? 0);
                if ($account->balance_units !== $ledger) {
                    $candidates[] = [
                        'walletId' => (int) $account->id,
                        'assetType' => $account->asset_type,
                        'projected' => $account->balance_units,
                        'ledger' => $ledger,
                    ];
                }
            }
        });

        $mismatches = [];

        // Ledger writers lock the wallet row then write ledger + balance in one transaction, so locking the wallet row gives a consistent pair.
        foreach ($candidates as $candidate) {
            $id = $candidate['walletId'];
            try {
                $mismatch = $this->recheck($id);
            } catch (QueryException $exception) {
                // A wallet busy past the lock wait must not abort the whole audit: keep the unlocked figures.
                report($exception);
                $mismatch = $candidate;
            }

            if ($mismatch !== null) {
                $mismatches[] = $mismatch;
            }
        }

        return $mismatches;
    }

    /** @return array{walletId:int, assetType:string, projected:int, ledger:int}|null */
    private function recheck(int $id): ?array
    {
        return DB::transaction(function () use ($id): ?array {
            $wallet = WalletAccount::query()->lockForUpdate()->find($id);
            if ($wallet === null) {
                return null;
            }

            $ledger = (int) WalletLedgerEntry::query()
                ->where('wallet_account_id', $wallet->id)
                ->selectRaw('SUM(CASE WHEN direction = ? THEN units ELSE -units END) as ledger_balance', ['credit'])
                ->value('ledger_balance');

            if ($wallet->balance_units === $ledger) {
                return null;
            }

            return [
                'walletId' => (int) $wallet->id,
                'assetType' => $wallet->asset_type,
                'projected' => $wallet->balance_units,
                'ledger' => $ledger,
            ];
        });
    }
}
