<?php

// Authenticated member routes shared by both API surfaces. Included inside the `v1` prefix by routes/api.php
// (`/api/v1/...`, website and older app builds) and by routes/api/mobile.php (`/api/mobile/v1/...`, names prefixed
// `mobile.`). Define a member route here once; never copy it into either surface, so the two cannot drift apart.
// Middleware that keys on paths or route names must use App\Support\ApiRoutes (see its docblock).

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\CallController;
use App\Http\Controllers\Api\CallGiftController;
use App\Http\Controllers\Api\CallRatingController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\DateOfBirthController;
use App\Http\Controllers\Api\HostCallPlanController;
use App\Http\Controllers\Api\HostEarningsController;
use App\Http\Controllers\Api\HostTermsController;
use App\Http\Controllers\Api\MemberTermsController;
use App\Http\Controllers\Api\PlayBillingController;
use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Api\SafetyController;
use App\Http\Controllers\Api\SupportChatController;
use App\Http\Controllers\Api\UserNotificationController;
use App\Http\Controllers\Api\WalletController;
use App\Http\Controllers\Api\Website\Home\HomeController;
use App\Http\Controllers\Api\Website\ProfileImageController;
use App\Http\Controllers\Api\Website\SpotlightController;
use App\Http\Controllers\Api\Website\StoryController;
use App\Models\SupportConversation;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'member.active', 'member.last-seen', 'member.verified', 'member.adult', 'member.page-updates'])->group(function (): void {
    Route::prefix('chat')->name('api.chat.')->middleware('throttle:api')->group(function (): void {
        Route::get('/unread-count', [ChatController::class, 'unreadCount'])->withoutMiddleware('throttle:api')->middleware('throttle:chat-read')->name('unread-count');
        Route::get('/conversations', [ChatController::class, 'index'])->withoutMiddleware('throttle:api')->middleware('throttle:chat-read')->name('conversations.index');
        Route::post('/conversations', [ChatController::class, 'open'])->middleware(['member.terms', 'throttle:12,1,chat-open'])->name('conversations.open');
        Route::get('/conversations/{conversation}', [ChatController::class, 'show'])->whereNumber('conversation')->withoutMiddleware('throttle:api')->middleware('throttle:chat-read')->name('conversations.show');
        Route::get('/conversations/{conversation}/messages', [ChatController::class, 'messages'])->whereNumber('conversation')->withoutMiddleware('throttle:api')->middleware('throttle:chat-read')->name('messages.index');
        Route::post('/conversations/{conversation}/messages', [ChatController::class, 'send'])->whereNumber('conversation')->middleware(['member.terms', 'throttle:30,1,chat-send'])->name('messages.store');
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
        Route::get('/ratings', [CallRatingController::class, 'hostIndex'])->name('ratings.index');
        Route::get('/earnings/overview', [HostEarningsController::class, 'overview'])->name('earnings.overview');
        Route::get('/earnings/statistics', [HostEarningsController::class, 'statistics'])->name('earnings.statistics');
        Route::get('/earnings/chart', [HostEarningsController::class, 'chart'])->name('earnings.chart');
        Route::get('/earnings/transactions', [HostEarningsController::class, 'transactions'])->name('earnings.transactions');
        Route::get('/withdrawals/eligibility', [HostEarningsController::class, 'eligibility'])->name('withdrawals.eligibility');
        Route::post('/withdrawals', [HostEarningsController::class, 'createWithdrawal'])->middleware('throttle:6,1,host-withdrawal')->name('withdrawals.store');
        Route::get('/withdrawals', [HostEarningsController::class, 'withdrawals'])->name('withdrawals.index');
        Route::post('/withdrawals/{withdrawal}/cancel', [HostEarningsController::class, 'cancelWithdrawal'])->whereNumber('withdrawal')->middleware('throttle:10,1,host-withdrawal-cancel')->name('withdrawals.cancel');
        Route::get('/payout-account', [HostEarningsController::class, 'payoutAccount'])->name('payout-account.show');
        Route::post('/payout-account', [HostEarningsController::class, 'savePayoutAccount'])->middleware('throttle:6,1,host-payout-account')->name('payout-account.store');
    });
    Route::get('/referrals', [ReferralController::class, 'show'])->middleware(['throttle:api', 'throttle:30,1,referrals'])->name('api.referrals.show');
    // Records a host's acceptance of the current Host Terms. Open to a pending and a locked host (see EnsureVerifiedMember).
    Route::post('/host-terms/acceptance', [HostTermsController::class, 'accept'])->middleware('throttle:10,1,host-terms-accept')->name('api.host-terms.accept');
    // A member with no confirmed birth date (see `member.adult`) states it here once; later changes go through Edit profile.
    Route::post('/profile/date-of-birth', [DateOfBirthController::class, 'store'])->middleware('throttle:10,1,dob-confirm')->name('api.profile.date-of-birth.store');
    // Records a member's acceptance of the current Terms of Service and Community Guidelines. Routes where members
    // create content or start contact carry `member.terms` and answer 403 `terms_acceptance_required` until then.
    Route::post('/legal/acceptance', [MemberTermsController::class, 'accept'])->middleware('throttle:10,1,member-terms-accept')->name('api.legal.acceptance.store');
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
    Route::post('/notifications/{notification}/engagement', [UserNotificationController::class, 'engagement'])->whereNumber('notification')->middleware('throttle:120,1,notification-engagement');
    Route::get('/notification-preferences', [UserNotificationController::class, 'showPreferences'])->middleware('throttle:api');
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
        Route::patch('/presence', [HomeController::class, 'presence'])->middleware('throttle:20,1,presence')->name('presence');
        // Each change refreshes every online boy's pages, so keep the rate low (a person flips a few switches at most).
        Route::patch('/communication', [HomeController::class, 'updateCommunication'])->middleware('throttle:20,1,communication')->name('communication.update');
        Route::patch('/profile', [HomeController::class, 'updateProfile'])->middleware('member.terms')->name('profile.update');
        Route::get('/profile/photo/status', [ProfileImageController::class, 'status'])->name('profile.photo.status');
        Route::post('/profile/photo', [ProfileImageController::class, 'store'])->middleware(['member.terms', 'throttle:6,1,profile-photo'])->name('profile.photo.store');
        Route::put('/interactions/{target}', [HomeController::class, 'interaction'])->whereNumber('target')->name('interaction');
        Route::get('/stories', [StoryController::class, 'index'])->middleware('throttle:story-feed')->name('stories.index');
        Route::get('/stories/settings', [StoryController::class, 'settings'])->name('stories.settings');
        Route::get('/stories/mine', [StoryController::class, 'mine'])->name('stories.mine');
        Route::post('/stories', [StoryController::class, 'store'])->middleware(['member.terms', 'throttle:story-upload'])->name('stories.store');
        Route::get('/stories/{story}', [StoryController::class, 'show'])->whereNumber('story')->name('stories.show');
        Route::delete('/stories/{story}', [StoryController::class, 'destroy'])->whereNumber('story')->name('stories.destroy');
        Route::get('/stories/{story}/media', [StoryController::class, 'media'])->whereNumber('story')->withoutMiddleware('throttle:api')->middleware('throttle:member-media')->name('story-media');
        Route::get('/stories/{story}/viewers', [StoryController::class, 'viewers'])->whereNumber('story')->name('stories.viewers.index');
        Route::post('/stories/{story}/view', [StoryController::class, 'viewed'])->whereNumber('story')->middleware('throttle:story-view')->name('stories.view');
        Route::put('/stories/{story}/reaction', [StoryController::class, 'reaction'])->whereNumber('story')->middleware('throttle:story-reaction')->name('stories.reaction');
        Route::get('/stories/{story}/comments', [StoryController::class, 'comments'])->whereNumber('story')->name('stories.comments.index');
        Route::post('/stories/{story}/comments', [StoryController::class, 'storeComment'])->whereNumber('story')->middleware(['member.terms', 'throttle:story-comment'])->name('stories.comments.store');
        Route::get('/stories/{story}/comments/{comment}/replies', [StoryController::class, 'replies'])->whereNumber('story')->whereNumber('comment')->name('stories.replies.index');
        Route::post('/stories/{story}/comments/{comment}/replies', [StoryController::class, 'storeReply'])->whereNumber('story')->whereNumber('comment')->middleware(['member.terms', 'throttle:story-comment'])->name('stories.replies.store');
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

// Member wallet, coin packages and Razorpay coin purchases.
Route::middleware(['auth:sanctum', 'member.active', 'member.verified', 'member.adult', 'member.page-updates', 'throttle:api'])->prefix('wallet')->name('api.wallet.')->group(function (): void {
    Route::get('/', [WalletController::class, 'show'])->name('show');
    Route::get('/packages', [WalletController::class, 'packages'])->name('packages');
    Route::get('/transactions', [WalletController::class, 'transactions'])->name('transactions');
    Route::get('/orders', [WalletController::class, 'orders'])->name('orders.index');
    Route::post('/orders', [WalletController::class, 'createOrder'])->middleware('throttle:wallet-order')->name('orders.store');
    Route::post('/demo-purchases', [WalletController::class, 'createDemoPurchase'])->middleware('throttle:wallet-order')->name('demo-purchases.store');
    Route::post('/play/orders', [PlayBillingController::class, 'createOrder'])->middleware('throttle:wallet-order')->name('play-orders.store');
    Route::post('/play/purchases', [PlayBillingController::class, 'verifyPurchase'])->middleware('throttle:play-verify')->name('play-purchases.store');
    Route::get('/orders/{order}', [WalletController::class, 'showOrder'])->whereNumber('order')->name('orders.show');
    Route::post('/orders/{order}/verify', [WalletController::class, 'verifyOrder'])->whereNumber('order')->middleware('throttle:wallet-verify')->name('orders.verify');
    Route::post('/orders/{order}/failure', [WalletController::class, 'recordFailure'])->whereNumber('order')->middleware('throttle:wallet-failure')->name('orders.failure');
});

// Agora audio/video calls, call history and per-minute billing.
Route::prefix('calls')->name('api.calls.')->middleware(['auth:sanctum', 'member.active', 'member.last-seen', 'member.verified', 'member.adult', 'member.page-updates', 'throttle:api'])->group(function (): void {
    // Numeric throttles carry a prefix so their counters are not shared with other routes' numeric limits.
    // A 15s heartbeat from one participant is 4/min; the limits below leave generous headroom for retries.
    Route::get('/config', [CallController::class, 'config'])->name('config');
    Route::get('/gift-catalog', [CallGiftController::class, 'catalog'])->name('gift-catalog');
    Route::get('/incoming', [CallController::class, 'incoming'])->withoutMiddleware('throttle:api')->middleware('throttle:calls-incoming')->name('incoming');
    Route::get('/', [CallController::class, 'index'])->name('index');
    Route::post('/', [CallController::class, 'store'])->middleware(['calls.app-only', 'member.terms', 'throttle:10,1,calls-create'])->name('store');
    Route::post('/random-match', [CallController::class, 'randomMatch'])->middleware(['calls.app-only', 'member.terms', 'throttle:30,1,calls-match'])->name('random-match');
    Route::post('/history/clear', [CallController::class, 'clearHistory'])->middleware('throttle:5,1,calls-history-clear')->name('history.clear');
    Route::get('/{call}', [CallController::class, 'show'])->whereNumber('call')->name('show');
    Route::delete('/{call}', [CallController::class, 'hide'])->whereNumber('call')->middleware('throttle:20,1,calls-hide')->name('hide');
    Route::post('/{call}/accept', [CallController::class, 'accept'])->whereNumber('call')->middleware(['calls.app-only', 'member.terms', 'throttle:20,1,calls-action'])->name('accept');
    Route::post('/{call}/reject', [CallController::class, 'reject'])->whereNumber('call')->middleware('throttle:20,1,calls-action')->name('reject');
    Route::post('/{call}/cancel', [CallController::class, 'cancel'])->whereNumber('call')->middleware('throttle:20,1,calls-action')->name('cancel');
    Route::post('/{call}/heartbeat', [CallController::class, 'heartbeat'])->whereNumber('call')->middleware('throttle:30,1,calls-heartbeat')->name('heartbeat');
    Route::post('/{call}/end', [CallController::class, 'end'])->whereNumber('call')->middleware('throttle:20,1,calls-action')->name('end');
    Route::post('/{call}/token', [CallController::class, 'token'])->whereNumber('call')->middleware(['calls.app-only', 'throttle:20,1,calls-action'])->name('token');
    // The caller rates the host once per completed call (or skips). Only for the caller, once, 409 on a repeat.
    Route::post('/{call}/rating', [CallRatingController::class, 'store'])->whereNumber('call')->middleware(['member.terms', 'throttle:20,1,calls-rating'])->name('rating.store');
    Route::post('/{call}/rating/skip', [CallRatingController::class, 'skip'])->whereNumber('call')->middleware('throttle:20,1,calls-rating')->name('rating.skip');
    // In-call gifts. The service announces to both participants itself, so these names are on the page-update skip list.
    Route::post('/{call}/gifts', [CallGiftController::class, 'store'])->whereNumber('call')->middleware('throttle:20,1,calls-gift')->name('gifts.store');
    Route::post('/{call}/gift-requests', [CallGiftController::class, 'storeRequest'])->whereNumber('call')->middleware('throttle:10,1,calls-gift-request')->name('gift-requests.store');
    Route::post('/{call}/gift-requests/{giftRequest}/accept', [CallGiftController::class, 'accept'])->whereNumber(['call', 'giftRequest'])->middleware('throttle:20,1,calls-gift')->name('gift-requests.accept');
    Route::post('/{call}/gift-requests/{giftRequest}/decline', [CallGiftController::class, 'decline'])->whereNumber(['call', 'giftRequest'])->middleware('throttle:20,1,calls-action')->name('gift-requests.decline');
    Route::post('/{call}/gift-requests/{giftRequest}/cancel', [CallGiftController::class, 'cancel'])->whereNumber(['call', 'giftRequest'])->middleware('throttle:20,1,calls-action')->name('gift-requests.cancel');
});
