<?php

use App\Http\Controllers\Api\App\Auth\AppAuthController;
use App\Http\Controllers\Api\AppStatusController;
use App\Http\Controllers\Api\CustomerAuthController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\Website\Account\WebsiteAccountDeletionController;
use App\Http\Controllers\Api\Website\Auth\WebsiteOtpAuthController;
use App\Http\Middleware\EnsureLegacyEmailAuthEnabled;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

Route::prefix('v1')->group(function (): void {
    Route::prefix('website/auth')->name('api.website.auth.')->group(function (): void {
        Route::post('/register', [WebsiteOtpAuthController::class, 'register'])->middleware('throttle:customer-register')->name('register');
        Route::post('/otp/request', [WebsiteOtpAuthController::class, 'requestOtp'])->middleware('throttle:customer-otp-request')->name('otp.request');
        Route::post('/otp/verify', [WebsiteOtpAuthController::class, 'verifyOtp'])->middleware('throttle:customer-otp-verify')->name('otp.verify');
        Route::post('/phone/link/request', [WebsiteOtpAuthController::class, 'requestPhoneLinkOtp'])->middleware('throttle:customer-otp-request')->name('phone.link.request');
        Route::post('/phone/link/verify', [WebsiteOtpAuthController::class, 'verifyPhoneLinkOtp'])->middleware('throttle:customer-otp-verify')->name('phone.link.verify');
    });

    // Signed-out account deletion (Google Play requirement): SMS code to the account phone, then the same closing as in the app.
    Route::prefix('website/account')->name('api.website.account.')->group(function (): void {
        Route::post('/deletion/otp', [WebsiteAccountDeletionController::class, 'requestOtp'])->middleware('throttle:customer-otp-request')->name('deletion.otp');
        Route::post('/deletion/confirm', [WebsiteAccountDeletionController::class, 'confirm'])->middleware(['throttle:customer-otp-verify', 'throttle:5,60,website-account-deletion'])->name('deletion.confirm');
    });

    Route::prefix('app/auth')->name('api.app.auth.')->group(function (): void {
        Route::post('/register', [AppAuthController::class, 'register'])->middleware('throttle:customer-register')->name('register');
        Route::post('/otp/request', [AppAuthController::class, 'requestOtp'])->middleware('throttle:customer-otp-request')->name('otp.request');
        Route::post('/otp/verify', [AppAuthController::class, 'verifyOtp'])->middleware('throttle:customer-otp-verify')->name('otp.verify');
        Route::post('/phone/link/request', [AppAuthController::class, 'requestPhoneLinkOtp'])->middleware('throttle:customer-otp-request')->name('phone.link.request');
        Route::post('/phone/link/verify', [AppAuthController::class, 'verifyPhoneLinkOtp'])->middleware('throttle:customer-otp-verify')->name('phone.link.verify');
    });

    Route::post('/auth/register', [CustomerAuthController::class, 'register'])->middleware([EnsureLegacyEmailAuthEnabled::class, 'throttle:customer-auth']);
    Route::post('/auth/login', [CustomerAuthController::class, 'login'])->middleware([EnsureLegacyEmailAuthEnabled::class, 'throttle:customer-auth']);
    Route::middleware(['auth:sanctum', 'member.active', 'member.last-seen', 'member.verified', 'member.page-updates'])->group(function (): void {
        Route::get('/auth/me', [CustomerAuthController::class, 'current']);
        Route::post('/auth/logout', [CustomerAuthController::class, 'logout']);
        Route::get('/app/auth/me', [CustomerAuthController::class, 'current']);
        Route::post('/app/auth/logout', [CustomerAuthController::class, 'logout']);
    });

    require __DIR__.'/api/member.php';
});

require __DIR__.'/api_wallet.php';
require __DIR__.'/api_calls.php';
require __DIR__.'/api_sms.php';

Route::get('/v1/documents/{document}', DocumentController::class)->middleware('throttle:60,1')->name('documents.show');
Route::get('/v1/app-status', AppStatusController::class)->middleware('throttle:600,1,app-status')->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)->name('app-status.show');

// Mobile app API: `/api/mobile/v1/...`, the same member routes plus mobile sign-in.
require __DIR__.'/api/mobile.php';
