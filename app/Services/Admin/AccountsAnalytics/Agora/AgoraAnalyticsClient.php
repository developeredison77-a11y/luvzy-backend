<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Agora;

use App\Services\Admin\AccountsAnalytics\Support\ProviderSyncException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Read-only client of the Agora Console RESTful API (projects list and usage). GET only. The project list carries the
 * App Certificate (`sign_key`): it is dropped here and never leaves this class. Error messages never hold a URL, a
 * header or a response body.
 */
final class AgoraAnalyticsClient
{
    /** Agora allows 10 requests per second; stay under it, also across workers. */
    private const MAX_CALLS_PER_SECOND = 8;

    /** @return list<string> Human readable problems, never a secret value. */
    public function configurationIssues(): array
    {
        $issues = [];
        if ($this->customerId() === '') {
            $issues[] = 'Agora RESTful customer ID is not set (AGORA_CUSTOMER_ID).';
        }
        if ($this->customerSecret() === '') {
            $issues[] = 'Agora RESTful customer secret is not set (AGORA_CUSTOMER_SECRET).';
        }
        if ($this->appId() === '') {
            $issues[] = 'Agora App ID is not set (AGORA_APP_ID).';
        }
        if (! str_starts_with(strtolower($this->baseUrl()), 'https://')) {
            $issues[] = 'Agora REST base URL must be an https URL.';
        }

        return $issues;
    }

    public function appId(): string
    {
        return trim((string) config('agora.app_id'));
    }

    /** @return list<array{id: string, name: string, vendor_key: string, status: int|null}> */
    public function projects(): array
    {
        $body = $this->get('/dev/v1/projects');
        $list = $body['projects'] ?? null;
        if (! is_array($list)) {
            throw new ProviderSyncException('unexpected_response', 'Agora returned an unexpected project list.');
        }

        $projects = [];
        foreach ($list as $project) {
            if (! is_array($project) || ! isset($project['id'])) {
                continue;
            }
            // sign_key and recording_server are deliberately not copied.
            $projects[] = [
                'id' => (string) $project['id'],
                'name' => mb_substr((string) ($project['name'] ?? ''), 0, 120),
                'vendor_key' => (string) ($project['vendor_key'] ?? ''),
                'status' => isset($project['status']) && is_numeric($project['status']) ? (int) $project['status'] : null,
            ];
        }

        return $projects;
    }

    /**
     * @return array{meta: array<string, mixed>, usages: list<array{date: string, usage: array<string, float>}>}
     */
    public function usage(string $projectId, string $fromDate, string $toDate): array
    {
        $body = $this->get('/dev/v3/usage', ['project_id' => $projectId, 'from_date' => $fromDate, 'to_date' => $toDate, 'business' => 'default']);
        $rows = $body['usages'] ?? null;
        if (! is_array($rows)) {
            throw new ProviderSyncException('unexpected_response', 'Agora returned an unexpected usage response.');
        }

        $usages = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['date'] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2}/', $row['date']) !== 1) {
                continue;
            }
            $fields = [];
            foreach ((array) ($row['usage'] ?? []) as $field => $value) {
                if (is_string($field) && preg_match('/^[A-Za-z0-9_]{1,60}$/', $field) === 1 && is_numeric($value)) {
                    $fields[$field] = (float) $value;
                }
            }
            $usages[] = ['date' => substr($row['date'], 0, 10), 'usage' => $fields];
        }

        return ['meta' => is_array($body['meta'] ?? null) ? $body['meta'] : [], 'usages' => $usages];
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        $this->throttle();

        try {
            $response = $this->request()->get($path, $query);
        } catch (ConnectionException) {
            throw new ProviderSyncException('unreachable', 'Agora could not be reached. It will be retried.', true);
        }

        return $this->decode($response);
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        $status = $response->status();
        if ($status === 429) {
            throw new ProviderSyncException('rate_limited', 'Agora rate limit reached. It will be retried.', true, 6);
        }
        if ($status === 401 || $status === 403) {
            throw new ProviderSyncException('auth_failed', 'Agora rejected the RESTful credentials (HTTP '.$status.').');
        }
        if ($status >= 500) {
            throw new ProviderSyncException('provider_error', 'Agora had a server error (HTTP '.$status.'). It will be retried.', true);
        }
        if ($status !== 200 && $status !== 201) {
            throw new ProviderSyncException('provider_error', 'Agora rejected the request (HTTP '.$status.').');
        }
        $json = $response->json();
        if (! is_array($json)) {
            throw new ProviderSyncException('unexpected_response', 'Agora returned a response that is not JSON.');
        }

        return $json;
    }

    private function request(): PendingRequest
    {
        return Http::withBasicAuth($this->customerId(), $this->customerSecret())
            ->withoutRedirecting()
            ->baseUrl(rtrim($this->baseUrl(), '/'))
            ->acceptJson()
            ->connectTimeout(max(1, (int) config('accounts_analytics.http_connect_timeout', 5)))
            ->timeout(max(1, (int) config('accounts_analytics.http_timeout', 10)));
    }

    /** Keeps calls under 8 per second (shared cache, so also across workers). Waits for the next second when full. */
    private function throttle(): void
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $key = 'accounts-analytics:agora:qps:'.time();
            if (! RateLimiter::tooManyAttempts($key, self::MAX_CALLS_PER_SECOND)) {
                RateLimiter::hit($key, 2);

                return;
            }
            usleep(150_000);
        }
    }

    private function customerId(): string
    {
        return trim((string) config('agora.rest.customer_id'));
    }

    private function customerSecret(): string
    {
        return trim((string) config('agora.rest.customer_secret'));
    }

    private function baseUrl(): string
    {
        return trim((string) config('agora.rest.base_url'));
    }
}
