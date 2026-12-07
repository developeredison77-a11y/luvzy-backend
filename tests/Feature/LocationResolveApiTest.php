<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

final class LocationResolveApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/website/location/city';

    public function test_route_is_named_and_throttled(): void
    {
        $route = app('router')->getRoutes()->getByName('api.website.location.city');

        self::assertSame(self::URL, '/'.$route->uri());
        self::assertContains('throttle:location-resolve', $route->gatherMiddleware());
    }

    public function test_nearest_city_is_returned_without_signing_in(): void
    {
        $this->postJson(self::URL, ['latitude' => 13.0827, 'longitude' => 80.2707])
            ->assertOk()->assertExactJson(['data' => ['city' => 'Chennai']]);
        $this->postJson(self::URL, ['latitude' => 9.9312, 'longitude' => 76.2673])
            ->assertOk()->assertExactJson(['data' => ['city' => 'Kochi']]);
        $this->postJson(self::URL, ['latitude' => '11.2588', 'longitude' => '75.7804'])
            ->assertOk()->assertExactJson(['data' => ['city' => 'Kozhikode']]);
    }

    public function test_a_position_too_far_from_any_city_gets_null(): void
    {
        $this->postJson(self::URL, ['latitude' => 51.5, 'longitude' => -0.12])
            ->assertOk()->assertExactJson(['data' => ['city' => null]]);
    }

    public function test_invalid_input_is_rejected(): void
    {
        $this->postJson(self::URL, [])->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'longitude']);
        $this->postJson(self::URL, ['latitude' => 91, 'longitude' => 10])->assertUnprocessable()->assertJsonValidationErrors(['latitude']);
        $this->postJson(self::URL, ['latitude' => 10, 'longitude' => -181])->assertUnprocessable()->assertJsonValidationErrors(['longitude']);
        $this->postJson(self::URL, ['latitude' => 'north', 'longitude' => 10])->assertUnprocessable()->assertJsonValidationErrors(['latitude']);
    }

    public function test_it_writes_no_rows_and_logs_no_coordinates(): void
    {
        Log::spy();
        $before = $this->rowCounts();

        $this->postJson(self::URL, ['latitude' => 13.0827, 'longitude' => 80.2707])->assertOk();

        self::assertSame($before, $this->rowCounts());
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('debug');
    }

    public function test_requests_are_limited_to_20_per_minute_per_ip(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->postJson(self::URL, ['latitude' => 13.0827, 'longitude' => 80.2707])->assertOk();
        }

        $this->postJson(self::URL, ['latitude' => 13.0827, 'longitude' => 80.2707])->assertTooManyRequests();
    }

    /** @return array<string, int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (['users', 'user_profiles', 'sessions', 'cache'] as $table) {
            $counts[$table] = DB::getSchemaBuilder()->hasTable($table) ? DB::table($table)->count() : 0;
        }

        return $counts;
    }
}
