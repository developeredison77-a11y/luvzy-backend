<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\WalletLedgerEntry;
use App\Services\Admin\WalletReconciliationService;
use Illuminate\Support\Facades\Cache;

/**
 * Read-only consistency audit between coin purchases, the wallet ledger and wallet projections. It never changes data
 * and reports ids and counts only (no personal data). Each check lists at most ID_LIMIT ids but always the full count.
 */
final class PaymentConsistencyAuditService
{
    public const CACHE_KEY = 'payments:audit-consistency:last';

    private const ID_LIMIT = 50;

    private const CHUNK = 500;

    public const CHECKS = [
        'credited_without_ledger' => 'Credited purchases without a matching ledger credit',
        'ledger_without_credited_purchase' => 'Coin purchase ledger entries without a matching credited purchase',
        'refund_clawback_mismatch' => 'Refund clawback ledger total differs from the purchase',
        'wallet_projection_mismatch' => 'Wallet balances that differ from the ledger sum',
        'duplicate_payments' => 'Purchases with duplicate payments (manual refund review)',
    ];

    /** Informational checks: listed for manual review, never counted in the discrepancy total or the exit code. */
    public const INFORMATIONAL = ['duplicate_payments'];

    public function __construct(private readonly WalletReconciliationService $wallets) {}

    /**
     * @return array{at: string, total: int, checks: array<string, array{count: int, ids: list<int>}>}
     */
    public function run(): array
    {
        return $this->summarize($this->findings());
    }

    /**
     * Every subject id each check found (purchase ids; wallet ids for the projection check), untrimmed. Read-only.
     *
     * @return array<string, list<int>>
     */
    public function findings(): array
    {
        $found = [
            'credited_without_ledger' => $this->creditedWithoutLedger(),
            'ledger_without_credited_purchase' => $this->ledgerWithoutCreditedPurchase(),
            'refund_clawback_mismatch' => $this->refundClawbackMismatch(),
            'wallet_projection_mismatch' => array_map(static fn (array $mismatch): int => $mismatch['walletId'], $this->wallets->mismatches()),
            'duplicate_payments' => $this->duplicatePayments(),
        ];
        foreach ($found as $name => $ids) {
            $ids = array_values(array_unique($ids));
            sort($ids);
            $found[$name] = $ids;
        }

        return $found;
    }

    /**
     * @param  array<string, list<int>>  $found
     * @return array{at: string, total: int, checks: array<string, array{count: int, ids: list<int>}>}
     */
    public function summarize(array $found): array
    {
        $checks = [];
        $total = 0;
        foreach ($found as $name => $ids) {
            $ids = array_values(array_unique($ids));
            sort($ids);
            $checks[$name] = ['count' => count($ids), 'ids' => array_slice($ids, 0, self::ID_LIMIT)];
            if (! in_array($name, self::INFORMATIONAL, true)) {
                $total += count($ids);
            }
        }

        return ['at' => now()->toIso8601String(), 'total' => $total, 'checks' => $checks];
    }

    /** Remember a run for the admin monitor. @param array<string, mixed> $result */
    public function remember(array $result): void
    {
        Cache::forever(self::CACHE_KEY, $result);
    }

    /** @return array{at: string, total: int, checks: array<string, array{count: int, ids: list<int>}>}|null */
    public function last(): ?array
    {
        $last = Cache::get(self::CACHE_KEY);

        return is_array($last) && isset($last['at'], $last['total'], $last['checks']) ? $last : null;
    }

    /** @return list<int> purchase ids */
    private function creditedWithoutLedger(): array
    {
        $ids = [];
        CoinPurchase::query()->whereIn('status', CoinPurchase::CREDITED_STATUSES)->select(['id', 'total_coins'])->orderBy('id')
            ->chunkById(self::CHUNK, function ($purchases) use (&$ids): void {
                $entries = WalletLedgerEntry::query()
                    ->whereIn('idempotency_key', $purchases->map(static fn (CoinPurchase $purchase): string => 'coin-purchase:'.$purchase->id)->all())
                    ->where('direction', 'credit')->where('reference_type', 'coin_purchase')
                    ->pluck('units', 'idempotency_key');
                foreach ($purchases as $purchase) {
                    if ((int) ($entries['coin-purchase:'.$purchase->id] ?? -1) !== (int) $purchase->total_coins) {
                        $ids[] = (int) $purchase->id;
                    }
                }
            });

        return $ids;
    }

    /** @return list<int> purchase ids (a ledger reference to a purchase that does not exist is reported as its reference id) */
    private function ledgerWithoutCreditedPurchase(): array
    {
        $ids = [];
        WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->select(['id', 'direction', 'units', 'reference_id'])->orderBy('id')
            ->chunkById(self::CHUNK, function ($entries) use (&$ids): void {
                $purchases = CoinPurchase::query()->whereKey($entries->pluck('reference_id')->filter(static fn ($id) => ctype_digit((string) $id))->all())->get(['id', 'status', 'total_coins'])->keyBy('id');
                foreach ($entries as $entry) {
                    $purchase = $purchases->get((int) $entry->reference_id);
                    if ($purchase === null || ! $purchase->isCredited() || $entry->direction !== 'credit' || (int) $entry->units !== (int) $purchase->total_coins) {
                        $ids[] = (int) $entry->reference_id;
                    }
                }
            });

        return $ids;
    }

    /** @return list<int> purchase ids whose debited clawback ledger total differs from coins_clawed_back */
    private function refundClawbackMismatch(): array
    {
        // Clawback debits, minus coins credited back from a refund hold that did not happen (or exceeded what was owed), minus
        // coins still held for a refund Razorpay has not settled yet: those leave the wallet before they count as clawed back.
        $ledger = WalletLedgerEntry::query()->whereIn('reference_type', ['coin_purchase_refund', 'coin_purchase_refund_release'])
            ->selectRaw("reference_id, SUM(CASE WHEN reference_type = 'coin_purchase_refund' AND direction = 'debit' THEN units WHEN reference_type = 'coin_purchase_refund_release' AND direction = 'credit' THEN -units ELSE 0 END) as total")
            ->groupBy('reference_id')->pluck('total', 'reference_id');
        $open = CoinPurchaseRefund::query()->whereNull('hold_released_at')->where('coins_held', '>', 0)
            ->selectRaw('coin_purchase_id, SUM(coins_held) as total')->groupBy('coin_purchase_id')->pluck('total', 'coin_purchase_id');
        $ledger = $ledger->map(static fn ($total, $purchaseId): int => (int) $total - (int) ($open[(int) $purchaseId] ?? 0));

        $ids = [];
        foreach ($ledger as $purchaseId => $total) {
            $purchase = ctype_digit((string) $purchaseId) ? CoinPurchase::query()->find((int) $purchaseId, ['id', 'coins_clawed_back']) : null;
            if ($purchase === null || (int) $purchase->coins_clawed_back !== (int) $total) {
                $ids[] = (int) $purchaseId;
            }
        }
        CoinPurchase::query()->where('coins_clawed_back', '>', 0)->orderBy('id')->select(['id', 'coins_clawed_back'])
            ->chunkById(self::CHUNK, function ($purchases) use (&$ids, $ledger): void {
                foreach ($purchases as $purchase) {
                    if ((int) ($ledger[(string) $purchase->id] ?? 0) !== (int) $purchase->coins_clawed_back) {
                        $ids[] = (int) $purchase->id;
                    }
                }
            });

        return $ids;
    }

    /** @return list<int> purchase ids */
    private function duplicatePayments(): array
    {
        $ids = [];
        CoinPurchase::query()->whereNotNull('duplicate_payment_ids')->select(['id', 'duplicate_payment_ids'])->orderBy('id')
            ->chunkById(self::CHUNK, function ($purchases) use (&$ids): void {
                foreach ($purchases as $purchase) {
                    if (($purchase->duplicate_payment_ids ?? []) !== []) {
                        $ids[] = (int) $purchase->id;
                    }
                }
            });

        return $ids;
    }
}
