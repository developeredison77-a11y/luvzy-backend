<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Events\MemberPageUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\App\StorePushDeviceRequest;
use App\Models\PushDevice;
use App\Models\User;
use App\Models\UserRiskSignal;
use App\Services\Calls\CalleeReachability;
use App\Services\Calls\RingDevicePresence;
use App\Services\Referrals\UserRiskSignalRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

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

        $user->loadMissing('profile');
        $isGirl = $user->profile?->account_type === 'girl';
        $readyBefore = $isGirl ? app(CalleeReachability::class)->ringReadiness($user) : null;
        // An install that moves from another member takes that member's phone away: she is re-checked below.
        $previousOwnerId = PushDevice::query()->where('fid', $request->validated('fid'))->value('user_id');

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
                ] + array_filter($request->safe()->only(['notifications_permission', 'incoming_call_channel', 'full_screen_intent']), fn (mixed $value): bool => $value !== null),
            );

            // Bound the rows per member: keep the most recent.
            $stale = PushDevice::query()->where('user_id', $user->getKey())->orderByDesc('last_seen_at')->orderByDesc('id')->skip(self::MAX_DEVICES_PER_USER)->take(PHP_INT_MAX)->pluck('id');
            if ($stale->isNotEmpty()) {
                PushDevice::query()->whereKey($stale)->delete();
            }
        });

        $this->reconcilePresence($user, $isGirl, $readyBefore, ($previousOwnerId !== null && (int) $previousOwnerId !== (int) $user->getKey()) ? (int) $previousOwnerId : null);

        // Shared-device signal for referral and host/payer fraud checks: every account type, hashed, and never allowed to fail the request.
        try {
            app(UserRiskSignalRecorder::class)->record((int) $user->getKey(), UserRiskSignal::DEVICE, (string) $request->validated('fid'));
        } catch (Throwable $exception) {
            report($exception);
        }

        return response()->json(['data' => ['registered' => true]]);
    }

    /**
     * A girl who just lost her last ring-capable phone is set offline; one whose readiness changed is told so her open
     * app and website refresh their switch. Never fails the request.
     */
    private function reconcilePresence(User $user, bool $isGirl, ?array $readyBefore, ?int $previousOwnerId): void
    {
        try {
            if ($isGirl) {
                app(RingDevicePresence::class)->reconcile($user);
                if ($readyBefore !== app(CalleeReachability::class)->ringReadiness($user)) {
                    event(new MemberPageUpdated((int) $user->getKey(), ['presence']));
                }
            }
            $previous = $previousOwnerId === null ? null : User::query()->find($previousOwnerId);
            if ($previous !== null) {
                app(RingDevicePresence::class)->reconcile($previous);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
