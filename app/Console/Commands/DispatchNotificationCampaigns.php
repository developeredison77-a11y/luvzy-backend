<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\DeliverNotificationCampaign;
use App\Models\NotificationCampaign;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class DispatchNotificationCampaigns extends Command
{
    protected $signature = 'notifications:dispatch-campaigns';

    protected $description = 'Queue due notification campaign runs (in-app and push); expire campaigns past their expiry';

    public function handle(): int
    {
        NotificationCampaign::query()->where('status', 'scheduled')->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', now('UTC'))->orderBy('id')->chunkById(100, function ($campaigns): void {
                foreach ($campaigns as $campaign) {
                    DB::transaction(function () use ($campaign): void {
                        $locked = NotificationCampaign::query()->lockForUpdate()->find($campaign->id);
                        if (! $locked || $locked->status !== 'scheduled' || ! $locked->next_run_at || $locked->next_run_at->isFuture()) {
                            return;
                        }
                        if ($locked->expires_at !== null && $locked->expires_at->lessThanOrEqualTo(now())) {
                            // Past its expiry: no run is created, and no further daily run either.
                            $locked->forceFill(['status' => 'expired', 'next_run_at' => null])->save();

                            return;
                        }
                        $runAt = $locked->next_run_at;
                        $run = $locked->runs()->firstOrCreate(['scheduled_for' => $runAt], ['status' => 'queued']);
                        if ($run->wasRecentlyCreated) {
                            DeliverNotificationCampaign::dispatch($run->id)->afterCommit();
                        }
                        $this->advance($locked, $runAt);
                    });
                }
            });

        return self::SUCCESS;
    }

    private function advance(NotificationCampaign $campaign, CarbonInterface $runAt): void
    {
        if (! in_array($campaign->schedule_type, ['daily', 'daily_range'], true)) {
            $campaign->forceFill(['status' => 'queued', 'next_run_at' => null])->save();

            return;
        }
        $next = $runAt->copy()->addDay();
        if ($campaign->schedule_type === 'daily_range' && $next->toDateString() > $campaign->ends_on->toDateString()) {
            $campaign->forceFill(['status' => 'completed', 'next_run_at' => null])->save();
        } else {
            $campaign->forceFill(['next_run_at' => $next])->save();
        }
    }
}
