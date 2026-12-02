<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ApiRoutes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsurePrivateHostFinancialResponses
{
    public function handle(Request $request, Closure $next): Response
    {
        $isHostFinancialRoute = ApiRoutes::isHostFinancial($request);

        $response = $next($request);
        if ($isHostFinancialRoute) {
            $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
            $response->headers->set('Pragma', 'no-cache');
        }

        return $response;
    }
}
