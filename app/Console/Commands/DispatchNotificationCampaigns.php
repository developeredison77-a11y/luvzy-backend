<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\DeliverNotificationCampaign;
use App\Models\NotificationCampaign;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class DispatchNotificationCampaigns extends Command
{
    protected $signature = 'notifications:dispatch-campaigns';

    protected $description = 'Queue due in-app notification campaign runs';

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

    private function advance(NotificationCampaign $campaign, Carbon $runAt): void
    {
        if (! in_array($campaign->schedule_type, ['daily', 'daily_range'], true)) {
            $campaign->forceFill(['status' => 'queued', 'next_run_at' => null])->save();

            return;
        }
        $next = $runAt->addDay();
        if ($campaign->schedule_type === 'daily_range' && $next->toDateString() > $campaign->ends_on->toDateString()) {
            $campaign->forceFill(['status' => 'completed', 'next_run_at' => null])->save();
        } else {
            $campaign->forceFill(['next_run_at' => $next])->save();
        }
    }
}
