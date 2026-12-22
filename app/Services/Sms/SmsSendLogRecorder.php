<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Models\SmsSendLog;
use App\Services\Auth\SmsSendReceipt;
use App\Support\Auth\PhoneNumber;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes one sms_send_logs row per OTP SMS attempt. This is bookkeeping for the admin analytics: it must never change
 * how a send behaves, so every failure here (missing table, duplicate request id, bad data) is swallowed.
 */
final class SmsSendLogRecorder
{
    public function recordSent(SmsSendReceipt $receipt, string $phone, string $purpose): void
    {
        try {
            $this->write($receipt, $phone, $purpose, 'sent');
        } catch (Throwable $exception) {
            Log::warning('SMS send log failed.', ['reason' => class_basename($exception)]);
        }
    }

    public function recordFailed(?SmsSendReceipt $receipt, string $phone, string $purpose): void
    {
        try {
            $receipt ??= SmsSendReceipt::none((bool) config('services.apitxt.enabled') ? 'apitxt' : 'twilio');
            $this->write($receipt, $phone, $purpose, 'failed');
        } catch (Throwable $exception) {
            Log::warning('SMS send log failed.', ['reason' => class_basename($exception)]);
        }
    }

    private function write(SmsSendReceipt $receipt, string $phone, string $purpose, string $status): void
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $sent = $status === 'sent';
        // A sent row without a request id can never match a delivery report, so it is not left pending forever.
        $noRequestId = $sent && ($receipt->requestId === null || $receipt->requestId === '');

        SmsSendLog::query()->create([
            'provider' => mb_substr($receipt->provider, 0, 20),
            'purpose' => $purpose === '' ? null : mb_substr($purpose, 0, 40),
            'request_id' => $sent ? $receipt->requestId : null,
            'phone_hash' => PhoneNumber::fingerprint($phone),
            'phone_last4' => strlen($digits) >= 4 ? substr($digits, -4) : null,
            'status' => $status,
            'http_status' => $receipt->httpStatus,
            'provider_status' => $receipt->providerStatus === null ? null : mb_substr($receipt->providerStatus, 0, 40),
            'provider_message' => $receipt->providerMessage === null ? null : mb_substr($receipt->providerMessage, 0, 200),
            'cost' => $sent ? $receipt->cost : null,
            'currency' => $sent && $receipt->cost !== null && $receipt->currency !== null ? strtoupper(substr($receipt->currency, 0, 3)) : null,
            'delivery_status' => $sent ? ($noRequestId ? 'unknown' : 'pending') : null,
            'delivery_failed_reason' => $noRequestId ? 'no_request_id' : null,
        ]);
    }
}
