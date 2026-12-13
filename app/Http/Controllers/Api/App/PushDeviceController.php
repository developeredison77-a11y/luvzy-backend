<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\App\StorePushDeviceRequest;
use App\Models\PushDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

final class PushDeviceController extends Controller
{
    private const MAX_DEVICES_PER_USER = 5;

    /**
     * Register (or re-bind) this install for pushes. Upserts by `fid`: a registration id that was bound to another
     * member or token moves to the current one, so one install never rings for two accounts.
     */
    public function store(StorePushDeviceRequest $request): JsonResponse
    {
        $user = $request->user();
        $token = $user->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            // Website cookie sessions have no bearer token to tie the device to.
            return response()->json([
                'message' => __('errors.push.token_required'),
                'errors' => ['token' => [__('errors.push.token_required')]],
            ], 422);
        }

        DB::transaction(function () use ($request, $user, $token): void {
            // One row per token: a device re-registering with a new id replaces its old row.
            PushDevice::query()->where('personal_access_token_id', $token->getKey())->where('fid', '!=', $request->validated('fid'))->delete();

            PushDevice::query()->updateOrCreate(
                ['fid' => $request->validated('fid')],
                [
                    'user_id' => $user->getKey(),
                    'personal_access_token_id' => $token->getKey(),
                    'platform' => $request->validated('platform'),
                    'app_version' => $request->validated('app_version'),
                    'last_seen_at' => now(),
                    // Sent only by newer app builds: an older build keeps what the device already reported.
                ] + ($request->validated('notifications_permission') === null ? [] : ['notifications_permission' => $request->validated('notifications_permission')]),
            );

            // Bound the rows per member: keep the most recent.
            $stale = PushDevice::query()->where('user_id', $user->getKey())->orderByDesc('last_seen_at')->orderByDesc('id')->skip(self::MAX_DEVICES_PER_USER)->take(PHP_INT_MAX)->pluck('id');
            if ($stale->isNotEmpty()) {
                PushDevice::query()->whereKey($stale)->delete();
            }
        });

        return response()->json(['data' => ['registered' => true]]);
    }
}
