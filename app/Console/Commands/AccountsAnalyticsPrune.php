<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AccountsAnalyticsPrune extends Command
{
    protected $signature = 'accounts-analytics:prune {--sync-log-days=90 : Keep sync logs this many days} {--sms-log-days=365 : Keep SMS send logs this many days}';

    protected $description = 'Delete old accounts analytics sync logs and SMS send logs.';

    public function handle(): int
    {
        $syncDays = $this->days('sync-log-days');
        $smsDays = $this->days('sms-log-days');
        if ($syncDays === null || $smsDays === null) {
            $this->error('The day options must be whole numbers of at least 1.');

            return self::FAILURE;
        }

        $this->info('Removed '.$this->prune('account_analytics_sync_logs', $syncDays).' sync log(s).');
        // The SMS log table belongs to the APITxT workstream and may not exist yet.
        if (Schema::hasTable('sms_send_logs')) {
            $this->info('Removed '.$this->prune('sms_send_logs', $smsDays).' SMS send log(s).');
        }

        return self::SUCCESS;
    }

    private function days(string $option): ?int
    {
        $value = (string) $this->option($option);

        return ctype_digit($value) && (int) $value >= 1 ? (int) $value : null;
    }

    private function prune(string $table, int $days): int
    {
        $cutoff = now()->subDays($days);
        $total = 0;
        do {
            $deleted = DB::table($table)->where('created_at', '<', $cutoff)->limit(5000)->delete();
            $total += $deleted;
        } while ($deleted >= 5000);

        return $total;
    }
}
