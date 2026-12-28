<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Legal\HostTermsService;
use App\Support\ApiRoutes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a girl who is waiting for the LUVZY team's verification out of the member features (Home, Explore, chat,
 * calls, wallet, stories…) until an admin verifies her. She can still read her account, sign out, contact support,
 * ask to delete her account and load her own profile photo. Boys are verified at sign-up and never stopped here.
 *
 * A member (boy or girl) whose verification an ADMIN removed is locked the same way with 403 `account_unverified`
 * (User::verificationRemovedByAdmin); the website and app show the Unverified Account page. Same allowlist.
 *
 * A verified girl who has not accepted the CURRENT Host Terms & Conditions is locked the same way (403
 * `host_terms_required`) until she accepts them; the pending check comes first. Both locks share the allowlist,
 * which also holds the route that records the acceptance. The host-terms lock (not the pending one) also leaves her
 * earnings, payout-account and withdrawal routes open, so she can always see and withdraw what she already earned.
 */
final class EnsureVerifiedMember
{
    public const CODE = 'verification_pending';

    /** English message key. */
    public const MESSAGE_KEY = 'errors.verification.pending';

    public const UNVERIFIED_CODE = 'account_unverified';

    public const UNVERIFIED_MESSAGE_KEY = 'errors.verification.unverified';

    public const HOST_TERMS_CODE = 'host_terms_required';

    public const HOST_TERMS_MESSAGE_KEY = 'errors.host_terms.required';

    /** Route names a waiting member may still use (exact names: a new route is closed until it is listed here). */
    private const ALLOWED_ROUTES = [
        'api.support.requests.index',
        'api.support.requests.store',
        'api.support.requests.show',
        'api.support.messages.store',
        'api.support.requests.read',
        'api.account.deletion',
        'api.host-terms.accept',
        'api.legal.acceptance.store',
        // Age check (member.adult): a waiting or locked girl must be able to confirm her birth date.
        'api.profile.date-of-birth.store',
    ];

    /**
     * Extra routes for a VERIFIED host who has not accepted the current Host Terms (never for a pending girl): she may
     * still view the earnings she already made, manage her payout account and withdraw them.
     */
    private const HOST_TERMS_ALLOWED_ROUTES = [
        'api.host.earnings.overview',
        'api.host.earnings.statistics',
        'api.host.earnings.chart',
        'api.host.earnings.transactions',
        'api.host.withdrawals.eligibility',
        'api.host.withdrawals.store',
        'api.host.withdrawals.index',
        'api.host.withdrawals.cancel',
        'api.host.payout-account.show',
        'api.host.payout-account.store',
        // Safety: she can always block, unblock and report a member.
        'api.safety.blocked.index',
        'api.safety.blocked.store',
        'api.safety.blocked.destroy',
        'api.safety.reports.store',
        // Avatars next to her notifications and blocked members. The photo controller keeps its own rules (verified,
        // eligible counterpart, blocked, deleted); nothing here lists, finds or exposes anyone.
        'api.website.home.profile-photo',
        // An ongoing call is never cut by a Host Terms version bump: she can still keep it alive and hang up. New calls
        // (store, accept, incoming) and gifts stay locked. `api.calls.token` renews the Agora token of that ongoing call (a
        // paid call only holds about one funded minute of token); CallService::renewToken refuses a locked host for any
        // call that is not ongoing, so a ringing call she placed herself stays closed.
        'api.calls.show',
        'api.calls.heartbeat',
        'api.calls.end',
        'api.calls.token',
    ];

    /**
     * Notification routes are unnamed, so they are matched by their route URI (canonical `api/v1` form, parameters
     * unfilled). A locked host can read her notifications, mark them read and change her notification preferences.
     */
    private const HOST_TERMS_ALLOWED_URIS = [
        'GET api/v1/notifications',
        'PATCH api/v1/notifications/read-all',
        'PATCH api/v1/notifications/{notification}/read',
        'POST api/v1/notifications/{notification}/engagement',
        'GET api/v1/notification-preferences',
        'PATCH api/v1/notification-preferences',
    ];

    /** Unnamed account routes a waiting member may still use (canonical paths: mobile twins map onto these, see ApiRoutes). */
    private const ALLOWED_PATHS = ['api/v1/auth/me', 'api/v1/auth/logout', 'api/v1/app/auth/me', 'api/v1/app/auth/logout'];

    public function __construct(private readonly HostTermsService $hostTerms) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        // Verification removed by an admin comes before the first-time waiting state.
        if ($user->verificationRemovedByAdmin()) {
            return $this->allowed($request, $user) ? $next($request) : $this->refuse(self::UNVERIFIED_MESSAGE_KEY, self::UNVERIFIED_CODE);
        }

        if ($user->isAwaitingVerification()) {
            return $this->allowed($request, $user) ? $next($request) : $this->refuse(self::MESSAGE_KEY, self::CODE);
        }

        // Verified, but she has not accepted the current Host Terms (boys never reach the query).
        if ($this->hostTerms->requiresAcceptance($user)) {
            $allowed = $this->allowed($request, $user)
                || in_array(ApiRoutes::canonicalName($request), self::HOST_TERMS_ALLOWED_ROUTES, true)
                || $this->hostTermsAllowedUri($request);

            return $allowed ? $next($request) : $this->refuse(self::HOST_TERMS_MESSAGE_KEY, self::HOST_TERMS_CODE);
        }

        return $next($request);
    }

    private function refuse(string $messageKey, string $code): Response
    {
        $message = __($messageKey);
        if (! is_string($message) || $message === $messageKey) {
            $message = $code === self::UNVERIFIED_CODE ? 'Your account is no longer verified.' : $code;
        }

        return response()->json(['message' => $message, 'code' => $code], 403);
    }

    private function hostTermsAllowedUri(Request $request): bool
    {
        $uri = $request->route()?->uri();
        if (! is_string($uri)) {
            return false;
        }
        if (str_starts_with($uri, ApiRoutes::MOBILE_PATH_PREFIX)) {
            $uri = 'api/v1/'.substr($uri, strlen(ApiRoutes::MOBILE_PATH_PREFIX));
        }

        return in_array($request->method().' '.$uri, self::HOST_TERMS_ALLOWED_URIS, true);
    }

    private function allowed(Request $request, User $user): bool
    {
        if (in_array(ApiRoutes::canonicalPath($request), self::ALLOWED_PATHS, true)) {
            return true;
        }

        $route = $request->route();
        $name = ApiRoutes::canonicalName($request);
        if (in_array($name, self::ALLOWED_ROUTES, true)) {
            return true;
        }

        // Her own photo (header avatar, waiting page); other members' photos stay closed.
        $photoOwner = $route?->parameter('user');
        $photoOwner = $photoOwner instanceof User ? $photoOwner->getKey() : $photoOwner;

        return $name === 'api.website.home.profile-photo' && (string) $photoOwner === (string) $user->getKey();
    }
}
