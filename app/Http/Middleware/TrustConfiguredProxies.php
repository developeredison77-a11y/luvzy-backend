<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Trusts only the proxies listed in config('app.trusted_proxies') (env TRUSTED_PROXIES), and only the
 * X-Forwarded-For/Proto/Port headers. X-Forwarded-Host is never trusted. Wildcards ('*', '**'), 'REMOTE_ADDR'
 * and /0 CIDRs are dropped, and an empty list trusts nothing: it never falls back to the framework defaults
 * (config('trustedproxy.proxies'), or '*' on Laravel Cloud/Forge/Vapor). In production a dropped wildcard is logged
 * as critical (once per process).
 *
 * The one exception is an explicit opt-in, TRUSTED_PROXIES_ALLOW_ALL=true (config app.trusted_proxies_allow_all), for
 * a platform whose edge IPs are dynamic and unlisted: it trusts whichever peer connects (REMOTE_ADDR), so it is only
 * safe when the app is unreachable except through that platform's edge. It is off by default and logs a warning.
 * Reading config here (not env() or a bootstrap-time list) keeps this working with config:cache.
 */
final class TrustConfiguredProxies extends TrustProxies
{
    private static bool $reported = false;

    /** @return array<int, string> */
    protected function proxies(): array
    {
        $configured = array_values(array_filter(
            array_map('trim', array_map('strval', (array) config('app.trusted_proxies', []))),
            static fn (string $proxy): bool => $proxy !== '',
        ));
        $safe = array_values(array_filter(
            $configured,
            static fn (string $proxy): bool => ! in_array($proxy, ['*', '**', 'REMOTE_ADDR'], true) && ! preg_match('#/0+$#', $proxy),
        ));

        if (count($safe) !== count($configured) && ! self::allowAll() && app()->environment('production') && ! self::$reported) {
            self::$reported = true;
            Log::critical('TRUSTED_PROXIES contains a wildcard or /0 range; it is ignored and no extra proxy is trusted. List the exact proxy IPs or CIDRs.');
        }

        return $safe;
    }

    private static function allowAll(): bool
    {
        return (bool) config('app.trusted_proxies_allow_all', false);
    }

    protected function setTrustedProxyIpAddresses(Request $request): void
    {
        $proxies = $this->proxies();

        if (self::allowAll()) {
            $remote = (string) $request->server->get('REMOTE_ADDR', '');
            if ($remote !== '') {
                $proxies[] = $remote;
            }
            if (! self::$reported) {
                self::$reported = true;
                Log::warning('TRUSTED_PROXIES_ALLOW_ALL is on: every directly connected peer is trusted to set X-Forwarded-For. Only safe when the app is reachable solely through the platform edge.');
            }
        }

        $request->setTrustedProxies($proxies, $this->getTrustedHeaderNames());
    }

    protected function headers(): int
    {
        return Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT;
    }
}
