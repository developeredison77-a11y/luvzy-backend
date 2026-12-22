<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SmsSendLog;
use Illuminate\Console\Command;

/**
 * Safety net: a sent SMS still pending after 72 hours will not get a delivery report any more (webhook not configured,
 * report lost), so it is recorded as unknown instead of looking in flight forever. Idempotent; logs counts only.
 */
final class ExpireStaleSmsDelivery extends Command
{
    protected $signature = 'sms:expire-stale-delivery {--hours=72 : Age after which a pending delivery becomes unknown}';

    protected $description = 'Mark sent SMS whose delivery report is still pending after 72 hours as unknown';

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $cutoff = now()->subHours($hours);
        $marked = 0;

        SmsSendLog::query()
            ->where('status', 'sent')->where('delivery_status', 'pending')->where('created_at', '<', $cutoff)
            ->chunkById(500, function ($rows) use (&$marked): void {
                $marked += SmsSendLog::query()
                    ->whereIn('id', $rows->pluck('id')->all())
                    ->where('delivery_status', 'pending')
                    ->update(['delivery_status' => 'unknown', 'delivery_failed_reason' => 'no_report_in_time', 'updated_at' => now()]);
            });

        $this->info("Marked {$marked} stale pending SMS deliveries as unknown.");

        return self::SUCCESS;
    }
}
