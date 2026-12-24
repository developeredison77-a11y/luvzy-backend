<?php

declare(strict_types=1);

namespace Tests\Feature\MobileApi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Tests\TestCase;

/** The mobile API accepts bearer tokens only: a browser session never starts there, so a website cookie cannot pass as the app. */
final class MobileApiStatelessTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_mobile_route_runs_the_stateful_session_middleware(): void
    {
        $mobile = collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(static fn (Route $route): bool => str_starts_with($route->uri(), 'api/mobile/v1/'));

        self::assertNotEmpty($mobile);
        foreach ($mobile as $route) {
            self::assertNotContains(EnsureFrontendRequestsAreStateful::class, $route->gatherMiddleware(), $route->uri());
        }
    }

    public function test_a_request_from_a_stateful_frontend_origin_starts_no_session_on_the_mobile_api(): void
    {
        config(['session.driver' => 'database']);
        $this->app['session']->forgetDrivers();
        $before = DB::table('sessions')->count();

        $response = $this->withHeaders(['Origin' => 'http://localhost:3000', 'Referer' => 'http://localhost:3000/'])
            ->getJson('/api/mobile/v1/wallet');

        $response->assertUnauthorized();
        self::assertSame([], $response->headers->getCookies());
        self::assertSame($before, DB::table('sessions')->count());
    }
}
