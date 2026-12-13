<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Keeps only recent member notifications (`user_notifications`): rows older than --days (default 15) are deleted,
 * read or unread, system or campaign. Campaign delivery numbers are stored on the campaign and its runs, so admin
 * statistics are unaffected. Delivery rows (`notification_deliveries`, the push statistics) are kept longer:
 * --delivery-days (default 90). Deletes in small id-ordered batches so a large backlog never locks the table for long.
 */
final class PruneOldNotifications extends Command
{
    protected $signature = 'notifications:prune {--days=15 : Keep notifications from this many most recent days} {--delivery-days=90 : Keep delivery statistics rows for this many days}';

    protected $description = 'Delete member notifications (15 days) and delivery statistics rows (90 days) older than the retention period';

    private const BATCH = 1000;

    public function handle(): int
    {
        $days = (int) $this->option('days');
        if ($days < 1) {
            $this->error('--days must be 1 or more.');

            return self::INVALID;
        }

        $deliveryDays = (int) $this->option('delivery-days');
        if ($deliveryDays < 1) {
            $this->error('--delivery-days must be 1 or more.');

            return self::INVALID;
        }

        $cutoff = now()->subDays($days);
        $deleted = 0;
        do {
            // Old rows have the lowest ids, so this stops scanning as soon as it has a batch.
            $ids = DB::table('user_notifications')->where('created_at', '<', $cutoff)->orderBy('id')->limit(self::BATCH)->pluck('id');
            if ($ids->isNotEmpty()) {
                $deleted += DB::table('user_notifications')->whereIn('id', $ids->all())->delete();
            }
        } while ($ids->count() === self::BATCH);

        $deliveryCutoff = now()->subDays($deliveryDays);
        $deliveries = 0;
        do {
            $ids = DB::table('notification_deliveries')->where('created_at', '<', $deliveryCutoff)->orderBy('id')->limit(self::BATCH)->pluck('id');
            if ($ids->isNotEmpty()) {
                $deliveries += DB::table('notification_deliveries')->whereIn('id', $ids->all())->delete();
            }
        } while ($ids->count() === self::BATCH);

        $this->info("Removed {$deleted} notifications older than {$days} days (before {$cutoff->toDateTimeString()}) and {$deliveries} delivery rows older than {$deliveryDays} days.");

        return self::SUCCESS;
    }
}
