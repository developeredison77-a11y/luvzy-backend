<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\CallSession;
use App\Services\AppSettings\AppSettingsService;
use App\Support\ApiRoutes;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Admin-controlled maintenance and minimum-version gates for the member API (the `api` group).
 *
 * - The app surface is `/api/mobile/v1/*`. `/api/v1/*` is the website surface, except that a request carrying a Sanctum personal
 *   access token (the app's bearer token; the backend hands the app `/api/v1/home/...` media URLs) counts as the app. Cookie
 *   sessions and guests are the website. No client header decides this. Anything else (webhooks outside those
 *   prefixes, `/api/broadcasting/auth`) is never gated. Webhooks under `/api/v1` and the signed push decline are listed below.
 * - Exempt paths are decided before the settings are read, and a failure reading them fails open (reported, no gate).
 * - Precedence: maintenance (503) before version (426). Version gates the app surface only; a missing or unparsable
 *   `X-App-Version` passes (old installs).
 * - The surface and every exemption are decided on the percent-decoded path, exactly as the router matches it, so an encoded
 *   slash (`/api/mobile%2Fv1/me`) cannot dodge the gate.
 * - During a gate only logout and calls already in progress keep working. A signed-in member can always end, reject or cancel
 *   a call and read call state (call details, heartbeat, incoming call), even after the server moved the call out of an active
 *   status, so a ring that ends during a gate clears on the client and a late `end` never gets 503/426. The call services check
 *   that the member takes part in the call. A member who is in a ringing or ongoing call also keeps IN_CALL_ROUTES (token,
 *   gifts, gift requests, call config and gift catalog). Every other route is gated, and starting or accepting a call is refused
 *   for everyone.
 * - The settings come from the cached public payload; the call table is read only when a gate is on and the route is not exempt.
 */
final class EnforceClientAccess
{
    private const APP_PREFIX = 'api/mobile/v1/';

    private const WEBSITE_PREFIX = 'api/v1/';

    /** Canonical (`api/v1`) paths never gated on either surface. */
    private const EXEMPT_PATHS = ['api/v1/app-status', 'api/v1/auth/logout', 'api/v1/app/auth/logout'];

    /** Server-to-server callers: no member, no client version. */
    private const WEBHOOK_PATTERNS = ['api/v1/payments/razorpay/webhook', 'api/v1/agora/notifications', 'api/v1/sms/apitxt/*'];

    /** Website only: legal documents, account deletion signed out (SMS code) and signed in (POST /account/deletion). */
    private const WEBSITE_EXEMPT_PATTERNS = ['api/v1/documents/*', 'api/v1/website/account/deletion/*', 'api/v1/account/deletion'];

    /** Refused for everyone while a gate is on, even for a member in a call. */
    private const NEW_CALL_ROUTES = ['api.calls.store', 'api.calls.accept'];

    /** A signed-in member can always end a call and read its state, whatever the call's status now (participation checked by the service). */
    private const SIGNED_IN_CALL_ROUTES = [
        'api.calls.end', 'api.calls.reject', 'api.calls.cancel', 'api.calls.show', 'api.calls.heartbeat', 'api.calls.incoming',
    ];

    /** Payment confirmation: a member who paid just before a gate must not see an error (coins also arrive by webhook). Signed in only. */
    private const SIGNED_IN_ROUTES = ['api.wallet.orders.verify', 'api.wallet.play-purchases.store'];

    /** Needed by the call screens while a call rings or runs; allowed only for a member with an active call. */
    private const IN_CALL_ROUTES = [
        'api.calls.config', 'api.calls.gift-catalog', 'api.calls.token',
        'api.calls.gifts.*', 'api.calls.gift-requests.*',
    ];

    public function __construct(private readonly AppSettingsService $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        $path = trim(rawurldecode($request->path()), '/');
        $isMobilePath = str_starts_with($path, self::APP_PREFIX);
        if (! $isMobilePath && ! str_starts_with($path, self::WEBSITE_PREFIX)) {
            return $next($request);
        }
        if ($isMobilePath && str_starts_with($path, self::APP_PREFIX.'push/')) {
            return $next($request);
        }

        // Decided on the path alone, before any settings are read: a settings failure must never block these.
        $canonical = ApiRoutes::canonicalize($path);
        if (in_array($canonical, self::EXEMPT_PATHS, true) || Str::is(self::WEBHOOK_PATTERNS, $canonical)) {
            return $next($request);
        }

        // Fail open on the settings read only: if the settings (cache or table) cannot be read, no gate applies, so members and
        // callers are never locked out by it. Everything after the read runs normally.
        try {
            $payload = $this->settings->payload();
        } catch (Throwable $e) {
            report($e);

            return $next($request);
        }

        return $this->refusal($request, $payload, $canonical, $isMobilePath) ?? $next($request);
    }

    /** The 503/426 response when the request is gated, null when it may proceed. */
    private function refusal(Request $request, array $payload, string $canonical, bool $isMobilePath): ?Response
    {
        $minimum = AppSettingsService::effectiveMinimum($payload['android']['update']);
        $androidMaintenance = (bool) $payload['android']['maintenance']['enabled'];
        $websiteMaintenance = (bool) $payload['website']['maintenance']['enabled'];
        if (! $androidMaintenance && ! $websiteMaintenance && $minimum === null) {
            return null;
        }

        $isApp = $isMobilePath || $this->isAppToken($request);
        $maintenance = $payload[$isApp ? 'android' : 'website']['maintenance'];
        $maintenanceOn = (bool) $maintenance['enabled'];
        $outdated = $isApp && ! $maintenanceOn && $this->belowMinimum($request, $minimum);
        if (! $maintenanceOn && ! $outdated) {
            return null;
        }

        if (! $isApp && Str::is(self::WEBSITE_EXEMPT_PATTERNS, $canonical)) {
            return null;
        }

        if ($this->routeAllowed($request)) {
            return null;
        }

        return $maintenanceOn ? $this->maintenanceResponse($maintenance, $isApp) : $this->updateResponse($payload['android']['update']);
    }

    /**
     * On the shared `/api/v1` paths the surface follows the credential, never a client header: a Sanctum personal access token
     * (bearer, issued to the app) is the app; a browser session cookie or no credential is the website.
     */
    private function isAppToken(Request $request): bool
    {
        $user = $request->user('sanctum');

        return $user !== null && method_exists($user, 'currentAccessToken') && $user->currentAccessToken() instanceof PersonalAccessToken;
    }

    private function belowMinimum(Request $request, ?string $minimum): bool
    {
        if ($minimum === null) {
            return false;
        }
        // versionName `x.y.z`; a suffix (`1.2.3+45`, `1.2.3-debug`) is ignored and a header that does not start with x.y.z counts as missing.
        if (preg_match('/^\s*(\d{1,4}\.\d{1,4}\.\d{1,4})(?![\d.])/', (string) $request->header('X-App-Version'), $match) !== 1) {
            return false;
        }

        return version_compare($match[1], $minimum, '<');
    }

    private function routeAllowed(Request $request): bool
    {
        if (ApiRoutes::routeIs($request, ...self::NEW_CALL_ROUTES)) {
            return false;
        }
        if (ApiRoutes::routeIs($request, ...self::SIGNED_IN_CALL_ROUTES, ...self::SIGNED_IN_ROUTES)) {
            return $request->user('sanctum') !== null;
        }

        return ApiRoutes::routeIs($request, ...self::IN_CALL_ROUTES) && $this->inActiveCall($request);
    }

    private function inActiveCall(Request $request): bool
    {
        $user = $request->user('sanctum');
        if ($user === null) {
            return false;
        }

        return CallSession::query()
            ->whereIn('status', CallSession::ACTIVE_STATUSES)
            ->where(fn ($query) => $query->where('caller_id', $user->getKey())->orWhere('callee_id', $user->getKey()))
            ->exists();
    }

    private function maintenanceResponse(array $maintenance, bool $isApp): Response
    {
        return response()->json([
            'message' => $maintenance['title'] ?: ($isApp ? 'The app is under maintenance. Please try again later.' : 'The website is under maintenance. Please try again later.'),
            'code' => $isApp ? 'app_maintenance' : 'website_maintenance',
            'maintenance' => $maintenance,
        ], 503);
    }

    private function updateResponse(array $update): Response
    {
        return response()->json([
            'message' => $update['message'] ?: 'Please update the app to continue.',
            'code' => 'app_update_required',
            'update' => $update,
        ], 426);
    }
}
