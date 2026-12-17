<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Result cache whose key carries a version per provider. Every sync bumps its provider's version, so new data shows up at
 * once and the old entries simply expire.
 */
final class AccountsAnalyticsCache
{
    /** @param  list<string>  $providers */
    public function remember(array $providers, string $key, int $ttl, Closure $fn): mixed
    {
        $versions = [];
        foreach ($providers as $provider) {
            $versions[] = $provider.'='.(int) Cache::get($this->versionKey($provider), 0);
        }

        return Cache::remember('accounts-analytics:data:'.sha1($key.'|'.implode(',', $versions)), $ttl, $fn);
    }

    public function bump(string $provider): void
    {
        Cache::add($this->versionKey($provider), 0);
        Cache::increment($this->versionKey($provider));
    }

    private function versionKey(string $provider): string
    {
        return 'accounts-analytics:version:'.$provider;
    }
}
