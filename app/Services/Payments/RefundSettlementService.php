<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Services\Wallet\EarningsHoldService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The one place where a Razorpay refund outcome is applied to a purchase and the buyer's wallet. Used by the
 * `refund.processed` / `refund.failed` webhooks and by refund reconciliation (fetching the refund from Razorpay), so both
 * paths claw back exactly the same coins exactly once: the refund id is recorded in `applied_refund_ids` under the purchase
 * row lock and the wallet debit carries a unique ledger key.
 */
final class RefundSettlementService
{
    /** A refund of a purchase that is not credited yet: retry later instead of dropping it. */
    public const DEFERRED = 'deferred_not_credited';

    /** The purchase was made under the other Razorpay mode; nothing is applied. */
    public const MODE_MISMATCH = 'mode_mismatch';

    public function __construct(
        private readonly CoinPurchaseService $purchases,
        private readonly MemberWalletService $wallets,
        private readonly EarningsHoldService $holds,
    ) {}

    /**
     * Apply a processed refund: settle the local refund request and claw back the proportional coins (capped at the
     * wallet balance; the rest is recorded as shortfall and the hosts paid with those coins are held for review).
     *
     * @return string `refunded`, `refunded_with_shortfall`, `duplicate_refund` or DEFERRED
     */
    public function applyProcessedRefund(CoinPurchase $purchase, string $refundId, int $amountMinor, ?int $localRefundId = null): string
    {
        // A deadlock rolls the whole transaction back (nothing was written), so retrying it is safe. No HTTP inside.
        $result = DB::transaction(function () use ($purchase, $refundId, $amountMinor, $localRefundId): string {
            $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
            if (! $locked->isCredited()) {
                return self::DEFERRED;
            }

            // Settle the admin's refund request so its reserved amount is not counted on top of this refund.
            $local = $this->resolveLocalRefund($locked, $refundId, $localRefundId);
            $local?->forceFill([
                'status' => CoinPurchaseRefund::PROCESSED,
                'provider_refund_id' => $local->provider_refund_id ?? $refundId,
                'provider_status' => 'processed',
                'failure_message' => null,
            ])->save();

            $applied = $locked->applied_refund_ids ?? [];
            if (in_array($refundId, $applied, true)) {
                return 'duplicate_refund';
            }

            $refunded = min($locked->amount_minor, $locked->refunded_minor + $amountMinor);
            // Cumulative floor so a full refund claws back exactly the purchased coins.
            $owedTotal = intdiv($locked->total_coins * $refunded, max(1, $locked->amount_minor));
            $owedNow = max(0, $owedTotal - $locked->coins_clawed_back - $locked->clawback_shortfall);

            $debit = 0;
            if ($owedNow > 0 && $locked->user_id !== null) {
                $wallet = $this->wallets->coinWallet($locked->user_id, lock: true);
                $debit = min($owedNow, (int) $wallet->balance_units);
                if ($debit > 0) {
                    $this->wallets->debit(
                        $wallet,
                        $debit,
                        'coin-purchase:'.$locked->getKey().':refund:'.$refundId,
                        'coin_purchase_refund',
                        (string) $locked->getKey(),
                        'Refund clawback · '.$locked->package_name,
                    );
                    $this->purchases->broadcastMemberUpdate((int) $locked->user_id, ['wallet']);
                }
            }

            $locked->forceFill([
                'refunded_minor' => $refunded,
                'last_refund_at' => now(),
                'coins_clawed_back' => $locked->coins_clawed_back + $debit,
                'clawback_shortfall' => $locked->clawback_shortfall + ($owedNow - $debit),
                'applied_refund_ids' => [...$applied, $refundId],
                'status' => $refunded >= $locked->amount_minor ? CoinPurchase::REFUNDED : CoinPurchase::PARTIALLY_REFUNDED,
            ])->save();

            return $owedNow > $debit ? 'refunded_with_shortfall' : 'refunded';
        }, 3);

        // Coins from this purchase were already spent: hosts paid with them cannot withdraw until reviewed.
        if ($result === 'refunded_with_shortfall') {
            $this->holds->holdHostsPaidBy($purchase->fresh() ?? $purchase, 'A coin purchase that paid you was refunded after the coins were spent.');
        }

        return $result;
    }

    /**
     * A refund Razorpay could not complete: fail the admin's local refund request and release its reservation.
     * Coins were never clawed back for it, so the purchase and wallet are untouched.
     *
     * @return string `refund_failed`, `refund_of_other_payment`, `ignored_refund_already_applied` or MODE_MISMATCH
     */
    public function applyFailedRefund(CoinPurchaseRefund $candidate, string $refundId, ?string $paymentId): string
    {
        return DB::transaction(function () use ($candidate, $refundId, $paymentId): string {
            $purchase = CoinPurchase::query()->lockForUpdate()->findOrFail($candidate->coin_purchase_id);
            if ($this->purchases->modeMismatch($purchase)) {
                return self::MODE_MISMATCH;
            }
            $local = CoinPurchaseRefund::query()->lockForUpdate()->findOrFail($candidate->getKey());

            if (is_string($paymentId) && $purchase->provider_payment_id !== $paymentId) {
                return 'refund_of_other_payment';
            }
            if ($local->status === CoinPurchaseRefund::PROCESSED || $local->isApplied($purchase)) {
                return 'ignored_refund_already_applied';
            }

            $local->forceFill([
                'status' => CoinPurchaseRefund::FAILED,
                'provider_refund_id' => $local->provider_refund_id ?? $refundId,
                'provider_status' => 'failed',
                'failure_message' => 'Razorpay reported that the refund failed.',
            ])->save();

            return 'refund_failed';
        }, 3);
    }

    /**
     * The local refund row: matched by Razorpay's refund id first, then by the id we sent in `notes.local_refund_id`.
     * Must run inside a transaction holding the purchase lock.
     */
    public function resolveLocalRefund(CoinPurchase $purchase, string $refundId, ?int $localRefundId): ?CoinPurchaseRefund
    {
        $local = CoinPurchaseRefund::query()->lockForUpdate()->where('provider_refund_id', $refundId)->first()
            ?? ($localRefundId !== null ? CoinPurchaseRefund::query()->lockForUpdate()->find($localRefundId) : null);

        if ($local !== null && (int) $local->coin_purchase_id !== (int) $purchase->getKey()) {
            Log::warning('Razorpay refund matched a local refund of another purchase.', ['purchase_id' => $purchase->getKey()]);

            return null;
        }

        return $local;
    }
}
