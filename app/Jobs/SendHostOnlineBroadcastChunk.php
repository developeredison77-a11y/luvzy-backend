<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Events\MemberPageUpdated;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\UserProfile;
use App\Services\Calls\CalleeReachability;
use App\Services\Notifications\AutomaticNotificationKeys;
use App\Services\Notifications\AutomaticNotificationPolicy;
use App\Services\Notifications\NotificationTemplateRenderer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * One page of the "host is online" fan-out to the boys (admin "Notify boys"). Pages by user id, so no boy is skipped or
 * repeated and no query runs per boy: one select for the page, one bulk insert of inbox rows, one of delivery rows, then
 * SendNotificationPush jobs of CAMPAIGN_BATCH rows each, forced onto the `push-bulk` queue (a broadcast never delays a call
 * or a transactional push). A full page queues the next one; a re-run of a page skips boys who already got this run's row.
 */
final class SendHostOnlineBroadcastChunk implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const CHUNK = 500;

    /** The inbox row and the push both expire after this many minutes: a stale "she is online" is worse than none. */
    public const LIFETIME_MINUTES = 120;

    /** A boy gets at most one "host is online" push per this many minutes, whichever hosts are announced. */
    public const PER_BOY_WINDOW_MINUTES = 60;

    public int $tries = 2;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [30];

    /**
     * @param  int  $afterId  boys with a greater id than this are handled by this page
     * @param  string  $runKey  tags this broadcast's rows (the repeat guard of a re-run page)
     */
    public function __construct(
        public readonly int $hostId,
        public readonly int $afterId,
        public readonly string $runKey,
    ) {
        $this->onQueue(SendNotificationPush::QUEUE_CAMPAIGN);
    }

    public function handle(AutomaticNotificationPolicy $policy, NotificationTemplateRenderer $renderer, CalleeReachability $reachability): void
    {
        $host = User::query()->find($this->hostId);
        // She may have gone offline, been suspended, unverified or age-locked since the admin clicked: nothing is sent then.
        if ($host === null || ! $reachability->isReachable($host) || ! $host->meetsAgeRule()) {
            return;
        }
        if (! $policy->decideBulk(AutomaticNotificationKeys::HOST_ONLINE_BROADCAST, 'boy')->allowed) {
            return;
        }

        $dedupeKey = 'host-online:'.$this->hostId.':'.$this->runKey;
        $boyIds = $this->boyIds($dedupeKey);
        if ($boyIds === []) {
            if ($this->afterId > 0) {
                $this->tellBoys(); // The previous page was full and this one is empty: the run is over.
            }

            return;
        }

        $template = NotificationTemplate::query()->where('key', AutomaticNotificationKeys::HOST_ONLINE_BROADCAST)->automatic()->first();
        $text = $renderer->render($template, 'boy', ['name' => Str::limit(trim((string) $host->name) ?: 'Someone', 60, '')], [], AutomaticNotificationKeys::HOST_ONLINE_BROADCAST);
        $deliveryIds = $this->store($boyIds, $dedupeKey, $text['title'], $text['message']);

        foreach (array_chunk($deliveryIds, SendNotificationPush::CAMPAIGN_BATCH) as $batch) {
            SendNotificationPush::dispatch($batch, NotificationDelivery::SOURCE_AUTOMATIC, [], 1, SendNotificationPush::QUEUE_CAMPAIGN);
        }

        if (count($boyIds) >= self::CHUNK) {
            self::dispatch($this->hostId, (int) end($boyIds), $this->runKey);
        } else {
            $this->tellBoys();
        }
    }

    /**
     * The next page of boys: active, opted in (in-app and offers), not blocked either way, of age, not switched off for this
     * type by an admin override, not notified by any host's broadcast in the last PER_BOY_WINDOW_MINUTES (which also covers
     * a boy already notified in this run).
     *
     * @return list<int>
     */
    private function boyIds(string $dedupeKey): array
    {
        $query = DB::table('users')
            ->join('user_profiles as p', 'p.user_id', '=', 'users.id')
            ->where('users.status', 'active')
            ->where('p.account_type', 'boy')
            ->where('p.notifications_enabled', true)
            ->where('p.promotional_notifications_enabled', true)
            ->where('users.id', '>', $this->afterId)
            ->where(fn ($age) => UserProfile::whereAgeAllowed($age, 'p.date_of_birth'))
            ->whereNotExists(fn ($block) => $block->from('user_interactions')
                ->where('type', 'block')
                ->where(fn ($pair) => $pair
                    ->where(fn ($q) => $q->whereColumn('user_interactions.user_id', 'users.id')->where('user_interactions.target_user_id', $this->hostId))
                    ->orWhere(fn ($q) => $q->where('user_interactions.user_id', $this->hostId)->whereColumn('user_interactions.target_user_id', 'users.id'))))
            ->whereNotExists(fn ($override) => $override->from('user_notification_overrides')
                ->whereColumn('user_notification_overrides.user_id', 'users.id')
                ->where('user_notification_overrides.template_key', AutomaticNotificationKeys::HOST_ONLINE_BROADCAST)
                ->where('user_notification_overrides.enabled', false))
            ->whereNotExists(fn ($recent) => $recent->from('user_notifications as recent_online')
                ->whereColumn('recent_online.user_id', 'users.id')
                ->where('recent_online.template_key', AutomaticNotificationKeys::HOST_ONLINE_BROADCAST)
                ->where('recent_online.created_at', '>=', now()->subMinutes(self::PER_BOY_WINDOW_MINUTES)))
            ->whereNotExists(fn ($done) => $done->from('user_notifications')
                ->whereColumn('user_notifications.user_id', 'users.id')
                ->where('user_notifications.dedupe_key', $dedupeKey));

        return User::whereNotVerificationRemoved($query)
            ->orderBy('users.id')
            ->limit(self::CHUNK)
            ->pluck('users.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Inbox rows and delivery rows for one page, in one transaction. Returns the delivery ids whose push is queued.
     *
     * @param  list<int>  $boyIds
     * @return list<int>
     */
    private function store(array $boyIds, string $dedupeKey, string $title, string $message): array
    {
        $now = Carbon::now();
        $data = json_encode(['member_id' => $this->hostId, 'link' => '/profile/'.$this->hostId]);
        $fcmOn = (bool) config('services.fcm.enabled');
        $withDevice = $fcmOn
            ? array_flip(DB::table('push_devices')->whereIn('user_id', $boyIds)->distinct()->pluck('user_id')->map(static fn ($id): int => (int) $id)->all())
            : [];

        return DB::transaction(function () use ($boyIds, $dedupeKey, $title, $message, $now, $data, $fcmOn, $withDevice): array {
            DB::table('user_notifications')->insert(array_map(fn (int $id): array => [
                'campaign_run_id' => null,
                'user_id' => $id,
                'title' => Str::limit(trim(strip_tags($title)), 160, ''),
                'message' => Str::limit(trim(strip_tags($message)), 500, ''),
                'type' => 'host.online',
                'data' => $data,
                'dedupe_key' => $dedupeKey,
                'template_key' => AutomaticNotificationKeys::HOST_ONLINE_BROADCAST,
                'expires_at' => $now->copy()->addMinutes(self::LIFETIME_MINUTES),
                'created_at' => $now,
                'updated_at' => $now,
            ], $boyIds));

            $notificationIds = UserNotification::query()->where('dedupe_key', $dedupeKey)->whereIn('user_id', $boyIds)->pluck('id', 'user_id');
            $rows = [];
            foreach ($boyIds as $id) {
                $skip = ! $fcmOn ? 'fcm_disabled' : (isset($withDevice[$id]) ? null : 'no_device');
                $rows[] = [
                    'user_id' => $id,
                    'user_notification_id' => $notificationIds[$id] ?? null,
                    'template_key' => AutomaticNotificationKeys::HOST_ONLINE_BROADCAST,
                    'source' => NotificationDelivery::SOURCE_AUTOMATIC,
                    'in_app_status' => NotificationDelivery::IN_APP_STORED,
                    'push_status' => $skip === null ? NotificationDelivery::PUSH_QUEUED : NotificationDelivery::PUSH_SKIPPED,
                    'skip_reason' => $skip,
                    'queued_at' => $skip === null ? $now : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            DB::table('notification_deliveries')->insert($rows);

            return NotificationDelivery::query()
                ->whereIn('user_notification_id', $notificationIds->values()->all())
                ->where('push_status', NotificationDelivery::PUSH_QUEUED)
                ->orderBy('id')
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
        });
    }

    /** One hint on the boys' channel: every boy's bell and inbox refresh at once. The rows are saved either way. */
    private function tellBoys(): void
    {
        try {
            $event = new MemberPageUpdated(0, ['notifications'], 'boy');
            Broadcast::connection()->broadcast($event->broadcastOn(), $event->broadcastAs(), $event->broadcastWith());
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
