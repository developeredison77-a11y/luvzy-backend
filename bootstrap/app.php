<?php

use App\Console\Commands\ReportLegacyHostPricing;
use App\Http\Middleware\AdminNoStore;
use App\Http\Middleware\AttachApiActionToast;
use App\Http\Middleware\BroadcastMemberPageUpdates;
use App\Http\Middleware\EnforceClientAccess;
use App\Http\Middleware\EnsureActiveMember;
use App\Http\Middleware\EnsureAdminMfa;
use App\Http\Middleware\EnsureAdminSessionIsCurrent;
use App\Http\Middleware\EnsureAdultMember;
use App\Http\Middleware\EnsureMemberTermsAccepted;
use App\Http\Middleware\EnsurePrivateHostFinancialResponses;
use App\Http\Middleware\EnsureVerifiedMember;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequireAdminPermission;
use App\Http\Middleware\RequireAppClientForCalls;
use App\Http\Middleware\RequireRecentAdminMfa;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TouchMemberLastSeen;
use App\Http\Middleware\TrustConfiguredProxies;
use App\Services\Calls\CallException;
use App\Support\ApiRoutes;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Support\Facades\Log;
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
        // A signed URL is checked before throttling and route-model binding: unsigned junk neither drains a bucket nor tells
        // an existing id (403) from a missing one (404).
        $middleware->prependToPriorityList(before: [ThrottleRequests::class, SubstituteBindings::class], prepend: ValidateSignature::class);
        // Only proxies listed in TRUSTED_PROXIES are trusted, and never X-Forwarded-Host (see TrustConfiguredProxies).
        $middleware->replace(TrustProxies::class, TrustConfiguredProxies::class);
        // Laravel skips this check in local and test environments; elsewhere only the APP_URL host and TRUSTED_HOSTS are accepted.
        $middleware->trustHosts(at: static fn (): array => array_map(
            static fn (string $host): string => '^'.preg_quote($host, '/').'$',
            array_values(array_unique(array_filter([
                ...(array) config('app.trusted_hosts', []),
                strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
            ], static fn ($host): bool => is_string($host) && $host !== ''))),
        ), subdomains: false);
        // Global so auth short-circuits (401, login redirects, 403) and 404s also carry the headers.
        $middleware->append(SecurityHeaders::class);
        $middleware->web(append: [HandleInertiaRequests::class]);
        $middleware->api(append: [EnsurePrivateHostFinancialResponses::class, AttachApiActionToast::class, EnforceClientAccess::class]);
        $middleware->statefulApi();
        // The Razorpay webhook must reach its controller untouched: both middleware decode the JSON body, and the controller
        // refuses oversized bodies (413) and verifies the signature over the raw bytes before anything is decoded. Only this path.
        $razorpayWebhook = static fn (Request $request): bool => $request->is('api/v1/payments/razorpay/webhook');
        // The APITxT delivery webhook is also left undecoded: its token check and size cap run in the controller first.
        $apiTxtWebhook = static fn (Request $request): bool => $request->is('api/v1/sms/apitxt/delivery-reports/*');
        $middleware->trimStrings([$razorpayWebhook, $apiTxtWebhook]);
        $middleware->convertEmptyStringsToNull([$razorpayWebhook, $apiTxtWebhook]);
        // Reject stale admin sessions before route model binding so a stale session cannot probe which IDs exist.
        $middleware->appendToPriorityList(AuthenticatesRequests::class, EnsureAdminSessionIsCurrent::class);
        // The MFA check follows the session check and, like it, runs before route model binding.
        $middleware->appendToPriorityList(EnsureAdminSessionIsCurrent::class, EnsureAdminMfa::class);
        // The permission check comes before step-up, so an admin who lacks the permission gets 403 instead of a code prompt.
        $middleware->appendToPriorityList(EnsureAdminMfa::class, RequireAdminPermission::class);
        $middleware->appendToPriorityList(RequireAdminPermission::class, RequireRecentAdminMfa::class);
        $middleware->redirectGuestsTo(fn () => route('admin.login'));
        $middleware->alias([
            'admin.permission' => RequireAdminPermission::class,
            'admin.no-store' => AdminNoStore::class,
            'admin.mfa' => EnsureAdminMfa::class,
            'admin.mfa.recent' => RequireRecentAdminMfa::class,
            'member.active' => EnsureActiveMember::class,
            'member.verified' => EnsureVerifiedMember::class,
            'member.terms' => EnsureMemberTermsAccepted::class,
            'member.adult' => EnsureAdultMember::class,
            'member.page-updates' => BroadcastMemberPageUpdates::class,
            'member.last-seen' => TouchMemberLastSeen::class,
            'calls.app-only' => RequireAppClientForCalls::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Client-facing 4xx call refusals are expected, so log them as info instead of error-level noise.
        $exceptions->report(function (CallException $e) {
            if ($e->status < 500) {
                Log::info('Call request refused.', [
                    'status' => $e->status,
                    'message' => $e->getMessage(),
                    'user_id' => auth()->id(),
                ]);

                return false;
            }
        });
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
            if (ApiRoutes::isHostFinancial(request())) {
                $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
                $response->headers->set('Pragma', 'no-cache');
            }

            return $response;
        });
    })
    ->create();
