<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CoinPurchase;
use App\Services\Payments\GooglePlay\ExternalTransactionReporter;
use Illuminate\Console\Command;

/** Dormant: counts Android purchases waiting to be reported to Google Play. Not scheduled; never changes rows yet. */
final class ReportPlayExternalTransactions extends Command
{
    protected $signature = 'payments:report-play-external-transactions';

    protected $description = 'Report pending Android coin purchases to Google Play as external transactions';

    public function handle(ExternalTransactionReporter $reporter): int
    {
        $pending = CoinPurchase::query()->where('play_report_status', 'pending')->count();
        $this->info("Pending Google Play reports: {$pending}");

        if (! $reporter->isConfigured()) {
            $this->warn('Google Play reporting is not configured (alternative billing enrolment, package name and service account are required). Nothing was reported.');

            return self::FAILURE;
        }

        $this->warn('Google Play reporting is not implemented yet. Nothing was reported.');

        return self::FAILURE;
    }
}
