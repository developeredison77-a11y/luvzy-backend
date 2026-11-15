<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Services\CityDirectoryService;
use Illuminate\Http\JsonResponse;

final class CityController extends Controller
{
    public function __invoke(CityDirectoryService $cities): JsonResponse
    {
        return response()->json($cities->options());
    }
}
