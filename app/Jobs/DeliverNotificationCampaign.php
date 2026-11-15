<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\NotificationCampaignRun;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

final class DeliverNotificationCampaign implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 120;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $runId) {}

    public function uniqueId(): string
    {
        return 'notification-campaign-run:'.$this->runId;
    }

    public function handle(): void
    {
        $run = NotificationCampaignRun::query()->with('campaign')->findOrFail($this->runId);
        if ($run->status === 'completed') {
            return;
        }
        if ($run->campaign->status === 'cancelled') {
            $run->forceFill(['status' => 'cancelled', 'completed_at' => now()])->save();

            return;
        }
        $run->forceFill(['status' => 'sending', 'started_at' => now()])->save();
        $campaign = $run->campaign;
        $users = User::query()->where('users.status', 'active')->whereHas('profile', function (Builder $query) use ($campaign): void {
            $query->where('notifications_enabled', true)->when($campaign->audience_type === 'profile_type', fn ($q) => $q->where('account_type', $campaign->profile_type));
        })->when($campaign->audience_type === 'individual', fn ($query) => $query->whereKey($campaign->target_user_id));
        $users->select('users.id')->chunkById(500, function ($batch) use ($campaign, $run): void {
            $now = now();
            DB::table('user_notifications')->insertOrIgnore($batch->map(fn (User $user): array => [
                'campaign_run_id' => $run->id, 'user_id' => $user->id, 'title' => $campaign->title,
                'message' => $campaign->message, 'created_at' => $now, 'updated_at' => $now,
            ])->all());
        });
        $recipientCount = DB::table('user_notifications')->where('campaign_run_id', $run->id)->count();
        DB::transaction(function () use ($run, $campaign, $recipientCount): void {
            $run->forceFill(['status' => 'completed', 'recipient_count' => $recipientCount, 'completed_at' => now()])->save();
            $campaign->forceFill(['delivered_count' => $campaign->runs()->where('status', 'completed')->sum('recipient_count')])->save();
        });
        if (! in_array($campaign->schedule_type, ['daily', 'daily_range'], true)) {
            $campaign->forceFill(['status' => 'completed'])->save();
        }
    }

    public function failed(?\Throwable $exception): void
    {
        NotificationCampaignRun::query()->whereKey($this->runId)->where('status', '!=', 'completed')->update([
            'status' => 'failed', 'failure_summary' => 'Delivery failed; review queue logs.', 'updated_at' => now(),
        ]);
        $run = NotificationCampaignRun::query()->with('campaign')->find($this->runId);
        if ($run && ! in_array($run->campaign->schedule_type, ['daily', 'daily_range'], true)) {
            $run->campaign->forceFill(['status' => 'failed', 'next_run_at' => null])->save();
        }
    }
}
