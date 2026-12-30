<?php

declare(strict_types=1);

namespace App\Services\Payments\GooglePlay;

use App\Models\CoinPurchase;
use App\Services\Payments\RefundSettlementService;
use Throwable;

/**
 * Daily sweep of Google Play's voided-purchases report (refunds, chargebacks, cancellations). Each void is matched to our
 * Google Play row and applied through {@see RefundSettlementService::applyProcessedRefund()} with a stable refund id
 * (`gpv:<orderId>`), so a re-run never claws back twice. We only sell quantity 1, so every void is a full refund.
 * Purchase tokens are hashed for matching and never logged.
 */
final class GooglePlayVoidedPurchaseService
{
    private const PAGE_SIZE = 1000;

    public function __construct(
        private readonly GooglePlayClient $client,
        private readonly RefundSettlementService $refunds,
    ) {}

    /** @return array{seen:int,applied:int,deduped:int,unmatched:int,deferred:int,errors:int,api_failed:bool} */
    public function sweep(?int $lookbackDays = null, int $maxPages = 50): array
    {
        $counts = ['seen' => 0, 'applied' => 0, 'deduped' => 0, 'unmatched' => 0, 'deferred' => 0, 'errors' => 0, 'api_failed' => false];
        // Google keeps 30 days of voids; asking for exactly 30 days can be refused, so the window starts 10 minutes inside it.
        $days = max(1, min(30, $lookbackDays ?? (int) config('services.google_play.voided_lookback_days', 30)));
        $startMillis = now()->subDays($days)->addMinutes(10)->getTimestampMs();

        $pageToken = null;
        for ($page = 0; $page < max(1, $maxPages); $page++) {
            $query = ['type' => 0, 'startTime' => $startMillis, 'pageSelection.maxResults' => self::PAGE_SIZE];
            if ($pageToken !== null) {
                $query['pageSelection.token'] = $pageToken;
            }

            try {
                $body = $this->client->listVoidedPurchases($query);
            } catch (GooglePlayApiException $exception) {
                $counts['errors']++;
                $counts['api_failed'] = true;
                logger()->warning('Google Play voided-purchases sweep stopped on an API error.', ['code' => $exception->errorCode, 'retryable' => $exception->isRetryable()]);
                PlayAlerts::raiseOnce(PlayAlerts::VOID_SWEEP_FAILED);

                break;
            }

            $entries = $body['voidedPurchases'] ?? [];
            foreach (is_array($entries) ? $entries : [] as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $counts['seen']++;
                $this->handle($entry, $counts);
            }

            $next = $body['tokenPagination']['nextPageToken'] ?? null;
            if (! is_string($next) || $next === '') {
                break;
            }
            $pageToken = $next;
        }

        return $counts;
    }

    /**
     * @param  array<string,mixed>  $entry
     * @param  array<string,int|bool>  $counts
     */
    private function handle(array $entry, array &$counts): void
    {
        $token = is_string($entry['purchaseToken'] ?? null) ? $entry['purchaseToken'] : '';
        $orderId = is_string($entry['orderId'] ?? null) ? $entry['orderId'] : '';
        $hash = $token !== '' ? hash('sha256', $token) : null;

        $row = null;
        if ($hash !== null) {
            $row = CoinPurchase::query()->where('provider', CoinPurchase::PROVIDER_GOOGLE_PLAY)->where('play_purchase_token_hash', $hash)->first();
        }
        if ($row === null && $orderId !== '') {
            $row = CoinPurchase::query()->where('provider', CoinPurchase::PROVIDER_GOOGLE_PLAY)->where('provider_payment_id', $orderId)->first();
        }
        if ($row === null) {
            $counts['unmatched']++;
            logger()->warning('Google Play voided purchase matches no local purchase.', ['order_id' => $orderId]);
            PlayAlerts::unmatchedVoid($orderId !== '' ? 'order:'.$orderId : ($hash !== null ? 'token:'.$hash : ''));

            return;
        }

        $refundId = 'gpv:'.($orderId !== '' ? $orderId : substr((string) $hash, 0, 40));

        try {
            $result = $this->refunds->applyProcessedRefund($row, $refundId, (int) $row->amount_minor);
        } catch (Throwable $exception) {
            $counts['errors']++;
            logger()->warning('Applying a Google Play voided purchase failed.', ['purchase_id' => $row->getKey(), 'exception' => $exception::class]);

            return;
        }

        if ($result === RefundSettlementService::DEFERRED) {
            $counts['deferred']++;
        } elseif ($result === 'duplicate_refund') {
            $counts['deduped']++;
        } else {
            $counts['applied']++;
        }
    }
}
