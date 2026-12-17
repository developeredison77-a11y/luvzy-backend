<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsSettingsService;
use App\Services\Sms\ApiTxtDeliveryReportProcessor;
use App\Support\Auth\ClientIp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * APITxT OTP delivery reports. APITxT documents no signature, so the URL carries a secret token (at least 32
 * characters, compared in constant time). It can only update delivery fields of SMS rows that already exist.
 */
final class ApiTxtDeliveryWebhookController extends Controller
{
    private const MIN_TOKEN_LENGTH = 32;

    private const MAX_BODY_BYTES = 262144;

    private const MAX_ITEMS = 500;

    private const MAX_REPORTS = 20;

    private const INVALID_LIMIT_KEY = 'apitxt-webhook-invalid:';

    private const INVALID_LIMIT_PER_MINUTE = 30;

    public function __invoke(Request $request, string $token, ApiTxtDeliveryReportProcessor $processor, AccountsAnalyticsSettingsService $settings): JsonResponse
    {
        $expected = config('services.apitxt.webhook_token');
        if (! is_string($expected) || strlen($expected) < self::MIN_TOKEN_LENGTH) {
            // Feature off: answer like an unknown route.
            return $this->notFound();
        }

        $key = self::INVALID_LIMIT_KEY.ClientIp::key($request);
        if (RateLimiter::tooManyAttempts($key, self::INVALID_LIMIT_PER_MINUTE)) {
            return response()->json(['message' => 'Too many requests.'], 429, ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        if (! hash_equals($expected, $token)) {
            RateLimiter::hit($key, 60);

            return $this->notFound();
        }

        // Size and content type are checked before any input is read: a multipart body would otherwise bypass the size cap.
        if ($this->tooLarge($request) || str_contains(strtolower((string) $request->header('Content-Type')), 'multipart/form-data')) {
            return $this->invalid();
        }
        $items = $this->items($request);
        if ($items === null) {
            return $this->invalid();
        }

        $result = $processor->process($items);

        try {
            $settings->mergeState('apitxt', ['webhook_last_received_at' => now()->toIso8601String()]);
        } catch (Throwable $exception) {
            Log::warning('APITxT webhook state update failed.', ['reason' => class_basename($exception)]);
        }

        return response()->json(['status' => 'ok', 'updated' => $result['updated'], 'ignored' => $result['ignored']]);
    }

    /**
     * The `data` form field holds a JSON string; a JSON body with `data` (string or array) or a bare list is accepted too.
     *
     * @return list<array{requestId: string, report: list<array<string, mixed>>}>|null
     */
    private function items(Request $request): ?array
    {
        $data = $request->input('data');
        if (is_string($data) && strlen($data) > self::MAX_BODY_BYTES) {
            return null;
        }
        if ($data === null && $request->isJson()) {
            $json = $request->json()->all();
            $data = array_is_list($json) && $json !== [] ? $json : null;
        }
        if (is_string($data)) {
            $data = json_decode($data, true);
        }
        if (! is_array($data) || ! array_is_list($data) || $data === [] || count($data) > self::MAX_ITEMS) {
            return null;
        }

        $items = [];
        foreach ($data as $item) {
            if (! is_array($item)) {
                return null;
            }
            $requestId = $item['requestId'] ?? null;
            $reports = $item['report'] ?? null;
            if (! is_string($requestId) || preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $requestId) !== 1
                || ! is_array($reports) || ! array_is_list($reports) || count($reports) > self::MAX_REPORTS) {
                return null;
            }
            foreach ($reports as $report) {
                if (! is_array($report)) {
                    return null;
                }
            }
            $items[] = ['requestId' => $requestId, 'report' => $reports];
        }

        return $items;
    }

    private function tooLarge(Request $request): bool
    {
        $declared = $request->header('Content-Length');

        return (is_string($declared) && ctype_digit($declared) && (int) $declared > self::MAX_BODY_BYTES)
            || strlen($request->getContent()) > self::MAX_BODY_BYTES;
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }

    private function invalid(): JsonResponse
    {
        return response()->json(['message' => 'Invalid payload.'], 422);
    }
}
