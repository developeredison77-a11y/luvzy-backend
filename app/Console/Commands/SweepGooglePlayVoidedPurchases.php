<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Payments\GooglePlay\GooglePlayClient;
use App\Services\Payments\GooglePlay\GooglePlayVoidedPurchaseService;
use Illuminate\Console\Command;

final class SweepGooglePlayVoidedPurchases extends Command
{
    protected $signature = 'payments:sweep-google-play-voided {--days= : Look-back window in days (default: services.google_play.voided_lookback_days)}';

    protected $description = 'Claw back coins for Google Play purchases that Google voided (refunds and chargebacks)';

    public function handle(GooglePlayClient $client, GooglePlayVoidedPurchaseService $voided): int
    {
        // Credentials, not the billing switch: voids of earlier purchases must still claw back after billing is switched off.
        if (! $client->hasCredentials()) {
            $this->info('Google Play credentials are not configured; nothing was swept.');

            return self::SUCCESS;
        }

        $days = $this->option('days');
        $counts = $voided->sweep(is_numeric($days) ? (int) $days : null);

        $this->info("Google Play voided purchases: seen {$counts['seen']}, applied {$counts['applied']}, already applied {$counts['deduped']}, unmatched {$counts['unmatched']}, deferred {$counts['deferred']}, errors {$counts['errors']}.");

        if ($counts['api_failed']) {
            $this->error('The Google Play voided-purchases report could not be read; an operator alert was raised.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
