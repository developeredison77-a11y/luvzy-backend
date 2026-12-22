<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Models\CallSession;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * FCM data payloads for calls. Privacy: only what the lock-screen ring needs (no phone, age, coins or photo).
 * All data values are strings, as FCM requires.
 */
final class CallPushMessages
{
    public const TYPE_INCOMING = 'call.incoming';

    public const TYPE_CANCEL = 'call.cancel';

    public const DECLINE_ROUTE = 'mobile.api.app.calls.push-decline';

    /** Cancel pushes only matter to a ring that is already showing, so a short TTL is enough. */
    private const CANCEL_TTL_SECONDS = 60;

    /** Whole seconds of ring left, or 0 when the call is not ringing or has expired. */
    public function remainingRingSeconds(CallSession $call, ?Carbon $now = null): int
    {
        if ($call->status !== CallSession::STATUS_RINGING || $call->ring_expires_at === null) {
            return 0;
        }

        return max(0, (int) ceil(($now ?? now())->floatDiffInSeconds($call->ring_expires_at, false)));
    }

    /** @return array{data: array<string,string>, android: array<string,mixed>} */
    public function incoming(CallSession $call, User $callee, int $remainingSeconds): array
    {
        return [
            'data' => [
                'type' => self::TYPE_INCOMING,
                'call_id' => (string) $call->getKey(),
                'call_type' => (string) $call->type,
                'caller_name' => Str::limit((string) ($call->caller?->name ?? ''), 60, ''),
                'ring_seconds' => (string) $remainingSeconds,
                // Absolute server expiry (epoch ms): the phone caps its own ring clock with it. ring_seconds stays for older apps.
                'ring_expires_at_ms' => (string) ($call->ring_expires_at?->getTimestampMs() ?? 0),
                'decline_url' => $this->declineUrl($call, $callee),
            ],
            'android' => [
                'priority' => 'HIGH',
                'ttl' => $remainingSeconds.'s',
            ],
        ];
    }

    /** @return array{data: array<string,string>, android: array<string,mixed>} */
    public function cancel(CallSession $call): array
    {
        return [
            'data' => [
                'type' => self::TYPE_CANCEL,
                'call_id' => (string) $call->getKey(),
                'status' => (string) $call->status,
            ],
            'android' => [
                'priority' => 'HIGH', // A normal-priority cancel can wait for a Doze window while the phone still rings.
                'ttl' => self::CANCEL_TTL_SECONDS.'s',
                'collapse_key' => 'call-'.$call->getKey(),
            ],
        ];
    }

    /**
     * Absolute URL on FCM_PUBLIC_BASE_URL (else APP_URL), signed over its relative path only (`signed:relative` on the route), so it still verifies when
     * the phone reaches the backend under another host name (adb reverse, proxy) than APP_URL.
     */
    private function declineUrl(CallSession $call, User $callee): string
    {
        $path = URL::temporarySignedRoute(
            self::DECLINE_ROUTE,
            $call->ring_expires_at,
            ['call' => $call->getKey(), 'user' => $callee->getKey()],
            absolute: false,
        );

        return rtrim((string) (config('services.fcm.public_base_url') ?: config('app.url')), '/').$path;
    }
}
