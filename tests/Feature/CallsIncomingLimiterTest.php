<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** The incoming-call poll has its own 90/min budget and neither uses up nor shares the 120/min `api` budget. */
final class CallsIncomingLimiterTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    public function test_the_route_uses_only_the_calls_incoming_limiter(): void
    {
        foreach (['api.calls.incoming', 'mobile.api.calls.incoming'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            if ($route === null) {
                continue;
            }
            $middleware = $route->gatherMiddleware();
            $this->assertContains('throttle:calls-incoming', $middleware, $name);
            $this->assertNotContains('throttle:api', $route->excludedMiddleware() === [] ? $middleware : array_diff($middleware, $route->excludedMiddleware()), $name);
        }
        $this->assertNotNull(Route::getRoutes()->getByName('api.calls.incoming'));
    }

    public function test_other_api_traffic_cannot_starve_the_incoming_poll(): void
    {
        $girl = $this->girl();
        foreach (range(1, 120) as $ignored) {
            $this->actingAs($girl)->getJson('/api/v1/calls/config')->assertOk();
        }
        $this->actingAs($girl)->getJson('/api/v1/calls/config')->assertStatus(429);

        $this->actingAs($girl)->getJson('/api/v1/calls/incoming')->assertOk();
    }

    public function test_the_incoming_poll_is_limited_to_90_a_minute_per_member_without_blocking_other_routes(): void
    {
        $girl = $this->girl();
        foreach (range(1, 90) as $ignored) {
            $this->actingAs($girl)->getJson('/api/v1/calls/incoming')->assertOk();
        }

        $this->actingAs($girl)->getJson('/api/v1/calls/incoming')->assertStatus(429);
        $this->actingAs($girl)->getJson('/api/v1/calls/config')->assertOk();
        $this->actingAs($this->girl())->getJson('/api/v1/calls/incoming')->assertOk();
    }
}
