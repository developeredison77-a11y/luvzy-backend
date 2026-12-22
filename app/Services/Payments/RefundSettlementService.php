<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Services\Referrals\ReferralHooks;
use App\Services\Wallet\EarningsHoldService;
use App\Services\Wallet\MemberWalletService;
use Carbon\CarbonInterface;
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
        return $this->holds->withProtectedPurchase($purchase, function (CoinPurchase $locked) use ($refundId, $amountMinor, $localRefundId): string {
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

            // Coins already taken out of the wallet when the refund was requested (CoinPurchaseRefundService)
            // count toward the clawback; only the rest is debited now. A hold larger than what is owed is credited back.
            $held = $local !== null && $local->hold_released_at === null && $locked->user_id !== null ? (int) $local->coins_held : 0;
            $heldApplied = min($held, $owedNow);
            if ($local !== null && $held > 0) {
                if ($held > $heldApplied) {
                    $this->wallets->credit(
                        $this->wallets->coinWallet($locked->user_id, lock: true),
                        $held - $heldApplied,
                        'coin-purchase:'.$locked->getKey().':refund-hold:'.$local->getKey().':excess',
                        'coin_purchase_refund_release',
                        (string) $locked->getKey(),
                        'Refund hold released · '.$locked->package_name,
                    );
                }
                $local->forceFill(['hold_released_at' => now()])->save();
            }
            $owedNow -= $heldApplied;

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
                'coins_clawed_back' => $locked->coins_clawed_back + $heldApplied + $debit,
                'clawback_shortfall' => $locked->clawback_shortfall + ($owedNow - $debit),
                'applied_refund_ids' => [...$applied, $refundId],
                'status' => $refunded >= $locked->amount_minor ? CoinPurchase::REFUNDED : CoinPurchase::PARTIALLY_REFUNDED,
            ])->save();
            app(ReferralHooks::class)->purchaseChanged($locked->user_id === null ? null : (int) $locked->user_id, (int) $locked->getKey(), 'refund');

            if ($owedNow > $debit) {
                $this->holds->holdHostsPaidBy($locked, 'A coin purchase that paid you was refunded after the coins were spent.');

                return 'refunded_with_shortfall';
            }

            return 'refunded';
        });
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
            $this->releaseHold($purchase, $local);
            app(ReferralHooks::class)->purchaseChanged($purchase->user_id === null ? null : (int) $purchase->user_id, (int) $purchase->getKey(), 'refund_failed');

            return 'refund_failed';
        }, 3);
    }

    /**
     * A refund request whose gateway answer was lost (CREATING / UNKNOWN, never linked to a Razorpay refund) that Razorpay
     * still does not know about after the grace period: fail it and release its hold, so the member's coins and the
     * purchase's refundable amount are not frozen forever. Same locks, same release and same final state as
     * {@see applyFailedRefund()}, so it holds once. Re-checked under the locks, so a refund that was linked, settled or
     * failed meanwhile (webhook, admin, another run) is left alone. If Razorpay did create the refund after all, its
     * `refund.processed` webhook still resolves this row by `notes.local_refund_id` and claws the coins back from the
     * wallet through {@see applyProcessedRefund()} (the hold is already released, so nothing is double counted).
     *
     * @return string `refund_failed`, `ignored_not_stuck` or MODE_MISMATCH
     */
    public function failUnconfirmedRefund(CoinPurchaseRefund $candidate, CarbonInterface $createdBefore): string
    {
        return DB::transaction(function () use ($candidate, $createdBefore): string {
            $purchase = CoinPurchase::query()->lockForUpdate()->findOrFail($candidate->coin_purchase_id);
            if ($this->purchases->modeMismatch($purchase)) {
                return self::MODE_MISMATCH;
            }
            $local = CoinPurchaseRefund::query()->lockForUpdate()->findOrFail($candidate->getKey());

            if (! in_array($local->status, [CoinPurchaseRefund::CREATING, CoinPurchaseRefund::UNKNOWN], true)
                || $local->provider_refund_id !== null
                || $local->created_at === null
                || $local->created_at->greaterThan($createdBefore)) {
                return 'ignored_not_stuck';
            }

            $local->forceFill([
                'status' => CoinPurchaseRefund::FAILED,
                'provider_status' => 'not_found',
                'failure_message' => 'Razorpay has no record of this refund request after the waiting period; the request was cancelled and the held coins returned.',
            ])->save();
            $this->releaseHold($purchase, $local);
            app(ReferralHooks::class)->purchaseChanged($purchase->user_id === null ? null : (int) $purchase->user_id, (int) $purchase->getKey(), 'refund_failed');
            Log::warning('A refund request Razorpay never confirmed was failed and its hold released.', ['purchase_id' => $purchase->getKey(), 'refund_id' => $local->getKey()]);

            return 'refund_failed';
        }, 3);
    }

    /**
     * Credit back the coins held for a refund that did not happen. Once only: the credit has a unique ledger key and the
     * row records the release. Must run inside a transaction holding the purchase and refund locks.
     */
    public function releaseHold(CoinPurchase $purchase, CoinPurchaseRefund $refund): void
    {
        if ((int) $refund->coins_held <= 0 || $refund->hold_released_at !== null || $purchase->user_id === null) {
            return;
        }
        $this->wallets->credit(
            $this->wallets->coinWallet($purchase->user_id, lock: true),
            (int) $refund->coins_held,
            'coin-purchase:'.$purchase->getKey().':refund-hold:'.$refund->getKey().':release',
            'coin_purchase_refund_release',
            (string) $purchase->getKey(),
            'Refund did not complete; held coins returned · '.$purchase->package_name,
        );
        $refund->forceFill(['hold_released_at' => now()])->save();
        $this->purchases->broadcastMemberUpdate((int) $purchase->user_id, ['wallet']);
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
