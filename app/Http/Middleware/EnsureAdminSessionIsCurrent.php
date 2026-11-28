<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class EnsureAdminSessionIsCurrent
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('admin');
        $fingerprint = $guard->hashPasswordForCookie($guard->user()->getAuthPassword());
        $stored = $request->session()->get('admin_password_fingerprint');

        // A remembered login has no existing session, but its signed recaller contains
        // the password fingerprint. Sessions created before this check must sign in again.
        if (! is_string($stored) && $guard->viaRemember()) {
            $stored = explode('|', (string) $request->cookies->get($guard->getRecallerName()))[2] ?? '';
            if (hash_equals($fingerprint, $stored)) {
                $request->session()->put('admin_password_fingerprint', $fingerprint);
            }
        }

        if (! is_string($stored) || ! hash_equals($fingerprint, $stored)) {
            $guard->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('admin.login');
        }

        return $next($request);
    }
}
