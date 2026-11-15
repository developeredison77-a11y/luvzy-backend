<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\City;

final class CityDirectoryService
{
    public function options(): array
    {
        $cities = City::query()->active()->orderByRaw("slug = 'kochi' DESC")->orderByDesc('sort_order')->orderBy('name')->get(['id', 'name', 'state', 'state_code', 'slug']);
        $defaultId = $cities->firstWhere('slug', 'kochi')?->id ?? $cities->first()?->id;

        return [
            'data' => $cities->map(static fn (City $city): array => [
                'id' => $city->id,
                'name' => $city->name,
                'state' => $city->state,
                'state_code' => $city->state_code,
                'is_default' => $city->id === $defaultId,
            ])->values(),
            'default_city_id' => $defaultId,
        ];
    }
}
