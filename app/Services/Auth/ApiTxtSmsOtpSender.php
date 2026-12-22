<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * APITxT SMS OTP delivery (POST form to the sendOTP endpoint). Laravel still generates, stores (HMAC only) and verifies
 * the code; the provider only delivers it. Success is accepted only on a clear signal (`status` true or a success word, or `type` success).
 */
final class ApiTxtSmsOtpSender implements SmsOtpSender
{
    private const SUCCESS_STATUSES = ['success', 'ok', 'sent'];

    public function assertConfigured(): void
    {
        $baseUrl = (string) config('services.apitxt.base_url');

        if (
            ! (bool) config('services.apitxt.enabled')
            || trim((string) config('services.apitxt.auth_key')) === ''
            || ! str_starts_with(strtolower($baseUrl), 'https://')
            || filter_var($baseUrl, FILTER_VALIDATE_URL) === false
            || trim((string) config('services.apitxt.otp_endpoint')) === ''
        ) {
            throw new SmsOtpNotConfigured('SMS delivery is not configured.');
        }
    }

    public function send(string $phone, string $code): SmsSendReceipt
    {
        $this->assertConfigured();
        $authKey = (string) config('services.apitxt.auth_key');
        $country = $this->optional('country');
        $url = rtrim((string) config('services.apitxt.base_url'), '/').'/'.ltrim((string) config('services.apitxt.otp_endpoint'), '/');

        $params = [
            'authkey' => $authKey,
            'mobile' => $this->mobile($phone, $country),
            'otp' => $code,
            'channel' => (string) config('services.apitxt.channel'),
        ];
        foreach (['template_id' => $this->optional('template_id'), 'country' => $country] as $name => $value) {
            if ($value !== null) {
                $params[$name] = $value;
            }
        }

        try {
            // No retries: a retry after a timeout could send a second SMS. The connect phase (DNS, TCP and TLS) gets
            // 10 seconds because slow mobile networks can need about 5 seconds for the TLS handshake alone.
            $response = Http::asForm()->acceptJson()->connectTimeout(10)->timeout(15)->post($url, $params);
        } catch (Throwable $exception) {
            // Only the class and the cURL error number are logged: the message can carry the URL.
            $context = ['reason' => class_basename($exception)];
            if (preg_match('/\bcURL error (\d{1,3})\b/', $exception->getMessage(), $match) === 1) {
                $context['curl_error'] = (int) $match[1];
            }
            Log::warning('APITxT OTP delivery failed.', $context);

            throw new SmsOtpDeliveryFailed('SMS provider could not complete the delivery request.', previous: $exception, receipt: SmsSendReceipt::none('apitxt'));
        }

        $body = $response->json();
        $secrets = [$authKey, $code, $phone, $params['mobile']];
        if ($response->successful() && is_array($body) && ! array_is_list($body) && $this->isSuccess($body)) {
            return $this->receipt($response->status(), $body, $secrets);
        }

        $providerStatus = $this->providerStatus($body);
        $providerMessage = $this->providerMessage($body, $secrets);
        Log::warning('APITxT OTP delivery failed.', [
            'http_status' => $response->status(),
            'provider_status' => $providerStatus,
            'provider_message' => $providerMessage,
        ]);

        throw new SmsOtpDeliveryFailed(
            'SMS provider rejected the delivery request.',
            receipt: new SmsSendReceipt('apitxt', httpStatus: $response->status(), providerStatus: $providerStatus, providerMessage: $providerMessage),
        );
    }

    /**
     * Reads the optional `data.request_id` and `data.cost` of a success body. It must never throw: the SMS is already
     * sent, so any surprise in the body only means a receipt with empty fields.
     *
     * @param  array<string, mixed>  $body
     * @param  list<string>  $secrets
     */
    private function receipt(int $httpStatus, array $body, array $secrets): SmsSendReceipt
    {
        try {
            $data = is_array($body['data'] ?? null) ? $body['data'] : [];
            $requestId = $data['request_id'] ?? null;
            $requestId = is_string($requestId) && preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $requestId) === 1 ? $requestId : null;
            $cost = $data['cost'] ?? null;
            $cost = (is_int($cost) || is_float($cost) || (is_string($cost) && is_numeric($cost))) && (float) $cost >= 0 && (float) $cost <= 1000 ? (float) $cost : null;

            return new SmsSendReceipt('apitxt', $requestId, $cost, null, $httpStatus, $this->providerStatus($body), $this->providerMessage($body, $secrets));
        } catch (Throwable) {
            return SmsSendReceipt::none('apitxt');
        }
    }

    /** Digits of the E.164 number; the national number when it carries the configured country code (the code is sent in its own field). */
    private function mobile(string $phone, ?string $country): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if ($country !== null && str_starts_with($digits, $country) && strlen($digits) - strlen($country) === 10) {
            return substr($digits, strlen($country));
        }

        return $digits;
    }

    private function optional(string $key): ?string
    {
        $value = config('services.apitxt.'.$key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** @param  array<string, mixed>  $body */
    private function isSuccess(array $body): bool
    {
        $status = $body['status'] ?? null;
        if ($status === true) {
            return true;
        }
        if (is_string($status) && in_array(strtolower($status), self::SUCCESS_STATUSES, true)) {
            return true;
        }

        return is_string($body['type'] ?? null) && strtolower($body['type']) === 'success';
    }

    private function providerStatus(mixed $body): ?string
    {
        if (! is_array($body) || ! isset($body['status']) || ! is_scalar($body['status'])) {
            return null;
        }

        return mb_substr(is_bool($body['status']) ? ($body['status'] ? 'true' : 'false') : (string) $body['status'], 0, 40);
    }

    /** @param  list<string>  $secrets */
    private function providerMessage(mixed $body, array $secrets): ?string
    {
        if (! is_array($body) || ! isset($body['message']) || ! is_scalar($body['message'])) {
            return null;
        }

        $message = (string) $body['message'];
        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $message = str_replace($secret, '[removed]', $message);
            }
        }
        $message = preg_replace('/\d{4,}/', '[digits]', $message) ?? '';

        return mb_substr($message, 0, 200);
    }
}
