<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsurePrivateHostFinancialResponses
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->path();
        $isHostFinancialRoute = str_starts_with($path, 'api/v1/host/earnings/')
            || str_starts_with($path, 'api/v1/host/withdrawals')
            || $path === 'api/v1/host/payout-account';

        $response = $next($request);
        if ($isHostFinancialRoute) {
            $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
            $response->headers->set('Pragma', 'no-cache');
        }

        return $response;
    }
}
