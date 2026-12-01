<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\CoinPurchase;
use App\Models\PaymentDiscrepancy;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;

/**
 * The ONE controlled repair for payment discrepancies, and only for the two classes that can be fixed safely and
 * idempotently through the existing paths:
 *
 *  - a purchase marked credited that has no ledger credit: the credit is posted with the same ledger key the normal
 *    settlement uses (`coin-purchase:{id}`), so it exists at most once;
 *  - a purchase Razorpay shows as captured that was never credited: the normal gateway-verified settlement runs
 *    (RazorpayReconciliationService), under the same purchase and wallet locks as a webhook, so it credits at most once.
 *
 * A wallet balance that differs from its ledger is NEVER repaired here (no direct balance edit exists): it is reviewed
 * and resolved with a note after investigation (a wallet adjustment moves balance and ledger together, so it cannot fix it).
 */
final class PaymentRepairService
{
    /** Discrepancy types this service may act on. */
    public const REPAIRABLE_TYPES = ['credited_without_ledger', 'ledger_without_credited_purchase'];

    /** Outcomes after which the purchase is consistent again. */
    public const SUCCESS_OUTCOMES = ['restored', 'already_consistent', 'credited', 'duplicate_payment'];

    public function __construct(
        private readonly CoinPurchaseService $purchases,
        private readonly RazorpayReconciliationService $reconciliation,
        private readonly RazorpayClient $razorpay,
    ) {}

    public static function canRepair(PaymentDiscrepancy $discrepancy): bool
    {
        return in_array($discrepancy->type, self::REPAIRABLE_TYPES, true) && $discrepancy->coin_purchase_id !== null;
    }

    /**
     * @return string `restored`, `already_consistent`, `credited`, `duplicate_payment` (done) or `manual_review`, `not_repairable`,
     *                `not_configured`, `mode_mismatch`, `gateway_error`, `pending`, `failed`, `mismatch`, `expired`, `processing`, ... (nothing credited)
     */
    public function repairPurchase(CoinPurchase $purchase): string
    {
        if ($purchase->provider !== 'razorpay') {
            return 'not_repairable';
        }

        $fresh = CoinPurchase::query()->find($purchase->getKey());
        if ($fresh === null) {
            return 'not_repairable';
        }
        if ($fresh->isCredited()) {
            return $this->purchases->restoreMissingLedgerCredit($fresh);
        }

        if (! $this->razorpay->isConfigured()) {
            return 'not_configured';
        }
        if ($fresh->mode !== null && $fresh->mode !== $this->razorpay->mode()) {
            return 'mode_mismatch';
        }

        try {
            return $this->reconciliation->reconcilePurchase($fresh);
        } catch (PaymentsNotConfigured) {
            return 'not_configured';
        } catch (RazorpayGatewayException) {
            return 'gateway_error';
        }
    }

    /**
     * Ids and amounts only, for the audit log (before and after a repair).
     *
     * @return array<string, mixed>
     */
    public function snapshot(CoinPurchase $purchase): array
    {
        $fresh = CoinPurchase::query()->find($purchase->getKey());
        $entries = WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$purchase->getKey());
        $balance = $fresh?->user_id === null ? null : WalletAccount::query()->where('user_id', $fresh->user_id)->where('asset_type', 'coins')->value('balance_units');

        return [
            'purchase_id' => (int) $purchase->getKey(),
            'status' => $fresh?->status,
            'total_coins' => $fresh === null ? null : (int) $fresh->total_coins,
            'ledger_credits' => $entries->count(),
            'wallet_balance' => $balance === null ? null : (int) $balance,
        ];
    }
}
