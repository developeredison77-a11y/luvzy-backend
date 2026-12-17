<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\ApiTxt;

use App\Services\Admin\AccountsAnalytics\Support\ProviderSyncException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Read-only APITxT client: the Balance API only. The key goes in a form body (POST), like the OTP sender, never in the URL.
 * Checked live on 2026-12-17: the `authkey` header the docs show answers 400 "Authentication Key is required".
 */
final class ApiTxtAnalyticsClient
{
    /** @return list<string> Never contains a secret value. */
    public function configurationIssues(): array
    {
        $issues = [];
        if (trim((string) config('services.apitxt.auth_key')) === '') {
            $issues[] = 'APITXT_AUTH_KEY is not set.';
        }
        $baseUrl = (string) config('services.apitxt.base_url');
        if (! str_starts_with(strtolower($baseUrl), 'https://') || filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
            $issues[] = 'APITXT_BASE_URL must be a valid https URL.';
        }
        if (trim((string) config('services.apitxt.balance_endpoint')) === '') {
            $issues[] = 'APITXT_BALANCE_ENDPOINT is not set.';
        }

        return $issues;
    }

    /**
     * @return array{balance: float, currency: string|null} currency is null when APITxT did not report one
     *
     * @throws ProviderSyncException
     */
    public function balance(): array
    {
        $url = rtrim((string) config('services.apitxt.base_url'), '/').'/'.ltrim((string) config('services.apitxt.balance_endpoint'), '/');

        try {
            $response = Http::asForm()->withoutRedirecting()
                ->acceptJson()->connectTimeout(max(1, (int) config('accounts_analytics.http_connect_timeout', 5)))->timeout(max(1, (int) config('accounts_analytics.http_timeout', 10)))->post($url, ['authkey' => (string) config('services.apitxt.auth_key')]);
        } catch (Throwable $exception) {
            Log::warning('APITxT balance request failed.', ['reason' => class_basename($exception)]);

            throw new ProviderSyncException('unreachable', 'APITxT could not be reached.', true);
        }

        $status = $response->status();
        match (true) {
            $status === 401 => throw new ProviderSyncException('auth_failed', 'APITxT rejected the auth key.'),
            $status === 403 => throw new ProviderSyncException('forbidden_or_ip_not_whitelisted', 'APITxT refused the request: the key is disabled or this server IP is not whitelisted.'),
            $status === 429 => throw new ProviderSyncException('rate_limited', 'APITxT rate limit reached.', true, 60),
            $status >= 500 => throw new ProviderSyncException('provider_error', 'APITxT had a server error.', true),
            ! $response->successful() => throw new ProviderSyncException('unexpected_response', 'APITxT answered with an unexpected HTTP status.'),
            default => null,
        };

        $body = $response->json();
        if (! is_array($body)) {
            throw new ProviderSyncException('unexpected_response', 'APITxT returned an unreadable balance response.');
        }
        // APITxT can answer errors with HTTP 200 and a non-success status.
        $providerStatus = $body['status'] ?? null;
        if (! (is_string($providerStatus) && strtolower($providerStatus) === 'success')) {
            $word = is_string($providerStatus) ? strtolower($providerStatus) : '';
            if (str_contains($word, 'auth')) {
                throw new ProviderSyncException('auth_failed', 'APITxT rejected the auth key.');
            }

            throw new ProviderSyncException('provider_error', 'APITxT reported an error for the balance request.');
        }

        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $balance = $data['balance'] ?? null;
        if (! (is_int($balance) || is_float($balance) || (is_string($balance) && is_numeric($balance)))) {
            throw new ProviderSyncException('unexpected_response', 'APITxT returned a balance response without a balance.');
        }
        $currency = is_string($data['currency'] ?? null) && preg_match('/^[A-Za-z]{3}$/', $data['currency']) === 1 ? strtoupper($data['currency']) : null;

        return ['balance' => round((float) $balance, 4), 'currency' => $currency];
    }
}
