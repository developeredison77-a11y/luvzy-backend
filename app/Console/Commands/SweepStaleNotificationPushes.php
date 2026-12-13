<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\SendNotificationPush;
use App\Models\NotificationDelivery;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Safety net: a push row still `queued` or `sending` after an hour will never be sent (lost job, killed worker), so it is
 * recorded as failed with fcm_error `stale` instead of looking in flight forever. A campaign row still `queued` that was
 * never dispatched again (its queued_at still equals its created_at) gets one more dispatch and a fresh clock first; only
 * a second stale period fails it. Campaign rows that are still being re-dispatched by their run are far younger than an hour.
 */
final class SweepStaleNotificationPushes extends Command
{
    protected $signature = 'notifications:sweep-stale-pushes {--minutes=60 : Age after which an unsent push is failed}';

    protected $description = 'Re-dispatch lost campaign pushes once, then mark pushes stuck in queued/sending for over an hour as failed (stale)';

    public function handle(): int
    {
        $minutes = max(1, (int) $this->option('minutes'));
        $cutoff = now()->subMinutes($minutes);

        $redispatched = 0;
        NotificationDelivery::query()
            ->where('source', NotificationDelivery::SOURCE_CAMPAIGN)
            ->where('push_status', NotificationDelivery::PUSH_QUEUED)
            ->where('updated_at', '<', $cutoff)
            ->where('queued_at', '<', $cutoff)
            ->whereColumn('queued_at', '<=', 'created_at')
            ->chunkById(500, function (Collection $rows) use (&$redispatched): void {
                $ids = $rows->pluck('id')->map(fn ($id): int => (int) $id)->all();
                NotificationDelivery::query()->whereIn('id', $ids)->update(['queued_at' => now(), 'updated_at' => now()]);
                foreach (array_chunk($ids, SendNotificationPush::CAMPAIGN_BATCH) as $group) {
                    try {
                        SendNotificationPush::dispatch($group, NotificationDelivery::SOURCE_CAMPAIGN);
                        $redispatched += count($group);
                    } catch (Throwable $exception) {
                        report($exception); // The clock was restarted: a second stale period fails these rows.
                    }
                }
            });

        $marked = NotificationDelivery::query()
            ->whereIn('push_status', [NotificationDelivery::PUSH_QUEUED, NotificationDelivery::PUSH_SENDING])
            ->where('updated_at', '<', $cutoff)
            ->where(fn ($query) => $query->whereNull('queued_at')->orWhere('queued_at', '<', $cutoff))
            ->update(['push_status' => NotificationDelivery::PUSH_FAILED, 'fcm_error' => 'stale', 'failed_at' => now(), 'updated_at' => now()]);

        $this->info("Re-dispatched {$redispatched} lost campaign pushes.");
        $this->info("Marked {$marked} stale pushes as failed.");

        return self::SUCCESS;
    }
}
