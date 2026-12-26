<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Services\Payments\DisputeSettlementService;
use App\Services\Payments\RazorpayClient;
use Illuminate\Support\Collection;

/**
 * Adds up what a referred member paid. Only real Razorpay payments and verified Google Play purchases (INR only) of the
 * current mode count: never demo orders, the sideload test checkout, rows of the other mode or rows without a mode (legacy).
 * Production never counts test payments, Razorpay or Play. The amount is amount_minor minus refunded_minor for both.
 * Callers hold the referral locks; this reads the purchases fresh each time.
 */
final class ReferralQualification
{
    private const OPEN_DISPUTES = DisputeSettlementService::OPEN_STATUSES;

    public function __construct(private readonly RazorpayClient $razorpay) {}

    /** @throws ReferralEvaluationDeferred */
    public function compute(int $referredUserId): QualificationResult
    {
        $mode = $this->expectedMode();

        /** @var \Illuminate\Database\Eloquent\Collection<int, CoinPurchase> $purchases */
        $purchases = CoinPurchase::query()
            ->where('user_id', $referredUserId)
            ->where(fn ($query) => $query
                ->where('provider', 'razorpay')
                ->orWhere(fn ($play) => $play->where('provider', CoinPurchase::PROVIDER_GOOGLE_PLAY)->where('currency', 'INR')))
            ->whereIn('status', [CoinPurchase::PAID, CoinPurchase::PARTIALLY_REFUNDED, CoinPurchase::REFUNDED])
            ->whereNotNull('paid_at')
            ->whereNotNull('provider_payment_id')
            ->where(fn ($query) => $query->whereNull('play_report_status')->orWhere('play_report_status', '!=', CoinPurchase::PLAY_REPORT_SIDELOAD_TEST))
            ->where('mode', $mode)
            ->get()
            ->keyBy('id');

        $reserved = $this->reservedByPurchase($purchases);
        $qualifying = 0;
        $playQualifying = 0;
        $retained = 0;
        $lost = 0;
        $refunded = 0;
        $counted = [];
        $pendingDispute = false;
        $pendingChangedAt = null;

        foreach ($purchases as $purchase) {
            $net = max(0, (int) $purchase->amount_minor - (int) $purchase->refunded_minor);
            $refunded += (int) $purchase->refunded_minor;
            $dispute = $purchase->dispute_status;

            if ($dispute === 'lost') {
                $lost += $net;

                continue;
            }
            $retained += $net;
            if ($dispute === null || $dispute === 'won') {
                $contribution = max(0, $net - ($reserved[$purchase->getKey()] ?? 0));
                if ($contribution > 0) {
                    $qualifying += $contribution;
                    if ($purchase->provider === CoinPurchase::PROVIDER_GOOGLE_PLAY) {
                        $playQualifying += $contribution;
                    }
                    $counted[] = (int) $purchase->getKey();
                }
            } elseif (in_array($dispute, [...self::OPEN_DISPUTES, 'closed'], true)) {
                $pendingDispute = true;
                if ($purchase->updated_at !== null && ($pendingChangedAt === null || $purchase->updated_at->greaterThan($pendingChangedAt))) {
                    $pendingChangedAt = $purchase->updated_at;
                }
            }
        }

        return new QualificationResult($qualifying, $retained, $counted, $lost, $refunded, $pendingDispute, $pendingChangedAt, $playQualifying);
    }

    /** @throws ReferralEvaluationDeferred */
    private function expectedMode(): string
    {
        if (app()->isProduction()) {
            return 'live';
        }

        return $this->razorpay->mode() ?? throw new ReferralEvaluationDeferred('Razorpay mode is not determinable.');
    }

    /**
     * Pending admin refunds hold part of a purchase back until Razorpay answers.
     *
     * @param  Collection<int, CoinPurchase>  $purchases
     * @return array<int, int>
     */
    private function reservedByPurchase($purchases): array
    {
        if ($purchases->isEmpty()) {
            return [];
        }
        $reserved = [];
        $refunds = CoinPurchaseRefund::query()
            ->whereIn('coin_purchase_id', $purchases->keys())
            ->whereIn('status', [CoinPurchaseRefund::CREATING, CoinPurchaseRefund::UNKNOWN, CoinPurchaseRefund::REQUESTED])
            ->get();
        foreach ($refunds as $refund) {
            $purchase = $purchases->get($refund->coin_purchase_id);
            if ($purchase !== null && $refund->isReserved($purchase)) {
                $reserved[$purchase->getKey()] = ($reserved[$purchase->getKey()] ?? 0) + (int) $refund->amount_minor;
            }
        }

        return $reserved;
    }
}
