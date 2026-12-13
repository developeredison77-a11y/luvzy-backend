<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ApiActionToast;
use App\Support\ApiRoutes;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AttachApiActionToast
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $this->attach($request, $response);

        return $response;
    }

    public function attach(Request $request, Response $response): void
    {
        $path = ApiRoutes::canonicalPath($request);
        if (! str_starts_with($path, 'api/v1/') || ! $response instanceof JsonResponse) {
            return;
        }

        $body = $response->getData(true);
        if (! is_array($body) || isset($body['toast'])) {
            return;
        }

        $toast = ApiActionToast::make($request, $response->getStatusCode(), $body);
        if ($toast !== null) {
            $body['toast'] = $toast;
            $response->setData($body);
        }
    }
}
