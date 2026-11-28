<?php

use App\Console\Commands\ReportLegacyHostPricing;
use App\Http\Middleware\AttachApiActionToast;
use App\Http\Middleware\BroadcastMemberPageUpdates;
use App\Http\Middleware\EnsureActiveMember;
use App\Http\Middleware\EnsureAdminSessionIsCurrent;
use App\Http\Middleware\EnsurePrivateHostFinancialResponses;
use App\Http\Middleware\EnsureVerifiedMember;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequireAdminPermission;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(__DIR__.'/../routes/channels.php', [
        'prefix' => 'api',
        'middleware' => ['api', 'auth:sanctum', 'member.active'],
    ])
    ->withCommands([
        ReportLegacyHostPricing::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [HandleInertiaRequests::class]);
        $middleware->api(append: [EnsurePrivateHostFinancialResponses::class, AttachApiActionToast::class]);
        $middleware->statefulApi();
        // Reject stale admin sessions before route model binding so a stale session cannot probe which IDs exist.
        $middleware->appendToPriorityList(AuthenticatesRequests::class, EnsureAdminSessionIsCurrent::class);
        $middleware->redirectGuestsTo(fn () => route('admin.login'));
        $middleware->alias([
            'admin.permission' => RequireAdminPermission::class,
            'member.active' => EnsureActiveMember::class,
            'member.verified' => EnsureVerifiedMember::class,
            'member.page-updates' => BroadcastMemberPageUpdates::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A request body above PHP's post_max_size is rejected before routing; answer API clients with JSON
        // instead of the default HTML error page so the app can show a readable message.
        $exceptions->render(function (PostTooLargeException $exception, Request $request): ?JsonResponse {
            return $request->is('api/*')
                ? response()->json(['message' => __('errors.upload.too_large')], 413)
                : null;
        });
        // API 404s all look the same, so a response never reveals which model or route was probed: Eloquent's
        // "No query results for model [App\Models\User] 12" and framework "The route ... could not be found" become
        // {"message":"Not found."}. Messages written on purpose (abort(404, 'This member is not available for
        // calls.')) are kept.
        $exceptions->render(function (ModelNotFoundException $exception, Request $request): ?JsonResponse {
            return $request->is('api/*') ? response()->json(['message' => __('errors.generic.not_found')], 404) : null;
        });
        $exceptions->render(function (NotFoundHttpException $exception, Request $request): ?JsonResponse {
            if (! $request->is('api/*')) {
                return null;
            }
            $message = $exception->getMessage();
            $generic = $message === '' || str_starts_with($message, 'No query results for model') || str_starts_with($message, 'The route ');

            return $generic ? response()->json(['message' => __('errors.generic.not_found')], 404) : null;
        });
        $exceptions->respond(function (Response $response): Response {
            app(AttachApiActionToast::class)->attach(request(), $response);
            $path = request()->path();
            if (str_starts_with($path, 'api/v1/host/earnings/')
                || str_starts_with($path, 'api/v1/host/withdrawals')
                || $path === 'api/v1/host/payout-account') {
                $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
                $response->headers->set('Pragma', 'no-cache');
            }

            return $response;
        });
    })
    ->create();
