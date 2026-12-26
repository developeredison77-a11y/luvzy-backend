<?php

declare(strict_types=1);

namespace App\Services\Payments\GooglePlay;

use App\Models\CoinPurchase;
use App\Models\PaymentAlert;
use App\Services\Admin\CoinRevenueSettingsService;
use App\Support\ClientPlatform;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Reports Android Razorpay purchases (India user choice billing) to Google Play as external transactions
 * (androidpublisher v3 externalTransactions.createexternaltransaction). Only live Razorpay rows with a Play token are
 * reported; test-mode, sideload-test, website and google_play-provider rows never are.
 */
final class ExternalTransactionReporter
{
    public const ERROR_MISSING_REGION = 'missing_tax_region';

    public const ERROR_MISSING_TAX_SETTINGS = 'missing_tax_settings';

    public function __construct(
        private readonly GooglePlayClient $client,
        private readonly CoinRevenueSettingsService $settings,
    ) {}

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
    public function requestBody(CoinPurchase $purchase, int $preTaxMicros, int $taxMicros, ?string $administrativeArea = null): array
    {
        $currency = strtoupper($purchase->currency);
        $address = ['regionCode' => 'IN'];
        if ($administrativeArea !== null && $administrativeArea !== '') {
            $address['administrativeArea'] = $administrativeArea;
        }

        return [
            'originalPreTaxAmount' => ['priceMicros' => (string) $preTaxMicros, 'currency' => $currency],
            'originalTaxAmount' => ['priceMicros' => (string) $taxMicros, 'currency' => $currency],
            'transactionTime' => ($purchase->paid_at ?? now())->utc()->format('Y-m-d\TH:i:s\Z'),
            'oneTimeTransaction' => ['externalTransactionToken' => (string) $purchase->play_external_transaction_token],
            'userTaxAddress' => $address,
        ];
    }

    /**
     * Whether the sale-tax percentage AND the sale-tax basis (inclusive or exclusive) are configured for the purchase's paid_at.
     * Without both the split is unknown and nothing is sent to Google (an unset basis is never guessed). A percentage of 0 is a
     * configured value.
     */
    public function taxSettingsConfigured(CoinPurchase $purchase): bool
    {
        $at = Carbon::instance($purchase->paid_at ?? now());
        $percent = $this->settings->currentValue('tax.customer_sale_percent', null, $at);
        $basis = $this->settings->currentValue('tax.customer_sale_basis', null, $at);

        return ((is_string($percent) && trim($percent) !== '') || is_int($percent))
            && in_array($basis, ['inclusive', 'exclusive'], true);
    }

    /**
     * Pre-tax / tax split of what the member paid, in micros, with integer math only. Inclusive: the amount contains the tax.
     * Exclusive: the amount is pre-tax and the tax is added on top. Only called once taxSettingsConfigured() is true, so the
     * basis is always one of the two.
     *
     * @return array{0: int, 1: int} [preTaxMicros, taxMicros]
     */
    public function splitMicros(CoinPurchase $purchase): array
    {
        $at = Carbon::instance($purchase->paid_at ?? now());
        $percent = $this->settings->currentValue('tax.customer_sale_percent', null, $at);
        $basis = $this->settings->currentValue('tax.customer_sale_basis', null, $at);
        $rateBps = $this->rateBps($percent);
        $total = (int) $purchase->amount_minor * 10_000;

        if ($rateBps === 0) {
            return [$total, 0];
        }
        if ($basis === 'exclusive') {
            return [$total, intdiv($total * $rateBps + 5_000, 10_000)];
        }
        $denominator = 10_000 + $rateBps;
        $preTax = intdiv($total * 10_000 + intdiv($denominator, 2), $denominator);

        return [$preTax, $total - $preTax];
    }

    /** Sideload test orders, test-mode rows and anything without a Play token are never reported to Google Play. */
    public function shouldReport(CoinPurchase $purchase): bool
    {
        if ($purchase->provider !== 'razorpay' || $purchase->mode !== 'live') {
            return false;
        }
        if ($purchase->platform === null || $purchase->platform === ClientPlatform::WEBSITE) {
            return false;
        }
        if ($purchase->getRawOriginal('play_external_transaction_token') === null) {
            return false;
        }
        if ((int) $purchase->play_report_attempts >= $this->maxAttempts()) {
            return false;
        }
        if ($purchase->play_report_status === 'pending') {
            return true;
        }

        // A row blocked only for a missing setting is retried once the owner configures it.
        if ($purchase->play_report_status !== 'failed') {
            return false;
        }

        return match ($purchase->play_report_error) {
            self::ERROR_MISSING_REGION => $this->administrativeArea($purchase) !== null,
            self::ERROR_MISSING_TAX_SETTINGS => $this->taxSettingsConfigured($purchase),
            default => false,
        };
    }

    /** Reports one purchase. Never throws for API problems: the outcome is stored on the row. */
    public function report(CoinPurchase $purchase): void
    {
        if (! $this->shouldReport($purchase)) {
            return;
        }

        $area = $this->administrativeArea($purchase);
        if ($area === null) {
            $this->fail($purchase, self::ERROR_MISSING_REGION, countAttempt: false);

            return;
        }

        if (! $this->taxSettingsConfigured($purchase)) {
            // Never guess a tax split: nothing is sent to Google until the owner sets the sale-tax percentage.
            $this->fail($purchase, self::ERROR_MISSING_TAX_SETTINGS, countAttempt: false);

            return;
        }

        $externalId = 'lvz_cp_'.$purchase->getKey();

        [$preTax, $tax] = $this->splitMicros($purchase);
        try {
            $body = $this->requestBody($purchase, $preTax, $tax, $area);
        } catch (Throwable) {
            $this->fail($purchase, 'token_unreadable');

            return;
        }

        try {
            $this->client->createExternalTransaction($externalId, $body);
        } catch (GooglePlayApiException $exception) {
            if ($exception->isConflict()) {
                try {
                    $this->client->getExternalTransaction($externalId);
                } catch (GooglePlayApiException $confirm) {
                    $this->handleError($purchase, $confirm);

                    return;
                }
                $this->markReported($purchase, $externalId);

                return;
            }
            $this->handleError($purchase, $exception);

            return;
        }

        $this->markReported($purchase, $externalId);
    }

    private function markReported(CoinPurchase $purchase, string $externalId): void
    {
        $purchase->forceFill([
            'play_report_status' => 'reported',
            'play_reported_at' => now(),
            'play_external_transaction_id' => $externalId,
            'play_report_error' => null,
        ])->save();
    }

    private function handleError(CoinPurchase $purchase, GooglePlayApiException $exception): void
    {
        if ($exception->isRetryable()) {
            $attempts = (int) $purchase->play_report_attempts + 1;
            if ($attempts >= $this->maxAttempts()) {
                $this->fail($purchase, $exception->errorCode);

                return;
            }
            $purchase->forceFill([
                'play_report_attempts' => $attempts,
                'play_report_error' => mb_substr($exception->errorCode, 0, 255),
            ])->save();

            return;
        }

        $this->fail($purchase, $exception->errorCode);
    }

    private function fail(CoinPurchase $purchase, string $code, bool $countAttempt = true): void
    {
        $purchase->forceFill([
            'play_report_status' => 'failed',
            'play_report_attempts' => (int) $purchase->play_report_attempts + ($countAttempt ? 1 : 0),
            'play_report_error' => mb_substr($code, 0, 255),
        ])->save();
        $this->alert($purchase);
    }

    /** One open or acknowledged alert per purchase. */
    private function alert(CoinPurchase $purchase): void
    {
        if ($purchase->user_id === null) {
            return;
        }
        $exists = PaymentAlert::query()
            ->where('rule', 'play_report_failed')
            ->where('coin_purchase_id', $purchase->getKey())
            ->whereIn('status', [PaymentAlert::OPEN, PaymentAlert::ACKNOWLEDGED])
            ->exists();
        if ($exists) {
            return;
        }
        PaymentAlert::query()->create([
            'user_id' => (int) $purchase->user_id, 'coin_purchase_id' => $purchase->getKey(), 'rule' => 'play_report_failed', 'count' => 1,
            'window_minutes' => 60, 'status' => PaymentAlert::OPEN, 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
    }

    /**
     * Indian state for `userTaxAddress.administrativeArea`. LUVZY collects no state (only a city), so the only source is
     * the owner-configured fallback; there is deliberately no guess.
     */
    private function administrativeArea(CoinPurchase $purchase): ?string
    {
        $fallback = trim((string) config('services.google_play.external_tx_admin_area_fallback'));

        return $fallback !== '' ? $fallback : null;
    }

    private function maxAttempts(): int
    {
        return max(1, (int) config('services.google_play.report_max_attempts', 20));
    }

    /** Percentage with up to 2 decimals as basis points ("18" and "18.00" are 1800); anything else is 0. */
    private function rateBps(mixed $percent): int
    {
        if (! is_string($percent) && ! is_int($percent)) {
            return 0;
        }
        if (preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', trim((string) $percent), $match) !== 1) {
            return 0;
        }

        return (int) $match[1] * 100 + (int) str_pad($match[2] ?? '', 2, '0');
    }
}
