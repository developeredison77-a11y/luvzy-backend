<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Website;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Website\Location\ResolveCityRequest;
use App\Services\Location\NearestCityResolver;
use Illuminate\Http\JsonResponse;

final class LocationController extends Controller
{
    /** Suggests the nearest city for a position. The coordinates are used once: never stored, logged or sent elsewhere. */
    public function city(ResolveCityRequest $request, NearestCityResolver $resolver): JsonResponse
    {
        $nearest = $resolver->nearest((float) $request->validated('latitude'), (float) $request->validated('longitude'));

        return response()->json(['data' => ['city' => $nearest['name'] ?? null]]);
    }
}
