<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Calls\CallService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Agora Notifications (NCS) webhook. Trusted leave events end calls even when a client never says goodbye.
 *
 * Authenticated only by the HMAC-SHA256 signature over the raw body (Agora-Signature-V2). Agora needs HTTP 200
 * within 10 s, retries failures up to three times and may deliver duplicates or out of order, so processing is
 * idempotent and deduplicated on noticeId.
 */
final class AgoraNotificationController extends Controller
{
    private const PRODUCT_RTC = 1;

    /** 108 = user left (communication profile), 104 = broadcaster left (live profile). */
    private const LEAVE_EVENTS = [108, 104];

    private const INVALID_LIMIT_KEY = 'agora-ncs-invalid:';

    private const INVALID_LIMIT_PER_MINUTE = 60;

    private const HEALTH_CHECK_CHANNEL = 'test_webhook';

    public function __invoke(Request $request, CallService $calls): JsonResponse
    {
        $secret = config('agora.ncs_secret');
        if (! is_string($secret) || $secret === '') {
            // Feature off: answer like an unknown route and reveal nothing.
            return response()->json(['message' => 'Not found.'], 404);
        }

        // The signature covers the exact bytes Agora sent, so verify the raw body before parsing or touching the database.
        $rawBody = $request->getContent();
        $signature = (string) $request->header('Agora-Signature-V2');
        if ($signature === '' || ! hash_equals(hash_hmac('sha256', $rawBody, $secret), strtolower($signature))) {
            return $this->rejectInvalidSignature($request);
        }

        $body = json_decode($rawBody, true);
        if (! is_array($body)) {
            return response()->json(['message' => 'Invalid payload.'], 422);
        }
        $payload = is_array($body['payload'] ?? null) ? $body['payload'] : [];

        // The console's "test" button: must be answered 200 with a JSON body.
        if (($payload['channelName'] ?? null) === self::HEALTH_CHECK_CHANNEL) {
            return $this->ok();
        }

        $noticeId = $body['noticeId'] ?? null;
        $channel = $payload['channelName'] ?? null;
        if (($body['productId'] ?? null) !== self::PRODUCT_RTC
            || ! in_array($body['eventType'] ?? null, self::LEAVE_EVENTS, true)
            || ! is_string($noticeId) || $noticeId === '' || strlen($noticeId) > 200
            || ! is_string($channel) || $channel === ''
            || ! $this->isInteger($payload['uid'] ?? null)
            || ! $this->isInteger($payload['reason'] ?? null)
            // Without Agora's own timestamp a late delivery could bill minutes started after the real leave.
            || ! $this->isInteger($payload['ts'] ?? null) || (int) $payload['ts'] <= 0) {
            return $this->ok(ignored: true);
        }

        $dedupeKey = 'agora-ncs:'.sha1($noticeId);
        if (! Cache::add($dedupeKey, true, now()->addDay())) {
            return $this->ok(ignored: true);
        }

        try {
            $calls->handleProviderLeave($channel, (int) $payload['uid'], (int) $payload['reason'], $this->eventTime($payload['ts'] ?? null));
        } catch (Throwable $exception) {
            // A failed attempt must not be remembered as processed: answer 503 so Agora delivers the notice again.
            Cache::forget($dedupeKey);
            Log::error('Agora notification could not be applied.', ['exception' => $exception::class]);

            return response()->json(['ok' => false], 503);
        }

        return $this->ok();
    }

    /**
     * Only failed verifications count against a per-IP limiter, so abuse cannot block Agora's own (validly signed)
     * deliveries: those never reach this method.
     */
    private function rejectInvalidSignature(Request $request): JsonResponse
    {
        $key = self::INVALID_LIMIT_KEY.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::INVALID_LIMIT_PER_MINUTE)) {
            return response()->json(['message' => 'Too many requests.'], 429, ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);

        return response()->json(['message' => 'Invalid signature.'], 401);
    }

    private function ok(bool $ignored = false): JsonResponse
    {
        return response()->json($ignored ? ['ok' => true, 'ignored' => true] : ['ok' => true]);
    }

    private function isInteger(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && preg_match('/^\d{1,18}$/', $value) === 1);
    }

    /** Agora sends `ts` in seconds (already validated as a positive integer); milliseconds are tolerated. */
    private function eventTime(mixed $ts): CarbonImmutable
    {
        $seconds = (int) $ts > 10_000_000_000 ? intdiv((int) $ts, 1000) : (int) $ts;

        return CarbonImmutable::createFromTimestampUTC($seconds);
    }
}
