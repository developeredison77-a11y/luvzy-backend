<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * One place that knows the two member API surfaces share their routes.
 *
 * The website (and app builds released before the mobile API) call `/api/v1/...`. The mobile app calls
 * `/api/mobile/v1/...`, defined by `routes/api/mobile.php` from the same shared route file, so every member route has a
 * mobile twin with the same controller and middleware. Mobile route names carry the `mobile.` prefix
 * (`mobile.api.chat.messages.store`), and mobile sign-in lives at `/api/mobile/v1/auth/*` instead of `/api/v1/app/auth/*`.
 *
 * Middleware that keys behaviour on a path or route name (verification lock, no-store headers, toasts, realtime hints)
 * reads the canonical `/api/v1` path and name from here, so a mobile request is treated exactly like its website twin.
 */
final class ApiRoutes
{
    public const MOBILE_NAME_PREFIX = 'mobile.';

    public const MOBILE_PATH_PREFIX = 'api/mobile/v1/';

    private const MOBILE_AUTH_PREFIX = 'api/mobile/v1/auth/';

    /** The request path without slashes at either end, with a mobile path mapped to its `api/v1` twin. */
    public static function canonicalPath(Request $request): string
    {
        return self::canonicalize(trim($request->path(), '/'));
    }

    /** Maps an already trimmed path (raw or decoded) to its canonical `api/v1` form. */
    public static function canonicalize(string $path): string
    {
        if (str_starts_with($path, self::MOBILE_AUTH_PREFIX)) {
            return 'api/v1/app/auth/'.substr($path, strlen(self::MOBILE_AUTH_PREFIX));
        }

        if (str_starts_with($path, self::MOBILE_PATH_PREFIX)) {
            return 'api/v1/'.substr($path, strlen(self::MOBILE_PATH_PREFIX));
        }

        return $path;
    }

    /** The route name without the `mobile.` prefix ('' for an unnamed route). */
    public static function canonicalName(Request $request): string
    {
        $name = (string) $request->route()?->getName();

        return str_starts_with($name, self::MOBILE_NAME_PREFIX) ? substr($name, strlen(self::MOBILE_NAME_PREFIX)) : $name;
    }

    /** Like Request::routeIs(), but a mobile route also matches the patterns of its website twin. */
    public static function routeIs(Request $request, string ...$patterns): bool
    {
        $name = self::canonicalName($request);

        return $name !== '' && Str::is($patterns, $name);
    }

    /**
     * Host earnings, withdrawal and payout-account routes, whose responses must never be cached. Decided by the matched
     * route when there is one (encoding-proof: `earnings%2Foverview` still matches its route), else by the decoded path
     * (requests refused before or without routing, e.g. 401/404).
     */
    public static function isHostFinancial(Request $request): bool
    {
        if ($request->route() !== null && self::routeIs($request, 'api.host.earnings.*', 'api.host.withdrawals.*', 'api.host.payout-account.*')) {
            return true;
        }

        $path = rawurldecode(self::canonicalPath($request));

        return str_starts_with($path, 'api/v1/host/earnings/')
            || str_starts_with($path, 'api/v1/host/withdrawals')
            || $path === 'api/v1/host/payout-account';
    }
}
