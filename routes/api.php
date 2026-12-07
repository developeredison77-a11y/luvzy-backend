<?php

use App\Http\Controllers\Api\App\Auth\AppAuthController;
use App\Http\Controllers\Api\CustomerAuthController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\Website\Auth\WebsiteOtpAuthController;
use App\Http\Controllers\Api\Website\LocationController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::prefix('website/auth')->name('api.website.auth.')->group(function (): void {
        Route::post('/register', [WebsiteOtpAuthController::class, 'register'])->middleware('throttle:customer-auth')->name('register');
        Route::post('/otp/request', [WebsiteOtpAuthController::class, 'requestOtp'])->middleware('throttle:customer-otp-request')->name('otp.request');
        Route::post('/otp/verify', [WebsiteOtpAuthController::class, 'verifyOtp'])->middleware('throttle:customer-otp-verify')->name('otp.verify');
        Route::post('/phone/link/request', [WebsiteOtpAuthController::class, 'requestPhoneLinkOtp'])->middleware('throttle:customer-otp-request')->name('phone.link.request');
        Route::post('/phone/link/verify', [WebsiteOtpAuthController::class, 'verifyPhoneLinkOtp'])->middleware('throttle:customer-otp-verify')->name('phone.link.verify');
    });

    // Public and read-only: suggests a city for a position and stores nothing.
    Route::post('/website/location/city', [LocationController::class, 'city'])->middleware('throttle:location-resolve')->name('api.website.location.city');

    Route::prefix('app/auth')->name('api.app.auth.')->group(function (): void {
        Route::post('/register', [AppAuthController::class, 'register'])->middleware('throttle:customer-auth')->name('register');
        Route::post('/otp/request', [AppAuthController::class, 'requestOtp'])->middleware('throttle:customer-otp-request')->name('otp.request');
        Route::post('/otp/verify', [AppAuthController::class, 'verifyOtp'])->middleware('throttle:customer-otp-verify')->name('otp.verify');
        Route::post('/phone/link/request', [AppAuthController::class, 'requestPhoneLinkOtp'])->middleware('throttle:customer-otp-request')->name('phone.link.request');
        Route::post('/phone/link/verify', [AppAuthController::class, 'verifyPhoneLinkOtp'])->middleware('throttle:customer-otp-verify')->name('phone.link.verify');
    });

    Route::post('/auth/register', [CustomerAuthController::class, 'register'])->middleware('throttle:customer-auth');
    Route::post('/auth/login', [CustomerAuthController::class, 'login'])->middleware('throttle:customer-auth');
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

Route::get('/v1/documents/{document}', DocumentController::class)->name('documents.show');

// Mobile app API: `/api/mobile/v1/...`, the same member routes plus mobile sign-in.
require __DIR__.'/api/mobile.php';
