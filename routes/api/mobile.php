<?php

// Mobile app API, version 1: `/api/mobile/v1/...`. Loaded from routes/api.php (the `api` prefix and middleware group
// come from there). Route names carry the `mobile.` prefix in front of the shared name, e.g. `mobile.api.chat.messages.store`.
//
// - Sign-in is the app's phone OTP flow (AppAuthController) at `/auth/*`; website OTP and legacy password sign-in are not
//   exposed here.
// - Every authenticated member route comes from routes/api/member.php, the same file the website surface uses, so both
//   surfaces share controllers, validation, business rules, middleware and rate-limit counters.
// - Server-to-server webhooks (Razorpay, Agora) are not part of the mobile surface.
// - A breaking change to the mobile contract gets a new `mobile/v2` prefix; v1 stays for installed app versions.
//   Contract: docs/api/mobile-v1.openapi.yaml (tests/Feature/MobileApi/MobileApiRoutesTest keeps it in step).

use App\Http\Controllers\Api\App\Auth\AppAuthController;
use App\Http\Controllers\Api\App\CallPushDeclineController;
use App\Http\Controllers\Api\App\PushDeviceController;
use App\Http\Controllers\Api\AppStatusController;
use App\Http\Controllers\Api\CustomerAuthController;
use App\Http\Controllers\Api\DocumentController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

// Bearer tokens only: the app never uses a browser session, so a website session cookie is not accepted on the mobile API.
Route::prefix('mobile/v1')->name('mobile.')->withoutMiddleware([EnsureFrontendRequestsAreStateful::class])->group(function (): void {
    Route::prefix('auth')->name('api.app.auth.')->group(function (): void {
        Route::post('/register', [AppAuthController::class, 'register'])->middleware('throttle:customer-register')->name('register');
        Route::post('/otp/request', [AppAuthController::class, 'requestOtp'])->middleware('throttle:customer-otp-request')->name('otp.request');
        Route::post('/otp/verify', [AppAuthController::class, 'verifyOtp'])->middleware('throttle:customer-otp-verify')->name('otp.verify');
        Route::post('/phone/link/request', [AppAuthController::class, 'requestPhoneLinkOtp'])->middleware('throttle:customer-otp-request')->name('phone.link.request');
        Route::post('/phone/link/verify', [AppAuthController::class, 'verifyPhoneLinkOtp'])->middleware('throttle:customer-otp-verify')->name('phone.link.verify');

        Route::middleware(['auth:sanctum', 'member.active', 'member.last-seen', 'member.verified', 'member.page-updates'])->group(function (): void {
            Route::get('/me', [CustomerAuthController::class, 'current'])->name('me');
            Route::post('/logout', [CustomerAuthController::class, 'logout'])->name('logout');
        });
    });

    // Mobile-only (no website twin). Push device registration is tied to the bearer token it is sent with.
    Route::post('/devices', [PushDeviceController::class, 'store'])
        ->middleware(['auth:sanctum', 'member.active', 'throttle:push-devices'])->name('api.app.devices.store');

    // Lock-screen Decline from the call push: no bearer token, a short-lived signed URL (path-only signature) is the credential.
    Route::post('/push/calls/{call}/decline/{user}', CallPushDeclineController::class)
        ->whereNumber(['call', 'user'])->middleware(['signed:relative', 'throttle:push-decline'])->name('api.app.calls.push-decline');

    Route::get('/documents/{document}', DocumentController::class)->middleware('throttle:60,1')->name('documents.show');
    Route::get('/app-status', AppStatusController::class)->middleware('throttle:600,1,app-status')->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)->name('app-status.show');

    require __DIR__.'/member.php';
});
