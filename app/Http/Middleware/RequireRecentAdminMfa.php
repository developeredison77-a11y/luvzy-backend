<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\AdminUser;
use App\Services\Admin\AdminMfaService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step-up for sensitive financial and access-control actions: the admin must have passed an MFA check within the last
 * `admin.mfa.recent_minutes` (or the minutes given as the middleware parameter), otherwise they re-enter a code and return.
 */
final class RequireRecentAdminMfa
{
    public function __construct(private readonly AdminMfaService $mfa) {}

    public function handle(Request $request, Closure $next, ?string $minutes = null): Response
    {
        if (! AdminMfaService::enforced()) {
            return $next($request);
        }

        /** @var AdminUser $admin */
        $admin = Auth::guard('admin')->user();
        $window = $minutes !== null && ctype_digit($minutes) && (int) $minutes > 0 ? (int) $minutes : AdminMfaService::recentMinutes();
        if ($this->mfa->sessionIsRecent($request, $admin, $window)) {
            return $next($request);
        }

        // A write cannot be replayed after the code is entered, and neither is a background JSON read (it is not a page), so
        // both return to the page the admin came from. A page visit returns to itself.
        $fromReferer = ! $request->isMethod('GET') || ($request->expectsJson() && ! $request->header('X-Inertia'));
        $target = $fromReferer ? (string) parse_url((string) $request->headers->get('referer'), PHP_URL_PATH) : $request->getRequestUri();
        $query = $fromReferer ? (string) parse_url((string) $request->headers->get('referer'), PHP_URL_QUERY) : '';
        if ($fromReferer && $query !== '') {
            $target .= '?'.$query;
        }
        $url = route('admin.mfa.confirm', ['intended' => AdminMfaService::safeIntended($target)], false);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'Confirm your identity with an authentication code to continue.', 'redirect' => $url], 423);
        }

        return redirect($url, 303)->with('error', 'Confirm your identity with an authentication code to continue.');
    }
}
