<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;

final class WalletReconciliationService
{
    /** @return list<array{walletId:int, assetType:string, projected:int, ledger:int}> */
    public function mismatches(): array
    {
        $mismatches = [];

        WalletAccount::query()->orderBy('id')->chunkById(500, function ($accounts) use (&$mismatches): void {
            $totals = WalletLedgerEntry::query()
                ->whereIn('wallet_account_id', $accounts->pluck('id'))
                ->select('wallet_account_id')
                ->selectRaw('SUM(CASE WHEN direction = ? THEN units ELSE -units END) as ledger_balance', ['credit'])
                ->groupBy('wallet_account_id')
                ->pluck('ledger_balance', 'wallet_account_id');

            foreach ($accounts as $account) {
                $ledger = (int) ($totals[$account->id] ?? 0);
                if ($account->balance_units !== $ledger) {
                    $mismatches[] = [
                        'walletId' => (int) $account->id,
                        'assetType' => $account->asset_type,
                        'projected' => $account->balance_units,
                        'ledger' => $ledger,
                    ];
                }
            }
        });

        return $mismatches;
    }
}
