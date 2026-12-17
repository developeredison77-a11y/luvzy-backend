<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics;

use App\Services\Admin\AccountsAnalytics\Contracts\AnalyticsProvider;

/** The providers named in config('accounts_analytics.providers'), in tab order. A class that is not installed yet is skipped. */
final class ProviderRegistry
{
    /** @var array<string, AnalyticsProvider>|null */
    private ?array $providers = null;

    /** @return list<AnalyticsProvider> */
    public function all(): array
    {
        if ($this->providers === null) {
            $this->providers = [];
            foreach ((array) config('accounts_analytics.providers', []) as $key => $class) {
                if (! is_string($key) || ! is_string($class) || ! class_exists($class)) {
                    continue;
                }
                $provider = app($class);
                if ($provider instanceof AnalyticsProvider) {
                    $this->providers[$key] = $provider;
                }
            }
        }

        return array_values($this->providers);
    }

    public function has(string $key): bool
    {
        return in_array($key, $this->keys(), true);
    }

    /** Aborts with 404 for a key that is not registered. */
    public function get(string $key): AnalyticsProvider
    {
        $this->all();
        $provider = $this->providers[$key] ?? null;
        abort_if($provider === null, 404);

        return $provider;
    }

    /** @return list<string> */
    public function keys(): array
    {
        $this->all();

        return array_keys($this->providers ?? []);
    }

    /** @return array<string, string> dataset key => label, over every provider */
    public function exportDatasets(): array
    {
        $datasets = [];
        foreach ($this->all() as $provider) {
            $datasets += $provider->exportDatasets();
        }

        return $datasets;
    }

    /** The provider that owns an export dataset, or null. */
    public function providerForDataset(string $dataset): ?AnalyticsProvider
    {
        foreach ($this->all() as $provider) {
            if (array_key_exists($dataset, $provider->exportDatasets())) {
                return $provider;
            }
        }

        return null;
    }
}
