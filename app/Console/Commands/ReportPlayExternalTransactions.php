<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CoinPurchase;
use App\Services\Payments\GooglePlay\ExternalTransactionReporter;
use App\Services\Payments\GooglePlay\GooglePlayClient;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

final class ReportPlayExternalTransactions extends Command
{
    /** Most rows blocked by a missing setting that one run looks at, so they can never fill the whole window. */
    private const BLOCKED_SCAN_CAP = 500;

    protected $signature = 'payments:report-play-external-transactions {--limit=100 : Maximum rows handled per run}';

    protected $description = 'Report live Android Razorpay coin purchases to Google Play as external transactions';

    public function handle(ExternalTransactionReporter $reporter, GooglePlayClient $client): int
    {
        if (config('services.google_play.alternative_billing_enrolled') !== true || ! $client->isConfigured()) {
            $this->info('Google Play external transaction reporting is not enrolled or configured; nothing was reported.');

            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));
        $reported = 0;
        $processed = 0;
        $failed = 0;
        $errors = 0;

        // Pending rows always go first. Rows blocked by a missing setting (failed) only use what is left of the window, and
        // only a capped number of them is looked at, so a pile of blocked rows can never starve a pending one.
        $groups = [
            fn () => $this->candidates()->where('play_report_status', 'pending')->orderBy('id')->limit($limit * 3)->get(),
            fn () => $this->candidates()->where('play_report_status', 'failed')
                ->whereIn('play_report_error', [ExternalTransactionReporter::ERROR_MISSING_REGION, ExternalTransactionReporter::ERROR_MISSING_TAX_SETTINGS])
                ->orderBy('id')->limit(self::BLOCKED_SCAN_CAP)->get(),
        ];

        foreach ($groups as $load) {
            if ($processed >= $limit) {
                break;
            }
            foreach ($load() as $row) {
                if ($processed >= $limit) {
                    break;
                }
                if (! $reporter->shouldReport($row)) {
                    continue;
                }
                $processed++;
                try {
                    $reporter->report($row);
                    $status = $row->fresh()?->play_report_status;
                    $reported += $status === 'reported' ? 1 : 0;
                    $failed += $status === 'failed' ? 1 : 0;
                } catch (Throwable $exception) {
                    $errors++;
                    logger()->warning('Google Play external transaction report crashed.', ['purchase_id' => $row->getKey(), 'exception' => $exception::class]);
                }
            }
        }

        $this->info("Google Play external transactions: processed {$processed}, reported {$reported}, failed {$failed}, errors {$errors}.");

        return self::SUCCESS;
    }

    /** @return Builder<CoinPurchase> */
    private function candidates(): Builder
    {
        return CoinPurchase::query()
            ->where('provider', 'razorpay')
            ->where('mode', 'live')
            ->where('play_report_attempts', '<', max(1, (int) config('services.google_play.report_max_attempts', 20)))
            ->whereNotNull('play_external_transaction_token');
    }
}
