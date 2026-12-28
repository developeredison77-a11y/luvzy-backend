<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Jobs\SendHostOnlineBroadcastChunk;
use App\Models\User;
use App\Services\Calls\CalleeReachability;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Two phone pushes about a host's presence, both through the automatic notification pipeline (inbox row, policy,
 * delivery row, SendNotificationPush):
 *  - `host_offline_alert` to the host herself: "you are offline". Sent by the admin button and automatically when an
 *    admin turned her offline (the system's missed-calls switch-off sends `host_auto_offline` instead, see MissedCallPresenceGuard).
 *    Her own switch (`offline_alerts_enabled`) gates both. At most one per host
 *    per 10 minutes, shared by every path (atomic Cache::add).
 *  - `host_online_broadcast` to the boys: "<host> is online". Admin button only; at most one per host per 30 minutes.
 *    The fan-out runs in chunked queued jobs on the `push-bulk` queue, so no request ever calls FCM or loops over boys.
 */
final class HostPresenceAlerts
{
    public const OFFLINE_DEDUPE_SECONDS = 600;

    public const ONLINE_THROTTLE_SECONDS = 1800;

    public const SENT = 'sent';

    public const THROTTLED = 'throttled';

    public const NOT_A_HOST = 'not_a_host';

    public const NOT_OFFLINE = 'not_offline';

    public const NOT_ONLINE = 'not_online';

    public const ALERTS_OFF = 'alerts_off';

    public const DENIED = 'denied';

    public const FAILED = 'failed';

    public function __construct(
        private readonly AutomaticNotificationPolicy $policy,
        private readonly AutomaticNotificationDispatcher $dispatcher,
        private readonly CalleeReachability $reachability,
    ) {}

    /** Seconds left before the same host may get another offline alert (0 when free). */
    public function offlineWaitSeconds(int $hostId): int
    {
        return $this->waitSeconds($this->offlineKey($hostId), self::OFFLINE_DEDUPE_SECONDS);
    }

    /** Seconds left before the same host may be announced to the boys again (0 when free). */
    public function onlineWaitSeconds(int $hostId): int
    {
        return $this->waitSeconds($this->onlineKey($hostId), self::ONLINE_THROTTLE_SECONDS);
    }

    /** Pushes "you are offline" to the host. Returns one of the result constants. */
    public function sendOfflineAlert(int $hostId): string
    {
        $host = User::query()->with('profile')->find($hostId);
        if ($host === null || $host->profile?->account_type !== 'girl' || $host->status !== 'active') {
            return self::NOT_A_HOST;
        }
        if ($host->presence_status === 'online') {
            return self::NOT_OFFLINE; // She is back online (or an admin put her online) before the alert ran.
        }
        if (! (bool) ($host->profile->offline_alerts_enabled ?? true)) {
            return self::ALERTS_OFF;
        }
        if (! $this->policy->decide($host, AutomaticNotificationKeys::HOST_OFFLINE_ALERT)->allowed) {
            return self::DENIED;
        }

        $key = $this->offlineKey($hostId);
        if (! Cache::add($key, now()->timestamp, self::OFFLINE_DEDUPE_SECONDS)) {
            return self::THROTTLED;
        }
        $delivery = $this->dispatcher->send(
            AutomaticNotificationKeys::HOST_OFFLINE_ALERT,
            $host,
            data: ['link' => '/home'],
        );
        if ($delivery === null) {
            Cache::forget($key); // Nothing was recorded: let the next attempt through.

            return self::FAILED;
        }

        return self::SENT;
    }

    /** Starts the chunked fan-out "this host is online" to every eligible boy. Returns one of the result constants. */
    public function queueOnlineBroadcast(int $hostId): string
    {
        $host = User::query()->with('profile')->find($hostId);
        if ($host === null || $host->profile?->account_type !== 'girl') {
            return self::NOT_A_HOST;
        }
        if (! $this->reachability->isReachable($host) || ! $host->meetsAgeRule()) {
            return self::NOT_ONLINE; // Offline, suspended, unverified or age-locked: boys must not be sent to her.
        }
        if (! $this->policy->decideBulk(AutomaticNotificationKeys::HOST_ONLINE_BROADCAST, 'boy')->allowed) {
            return self::DENIED;
        }

        $key = $this->onlineKey($hostId);
        if (! Cache::add($key, now()->timestamp, self::ONLINE_THROTTLE_SECONDS)) {
            return self::THROTTLED;
        }
        try {
            SendHostOnlineBroadcastChunk::dispatch($hostId, 0, (string) now()->timestamp);
        } catch (Throwable $exception) {
            report($exception);
            Cache::forget($key);

            return self::FAILED;
        }

        return self::SENT;
    }

    private function offlineKey(int $hostId): string
    {
        return 'host-presence-alert:offline:'.$hostId;
    }

    private function onlineKey(int $hostId): string
    {
        return 'host-presence-alert:online:'.$hostId;
    }

    private function waitSeconds(string $key, int $window): int
    {
        $startedAt = Cache::get($key);

        return is_numeric($startedAt) ? max(0, (int) $startedAt + $window - now()->timestamp) : 0;
    }
}
