<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\CoinPurchase;
use App\Services\Referrals\ReferralHooks;
use App\Services\Wallet\EarningsHoldService;
use Illuminate\Support\Facades\Log;

/**
 * The one place where a Razorpay chargeback state is applied to a purchase. Used by the `payment.dispute.*` webhooks and
 * by the daily provider sweep (GET /disputes), so both paths pause and hold exactly the same way.
 *
 * Open states pause the buyer's spending and hold the hosts he paid; `won` resumes; `lost` keeps the holds; `closed`
 * changes nothing automatically (admin review). A final state of a dispute is never reopened by a late open state.
 */
final class DisputeSettlementService
{
    /** Dispute states in which the chargeback is still being fought: spending and host payouts stay paused. */
    public const OPEN_STATUSES = ['open', 'under_review', 'action_required'];

    /** Dispute states that a late open event must never overwrite. */
    public const FINAL_STATUSES = ['won', 'lost', 'closed'];

    public const UNCHANGED = 'dispute_unchanged';

    public const OTHER_PAYMENT = 'dispute_of_other_payment';

    public function __construct(
        private readonly CoinPurchaseService $purchases,
        private readonly EarningsHoldService $holds,
    ) {}

    /** Whether `$status` is a dispute state this service understands. */
    public static function knownStatus(?string $status): bool
    {
        return in_array($status, [...self::OPEN_STATUSES, ...self::FINAL_STATUSES], true);
    }

    /**
     * @param  string  $status  One of OPEN_STATUSES or FINAL_STATUSES.
     * @param  bool  $onlyIfChanged  Sweep mode: a dispute whose stored state already equals the effective one does nothing
     *                               (no re-pause after an admin lifted it, no repeated holds).
     * @return string `dispute_recorded`, `dispute_unchanged`, `unknown_payment` or MODE_MISMATCH
     */
    public function apply(string $disputeId, string $paymentId, string $status, bool $onlyIfChanged = false): string
    {
        $purchase = CoinPurchase::query()->where('provider_payment_id', $paymentId)->first()
            ?? CoinPurchase::query()->whereJsonContains('duplicate_payment_ids', $paymentId)->first();
        if (! $purchase) {
            return 'unknown_payment';
        }
        if ($this->purchases->modeMismatch($purchase)) {
            return RefundSettlementService::MODE_MISMATCH;
        }
        $applied = $this->holds->withProtectedPurchase($purchase, function (CoinPurchase $locked) use ($disputeId, $paymentId, $status, $onlyIfChanged): ?string {
            // A duplicate captured payment did not fund these coins. Its dispute must not replace the
            // credited payment's sole dispute state or lift that payment's spending pause.
            if ($locked->provider_payment_id !== $paymentId) {
                return self::OTHER_PAYMENT;
            }
            // Events arrive out of order: a final outcome of the same dispute is never reopened by a late open event.
            $final = in_array($locked->dispute_status, self::FINAL_STATUSES, true) && $locked->dispute_id === $disputeId;
            $effective = $final && in_array($status, self::OPEN_STATUSES, true) ? (string) $locked->dispute_status : $status;
            if ($onlyIfChanged && $locked->dispute_id === $disputeId && $locked->dispute_status === $effective) {
                return null;
            }
            $locked->forceFill([
                'dispute_id' => $disputeId,
                'dispute_status' => $effective,
                'disputed_at' => $locked->disputed_at ?? now(),
            ])->save();
            app(ReferralHooks::class)->purchaseChanged($locked->user_id === null ? null : (int) $locked->user_id, (int) $locked->getKey(), 'dispute');

            // A dispute on a duplicate payment did not fund any coins.
            if ($locked->provider_payment_id === $paymentId && ($effective === 'lost' || in_array($effective, self::OPEN_STATUSES, true))) {
                $this->holds->pauseBuyerSpending($locked);
                $this->holds->holdHostsPaidBy($locked, 'A payment that funded your earnings is under a chargeback.');
            } elseif ($effective === 'won') {
                $this->holds->resumeBuyerSpendingIfClear($locked);
            }

            return $effective;
        });
        if ($applied === null) {
            return self::UNCHANGED;
        }
        if ($applied === self::OTHER_PAYMENT) {
            return self::OTHER_PAYMENT;
        }
        Log::warning('Razorpay payment dispute recorded.', ['purchase_id' => $purchase->getKey(), 'dispute_status' => $applied]);

        return 'dispute_recorded';
    }
}
