<?php

// Agora audio/video calls, call history and per-minute billing. Loaded from routes/api.php.

use App\Http\Controllers\Api\AgoraNotificationController;
use App\Http\Controllers\Api\CallController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    // Agora Notifications (NCS) webhook: no member auth, authenticated by its HMAC signature (404 while no secret is configured).
    // No route-level throttle on purpose: it could block genuine Agora deliveries. The controller rate-limits only
    // failed signature checks, per IP. API routes carry no CSRF middleware.
    Route::post('/agora/notifications', AgoraNotificationController::class)->name('api.agora.notifications');

    Route::prefix('calls')->name('api.calls.')->middleware(['auth:sanctum', 'member.active', 'member.verified', 'member.page-updates', 'throttle:api'])->group(function (): void {
        // Numeric throttles carry a prefix so their counters are not shared with other routes' numeric limits.
        // A 15s heartbeat from one participant is 4/min; the limits below leave generous headroom for retries.
        Route::get('/config', [CallController::class, 'config'])->name('config');
        Route::get('/incoming', [CallController::class, 'incoming'])->middleware('throttle:60,1,calls-incoming')->name('incoming');
        Route::get('/', [CallController::class, 'index'])->name('index');
        Route::post('/', [CallController::class, 'store'])->middleware('throttle:10,1,calls-create')->name('store');
        Route::get('/{call}', [CallController::class, 'show'])->whereNumber('call')->name('show');
        Route::delete('/{call}', [CallController::class, 'hide'])->whereNumber('call')->middleware('throttle:20,1,calls-hide')->name('hide');
        Route::post('/{call}/accept', [CallController::class, 'accept'])->whereNumber('call')->middleware('throttle:20,1,calls-action')->name('accept');
        Route::post('/{call}/reject', [CallController::class, 'reject'])->whereNumber('call')->middleware('throttle:20,1,calls-action')->name('reject');
        Route::post('/{call}/cancel', [CallController::class, 'cancel'])->whereNumber('call')->middleware('throttle:20,1,calls-action')->name('cancel');
        Route::post('/{call}/heartbeat', [CallController::class, 'heartbeat'])->whereNumber('call')->middleware('throttle:30,1,calls-heartbeat')->name('heartbeat');
        Route::post('/{call}/end', [CallController::class, 'end'])->whereNumber('call')->middleware('throttle:20,1,calls-action')->name('end');
        Route::post('/{call}/token', [CallController::class, 'token'])->whereNumber('call')->middleware('throttle:20,1,calls-action')->name('token');
    });
});
