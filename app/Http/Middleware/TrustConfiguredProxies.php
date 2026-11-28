<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

/**
 * Trusts only the proxies listed in config('app.trusted_proxies') (env TRUSTED_PROXIES), and only the
 * X-Forwarded-For/Proto/Port headers. X-Forwarded-Host is never trusted. Wildcards ('*', '**'), 'REMOTE_ADDR'
 * and /0 CIDRs are dropped, and an empty list trusts nothing: it never falls back to the framework defaults
 * (config('trustedproxy.proxies'), or '*' on Laravel Cloud/Forge/Vapor).
 * Reading config here (not env() or a bootstrap-time list) keeps this working with config:cache.
 */
final class TrustConfiguredProxies extends TrustProxies
{
    /** @return array<int, string> */
    protected function proxies(): array
    {
        return array_values(array_filter(
            array_map('trim', array_map('strval', (array) config('app.trusted_proxies', []))),
            static fn (string $proxy): bool => $proxy !== ''
                && ! in_array($proxy, ['*', '**', 'REMOTE_ADDR'], true)
                && ! preg_match('#/0+$#', $proxy),
        ));
    }

    protected function setTrustedProxyIpAddresses(Request $request): void
    {
        $request->setTrustedProxies($this->proxies(), $this->getTrustedHeaderNames());
    }

    protected function headers(): int
    {
        return Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT;
    }
}
