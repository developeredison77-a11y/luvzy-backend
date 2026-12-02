<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ApiRoutes;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApiRoutesTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function paths(): iterable
    {
        yield 'mobile member' => ['/api/mobile/v1/host/earnings/overview', 'api/v1/host/earnings/overview'];
        yield 'mobile auth' => ['/api/mobile/v1/auth/me', 'api/v1/app/auth/me'];
        yield 'mobile root-like' => ['/api/mobile/v1/wallet', 'api/v1/wallet'];
        yield 'website untouched' => ['/api/v1/auth/me', 'api/v1/auth/me'];
        yield 'look-alike not mapped' => ['/api/mobile/v10/wallet', 'api/mobile/v10/wallet'];
        yield 'mobile without version' => ['/api/mobile/wallet', 'api/mobile/wallet'];
    }

    #[DataProvider('paths')]
    public function test_canonical_path(string $path, string $expected): void
    {
        self::assertSame($expected, ApiRoutes::canonicalPath(Request::create($path)));
    }

    public function test_names_and_patterns_match_across_surfaces(): void
    {
        $mobile = $this->named('/api/mobile/v1/calls/1/heartbeat', 'mobile.api.calls.heartbeat');
        $website = $this->named('/api/v1/calls/1/heartbeat', 'api.calls.heartbeat');
        $unnamed = Request::create('/api/v1/notifications');

        self::assertSame('api.calls.heartbeat', ApiRoutes::canonicalName($mobile));
        self::assertTrue(ApiRoutes::routeIs($mobile, 'api.calls.heartbeat'));
        self::assertTrue(ApiRoutes::routeIs($mobile, 'api.calls.*'));
        self::assertTrue(ApiRoutes::routeIs($website, 'api.calls.heartbeat'));
        self::assertFalse(ApiRoutes::routeIs($mobile, 'api.calls.token'));
        self::assertFalse(ApiRoutes::routeIs($unnamed, '*'));
        self::assertTrue(ApiRoutes::isHostFinancial(Request::create('/api/mobile/v1/host/payout-account')));
        self::assertTrue(ApiRoutes::isHostFinancial(Request::create('/api/mobile/v1/host/earnings%2Foverview')));
        self::assertFalse(ApiRoutes::isHostFinancial(Request::create('/api/mobile/v1/host/plans')));
    }

    private function named(string $uri, string $name): Request
    {
        $request = Request::create($uri, 'POST');
        $route = (new Route(['POST'], ltrim($uri, '/'), []))->name($name);
        $request->setRouteResolver(static fn (): Route => $route);

        return $request;
    }
}
