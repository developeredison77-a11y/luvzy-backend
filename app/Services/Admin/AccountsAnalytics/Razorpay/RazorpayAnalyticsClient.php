<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Razorpay;

use App\Services\Admin\AccountsAnalytics\Support\ProviderNotConfigured;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSyncException;
use App\Services\Payments\RazorpayClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Read-only Razorpay client for analytics. It sends GET requests only: no write method exists here, so analytics code can
 * never create an order, capture a payment or issue a refund. Credentials come from config through RazorpayClient's getters
 * and are never logged. Every list call returns one page of at most 100 items.
 */
final class RazorpayAnalyticsClient
{
    public const PAGE_SIZE = 100;

    public function __construct(private readonly RazorpayClient $config) {}

    /** @return list<string> Problems with the credentials or mode. Never contains a key value. */
    public function configurationIssues(): array
    {
        return $this->config->configurationIssues();
    }

    /** `test` or `live` while the server may talk to Razorpay, otherwise null. */
    public function mode(): ?string
    {
        return $this->config->mode();
    }

    public function currency(): string
    {
        return $this->config->currency();
    }

    /** @return list<array<string, mixed>> */
    public function listPayments(int $fromUnix, int $toUnix, int $skip = 0, int $count = self::PAGE_SIZE): array
    {
        return $this->page('/payments', $fromUnix, $toUnix, $skip, $count);
    }

    /** @return list<array<string, mixed>> */
    public function listRefunds(int $fromUnix, int $toUnix, int $skip = 0, int $count = self::PAGE_SIZE): array
    {
        return $this->page('/refunds', $fromUnix, $toUnix, $skip, $count);
    }

    /** @return list<array<string, mixed>> */
    public function listSettlements(int $fromUnix, int $toUnix, int $skip = 0, int $count = self::PAGE_SIZE): array
    {
        return $this->page('/settlements', $fromUnix, $toUnix, $skip, $count);
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws ProviderSyncException
     */
    private function page(string $path, int $fromUnix, int $toUnix, int $skip, int $count): array
    {
        $issues = $this->configurationIssues();
        if ($issues !== []) {
            throw new ProviderNotConfigured('Razorpay is not configured: '.implode('; ', $issues).'.');
        }

        $query = [
            'from' => max(0, $fromUnix),
            'to' => max(0, $toUnix),
            'count' => min(self::PAGE_SIZE, max(1, $count)),
            'skip' => max(0, $skip),
        ];

        try {
            $response = Http::withBasicAuth($this->config->keyId(), $this->config->keySecret())
                ->withoutRedirecting()
                ->baseUrl((string) config('services.razorpay.base_url', 'https://api.razorpay.com/v1'))
                ->acceptJson()
                ->connectTimeout(max(1, (int) config('accounts_analytics.http_connect_timeout', 5)))
                ->timeout(max(1, (int) config('accounts_analytics.http_timeout', 10)))
                ->get($path, $query);
        } catch (ConnectionException) {
            Log::warning('Razorpay analytics request could not connect.', ['path' => $path]);

            throw new ProviderSyncException('unreachable', 'Razorpay could not be reached.', true);
        }

        $this->assertSuccessful($response, $path);

        $body = $response->json();
        if (! is_array($body)) {
            throw new ProviderSyncException('provider_error', 'Razorpay returned an unexpected response.');
        }
        $items = $body['items'] ?? null;
        // An empty collection can omit `items` entirely.
        if ($items === null && ($body['entity'] ?? null) === 'collection') {
            return [];
        }
        if (! is_array($items)) {
            throw new ProviderSyncException('provider_error', 'Razorpay returned an unexpected list.');
        }

        return array_values(array_filter($items, 'is_array'));
    }

    private function assertSuccessful(Response $response, string $path): void
    {
        if ($response->successful()) {
            return;
        }
        $status = $response->status();
        Log::warning('Razorpay analytics request failed.', ['path' => $path, 'status' => $status, 'code' => $response->json('error.code')]);

        throw match (true) {
            $status === 429 => new ProviderSyncException('rate_limited', 'Razorpay rate limit reached. The sync resumes later.', true, 60),
            $status === 401 || $status === 403 => new ProviderSyncException('auth_failed', 'Razorpay rejected the API credentials.'),
            $status >= 500 => new ProviderSyncException('provider_error', 'Razorpay had a server error.', true),
            default => new ProviderSyncException('provider_error', 'Razorpay rejected the request (HTTP '.$status.').'),
        };
    }
}
