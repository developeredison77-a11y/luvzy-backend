<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\NotificationCampaign;
use App\Models\NotificationCampaignRun;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Services\Notifications\CampaignAudience;
use App\Services\Notifications\CampaignDeliveryGuard;
use App\Services\Notifications\NotificationPushPayload;
use App\Services\Notifications\NotificationTemplateRenderer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Fans one campaign run out to its audience: the audience is read in chunks of 500, each member is checked by
 * CampaignDeliveryGuard, and every sent notification gets an inbox row (`user_notifications`) and a delivery row
 * (`notification_deliveries`); a member who was skipped gets a delivery row with the reason. Pushes go out through
 * SendNotificationPush on the `push-bulk` queue, 25 deliveries per job. Safe to retry: a member who already has a
 * row for this run is not processed again, a unique (campaign_run_id, user_id) index backs that up, and a duplicate
 * push dispatch is harmless because the push job claims each row atomically. Campaigns never consult the automatic-notification policy.
 *
 * Time: the job's timeout (80s) is below the queue's retry_after (90s), so a running job is never picked up a second
 * time. A big audience is therefore processed in slices: after about 50s the job saves its position (user id cursor, in
 * the cache; losing it only rescans, because processed members are skipped) and releases itself to continue. Every
 * execution first re-dispatches this run's pushes still `queued` after 5 minutes (a lost dispatch or a dead worker).
 */
final class DeliverNotificationCampaign implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'push-bulk';

    private const CHUNK = 500;

    private const STALE_QUEUED_MINUTES = 5;

    /** At the end of a run only the pushes dispatched in the last minute (still on their way) are left alone. */
    private const FINAL_STALE_MINUTES = 1;

    /** Continuations (release) must not count as attempts; real failures are capped by maxExceptions. */
    public int $tries = 0;

    public int $maxExceptions = 5;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** Must stay below the queue's retry_after (90s). */
    public int $timeout = 80;

    public int $uniqueFor = 3600;

    private int $budgetSeconds = 50;

    public function __construct(public readonly int $runId)
    {
        $this->onQueue(self::QUEUE);
    }

    /**
     * Fixed when the job is dispatched. A quiet-hours release can wait almost 24 hours (the window start and end only
     * differ, they may span a whole day), so this must outlast it plus the fan-out itself. A fresh delayed dispatch is
     * not an option: this job still holds its ShouldBeUnique lock while it runs, so the new dispatch would be dropped.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(48);
    }

    /** Time one execution may spend before it saves its position and releases itself (tests lower it). */
    public function withBudget(int $seconds): self
    {
        $this->budgetSeconds = $seconds;

        return $this;
    }

    private function cursorKey(): string
    {
        return 'notification-campaign-run-cursor:'.$this->runId;
    }

    public function uniqueId(): string
    {
        return 'notification-campaign-run:'.$this->runId;
    }

    public function handle(): void
    {
        $audience = app(CampaignAudience::class);
        $guard = app(CampaignDeliveryGuard::class);
        $renderer = app(NotificationTemplateRenderer::class);
        $run = NotificationCampaignRun::query()->with('campaign')->findOrFail($this->runId);
        if (in_array($run->status, ['completed', 'cancelled', 'expired'], true)) {
            return;
        }
        $campaign = $run->campaign;
        if ($campaign->status === 'cancelled') {
            $run->forceFill(['status' => 'cancelled', 'completed_at' => now()])->save();

            return;
        }
        if ($guard->expired($campaign)) {
            $run->forceFill(['status' => 'expired', 'completed_at' => now()])->save();
            $this->finishCampaign($campaign, 'expired');

            return;
        }
        $wait = $guard->quietHoursDelaySeconds($campaign);
        if ($wait > 0) {
            // Quiet hours: the run stays queued and starts again when the window ends.
            $this->release($wait);

            return;
        }

        $run->forceFill(['status' => 'sending', 'started_at' => $run->started_at ?? now()])->save();
        $templateKey = $campaign->template?->key;

        $this->redispatchStale($run, self::STALE_QUEUED_MINUTES);

        $deadline = microtime(true) + $this->budgetSeconds;
        $yielded = false;
        $cursor = (int) Cache::get($this->cursorKey(), 0);
        $audience->forCampaign($campaign)->select(['users.id', 'users.name'])->where('users.id', '>', $cursor)
            ->chunkById(self::CHUNK, function (Collection $users) use ($run, $campaign, $guard, $renderer, $templateKey, $deadline, &$yielded): bool {
                if (NotificationCampaign::query()->whereKey($campaign->id)->value('status') === 'cancelled') {
                    return false;
                }
                $this->deliverChunk($users, $run, $campaign, $guard, $renderer, $templateKey);
                Cache::put($this->cursorKey(), (int) $users->max('id'), now()->addDay());
                if (microtime(true) >= $deadline) {
                    $yielded = true;

                    return false;
                }

                return true;
            });
        if ($yielded) {
            $this->release(1); // The rest of the audience continues in a fresh execution.

            return;
        }
        Cache::forget($this->cursorKey());

        // Last chance before the run is closed: pushes still `queued` from earlier executions (a lost dispatch) go out again.
        $this->redispatchStale($run, self::FINAL_STALE_MINUTES);

        $stored = NotificationDelivery::query()->where('campaign_run_id', $run->id)->where('in_app_status', NotificationDelivery::IN_APP_STORED)->count();
        $cancelled = NotificationCampaign::query()->whereKey($campaign->id)->value('status') === 'cancelled';
        DB::transaction(function () use ($run, $campaign, $stored, $cancelled): void {
            $run->forceFill(['status' => $cancelled ? 'cancelled' : 'completed', 'recipient_count' => $stored, 'completed_at' => now()])->save();
            $campaign->forceFill(['delivered_count' => $campaign->runs()->whereIn('status', ['completed', 'cancelled'])->sum('recipient_count')])->save();
        });
        if (! $cancelled) {
            $this->finishCampaign($campaign, 'completed');
        }
    }

    public function failed(?Throwable $exception): void
    {
        NotificationCampaignRun::query()->whereKey($this->runId)->where('status', '!=', 'completed')->update([
            'status' => 'failed', 'failure_summary' => 'Delivery failed; review queue logs.', 'updated_at' => now(),
        ]);
        $run = NotificationCampaignRun::query()->with('campaign')->find($this->runId);
        if ($run && ! in_array($run->campaign->schedule_type, ['daily', 'daily_range'], true)) {
            $run->campaign->forceFill(['status' => 'failed', 'next_run_at' => null])->save();
        }
    }

    /** A one-off campaign ends with its run; a daily one stays scheduled for its next run. */
    private function finishCampaign(NotificationCampaign $campaign, string $status): void
    {
        if (NotificationCampaign::query()->whereKey($campaign->id)->value('status') === 'cancelled') {
            return;
        }
        if ($status === 'expired') {
            $campaign->forceFill(['status' => 'expired', 'next_run_at' => null])->save();
        } elseif (! in_array($campaign->schedule_type, ['daily', 'daily_range'], true)) {
            $campaign->forceFill(['status' => 'completed'])->save();
        }
    }

    /** @param  Collection<int, User>  $users */
    private function deliverChunk(Collection $users, NotificationCampaignRun $run, NotificationCampaign $campaign, CampaignDeliveryGuard $guard, NotificationTemplateRenderer $renderer, ?string $templateKey): void
    {
        $ids = $users->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $done = DB::table('user_notifications')->where('campaign_run_id', $run->id)->whereIn('user_id', $ids)->pluck('user_id')
            ->merge(DB::table('notification_deliveries')->where('campaign_run_id', $run->id)->whereIn('user_id', $ids)->pluck('user_id'))
            ->map(fn ($id): int => (int) $id)->flip();
        $pending = $users->reject(fn (User $user): bool => $done->has((int) $user->id));
        if ($pending->isEmpty()) {
            return;
        }
        $pendingIds = $pending->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $denied = $guard->denied($campaign, $pendingIds);
        $accountTypes = DB::table('user_profiles')->whereIn('user_id', $pendingIds)->pluck('account_type', 'user_id');
        $withDevice = DB::table('push_devices')->whereIn('user_id', $pendingIds)->distinct()->pluck('user_id')->map(fn ($id): int => (int) $id)->flip();
        $fcmEnabled = (bool) config('services.fcm.enabled');
        $data = $this->data($campaign);
        $now = now();

        $inbox = [];
        $skipped = [];
        foreach ($pending as $user) {
            $id = (int) $user->id;
            if (isset($denied[$id])) {
                $skipped[] = $this->deliveryRow($id, $run, $campaign, $templateKey, null, $denied[$id], $now);

                continue;
            }
            $text = $renderer->renderFor($campaign, $accountTypes->get($id), (string) $user->name);
            $inbox[$id] = [
                'campaign_run_id' => $run->id, 'user_id' => $id, 'title' => $text['title'], 'message' => $text['message'],
                'type' => null, 'data' => $data === [] ? null : json_encode($data), 'template_key' => $templateKey,
                'expires_at' => $campaign->expires_at, 'created_at' => $now, 'updated_at' => $now,
            ];
        }

        $pushUsers = [];
        DB::transaction(function () use ($inbox, $skipped, $run, $campaign, $templateKey, $withDevice, $fcmEnabled, $now, &$pushUsers): void {
            $rows = $skipped;
            if ($inbox !== []) {
                DB::table('user_notifications')->insertOrIgnore(array_values($inbox));
                $notificationIds = DB::table('user_notifications')->where('campaign_run_id', $run->id)
                    ->whereIn('user_id', array_keys($inbox))->pluck('id', 'user_id');
                foreach (array_keys($inbox) as $userId) {
                    $pushSkip = ! $fcmEnabled ? 'fcm_disabled' : ($withDevice->has($userId) ? null : 'no_device');
                    $rows[] = $this->deliveryRow($userId, $run, $campaign, $templateKey, (int) $notificationIds->get($userId), $pushSkip, $now, true);
                    if ($pushSkip === null) {
                        $pushUsers[] = $userId;
                    }
                }
            }
            foreach (array_chunk($rows, 200) as $part) {
                DB::table('notification_deliveries')->insertOrIgnore($part);
            }
        });

        if ($pushUsers === []) {
            return;
        }
        // Every still-queued row of these members is dispatched, also one a parallel execution inserted: the push job's
        // atomic claim makes a second dispatch harmless, while holding the chunk back would leave a dropped row stuck.
        $deliveryIds = NotificationDelivery::query()->where('campaign_run_id', $run->id)->whereIn('user_id', $pushUsers)
            ->where('push_status', NotificationDelivery::PUSH_QUEUED)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $this->dispatchPushes($deliveryIds);
    }

    /** @param  list<int>  $deliveryIds */
    private function dispatchPushes(array $deliveryIds): void
    {
        foreach (array_chunk($deliveryIds, SendNotificationPush::CAMPAIGN_BATCH) as $group) {
            try {
                SendNotificationPush::dispatch($group, NotificationDelivery::SOURCE_CAMPAIGN);
            } catch (Throwable $exception) {
                report($exception);
                NotificationDelivery::query()->whereIn('id', $group)->update(['push_status' => NotificationDelivery::PUSH_FAILED, 'fcm_error' => 'dispatch_failed', 'failed_at' => now()]);
            }
        }
    }

    /**
     * Recovery: this run's pushes still `queued` after a few minutes had their dispatch lost (queue outage, worker killed
     * between insert and dispatch). They are dispatched again and their clock restarted; the push job's atomic claim makes
     * a duplicate harmless.
     */
    private function redispatchStale(NotificationCampaignRun $run, int $minutes): void
    {
        $ids = NotificationDelivery::query()->where('campaign_run_id', $run->id)
            ->where('push_status', NotificationDelivery::PUSH_QUEUED)->where('queued_at', '<', now()->subMinutes($minutes))
            ->orderBy('id')->limit(5000)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($ids === []) {
            return;
        }
        NotificationDelivery::query()->whereIn('id', $ids)->update(['queued_at' => now()]);
        $this->dispatchPushes($ids);
    }

    /** @return array<string, mixed> */
    private function deliveryRow(int $userId, NotificationCampaignRun $run, NotificationCampaign $campaign, ?string $templateKey, ?int $notificationId, ?string $reason, mixed $now, bool $stored = false): array
    {
        $queued = $stored && $reason === null;

        return [
            'user_id' => $userId, 'user_notification_id' => $notificationId, 'template_key' => $templateKey,
            'campaign_id' => $campaign->id, 'campaign_run_id' => $run->id, 'source' => NotificationDelivery::SOURCE_CAMPAIGN,
            'in_app_status' => $stored ? NotificationDelivery::IN_APP_STORED : NotificationDelivery::IN_APP_SKIPPED,
            'push_status' => $queued ? NotificationDelivery::PUSH_QUEUED : NotificationDelivery::PUSH_SKIPPED,
            'skip_reason' => $reason, 'devices_targeted' => 0, 'devices_accepted' => 0, 'devices_failed' => 0,
            'queued_at' => $queued ? $now : null, 'created_at' => $now, 'updated_at' => $now,
        ];
    }

    /**
     * Small, non-sensitive data stored with the inbox row: the image and the deep link the app opens.
     *
     * @return array<string, mixed>
     */
    private function data(NotificationCampaign $campaign): array
    {
        $data = ['campaign_id' => $campaign->id];
        if ($campaign->image_path !== null && $campaign->image_path !== '') {
            $data['image_url'] = Storage::disk('public')->url($campaign->image_path);
        }
        $link = NotificationPushPayload::safeLink($campaign->deep_link);
        if ($link !== null) {
            $data['link'] = $link;
        }

        return $data;
    }
}
