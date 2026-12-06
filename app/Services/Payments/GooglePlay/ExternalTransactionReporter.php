<?php

declare(strict_types=1);

namespace App\Services\Payments\GooglePlay;

use App\Models\CoinPurchase;

/**
 * Contract for reporting Android Razorpay purchases to Google Play (androidpublisher v3 externalTransactions).
 * Dormant: the OAuth and HTTP call are intentionally not implemented until enrolment, a service account and the
 * pre-tax / tax split policy exist.
 */
final class ExternalTransactionReporter
{
    public function isConfigured(): bool
    {
        return config('services.google_play.alternative_billing_enrolled') === true
            && trim((string) config('services.google_play.package_name')) !== ''
            && trim((string) config('services.google_play.service_account_json')) !== '';
    }

    /**
     * Request body for `applications.externalTransactions.createexternaltransaction`.
     *
     * @return array<string, mixed>
     */
    public function requestBody(CoinPurchase $purchase, int $preTaxMicros, int $taxMicros): array
    {
        $currency = strtoupper($purchase->currency);

        return [
            'originalPreTaxAmount' => ['priceMicros' => (string) $preTaxMicros, 'currency' => $currency],
            'originalTaxAmount' => ['priceMicros' => (string) $taxMicros, 'currency' => $currency],
            'transactionTime' => ($purchase->paid_at ?? now())->utc()->format('Y-m-d\TH:i:s\Z'),
            'oneTimeTransaction' => ['externalTransactionToken' => (string) $purchase->play_external_transaction_token],
            'userTaxAddress' => ['regionCode' => 'IN'],
        ];
    }

    /** Sideload test orders (and any order without a Play token) are never reported to Google Play. */
    public function shouldReport(CoinPurchase $purchase): bool
    {
        return $purchase->play_report_status !== CoinPurchase::PLAY_REPORT_SIDELOAD_TEST
            && $purchase->getRawOriginal('play_external_transaction_token') !== null;
    }

    /** @throws GooglePlayReportingNotConfigured */
    public function report(CoinPurchase $purchase): void
    {
        if (! $this->shouldReport($purchase)) {
            return;
        }

        throw new GooglePlayReportingNotConfigured;
    }
}
