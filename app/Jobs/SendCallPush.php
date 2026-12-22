<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\CallSession;
use App\Models\NotificationDelivery;
use App\Models\PushDevice;
use App\Services\Calls\CallPushMessages;
use App\Services\Calls\RingDevicePresence;
use App\Services\Push\FcmClient;
use App\Services\Push\FcmResult;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/** Pushes a call to the callee's devices: `incoming` while it rings, `cancel` once it stops ringing. */
final class SendCallPush implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const KIND_INCOMING = 'incoming';

    public const KIND_CANCEL = 'cancel';

    public const MAX_ROUNDS = 3;

    public int $tries = 1;

    /**
     * @param  list<int>  $deviceIds  restrict to these push_devices (a retry round); empty = all of the callee's devices
     * @param  int  $round  1 for the first send; a retry round re-queues only the devices that failed
     * @param  int|null  $deliveryId  `notification_deliveries` row of an incoming push: statistics only, it never changes what is sent
     */
    public function __construct(
        public readonly int $callId,
        public readonly string $kind,
        public readonly array $deviceIds = [],
        public readonly int $round = 1,
        public readonly ?int $deliveryId = null,
    ) {
        $this->onQueue('push');
    }

    /** A classic FCM registration token (long, has a colon) goes to `token`; a Firebase Installation ID to `fid`. */
    public static function targetField(string $id): string
    {
        return str_contains($id, ':') || strlen($id) > 64 ? 'token' : 'fid';
    }

    /** An expired token no longer authenticates, so its device is not pushed to (pruning removes the row later). */
    public static function tokenExpired(?PersonalAccessToken $token): bool
    {
        if ($token === null) {
            return true;
        }
        if ($token->expires_at !== null && $token->expires_at->isPast()) {
            return true;
        }
        $minutes = config('sanctum.expiration');

        return $minutes !== null && $token->created_at !== null && $token->created_at->copy()->addMinutes((int) $minutes)->isPast();
    }

    public function handle(FcmClient $fcm, CallPushMessages $messages): void
    {
        if (! (bool) config('services.fcm.enabled')) {
            $this->skipDelivery('fcm_disabled');

            return;
        }

        $call = CallSession::query()->with('caller:id,name')->find($this->callId);
        if ($call === null || $call->callee_id === null) {
            $this->skipDelivery('call_gone');

            return;
        }

        $remaining = $messages->remainingRingSeconds($call);
        if ($this->kind === self::KIND_INCOMING && $remaining < 1) {
            $this->skipDelivery('expired');

            return; // Answered, cancelled or expired before the job ran: nothing to ring.
        }

        $callee = $call->callee;
        $devices = PushDevice::query()->with('token')->where('user_id', $call->callee_id)
            ->when($this->deviceIds !== [], fn ($query) => $query->whereIn('id', $this->deviceIds))
            ->get()->reject(fn (PushDevice $device): bool => self::tokenExpired($device->token));
        if ($callee === null || $devices->isEmpty()) {
            $this->skipDelivery('no_device');

            return;
        }

        $payload = $this->kind === self::KIND_INCOMING ? $messages->incoming($call, $callee, $remaining) : $messages->cancel($call);

        $failed = [];
        $accepted = 0;
        $unregistered = false;
        foreach ($devices as $device) {
            $result = $fcm->send([self::targetField($device->fid) => $device->fid] + $payload);
            if ($result === FcmResult::Sent) {
                $accepted++;
            } elseif ($result === FcmResult::Unregistered) {
                PushDevice::query()->whereKey($device->getKey())->delete();
                $unregistered = true;
            } elseif ($result === FcmResult::Retryable) {
                $failed[] = (int) $device->getKey();
            }
        }

        // A dead registration may have been her last phone that can ring: she goes offline instead of staying listed.
        // Guarded: it must never affect the ring loop or the retry below.
        if ($unregistered) {
            rescue(fn () => app(RingDevicePresence::class)->reconcile($callee), report: true);
        }

        // Only the devices that failed are tried again; devices already Sent are not rung twice.
        $retry = $failed !== [] && $this->round < self::MAX_ROUNDS;
        if ($retry) {
            self::dispatch($this->callId, $this->kind, $failed, $this->round + 1, $this->deliveryId)->delay(now()->addSeconds($this->round));
        }
        $this->recordDelivery($devices->count(), $accepted, $devices->count() - $accepted - ($retry ? count($failed) : 0), $retry);
    }

    /** The job crashed or timed out: the incoming delivery row is recorded as failed instead of staying `queued`. */
    public function failed(?Throwable $exception): void
    {
        if ($this->deliveryId === null || $this->kind !== self::KIND_INCOMING) {
            return;
        }
        try {
            NotificationDelivery::query()->whereKey($this->deliveryId)->where('push_status', NotificationDelivery::PUSH_QUEUED)
                ->update(['push_status' => NotificationDelivery::PUSH_FAILED, 'fcm_error' => 'job_failed', 'failed_at' => now()]);
        } catch (Throwable $inner) {
            report($inner);
        }
    }

    /** Statistics for an incoming push only; a problem here never affects the ring. */
    private function skipDelivery(string $reason): void
    {
        if ($this->deliveryId === null || $this->kind !== self::KIND_INCOMING) {
            return;
        }
        try {
            NotificationDelivery::query()->whereKey($this->deliveryId)->where('push_status', NotificationDelivery::PUSH_QUEUED)
                ->update(['push_status' => NotificationDelivery::PUSH_SKIPPED, 'skip_reason' => $reason]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function recordDelivery(int $targeted, int $accepted, int $failedNow, bool $retryPending): void
    {
        if ($this->deliveryId === null || $this->kind !== self::KIND_INCOMING) {
            return;
        }
        try {
            $delivery = NotificationDelivery::query()->find($this->deliveryId);
            if ($delivery === null) {
                return;
            }
            $acceptedTotal = $delivery->devices_accepted + $accepted;
            $attributes = ['devices_accepted' => $acceptedTotal, 'devices_failed' => $delivery->devices_failed + $failedNow];
            if ($this->round === 1) {
                $attributes['devices_targeted'] = $targeted;
            }
            if ($acceptedTotal > 0) {
                $attributes += ['push_status' => NotificationDelivery::PUSH_ACCEPTED, 'accepted_at' => $delivery->accepted_at ?? now()];
            } elseif (! $retryPending) {
                $attributes += ['push_status' => NotificationDelivery::PUSH_FAILED, 'failed_at' => now()];
            }
            $delivery->forceFill($attributes)->save();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
