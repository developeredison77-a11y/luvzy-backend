<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Admin\WalletReconciliationService;
use Illuminate\Console\Command;

final class ReconcileWalletLedgers extends Command
{
    protected $signature = 'finance:wallet-reconcile';

    protected $description = 'Compare wallet balance projections to the immutable ledger without changing data';

    public function handle(WalletReconciliationService $reconciliation): int
    {
        $mismatches = $reconciliation->mismatches();
        foreach ($mismatches as $mismatch) {
            $this->components->error(sprintf(
                'Wallet %d (%s): projection=%d ledger=%d',
                $mismatch['walletId'],
                $mismatch['assetType'],
                $mismatch['projected'],
                $mismatch['ledger'],
            ));
        }

        if ($mismatches !== []) {
            $this->components->warn(count($mismatches).' wallet balance mismatch(es) found; no data was changed.');

            return self::FAILURE;
        }

        $this->components->info('Wallet balances match the ledger. No data was changed.');

        return self::SUCCESS;
    }
}
