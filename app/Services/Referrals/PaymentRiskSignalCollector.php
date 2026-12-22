<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Models\CoinPurchase;
use App\Models\UserRiskSignal;
use App\Services\Payments\RazorpayClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads the payer's UPI id, contact and email for one Razorpay payment from the gateway (the webhook drops them) and
 * keeps only hashes. Makes an HTTP call, so it never runs inside a database transaction. Best effort: never throws and
 * never logs or stores a raw value.
 */
final class PaymentRiskSignalCollector
{
    /** A payment is fetched once; a payment with no usable payer data is not fetched again for a week. */
    private const ATTEMPT_TTL_DAYS = 7;

    public function __construct(
        private readonly RazorpayClient $razorpay,
        private readonly UserRiskSignalRecorder $recorder,
    ) {}

    public function collect(CoinPurchase $purchase): void
    {
        try {
            if (! $this->mayCollect($purchase)) {
                return;
            }
            $cacheKey = 'referral:payment-signals:'.$purchase->getKey();
            if (Cache::has($cacheKey)) {
                return;
            }

            $payment = $this->razorpay->fetchPayment((string) $purchase->provider_payment_id);
            if (isset($payment['id']) && $payment['id'] !== $purchase->provider_payment_id) {
                return;
            }

            $userId = (int) $purchase->user_id;
            $purchaseId = (int) $purchase->getKey();
            $vpa = $payment['vpa'] ?? ($payment['upi']['vpa'] ?? null);
            foreach ([
                UserRiskSignal::PAY_VPA => $vpa,
                UserRiskSignal::PAY_CONTACT => $payment['contact'] ?? null,
                UserRiskSignal::PAY_EMAIL => $payment['email'] ?? null,
            ] as $kind => $value) {
                if (is_string($value) && $value !== '') {
                    $this->recorder->record($userId, $kind, $value, $purchaseId);
                }
            }
            Cache::put($cacheKey, true, now()->addDays(self::ATTEMPT_TTL_DAYS));
        } catch (Throwable $exception) {
            // Class only: gateway error text must not carry payer data into the log.
            Log::warning('Payment risk signals could not be collected.', ['purchase_id' => $purchase->getKey(), 'error' => $exception::class]);
        }
    }

    private function mayCollect(CoinPurchase $purchase): bool
    {
        // The call must never sit inside a transaction (it holds locks while waiting for Razorpay). The test harness wraps
        // every test in one, so tests are exempt.
        if (DB::transactionLevel() > 0 && ! app()->runningUnitTests()) {
            return false;
        }
        if ($purchase->provider !== 'razorpay' || $purchase->provider_payment_id === null || $purchase->user_id === null || ! $purchase->isCredited()) {
            return false;
        }
        $mode = $this->razorpay->mode();
        if ($mode === null) {
            return false;
        }

        return $purchase->mode === null || $purchase->mode === $mode;
    }
}
