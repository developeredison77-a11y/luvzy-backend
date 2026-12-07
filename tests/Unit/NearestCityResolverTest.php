<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Location\NearestCityResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class NearestCityResolverTest extends TestCase
{
    /** @return iterable<string, array{float, float, string}> */
    public static function knownPoints(): iterable
    {
        yield 'Thiruvananthapuram' => [8.5241, 76.9366, 'Thiruvananthapuram'];
        yield 'Kozhikode' => [11.2588, 75.7804, 'Kozhikode'];
        yield 'Bengaluru' => [12.9716, 77.5946, 'Bengaluru'];
        yield 'Mumbai' => [19.0760, 72.8777, 'Mumbai'];
        yield 'Delhi' => [28.6139, 77.2090, 'Delhi'];
        yield 'Chennai' => [13.0827, 80.2707, 'Chennai'];
        yield 'Kochi' => [9.9312, 76.2673, 'Kochi'];
        yield 'a point near Kochi' => [9.9816, 76.2999, 'Kochi'];
    }

    #[DataProvider('knownPoints')]
    public function test_known_points_resolve_to_their_city(float $lat, float $lng, string $city): void
    {
        $nearest = (new NearestCityResolver)->nearest($lat, $lng);

        self::assertNotNull($nearest);
        self::assertSame($city, $nearest['name']);
        self::assertLessThan(15.0, $nearest['distance_km']);
    }

    public function test_a_position_outside_the_limit_gets_no_city(): void
    {
        self::assertNull((new NearestCityResolver)->nearest(51.5074, -0.1278));
        self::assertNull((new NearestCityResolver)->nearest(0.0, 0.0));
    }

    public function test_the_distance_limit_is_configurable(): void
    {
        // Mid-way between Kochi and Thrissur, about 40 km from either.
        self::assertNotNull((new NearestCityResolver)->nearest(10.2, 76.25));
        config(['location.nearest_city_max_km' => 1]);
        self::assertNull((new NearestCityResolver)->nearest(10.2, 76.25));
    }

    public function test_the_city_list_is_well_formed_and_contains_the_default(): void
    {
        $cities = config('location.cities');
        $names = array_column($cities, 'name');

        self::assertGreaterThanOrEqual(200, count($cities));
        self::assertSame($names, array_values(array_unique($names)), 'City names must be unique.');
        self::assertContains(config('location.default_city'), $names);
        foreach ($cities as $city) {
            self::assertNotSame('', trim($city['name']));
            self::assertNotSame('', trim($city['state']));
            // All entries are inside India's bounding box.
            self::assertGreaterThan(6.0, $city['lat']);
            self::assertLessThan(37.0, $city['lat']);
            self::assertGreaterThan(68.0, $city['lng']);
            self::assertLessThan(98.0, $city['lng']);
        }
        $kochi = $cities[array_search('Kochi', $names, true)];
        self::assertSame([9.9312, 76.2673], [$kochi['lat'], $kochi['lng']]);
        $chennai = $cities[array_search('Chennai', $names, true)];
        self::assertSame([13.0827, 80.2707], [$chennai['lat'], $chennai['lng']]);
    }
}
