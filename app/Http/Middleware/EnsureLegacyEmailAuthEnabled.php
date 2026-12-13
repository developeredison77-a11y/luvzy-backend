<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The legacy email/password sign-in and sign-up (`/api/v1/auth/login|register`) skip phone verification. No client
 * uses them any more (website and app sign in with phone OTP), so they answer 410 unless `auth.legacy_email_auth_enabled` is on.
 */
final class EnsureLegacyEmailAuthEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('auth.legacy_email_auth_enabled', false)) {
            return response()->json(['message' => __('errors.auth.legacy_auth_removed')], 410);
        }

        return $next($request);
    }
}
