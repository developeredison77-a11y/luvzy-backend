<?php

use App\Http\Controllers\Api\App\Auth\AppAuthController;
use App\Http\Controllers\Api\App\CityController as AppCityController;
use App\Http\Controllers\Api\CustomerAuthController;
use App\Http\Controllers\Api\UserNotificationController;
use App\Http\Controllers\Api\Website\Auth\WebsiteOtpAuthController;
use App\Http\Controllers\Api\Website\Home\HomeController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/app/cities', AppCityController::class)->name('api.app.cities.index');
    Route::prefix('website/auth')->name('api.website.auth.')->group(function (): void {
        Route::post('/register', [WebsiteOtpAuthController::class, 'register'])->middleware('throttle:customer-auth')->name('register');
        Route::post('/otp/request', [WebsiteOtpAuthController::class, 'requestOtp'])->middleware('throttle:customer-otp-request')->name('otp.request');
        Route::post('/otp/verify', [WebsiteOtpAuthController::class, 'verifyOtp'])->middleware('throttle:customer-otp-verify')->name('otp.verify');
        Route::post('/phone/link/request', [WebsiteOtpAuthController::class, 'requestPhoneLinkOtp'])->middleware('throttle:customer-otp-request')->name('phone.link.request');
        Route::post('/phone/link/verify', [WebsiteOtpAuthController::class, 'verifyPhoneLinkOtp'])->middleware('throttle:customer-otp-verify')->name('phone.link.verify');
    });

    Route::prefix('app/auth')->name('api.app.auth.')->group(function (): void {
        Route::post('/register', [AppAuthController::class, 'register'])->middleware('throttle:customer-auth')->name('register');
        Route::post('/otp/request', [AppAuthController::class, 'requestOtp'])->middleware('throttle:customer-otp-request')->name('otp.request');
        Route::post('/otp/verify', [AppAuthController::class, 'verifyOtp'])->middleware('throttle:customer-otp-verify')->name('otp.verify');
        Route::post('/phone/link/request', [AppAuthController::class, 'requestPhoneLinkOtp'])->middleware('throttle:customer-otp-request')->name('phone.link.request');
        Route::post('/phone/link/verify', [AppAuthController::class, 'verifyPhoneLinkOtp'])->middleware('throttle:customer-otp-verify')->name('phone.link.verify');
    });

    Route::post('/auth/register', [CustomerAuthController::class, 'register'])->middleware('throttle:customer-auth');
    Route::post('/auth/login', [CustomerAuthController::class, 'login'])->middleware('throttle:customer-auth');
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/auth/me', [CustomerAuthController::class, 'current']);
        Route::post('/auth/logout', [CustomerAuthController::class, 'logout']);
        Route::get('/app/auth/me', [CustomerAuthController::class, 'current']);
        Route::post('/app/auth/logout', [CustomerAuthController::class, 'logout']);
        Route::get('/notifications', [UserNotificationController::class, 'index'])->middleware('throttle:api');
        Route::patch('/notifications/read-all', [UserNotificationController::class, 'readAll'])->middleware('throttle:api');
        Route::patch('/notifications/{notification}/read', [UserNotificationController::class, 'read'])->whereNumber('notification')->middleware('throttle:api');
        Route::patch('/notification-preferences', [UserNotificationController::class, 'preferences'])->middleware('throttle:api');
        Route::prefix('home')->name('api.website.home.')->middleware('throttle:api')->group(function (): void {
            Route::get('/', [HomeController::class, 'show'])->name('show');
            Route::get('/profiles/{user}', [HomeController::class, 'profile'])->whereNumber('user')->name('profile');
            Route::patch('/presence', [HomeController::class, 'presence'])->name('presence');
            Route::patch('/profile', [HomeController::class, 'updateProfile'])->name('profile.update');
            Route::put('/interactions/{target}', [HomeController::class, 'interaction'])->whereNumber('target')->name('interaction');
            Route::post('/posts', [HomeController::class, 'createPost'])->name('posts.store');
            Route::post('/stories', [HomeController::class, 'createStory'])->middleware('throttle:5,1')->name('stories.store');
            Route::put('/stories/{story}/reaction', [HomeController::class, 'storyReaction'])->whereNumber('story')->name('stories.reaction');
            Route::post('/stories/{story}/comments', [HomeController::class, 'createStoryComment'])->whereNumber('story')->name('stories.comments.store');
            Route::get('/stories/{story}/media', [HomeController::class, 'storyMedia'])->whereNumber('story')->name('story-media');
            Route::get('/profiles/{user}/photo', [HomeController::class, 'profilePhoto'])->whereNumber('user')->name('profile-photo');
        });
    });
});
