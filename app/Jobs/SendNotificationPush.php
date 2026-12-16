<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\NotificationCampaign;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\PushDevice;
use App\Services\Notifications\NotificationPushPayload;
use App\Services\Push\FcmClient;
use App\Services\Push\FcmResult;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Pushes stored notifications to the recipients' devices and records what FCM answered on each delivery row.
 * `accepted` means FCM answered 2xx for at least one device; nothing here can know a phone showed it, so
 * "delivered" is never written. Queues: `default` for automatic (transactional) pushes, `push-bulk` for campaigns, `push` for
 * calls. Run workers with `--queue=push,default,push-bulk` (bulk last) so a broadcast never delays a call or a transactional push.
 * A first-round row is claimed atomically (`queued` -> `sending`), so a re-run or a duplicate job never pushes it twice.
 */
final class SendNotificationPush implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const QUEUE_AUTOMATIC = 'default';

    public const QUEUE_CAMPAIGN = 'push-bulk';

    public const MAX_ROUNDS = 3;

    public const MAX_DELIVERIES = 100;

    /** Campaign jobs carry fewer rows: each device is one FCM call of up to 5 seconds, and the job timeout is 60. */
    public const CAMPAIGN_BATCH = 25;

    /** Seconds a job works through its rows before it hands the untouched rest to a fresh job. */
    private int $budgetSeconds = 40;

    private const RETRY_DELAY_SECONDS = 30;

    private const MAX_TTL_SECONDS = 28 * 86400;

    public int $tries = 2;

    /** Must stay below the queue's retry_after (90s) or a slow job is picked up again while still running. */
    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [30];

    /**
     * @param  list<int>  $deliveryIds  at most MAX_DELIVERIES notification_deliveries rows
     * @param  list<int>  $deviceIds  restrict to these push_devices (a retry round); empty = all of each recipient's devices
     * @param  int  $round  1 for the first send; a retry round re-queues only the devices that failed
     * @param  string  $queueName  forces the queue (an automatic-type bulk send uses `push-bulk`); empty = by source
     */
    public function __construct(
        public readonly array $deliveryIds,
        public readonly string $source = NotificationDelivery::SOURCE_AUTOMATIC,
        public readonly array $deviceIds = [],
        public readonly int $round = 1,
        public readonly string $queueName = '',
    ) {
        $this->onQueue($queueName !== '' ? $queueName : ($source === NotificationDelivery::SOURCE_CAMPAIGN ? self::QUEUE_CAMPAIGN : self::QUEUE_AUTOMATIC));
    }

    /** Time budget before the rest is handed on (tests lower it). */
    public function withBudget(int $seconds): self
    {
        $this->budgetSeconds = $seconds;

        return $this;
    }

    public function handle(FcmClient $fcm, NotificationPushPayload $payloads): void
    {
        $deadline = microtime(true) + $this->budgetSeconds;
        $ids = array_slice(array_values(array_unique($this->deliveryIds)), 0, self::MAX_DELIVERIES);
        $deliveries = NotificationDelivery::query()->with('notification')->whereIn('id', $ids)->get();

        if (! (bool) config('services.fcm.enabled')) {
            foreach ($deliveries as $delivery) {
                if ($delivery->push_status === NotificationDelivery::PUSH_QUEUED) {
                    $this->skip($delivery, 'fcm_disabled');
                }
            }

            return;
        }

        $devicesByUser = PushDevice::query()->with('token')
            ->whereIn('user_id', $deliveries->pluck('user_id')->unique()->all())
            ->when($this->deviceIds !== [], fn ($query) => $query->whereIn('id', $this->deviceIds))
            ->get()
            ->reject(fn (PushDevice $device): bool => SendCallPush::tokenExpired($device->token))
            ->groupBy('user_id');

        $rest = $deliveries->values();
        foreach ($rest as $index => $delivery) {
            // Out of time (slow FCM answers): the rows not yet claimed go to a fresh job instead of hitting the job timeout.
            // At least one row is always handled, so every job makes progress.
            if ($this->round === 1 && $index > 0 && microtime(true) >= $deadline) {
                self::dispatch($rest->slice($index)->pluck('id')->map(fn ($id): int => (int) $id)->all(), $this->source, $this->deviceIds, $this->round, $this->queueName);

                return;
            }
            // A first round claims each row still queued (one atomic UPDATE), so a re-run or a parallel job cannot push it twice.
            if ($this->round === 1 && ! $this->claim($delivery)) {
                continue;
            }
            $this->push($fcm, $payloads, $delivery, $devicesByUser->get($delivery->user_id, new Collection));
        }
    }

    /** Wins the row only when it is still `queued`; the winner owns the push. */
    private function claim(NotificationDelivery $delivery): bool
    {
        $won = NotificationDelivery::query()->whereKey($delivery->getKey())->where('push_status', NotificationDelivery::PUSH_QUEUED)
            ->update(['push_status' => NotificationDelivery::PUSH_SENDING]) === 1;
        if ($won) {
            $delivery->push_status = NotificationDelivery::PUSH_SENDING;
            $delivery->syncOriginalAttribute('push_status'); // Already in the database: later saves compare against it.
        }

        return $won;
    }

    /** The job ran out of attempts: rows still `queued` or `sending` are recorded as failed, never left looking in flight. */
    public function failed(?Throwable $exception): void
    {
        NotificationDelivery::query()
            ->whereIn('id', $this->deliveryIds)
            ->whereIn('push_status', [NotificationDelivery::PUSH_QUEUED, NotificationDelivery::PUSH_SENDING])
            ->update(['push_status' => NotificationDelivery::PUSH_FAILED, 'fcm_error' => 'job_failed', 'failed_at' => now()]);
    }

    /** @param  Collection<int, PushDevice>  $devices */
    private function push(FcmClient $fcm, NotificationPushPayload $payloads, NotificationDelivery $delivery, Collection $devices): void
    {
        if ($devices->isEmpty()) {
            if ($this->round === 1) {
                $this->skip($delivery, 'no_device');
            } else {
                $this->record($delivery, 0, 0, null, false);
            }

            return;
        }

        $notification = $delivery->notification;
        if ($notification?->expires_at !== null && $notification->expires_at->isPast()) {
            if ($delivery->push_status !== NotificationDelivery::PUSH_ACCEPTED) {
                $this->skip($delivery, 'expired');
            }

            return;
        }
        $message = $payloads->forDelivery($delivery, $notification, $this->isTransactional($delivery), $this->ttlSeconds($notification?->expires_at));
        if ($message === null) {
            $this->skip($delivery, 'no_payload');

            return;
        }

        $accepted = 0;
        $permanent = 0;
        $retryable = [];
        $error = null;
        foreach ($devices as $device) {
            $outcome = $fcm->sendWithOutcome([SendCallPush::targetField($device->fid) => $device->fid] + $message);
            if ($outcome->result === FcmResult::Sent) {
                $accepted++;

                continue;
            }
            $error = $outcome->errorCode ?? $error;
            if ($outcome->result === FcmResult::Retryable) {
                $retryable[] = (int) $device->getKey();
            } else {
                $permanent++;
                if ($outcome->result === FcmResult::Unregistered) {
                    PushDevice::query()->whereKey($device->getKey())->delete();
                }
            }
        }

        // Only the devices that failed are tried again; devices FCM already accepted are not pushed twice.
        $retry = $retryable !== [] && $this->round < self::MAX_ROUNDS;
        $failedNow = $permanent + ($retry ? 0 : count($retryable));
        $this->record($delivery, $accepted, $failedNow, $error, $retry, $devices->count());
        if ($retry) {
            self::dispatch([(int) $delivery->getKey()], $this->source, $retryable, $this->round + 1, $this->queueName)
                ->delay(now()->addSeconds($this->round * self::RETRY_DELAY_SECONDS));
        }
    }

    private function record(NotificationDelivery $delivery, int $accepted, int $failedNow, ?string $error, bool $retryPending, int $targeted = 0): void
    {
        $acceptedTotal = $delivery->devices_accepted + $accepted;
        $attributes = ['devices_accepted' => $acceptedTotal, 'devices_failed' => $delivery->devices_failed + $failedNow];
        if ($this->round === 1) {
            $attributes['devices_targeted'] = $targeted;
        }
        if ($acceptedTotal > 0) {
            $attributes['push_status'] = NotificationDelivery::PUSH_ACCEPTED;
            $attributes['accepted_at'] = $delivery->accepted_at ?? now();
        } elseif ($retryPending) {
            // Stays `sending` while the next round is pending: a `queued` row would look unsent to the run's recovery and
            // the sweep, which would claim and push it a second time next to the retry round.
            $attributes['push_status'] = NotificationDelivery::PUSH_SENDING;
        } else {
            $attributes['push_status'] = NotificationDelivery::PUSH_FAILED;
            $attributes['failed_at'] = now();
        }
        if ($error !== null && $failedNow > 0) {
            $attributes['fcm_error'] = substr($error, 0, 64);
        }

        $delivery->forceFill($attributes)->save();
    }

    private function skip(NotificationDelivery $delivery, string $reason): void
    {
        $delivery->forceFill(['push_status' => NotificationDelivery::PUSH_SKIPPED, 'skip_reason' => $reason])->save();
    }

    private function isTransactional(NotificationDelivery $delivery): bool
    {
        if ($delivery->source === NotificationDelivery::SOURCE_AUTOMATIC) {
            return true;
        }

        return $delivery->campaign_id !== null
            && NotificationCampaign::query()->whereKey($delivery->campaign_id)->value('purpose') === NotificationTemplate::PURPOSE_TRANSACTIONAL;
    }

    /** Push life: until the notification expires, at most 28 days (FCM's limit); null keeps the default. */
    private function ttlSeconds(?DateTimeInterface $expiresAt): ?int
    {
        if ($expiresAt === null) {
            return null;
        }

        return max(1, min(self::MAX_TTL_SECONDS, (int) now()->diffInSeconds($expiresAt, false)));
    }
}
