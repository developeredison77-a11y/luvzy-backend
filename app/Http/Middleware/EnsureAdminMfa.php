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
 * Keeps every admin page behind a passed MFA check. `admin.mfa` demands a completed check (sending the admin to enrolment
 * or the challenge); `admin.mfa:session` only drops a session whose MFA enrolment was reset, for the MFA pages themselves.
 */
final class EnsureAdminMfa
{
    public function __construct(private readonly AdminMfaService $mfa) {}

    public function handle(Request $request, Closure $next, string $mode = 'full'): Response
    {
        if (! AdminMfaService::enforced()) {
            return $next($request);
        }

        $guard = Auth::guard('admin');
        /** @var AdminUser $admin */
        $admin = $guard->user();
        $session = $request->session();

        // A session verified against an enrolment that has since been reset (or replaced) is revoked outright.
        $epoch = $session->get(AdminMfaService::SESSION_EPOCH);
        $loginEpoch = $session->get(AdminMfaService::SESSION_LOGIN_EPOCH);
        $current = AdminMfaService::epochOf($admin);
        // Exception: a password-only session that signed in unenrolled (login epoch 0) and has never passed a check, while the admin
        // has since enrolled elsewhere, only has to pass the challenge like any new sign in; it is not logged out.
        $enrolledElsewhere = $epoch === null && $loginEpoch === 0 && $current !== 0;
        if (! $enrolledElsewhere && ($epoch !== null && $epoch !== $current || $loginEpoch !== null && $loginEpoch !== $current)) {
            $guard->logoutCurrentDevice();
            $session->invalidate();
            $session->regenerateToken();

            return redirect()->route('admin.login', [], 303);
        }

        if ($mode === 'session') {
            return $next($request);
        }

        if (! $admin->hasConfirmedTwoFactor()) {
            $this->rememberIntended($request);

            return $this->send($request, route('admin.mfa.setup', [], false), 'Set up two-factor authentication to continue.');
        }

        if (! $this->mfa->sessionVerified($request, $admin)) {
            $this->rememberIntended($request);

            return $this->send($request, route('admin.mfa.challenge', [], false), 'Enter your authentication code to continue.');
        }

        // Fresh recovery codes must be acknowledged before the admin carries on.
        if ($this->mfa->pendingCodes($session) !== null && ! $request->routeIs('admin.mfa.recovery-codes*')) {
            return $this->send($request, route('admin.mfa.recovery-codes', [], false), null);
        }

        return $next($request);
    }

    /** A full page visit (not a partial reload or a background request) is where the admin returns after the check. */
    private function rememberIntended(Request $request): void
    {
        $page = $request->isMethod('GET')
            && ! $request->header('X-Inertia-Partial-Data')
            && (! $request->expectsJson() || $request->header('X-Inertia'));
        $safe = $page ? AdminMfaService::safeIntended($request->getRequestUri(), '') : '';
        if ($safe !== '') {
            $request->session()->put('url.intended', $safe);
        }
    }

    private function send(Request $request, string $url, ?string $message): Response
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $message ?? 'Two-factor authentication is required.', 'redirect' => $url], 423);
        }

        return redirect($url, 303);
    }
}
