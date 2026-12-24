<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starting, accepting and token renewal hand out Agora credentials, and calling is app-only (owner decision: website calling
 * stays disabled). A bearer token is the app; a website SPA session carries a transient token. The client-declared
 * X-Client-Platform header is never trusted. Ending, rejecting, cancelling, heartbeats and reads stay open to both.
 */
final class RequireAppClientForCalls
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->currentAccessToken() instanceof PersonalAccessToken) {
            return response()->json(['message' => 'Calls are available in the LUVZY app.', 'code' => 'calls_app_only'], 403);
        }

        return $next($request);
    }
}
