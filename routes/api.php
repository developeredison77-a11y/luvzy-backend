<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\App\Auth\AppAuthController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\CustomerAuthController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\HostCallPlanController;
use App\Http\Controllers\Api\HostEarningsController;
use App\Http\Controllers\Api\HostTermsController;
use App\Http\Controllers\Api\SafetyController;
use App\Http\Controllers\Api\SupportChatController;
use App\Http\Controllers\Api\UserNotificationController;
use App\Http\Controllers\Api\Website\Auth\WebsiteOtpAuthController;
use App\Http\Controllers\Api\Website\Home\HomeController;
use App\Http\Controllers\Api\Website\ProfileImageController;
use App\Http\Controllers\Api\Website\SpotlightController;
use App\Http\Controllers\Api\Website\StoryController;
use App\Models\SupportConversation;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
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
    Route::middleware(['auth:sanctum', 'member.active', 'member.last-seen', 'member.verified', 'member.page-updates'])->group(function (): void {
        Route::get('/auth/me', [CustomerAuthController::class, 'current']);
        Route::post('/auth/logout', [CustomerAuthController::class, 'logout']);
        Route::get('/app/auth/me', [CustomerAuthController::class, 'current']);
        Route::post('/app/auth/logout', [CustomerAuthController::class, 'logout']);
        Route::prefix('chat')->name('api.chat.')->middleware('throttle:api')->group(function (): void {
            Route::get('/unread-count', [ChatController::class, 'unreadCount'])->withoutMiddleware('throttle:api')->middleware('throttle:chat-read')->name('unread-count');
            Route::get('/conversations', [ChatController::class, 'index'])->withoutMiddleware('throttle:api')->middleware('throttle:chat-read')->name('conversations.index');
            Route::post('/conversations', [ChatController::class, 'open'])->middleware('throttle:12,1,chat-open')->name('conversations.open');
            Route::get('/conversations/{conversation}', [ChatController::class, 'show'])->whereNumber('conversation')->withoutMiddleware('throttle:api')->middleware('throttle:chat-read')->name('conversations.show');
            Route::get('/conversations/{conversation}/messages', [ChatController::class, 'messages'])->whereNumber('conversation')->withoutMiddleware('throttle:api')->middleware('throttle:chat-read')->name('messages.index');
            Route::post('/conversations/{conversation}/messages', [ChatController::class, 'send'])->whereNumber('conversation')->middleware('throttle:30,1,chat-send')->name('messages.store');
            Route::patch('/conversations/{conversation}/read', [ChatController::class, 'read'])->whereNumber('conversation')->name('conversations.read');
            Route::post('/conversations/{conversation}/extensions', [ChatController::class, 'purchaseExtension'])->whereNumber('conversation')->middleware('throttle:6,1,chat-extension')->name('extensions.store');
            Route::post('/conversations/{conversation}/block', [ChatController::class, 'block'])->whereNumber('conversation')->middleware('throttle:30,1,chat-block')->name('conversations.block');
            Route::delete('/conversations/{conversation}/block', [ChatController::class, 'unblock'])->whereNumber('conversation')->middleware('throttle:30,1,chat-block')->name('conversations.unblock');
        });
        Route::prefix('support')->name('api.support.')->middleware('throttle:api')->group(function (): void {
            Route::get('/requests', [SupportChatController::class, 'index'])->name('requests.index');
            Route::post('/requests', [SupportChatController::class, 'store'])->middleware('throttle:5,1,support-request')->name('requests.store');
            Route::get('/requests/{supportRequest}', [SupportChatController::class, 'show'])->where('supportRequest', SupportConversation::REFERENCE_PATTERN)->name('requests.show');
            Route::post('/requests/{supportRequest}/messages', [SupportChatController::class, 'send'])->where('supportRequest', SupportConversation::REFERENCE_PATTERN)->middleware('throttle:10,1,support-send')->name('messages.store');
            Route::patch('/requests/{supportRequest}/read', [SupportChatController::class, 'read'])->where('supportRequest', SupportConversation::REFERENCE_PATTERN)->name('requests.read');
        });
        Route::prefix('host/plans')->name('api.host-plans.')->middleware('throttle:api')->group(function (): void {
            Route::get('/', [HostCallPlanController::class, 'index'])->name('index');
            Route::get('/current', [HostCallPlanController::class, 'current'])->name('current');
            Route::put('/selection', [HostCallPlanController::class, 'select'])->middleware('throttle:6,1,host-plan-select')->name('select');
        });
        Route::prefix('host')->name('api.host.')->middleware('throttle:api')->group(function (): void {
            Route::get('/earnings/overview', [HostEarningsController::class, 'overview'])->name('earnings.overview');
            Route::get('/earnings/statistics', [HostEarningsController::class, 'statistics'])->name('earnings.statistics');
            Route::get('/earnings/chart', [HostEarningsController::class, 'chart'])->name('earnings.chart');
            Route::get('/earnings/transactions', [HostEarningsController::class, 'transactions'])->name('earnings.transactions');
            Route::get('/withdrawals/eligibility', [HostEarningsController::class, 'eligibility'])->name('withdrawals.eligibility');
            Route::post('/withdrawals', [HostEarningsController::class, 'createWithdrawal'])->middleware('throttle:6,1,host-withdrawal')->name('withdrawals.store');
            Route::get('/withdrawals', [HostEarningsController::class, 'withdrawals'])->name('withdrawals.index');
            Route::get('/payout-account', [HostEarningsController::class, 'payoutAccount'])->name('payout-account.show');
            Route::post('/payout-account', [HostEarningsController::class, 'savePayoutAccount'])->middleware('throttle:6,1,host-payout-account')->name('payout-account.store');
        });
        // Records a host's acceptance of the current Host Terms. Open to a pending and a locked host (see EnsureVerifiedMember).
        Route::post('/host-terms/acceptance', [HostTermsController::class, 'accept'])->middleware('throttle:10,1,host-terms-accept')->name('api.host-terms.accept');
        Route::prefix('safety')->name('api.safety.')->middleware('throttle:api')->group(function (): void {
            Route::get('/blocked', [SafetyController::class, 'blocked'])->name('blocked.index');
            Route::post('/blocked', [HomeController::class, 'blockMember'])->middleware('throttle:30,1,safety-block')->name('blocked.store');
            Route::delete('/blocked/{user}', [SafetyController::class, 'unblock'])->whereNumber('user')->name('blocked.destroy');
            Route::post('/reports', [SafetyController::class, 'report'])->middleware('throttle:10,60,safety-reports')->name('reports.store');
        });
        Route::prefix('account')->name('api.account.')->middleware('throttle:api')->group(function (): void {
            Route::post('/deletion', [AccountController::class, 'requestDeletion'])->middleware('throttle:5,60,account-deletion')->name('deletion');
        });
        Route::get('/notifications', [UserNotificationController::class, 'index'])->middleware('throttle:api');
        Route::patch('/notifications/read-all', [UserNotificationController::class, 'readAll'])->middleware('throttle:api');
        Route::patch('/notifications/{notification}/read', [UserNotificationController::class, 'read'])->whereNumber('notification')->middleware('throttle:api');
        Route::patch('/notification-preferences', [UserNotificationController::class, 'preferences'])->middleware('throttle:api');
        Route::prefix('home')->name('api.website.home.')->middleware('throttle:api')->group(function (): void {
            Route::get('/', [HomeController::class, 'show'])->name('show');
            Route::get('/explore', [HomeController::class, 'explore'])->name('explore');
            Route::get('/active-profiles', [HomeController::class, 'activeProfiles'])->name('active-profiles');
            Route::get('/favorites', [HomeController::class, 'favorites'])->name('favorites');
            Route::get('/likes-received', [HomeController::class, 'likesReceived'])->name('likes-received');
            Route::put('/active-profiles/{profileKey}/like', [HomeController::class, 'activeProfileLike'])->name('active-profiles.like');
            Route::put('/active-profiles/{profileKey}/interest', [HomeController::class, 'activeProfileInterest'])->name('active-profiles.interest');
            Route::get('/active-profiles/{profileKey}/photo', [HomeController::class, 'activeProfilePhoto'])->withoutMiddleware('throttle:api')->middleware('throttle:member-media')->name('active-profiles.photo');
            Route::get('/active-girls', [HomeController::class, 'activeProfiles'])->name('active-girls');
            Route::put('/active-girls/{profileKey}/like', [HomeController::class, 'activeProfileLike'])->name('active-girls.like');
            Route::get('/active-girls/{profileKey}/photo', [HomeController::class, 'activeProfilePhoto'])->withoutMiddleware('throttle:api')->middleware('throttle:member-media')->name('active-girls.photo');
            Route::get('/random-call-profiles', [HomeController::class, 'randomCallProfiles'])->name('random-call-profiles');
            Route::get('/random-call-profiles/{profileKey}/photo', [HomeController::class, 'randomCallProfilePhoto'])->withoutMiddleware('throttle:api')->middleware('throttle:member-media')->name('random-call-profile-photo');
            Route::get('/profiles/{member}', [HomeController::class, 'profile'])->where('member', '[A-Za-z0-9-]{1,80}')->name('profile');
            Route::patch('/presence', [HomeController::class, 'presence'])->name('presence');
            Route::patch('/profile', [HomeController::class, 'updateProfile'])->name('profile.update');
            Route::get('/profile/photo/status', [ProfileImageController::class, 'status'])->name('profile.photo.status');
            Route::post('/profile/photo', [ProfileImageController::class, 'store'])->middleware('throttle:6,1,profile-photo')->name('profile.photo.store');
            Route::put('/interactions/{target}', [HomeController::class, 'interaction'])->whereNumber('target')->name('interaction');
            Route::post('/posts', [HomeController::class, 'createPost'])->name('posts.store');
            Route::get('/stories', [StoryController::class, 'index'])->middleware('throttle:story-feed')->name('stories.index');
            Route::get('/stories/settings', [StoryController::class, 'settings'])->name('stories.settings');
            Route::get('/stories/mine', [StoryController::class, 'mine'])->name('stories.mine');
            Route::post('/stories', [StoryController::class, 'store'])->middleware('throttle:story-upload')->name('stories.store');
            Route::get('/stories/{story}', [StoryController::class, 'show'])->whereNumber('story')->name('stories.show');
            Route::delete('/stories/{story}', [StoryController::class, 'destroy'])->whereNumber('story')->name('stories.destroy');
            Route::get('/stories/{story}/media', [StoryController::class, 'media'])->whereNumber('story')->withoutMiddleware('throttle:api')->middleware('throttle:member-media')->name('story-media');
            Route::post('/stories/{story}/view', [StoryController::class, 'viewed'])->whereNumber('story')->middleware('throttle:story-view')->name('stories.view');
            Route::put('/stories/{story}/reaction', [StoryController::class, 'reaction'])->whereNumber('story')->middleware('throttle:story-reaction')->name('stories.reaction');
            Route::get('/stories/{story}/comments', [StoryController::class, 'comments'])->whereNumber('story')->name('stories.comments.index');
            Route::post('/stories/{story}/comments', [StoryController::class, 'storeComment'])->whereNumber('story')->middleware('throttle:story-comment')->name('stories.comments.store');
            Route::get('/stories/{story}/comments/{comment}/replies', [StoryController::class, 'replies'])->whereNumber('story')->whereNumber('comment')->name('stories.replies.index');
            Route::post('/stories/{story}/comments/{comment}/replies', [StoryController::class, 'storeReply'])->whereNumber('story')->whereNumber('comment')->middleware('throttle:story-comment')->name('stories.replies.store');
            Route::delete('/stories/{story}/comments/{comment}', [StoryController::class, 'destroyComment'])->whereNumber('story')->whereNumber('comment')->name('stories.comments.destroy');
            Route::post('/stories/{story}/reports', [StoryController::class, 'report'])->whereNumber('story')->middleware('throttle:story-report')->name('stories.reports.store');
            Route::get('/profiles/{user}/photo', [HomeController::class, 'profilePhoto'])->whereNumber('user')->withoutMiddleware('throttle:api')->middleware('throttle:member-media')->name('profile-photo');
        });
        Route::prefix('spotlight')->name('api.website.spotlight.')->middleware('throttle:api')->group(function (): void {
            Route::get('/', [SpotlightController::class, 'settings'])->name('settings');
            Route::get('/availability', [SpotlightController::class, 'availability'])->name('availability');
            Route::post('/quote', [SpotlightController::class, 'quote'])->middleware('throttle:30,1,spotlight-quote')->name('quote');
            Route::post('/bookings', [SpotlightController::class, 'store'])->middleware('throttle:6,1,spotlight-booking')->name('bookings.store');
            Route::get('/bookings', [SpotlightController::class, 'index'])->name('bookings.index');
            Route::get('/current', [SpotlightController::class, 'current'])->name('current');
            Route::get('/bookings/{booking}/photo', [SpotlightController::class, 'photo'])->whereNumber('booking')->withoutMiddleware('throttle:api')->middleware('throttle:member-media')->name('photo');
        });
    });
});

require __DIR__.'/api_wallet.php';
require __DIR__.'/api_calls.php';

Route::get('/v1/documents/{document}', DocumentController::class)->name('documents.show');
