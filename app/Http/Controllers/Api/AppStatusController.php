<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AppSettings\AppSettingsService;
use Illuminate\Http\JsonResponse;

/** Public (no auth) app status: update, migration, maintenance and website banner settings. Never blocked by the access middleware. */
final class AppStatusController extends Controller
{
    public function __invoke(AppSettingsService $settings): JsonResponse
    {
        return response()->json(['data' => $settings->payload()])->header('Cache-Control', 'public, max-age=15');
    }
}
