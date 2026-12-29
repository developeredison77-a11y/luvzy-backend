<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CoinPurchase;
use App\Models\PaymentAlert;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Payments\GooglePlay\GooglePlayClient;
use App\Services\Payments\GooglePlay\GooglePlayPurchaseService;
use Illuminate\Console\Command;
use Throwable;

final class ReconcileGooglePlayPurchases extends Command
{
    protected $signature = 'payments:reconcile-google-play {--limit=100 : Maximum rows handled per category and run}';

    protected $description = 'Settle pending Google Play purchases, retry unconsumed credits and expire abandoned Play orders';

    public function handle(GooglePlayPurchaseService $play, CoinPurchaseService $purchases, GooglePlayClient $client): int
    {
        // Credentials, not the billing switch: purchases already paid for must still settle after billing is switched off.
        if (! $client->hasCredentials()) {
            $this->info('Google Play credentials are not configured; nothing was reconciled.');

            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));
        $reconciled = 0;
        $credited = 0;
        $alerted = 0;
        $consumed = 0;
        $expired = 0;
        $errors = 0;

        $processing = CoinPurchase::query()
            ->where('provider', CoinPurchase::PROVIDER_GOOGLE_PLAY)
            ->where('status', CoinPurchase::PROCESSING)
            ->whereNotNull('play_purchase_token_hash')
            ->where('created_at', '>=', now()->subDays(4))
            ->orderBy('id')
            ->limit($limit)
            ->get();
        foreach ($processing as $row) {
            try {
                $result = $play->reconcile($row);
                $reconciled++;
                $fresh = $result['purchase'] ?? $row;
                if ($fresh !== null && $fresh->isCredited()) {
                    $credited++;
                } elseif (in_array($result['outcome'], ['order_closed', 'test_purchase_refused', 'live_purchase_refused'], true)) {
                    // Refused for good (the row was expired): nothing is delayed, so no play_grant_delayed alert.
                } elseif ($row->created_at !== null && $row->created_at->lte(now()->subHour()) && $this->flagDelayed($row)) {
                    $alerted++;
                }
            } catch (Throwable $exception) {
                $errors++;
                logger()->warning('Google Play reconciliation failed for a purchase.', ['purchase_id' => $row->getKey(), 'exception' => $exception::class]);
            }
        }

        $unconsumed = CoinPurchase::query()
            ->where('provider', CoinPurchase::PROVIDER_GOOGLE_PLAY)
            ->whereIn('status', [CoinPurchase::PAID, CoinPurchase::PARTIALLY_REFUNDED]) // A refunded purchase is not consumed.
            ->whereNotNull('play_purchase_token_hash')
            ->whereNull('play_consumed_at')
            ->where('paid_at', '>=', now()->subDays(3)) // Older ones are left alone: Google's own policy applies.
            ->orderBy('id')
            ->limit($limit)
            ->get();
        foreach ($unconsumed as $row) {
            try {
                if ($play->consumeIfNeeded($row)) {
                    $consumed++;
                }
            } catch (Throwable $exception) {
                $errors++;
                logger()->warning('Google Play consume retry failed for a purchase.', ['purchase_id' => $row->getKey(), 'exception' => $exception::class]);
            }
        }

        $abandoned = CoinPurchase::query()
            ->where('provider', CoinPurchase::PROVIDER_GOOGLE_PLAY)
            ->where('status', CoinPurchase::CREATED)
            ->whereNull('play_purchase_token_hash')
            ->where('created_at', '<=', now()->subDays(3))
            ->orderBy('id')
            ->limit($limit)
            ->get();
        foreach ($abandoned as $row) {
            try {
                if ($purchases->expireIfUncredited($row)) {
                    $expired++;
                }
            } catch (Throwable $exception) {
                $errors++;
                logger()->warning('Google Play order expiry failed for a purchase.', ['purchase_id' => $row->getKey(), 'exception' => $exception::class]);
            }
        }

        $this->info("Google Play: reconciled {$reconciled} (credited {$credited}, delayed alerts {$alerted}), consumed {$consumed}, expired {$expired}, errors {$errors}.");

        return self::SUCCESS;
    }

    /** One open or acknowledged alert per purchase; returns whether a new one was created. */
    private function flagDelayed(CoinPurchase $row): bool
    {
        if ($row->user_id === null) {
            return false;
        }
        $exists = PaymentAlert::query()
            ->where('rule', 'play_grant_delayed')
            ->where('coin_purchase_id', $row->getKey())
            ->whereIn('status', [PaymentAlert::OPEN, PaymentAlert::ACKNOWLEDGED])
            ->exists();
        if ($exists) {
            return false;
        }
        PaymentAlert::query()->create([
            'user_id' => (int) $row->user_id, 'coin_purchase_id' => $row->getKey(), 'rule' => 'play_grant_delayed', 'count' => 1,
            'window_minutes' => 60, 'status' => PaymentAlert::OPEN, 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);

        return true;
    }
}
