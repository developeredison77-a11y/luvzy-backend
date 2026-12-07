<?php

declare(strict_types=1);

namespace App\Services\Location;

/**
 * Finds the nearest city in the offline list in config/location.php (haversine distance).
 * It reads no database and calls no service, and it never keeps the coordinates it is given.
 */
final class NearestCityResolver
{
    private const EARTH_RADIUS_KM = 6371.0088;

    /** @return array{name: string, state: string, distance_km: float}|null null when no listed city is within the maximum distance */
    public function nearest(#[\SensitiveParameter] float $latitude, #[\SensitiveParameter] float $longitude): ?array
    {
        $maxKm = (float) config('location.nearest_city_max_km', 200);
        $best = null;

        foreach ((array) config('location.cities', []) as $city) {
            $distance = $this->distanceKm($latitude, $longitude, (float) $city['lat'], (float) $city['lng']);
            if ($best === null || $distance < $best['distance_km']) {
                $best = ['name' => (string) $city['name'], 'state' => (string) $city['state'], 'distance_km' => $distance];
            }
        }

        if ($best === null || $best['distance_km'] > $maxKm) {
            return null;
        }

        $best['distance_km'] = round($best['distance_km'], 1);

        return $best;
    }

    private function distanceKm(#[\SensitiveParameter] float $lat1, #[\SensitiveParameter] float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_RADIUS_KM * asin(min(1.0, sqrt($a)));
    }
}
