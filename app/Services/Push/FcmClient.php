<?php

declare(strict_types=1);

namespace App\Services\Push;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Sends one FCM HTTP v1 message. Never logs registration ids or message bodies. */
final class FcmClient
{
    private const TIMEOUT_SECONDS = 5;

    public function __construct(
        private readonly FcmAccessTokenProvider $tokens,
        private readonly string $projectId,
    ) {}

    /** @param  array<string,mixed>  $message  the `message` object of the HTTP v1 request */
    public function send(array $message): FcmResult
    {
        return $this->sendWithOutcome($message)->result;
    }

    /** @param  array<string,mixed>  $message  the `message` object of the HTTP v1 request */
    public function sendWithOutcome(array $message): FcmSendOutcome
    {
        try {
            $response = Http::withToken($this->tokens->token())
                ->acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->post("https://fcm.googleapis.com/v1/projects/{$this->projectId}/messages:send", ['message' => $message]);
        } catch (Throwable $exception) {
            Log::warning('FCM send failed before a response.', ['exception' => $exception::class]);

            return new FcmSendOutcome(FcmResult::Retryable, null, 'network');
        }

        if ($response->successful()) {
            return new FcmSendOutcome(FcmResult::Sent, is_string($response->json('name')) ? $response->json('name') : null);
        }

        $status = $response->status();
        $error = (array) $response->json('error', []);
        $code = $this->errorCode($error);

        if ($status === 401) {
            $this->tokens->forget(); // Expired or revoked bearer: the retry fetches a new one.

            return new FcmSendOutcome(FcmResult::Retryable, null, 'UNAUTHENTICATED');
        }
        if ($status === 404 || in_array($code, ['UNREGISTERED', 'SENDER_ID_MISMATCH'], true) || ($status === 400 && $this->isTargetViolation($error))) {
            return new FcmSendOutcome(FcmResult::Unregistered, null, $code !== '' ? $code : 'http_'.$status);
        }
        if ($status === 429 || $status >= 500 || in_array($code, ['QUOTA_EXCEEDED', 'UNAVAILABLE', 'INTERNAL'], true)) {
            return new FcmSendOutcome(FcmResult::Retryable, null, $code !== '' ? $code : 'http_'.$status);
        }

        Log::warning('FCM rejected a message.', ['status' => $status, 'code' => $code]);

        return new FcmSendOutcome(FcmResult::Failed, null, $code !== '' ? $code : 'http_'.$status);
    }

    /** @param  array<string,mixed>  $error */
    private function errorCode(array $error): string
    {
        foreach ((array) ($error['details'] ?? []) as $detail) {
            if (is_array($detail) && isset($detail['errorCode']) && is_string($detail['errorCode'])) {
                return $detail['errorCode'];
            }
        }

        return is_string($error['status'] ?? null) ? $error['status'] : '';
    }

    /**
     * INVALID_ARGUMENT counts as a dead target only when the violation names the target field.
     *
     * @param  array<string,mixed>  $error
     */
    private function isTargetViolation(array $error): bool
    {
        if (($error['status'] ?? null) !== 'INVALID_ARGUMENT') {
            return false;
        }
        foreach ((array) ($error['details'] ?? []) as $detail) {
            foreach ((array) (is_array($detail) ? ($detail['fieldViolations'] ?? []) : []) as $violation) {
                $field = is_array($violation) ? (string) ($violation['field'] ?? '') : '';
                if (in_array($field, ['message.token', 'message.fid'], true)) {
                    return true;
                }
            }
        }

        return (bool) preg_match('/registration token|installation id|\bfid\b/i', (string) ($error['message'] ?? ''));
    }
}
