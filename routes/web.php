<?php

use App\Http\Controllers\Admin\AccountsAnalyticsController;
use App\Http\Controllers\Admin\AccountsAnalyticsRazorpayTransactionsController;
use App\Http\Controllers\Admin\AdminAuditController;
use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AdminManagementController;
use App\Http\Controllers\Admin\AdminMfaController;
use App\Http\Controllers\Admin\AdminPasswordResetController;
use App\Http\Controllers\Admin\AppSettingsController;
use App\Http\Controllers\Admin\AutomaticNotificationController;
use App\Http\Controllers\Admin\CallSessionController;
use App\Http\Controllers\Admin\ChatMonitoringController;
use App\Http\Controllers\Admin\ChildSafetyReportController;
use App\Http\Controllers\Admin\CoinPackageController;
use App\Http\Controllers\Admin\CoinPurchaseController;
use App\Http\Controllers\Admin\CoinRevenueController;
use App\Http\Controllers\Admin\ContactRequestController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\GiftCatalogController;
use App\Http\Controllers\Admin\GiftController;
use App\Http\Controllers\Admin\HostCallPlanController;
use App\Http\Controllers\Admin\HostPresenceAlertController;
use App\Http\Controllers\Admin\NotificationCampaignController;
use App\Http\Controllers\Admin\NotificationTemplateController;
use App\Http\Controllers\Admin\PaymentReviewController;
use App\Http\Controllers\Admin\PaymentWebhookController;
use App\Http\Controllers\Admin\PayoutAccountController;
use App\Http\Controllers\Admin\ProfileImageReviewController;
use App\Http\Controllers\Admin\ReferralController;
use App\Http\Controllers\Admin\SpotlightController;
use App\Http\Controllers\Admin\StoryController;
use App\Http\Controllers\Admin\StoryReportController;
use App\Http\Controllers\Admin\StorySettingsController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\UserHostPlanController;
use App\Http\Controllers\Admin\UserReportController;
use App\Http\Controllers\Admin\WalletController;
use App\Http\Controllers\Admin\WithdrawalController;
use App\Http\Middleware\EnsureAdminSessionIsCurrent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

Route::prefix('admin')->name('admin.')->group(function (): void {
    Route::get('/login', [AdminAuthController::class, 'create'])->name('login');
    Route::post('/login', [AdminAuthController::class, 'store'])->middleware('throttle:admin-login')->name('login.store');
    Route::get('/password/forgot', [AdminPasswordResetController::class, 'requestLink'])->name('password.request');
    Route::post('/password/email', [AdminPasswordResetController::class, 'sendLink'])->middleware('throttle:admin-login')->name('password.email');
    Route::get('/password/reset/{token}', [AdminPasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/password/reset', [AdminPasswordResetController::class, 'reset'])->middleware('throttle:admin-login')->name('password.update');
    // Signed in with a password: logout and the MFA enrolment/challenge pages, which must stay reachable before MFA passes.
    // The MFA POST routes share the named throttle `admin-mfa`, so other admin traffic cannot use up their budget (or the reverse).
    Route::middleware(['auth:admin', EnsureAdminSessionIsCurrent::class, 'admin.mfa:session'])->group(function (): void {
        Route::post('/logout', [AdminAuthController::class, 'destroy'])->name('logout');
        Route::middleware('admin.no-store')->group(function (): void {
            Route::get('/mfa/setup', [AdminMfaController::class, 'setup'])->name('mfa.setup');
            Route::post('/mfa/setup', [AdminMfaController::class, 'confirmSetup'])->middleware('throttle:30,1,admin-mfa')->name('mfa.setup.confirm');
            Route::get('/mfa/challenge', [AdminMfaController::class, 'challenge'])->name('mfa.challenge');
            Route::post('/mfa/challenge', [AdminMfaController::class, 'verifyChallenge'])->middleware('throttle:30,1,admin-mfa')->name('mfa.challenge.verify');
        });
    });
    // Every other admin page needs a passed MFA check (admin.mfa); `admin.mfa.recent` adds step-up on sensitive actions.
    Route::middleware(['auth:admin', EnsureAdminSessionIsCurrent::class, 'admin.mfa'])->group(function (): void {
        Route::middleware('admin.no-store')->group(function (): void {
            Route::get('/mfa/confirm', [AdminMfaController::class, 'confirm'])->name('mfa.confirm');
            Route::post('/mfa/confirm', [AdminMfaController::class, 'verifyConfirm'])->middleware('throttle:30,1,admin-mfa')->name('mfa.confirm.verify');
            Route::get('/mfa/recovery-codes', [AdminMfaController::class, 'recoveryCodes'])->name('mfa.recovery-codes');
            Route::post('/mfa/recovery-codes', [AdminMfaController::class, 'acknowledgeRecoveryCodes'])->name('mfa.recovery-codes.acknowledge');
            Route::get('/security', [AdminMfaController::class, 'security'])->name('security');
            Route::post('/security/recovery-codes', [AdminMfaController::class, 'regenerateRecoveryCodes'])->middleware('admin.mfa.recent')->name('security.recovery-codes');
        });
        // Private channel auth for the admin panel's realtime updates (members use /api/broadcasting/auth).
        Route::post('/broadcasting/auth', fn (Request $request) => str_starts_with((string) $request->input('channel_name'), 'private-Admin.') ? Broadcast::auth($request) : abort(403))->middleware('throttle:60,1')->name('broadcasting.auth');
        Route::get('/', fn () => redirect()->route('admin.dashboard'))->name('home');
        Route::get('/dashboard', DashboardController::class)->middleware('admin.permission:dashboard.view')->name('dashboard');
        Route::middleware('admin.permission:notifications.templates.manage')->group(function (): void {
            Route::get('/notification-templates', [NotificationTemplateController::class, 'index'])->name('notification-templates.index');
            Route::post('/notification-templates', [NotificationTemplateController::class, 'store'])->middleware('admin.mfa.recent')->name('notification-templates.store');
            Route::patch('/notification-templates/{template}', [NotificationTemplateController::class, 'update'])->whereNumber('template')->middleware('admin.mfa.recent')->name('notification-templates.update');
            Route::post('/notification-templates/{template}/duplicate', [NotificationTemplateController::class, 'duplicate'])->whereNumber('template')->middleware('admin.mfa.recent')->name('notification-templates.duplicate');
            Route::patch('/notification-templates/{template}/toggle', [NotificationTemplateController::class, 'toggle'])->whereNumber('template')->middleware('admin.mfa.recent')->name('notification-templates.toggle');
            Route::delete('/notification-templates/{template}', [NotificationTemplateController::class, 'destroy'])->whereNumber('template')->middleware('admin.mfa.recent')->name('notification-templates.destroy');
            Route::post('/notification-images', [NotificationTemplateController::class, 'uploadImage'])->middleware(['throttle:20,1', 'admin.mfa.recent'])->name('notification-images.store');
            Route::get('/notification-campaigns', [NotificationCampaignController::class, 'index'])->name('notification-campaigns.index');
            Route::get('/notification-campaigns/recipients', [NotificationCampaignController::class, 'recipients'])->middleware('throttle:30,1')->name('notification-campaigns.recipients');
            Route::get('/notification-campaigns/recipient-count', [NotificationCampaignController::class, 'count'])->name('notification-campaigns.count');
            Route::get('/notification-campaigns/preview', [NotificationCampaignController::class, 'preview'])->name('notification-campaigns.preview');
            Route::get('/notification-campaigns/{campaign}', [NotificationCampaignController::class, 'show'])->whereNumber('campaign')->name('notification-campaigns.show');
            Route::post('/notification-campaigns', [NotificationCampaignController::class, 'store'])->middleware(['throttle:10,1', 'admin.mfa.recent'])->name('notification-campaigns.store');
            Route::patch('/notification-campaigns/{campaign}/cancel', [NotificationCampaignController::class, 'cancel'])->whereNumber('campaign')->name('notification-campaigns.cancel');
        });
        Route::middleware('admin.permission:notifications.automatic.manage')->prefix('notifications/automatic')->name('notifications.automatic.')->group(function (): void {
            Route::get('/', [AutomaticNotificationController::class, 'index'])->name('index');
            Route::patch('/settings', [AutomaticNotificationController::class, 'updateSettings'])->middleware('admin.mfa.recent')->name('settings');
            Route::patch('/types/{key}', [AutomaticNotificationController::class, 'updateType'])->where('key', '[a-z_]+')->middleware('admin.mfa.recent')->name('types.update');
            Route::get('/users', [AutomaticNotificationController::class, 'searchUsers'])->middleware('throttle:30,1')->name('users.search');
            Route::get('/users/{user}', [AutomaticNotificationController::class, 'showUser'])->whereNumber('user')->name('users.show');
            Route::put('/users/{user}/overrides', [AutomaticNotificationController::class, 'setOverride'])->whereNumber('user')->middleware('admin.mfa.recent')->name('users.overrides.update');
            Route::delete('/users/{user}/overrides', [AutomaticNotificationController::class, 'resetOverrides'])->whereNumber('user')->middleware('admin.mfa.recent')->name('users.overrides.reset');
        });
        Route::middleware('admin.permission:users.view')->group(function (): void {
            Route::get('/users', [UserController::class, 'index'])->name('users.index');
            Route::get('/hosts', [UserController::class, 'hosts'])->name('hosts.index');
            Route::post('/users/export', [UserController::class, 'export'])->middleware(['admin.permission:exports.create', 'admin.mfa.recent'])->name('users.export');
            Route::patch('/users/order', [UserController::class, 'reorder'])->middleware('admin.permission:users.update')->name('users.order');
            Route::get('/users/{user}', [UserController::class, 'show'])->whereNumber('user')->name('users.show');
            Route::get('/users/{user}/listings/{list}', [UserController::class, 'listing'])
                ->whereNumber('user')
                ->whereIn('list', ['status-history', 'presence-history', 'plan-history', 'wallet', 'payments', 'withdrawals', 'calls', 'ratings', 'stories', 'reports', 'spotlight'])
                // Own throttle counter (not the shared per-admin one); wallet/payment JSON is not kept in the browser cache.
                ->middleware(['throttle:120,1,admin-user-listings', 'admin.no-store'])
                ->name('users.listings');
            Route::get('/users/{user}/profile-image', [UserController::class, 'profileImage'])
                ->whereNumber('user')
                ->middleware('admin.permission:users.profile.view')
                ->name('users.profile-image');
        });
        // Host bank account submissions, unmasked: the same protection as a withdrawal's payout details.
        Route::middleware(['admin.permission:withdrawals.review', 'admin.permission:withdrawals.approve', 'admin.mfa.recent', 'admin.no-store', 'throttle:60,1,admin-payout-accounts'])->prefix('payout-accounts')->name('payout-accounts.')->group(function (): void {
            Route::get('/', [PayoutAccountController::class, 'index'])->name('index');
            Route::get('/{payoutAccount}', [PayoutAccountController::class, 'show'])->whereNumber('payoutAccount')->name('show');
        });
        Route::middleware('admin.permission:spotlight.view')->prefix('spotlight')->name('spotlight.')->group(function (): void {
            Route::get('/', [SpotlightController::class, 'index'])->name('index');
            Route::get('/bookings/{booking}', [SpotlightController::class, 'show'])->whereNumber('booking')->name('bookings.show');
            Route::get('/girls', [SpotlightController::class, 'searchGirls'])->middleware(['admin.permission:spotlight.calendar.manage', 'throttle:30,1'])->name('girls.search');
            Route::post('/featured-girls', [SpotlightController::class, 'featureGirl'])->middleware('admin.permission:spotlight.calendar.manage')->name('featured-girls.store');
            Route::post('/settings', [SpotlightController::class, 'updateSettings'])->middleware(['admin.permission:spotlight.settings.manage', 'admin.mfa.recent'])->name('settings');
            Route::post('/calendar/blocks', [SpotlightController::class, 'block'])->middleware('admin.permission:spotlight.calendar.manage')->name('calendar.block');
            Route::delete('/calendar/blocks/{date}/{gender}', [SpotlightController::class, 'unblock'])->where('gender', 'boy')->middleware('admin.permission:spotlight.calendar.manage')->name('calendar.unblock');
            Route::patch('/bookings/{booking}/cancel', [SpotlightController::class, 'cancel'])->middleware(['admin.permission:spotlight.cancel', 'admin.permission:spotlight.refund', 'admin.mfa.recent'])->name('bookings.cancel');
        });
        Route::middleware(['admin.permission:users.view', 'admin.permission:users.update', 'admin.permission:users.profile.view'])->group(function (): void {
            Route::get('/users/{user}/edit', [UserController::class, 'edit'])->whereNumber('user')->name('users.edit');
            Route::patch('/users/{user}', [UserController::class, 'update'])->whereNumber('user')->name('users.update');
        });
        Route::middleware('admin.permission:stories.view')->group(function (): void {
            Route::get('/stories', [StoryController::class, 'index'])->name('stories.index');
            Route::get('/stories/{story}', [StoryController::class, 'show'])->whereNumber('story')->withTrashed()->name('stories.show');
            Route::get('/stories/{story}/media', [StoryController::class, 'media'])->whereNumber('story')->withTrashed()->name('stories.media');
            Route::patch('/stories/{story}/status', [StoryController::class, 'updateStatus'])->whereNumber('story')->name('stories.status');
            Route::patch('/stories/{story}/visibility', [StoryController::class, 'updateVisibility'])->whereNumber('story')->middleware('admin.permission:stories.remove')->name('stories.visibility');
            Route::delete('/stories/{story}', [StoryController::class, 'destroy'])->whereNumber('story')->middleware('admin.permission:stories.remove')->name('stories.destroy');
            Route::delete('/stories/{story}/comments/{comment}', [StoryController::class, 'removeComment'])->whereNumber('story')->whereNumber('comment')->middleware('admin.permission:stories.remove')->name('stories.comments.remove');
        });
        Route::get('/stories/settings', [StorySettingsController::class, 'show'])->middleware('admin.permission:stories.settings.manage')->name('stories.settings');
        Route::put('/stories/settings', [StorySettingsController::class, 'update'])->middleware(['admin.permission:stories.settings.manage', 'admin.mfa.recent'])->name('stories.settings.update');
        Route::middleware('admin.permission:users.profile.moderate')->prefix('profile-image-reviews')->name('profile-image-reviews.')->group(function (): void {
            Route::get('/', [ProfileImageReviewController::class, 'index'])->name('index');
            Route::get('/{user}/media', [ProfileImageReviewController::class, 'media'])->whereNumber('user')->name('media');
            Route::patch('/{user}', [ProfileImageReviewController::class, 'update'])->whereNumber('user')->name('update');
        });
        Route::middleware('admin.permission:reports.review')->group(function (): void {
            Route::get('/story-reports', [StoryReportController::class, 'index'])->name('story-reports.index');
            Route::get('/story-reports/{report}', [StoryReportController::class, 'show'])->whereNumber('report')->name('story-reports.show');
            Route::patch('/story-reports/{report}/status', [StoryReportController::class, 'updateStatus'])->whereNumber('report')->name('story-reports.status');
        });
        Route::patch('/users/{user}/status', [UserController::class, 'updateStatus'])->whereNumber('user')->middleware('admin.permission:users.suspend')->name('users.status');
        Route::patch('/users/{user}/presence', [UserController::class, 'updatePresence'])->whereNumber('user')->middleware('admin.permission:users.update')->name('users.presence');
        Route::post('/users/{user}/notify-online', [HostPresenceAlertController::class, 'notifyOnline'])->whereNumber('user')->middleware(['admin.permission:notifications.templates.manage', 'throttle:20,1', 'admin.mfa.recent'])->name('users.notify-online');
        Route::post('/users/{user}/notify-offline', [HostPresenceAlertController::class, 'notifyOffline'])->whereNumber('user')->middleware(['admin.permission:users.update', 'throttle:20,1'])->name('users.notify-offline');
        Route::patch('/users/{user}/verification', [UserController::class, 'updateVerification'])->whereNumber('user')->middleware('admin.permission:users.update')->name('users.verification');
        Route::patch('/users/{user}/notifications', [UserController::class, 'updateNotifications'])->whereNumber('user')->middleware('admin.permission:users.update')->name('users.notifications');
        Route::patch('/users/{user}/coin-spending', [UserController::class, 'updateCoinSpending'])->whereNumber('user')->middleware(['admin.permission:wallets.adjust', 'admin.mfa.recent'])->name('users.coin-spending');
        Route::patch('/users/{user}/earnings-hold', [UserController::class, 'updateEarningsHold'])->whereNumber('user')->middleware(['admin.permission:withdrawals.approve', 'admin.mfa.recent'])->name('users.earnings-hold');
        Route::patch('/users/{user}/date-of-birth-confirmation', [UserController::class, 'confirmDateOfBirth'])->whereNumber('user')->middleware(['admin.permission:users.update', 'admin.permission:users.profile.view', 'admin.mfa.recent'])->name('users.date-of-birth-confirmation');
        Route::patch('/users/{user}/explore-visibility', [UserController::class, 'updateExploreVisibility'])->whereNumber('user')->middleware('admin.permission:users.update')->name('users.explore-visibility');
        Route::middleware('admin.permission:reports.review')->group(function (): void {
            Route::get('/reports', [UserReportController::class, 'index'])->name('reports.index');
            Route::get('/reports/{report}', [UserReportController::class, 'show'])->whereNumber('report')->name('reports.show');
            Route::patch('/reports/{report}/status', [UserReportController::class, 'updateStatus'])->whereNumber('report')->name('reports.status');
        });
        // Restricted child safety queue: its own permission, and a recent MFA check to open or change a report.
        Route::middleware(['admin.permission:reports.child_safety.review', 'admin.no-store'])->prefix('child-safety-reports')->name('child-safety-reports.')->group(function (): void {
            Route::get('/', [ChildSafetyReportController::class, 'index'])->name('index');
            Route::middleware('admin.mfa.recent')->group(function (): void {
                Route::get('/{report}', [ChildSafetyReportController::class, 'show'])->whereNumber('report')->name('show');
                Route::patch('/{report}/status', [ChildSafetyReportController::class, 'updateStatus'])->whereNumber('report')->middleware('throttle:30,1')->name('status');
                Route::patch('/{report}/escalation', [ChildSafetyReportController::class, 'escalate'])->whereNumber('report')->middleware('throttle:30,1')->name('escalation');
                Route::patch('/{report}/legal-hold', [ChildSafetyReportController::class, 'legalHold'])->whereNumber('report')->middleware('throttle:30,1')->name('legal-hold');
            });
        });
        Route::middleware('admin.permission:support.manage')->prefix('contact-requests')->name('contact-requests.')->group(function (): void {
            Route::get('/', [ContactRequestController::class, 'index'])->name('index');
            Route::get('/{contactRequest}', [ContactRequestController::class, 'show'])->where('contactRequest', '[0-9]{1,18}')->name('show');
            Route::post('/{contactRequest}/messages', [ContactRequestController::class, 'reply'])->where('contactRequest', '[0-9]{1,18}')->middleware('throttle:60,1')->name('reply');
            Route::patch('/{contactRequest}/status', [ContactRequestController::class, 'updateStatus'])->where('contactRequest', '[0-9]{1,18}')->name('status');
        });
        Route::patch('/users/{user}/host-plan', [UserHostPlanController::class, 'update'])->whereNumber('user')->middleware(['admin.permission:users.update', 'throttle:30,1', 'admin.mfa.recent'])->name('users.host-plan');
        Route::patch('/users/{user}/host-plan-wait', [UserHostPlanController::class, 'resetWait'])->whereNumber('user')->middleware(['admin.permission:users.update', 'throttle:30,1'])->name('users.host-plan-wait');
        Route::middleware('admin.permission:coin_packages.manage')->group(function (): void {
            Route::get('/coin-packages', [CoinPackageController::class, 'index'])->name('coin-packages.index');
            Route::get('/coin-packages/{package}', [CoinPackageController::class, 'show'])->whereNumber('package')->name('coin-packages.show');
            Route::post('/coin-packages', [CoinPackageController::class, 'store'])->middleware('admin.mfa.recent')->name('coin-packages.store');
            Route::patch('/coin-packages/order', [CoinPackageController::class, 'reorder'])->middleware('admin.mfa.recent')->name('coin-packages.reorder');
            Route::patch('/coin-packages/{package}', [CoinPackageController::class, 'update'])->whereNumber('package')->middleware('admin.mfa.recent')->name('coin-packages.update');
        });
        Route::middleware('admin.permission:coin_revenue.manage')->prefix('coin-economy')->name('coin-economy.')->group(function (): void {
            Route::get('/', [CoinRevenueController::class, 'index'])->name('index');
            Route::patch('/settings', [CoinRevenueController::class, 'update'])->middleware('admin.mfa.recent')->name('settings');
            Route::post('/preview', [CoinRevenueController::class, 'preview'])->middleware('throttle:30,1')->name('preview');
            Route::post('/expenses', [CoinRevenueController::class, 'storeExpense'])->middleware('admin.mfa.recent')->name('expenses.store');
            Route::patch('/expenses/{expense}/status', [CoinRevenueController::class, 'updateExpenseStatus'])->whereNumber('expense')->middleware('admin.mfa.recent')->name('expenses.status');
        });
        Route::middleware('admin.permission:host_plans.manage')->prefix('host-plans')->name('host-plans.')->group(function (): void {
            Route::get('/', [HostCallPlanController::class, 'index'])->name('index');
            Route::post('/', [HostCallPlanController::class, 'store'])->middleware('admin.mfa.recent')->name('store');
            Route::patch('/settings', [HostCallPlanController::class, 'updateSettings'])->middleware('admin.mfa.recent')->name('settings');
            Route::patch('/{plan}', [HostCallPlanController::class, 'update'])->whereNumber('plan')->middleware('admin.mfa.recent')->name('update');
            Route::delete('/{plan}', [HostCallPlanController::class, 'destroy'])->whereNumber('plan')->middleware('admin.mfa.recent')->name('destroy');
        });
        Route::middleware('admin.permission:wallets.view')->group(function (): void {
            Route::get('/wallets', [WalletController::class, 'index'])->name('wallets.index');
            Route::get('/wallets/{wallet}', [WalletController::class, 'show'])->whereNumber('wallet')->name('wallets.show');
            Route::patch('/wallets/{wallet}/adjustments', [WalletController::class, 'adjust'])->whereNumber('wallet')->middleware(['admin.permission:wallets.adjust', 'admin.mfa.recent'])->name('wallets.adjust');
        });
        Route::middleware('admin.permission:withdrawals.review')->group(function (): void {
            Route::get('/withdrawals', [WithdrawalController::class, 'index'])->name('withdrawals.index');
            Route::get('/withdrawals/{withdrawal}', [WithdrawalController::class, 'show'])->whereNumber('withdrawal')->name('withdrawals.show');
            Route::get('/withdrawals/{withdrawal}/payout-details', [WithdrawalController::class, 'payoutDetails'])->whereNumber('withdrawal')->middleware(['admin.permission:withdrawals.approve', 'admin.mfa.recent', 'admin.no-store'])->name('withdrawals.payout-details');
            Route::patch('/withdrawals/{withdrawal}/status', [WithdrawalController::class, 'updateStatus'])->whereNumber('withdrawal')->middleware('admin.mfa.recent')->name('withdrawals.status');
            Route::patch('/withdrawals/{withdrawal}/settlement', [WithdrawalController::class, 'updateSettlement'])->whereNumber('withdrawal')->middleware(['admin.permission:withdrawals.execute', 'admin.mfa.recent'])->name('withdrawals.settlement');
            Route::middleware(['admin.permission:withdrawals.execute', 'admin.mfa.recent'])->prefix('withdrawals/{withdrawal}/payment-proofs')->name('withdrawals.payment-proofs.')->whereNumber(['withdrawal', 'proof'])->group(function (): void {
                Route::post('/', [WithdrawalController::class, 'storePaymentProof'])->middleware('throttle:10,1')->name('store');
                Route::get('/{proof}', [WithdrawalController::class, 'showPaymentProof'])->middleware('admin.no-store')->name('show');
                Route::get('/{proof}/download', [WithdrawalController::class, 'downloadPaymentProof'])->middleware('admin.no-store')->name('download');
            });
            Route::patch('/users/{user}/payout-account/verification', [WithdrawalController::class, 'updatePayoutVerification'])->whereNumber('user')->middleware(['admin.permission:withdrawals.approve', 'admin.mfa.recent'])->name('users.payout-account.verification');
        });
        Route::middleware('admin.permission:payments.view')->prefix('payments')->name('payments.')->group(function (): void {
            Route::get('/', [CoinPurchaseController::class, 'index'])->name('index');
            Route::post('/export', [CoinPurchaseController::class, 'export'])->middleware(['admin.permission:exports.create', 'throttle:10,1', 'admin.mfa.recent'])->name('export');
            Route::get('/webhooks', [PaymentWebhookController::class, 'index'])->name('webhooks.index');
            Route::post('/webhooks/{event}/replay', [PaymentWebhookController::class, 'replay'])->whereNumber('event')->middleware(['admin.permission:payments.reconcile', 'throttle:30,1', 'admin.mfa.recent'])->name('webhooks.replay');
            Route::middleware(['admin.permission:payments.reconcile', 'throttle:60,1', 'admin.mfa.recent'])->prefix('monitoring')->name('monitoring.')->group(function (): void {
                Route::post('/alerts/{alert}/acknowledge', [PaymentReviewController::class, 'acknowledgeAlert'])->whereNumber('alert')->name('alerts.acknowledge');
                Route::post('/alerts/{alert}/resolve', [PaymentReviewController::class, 'resolveAlert'])->whereNumber('alert')->name('alerts.resolve');
                Route::post('/restrictions/{restriction}/lift', [PaymentReviewController::class, 'liftRestriction'])->whereNumber('restriction')->name('restrictions.lift');
                Route::post('/discrepancies/{discrepancy}/acknowledge', [PaymentReviewController::class, 'acknowledgeDiscrepancy'])->whereNumber('discrepancy')->name('discrepancies.acknowledge');
                Route::post('/discrepancies/{discrepancy}/resolve', [PaymentReviewController::class, 'resolveDiscrepancy'])->whereNumber('discrepancy')->name('discrepancies.resolve');
                Route::post('/discrepancies/{discrepancy}/repair', [PaymentReviewController::class, 'repairDiscrepancy'])->whereNumber('discrepancy')->name('discrepancies.repair');
            });
            Route::get('/{purchase}', [CoinPurchaseController::class, 'show'])->whereNumber('purchase')->name('show');
            Route::post('/{purchase}/refunds', [CoinPurchaseController::class, 'refund'])->whereNumber('purchase')->middleware(['admin.permission:payments.refund', 'throttle:20,1', 'admin.mfa.recent'])->name('refund');
            Route::post('/{purchase}/reconcile', [CoinPurchaseController::class, 'reconcile'])->whereNumber('purchase')->middleware(['admin.permission:payments.reconcile', 'throttle:20,1', 'admin.mfa.recent'])->name('reconcile');
        });
        Route::get('/app-settings', [AppSettingsController::class, 'show'])->middleware('admin.permission:app_settings.view')->name('app-settings');
        Route::middleware(['admin.permission:app_settings.manage', 'throttle:10,1', 'admin.mfa.recent'])->prefix('app-settings')->name('app-settings.')->group(function (): void {
            Route::put('/version', [AppSettingsController::class, 'updateVersion'])->name('version');
            Route::put('/migration', [AppSettingsController::class, 'updateMigration'])->name('migration');
            Route::put('/maintenance', [AppSettingsController::class, 'updateMaintenance'])->name('maintenance');
            Route::put('/banner', [AppSettingsController::class, 'updateBanner'])->name('banner');
        });
        Route::middleware('admin.permission:referrals.view')->prefix('referrals')->name('referrals.')->group(function (): void {
            Route::get('/', [ReferralController::class, 'index'])->name('index');
            Route::get('/{referral}', [ReferralController::class, 'show'])->whereNumber('referral')->name('show');
            Route::patch('/settings', [ReferralController::class, 'updateSettings'])->middleware(['admin.permission:referrals.settings.manage', 'throttle:10,1', 'admin.mfa.recent'])->name('settings');
            Route::post('/{referral}/review', [ReferralController::class, 'review'])->whereNumber('referral')->middleware(['admin.permission:referrals.manage', 'throttle:30,1', 'admin.mfa.recent'])->name('review');
            Route::post('/{referral}/notes', [ReferralController::class, 'note'])->whereNumber('referral')->middleware(['admin.permission:referrals.manage', 'throttle:30,1', 'admin.mfa.recent'])->name('notes');
            Route::middleware(['admin.permission:referrals.manage', 'throttle:20,1', 'admin.mfa.recent'])->group(function (): void {
                Route::post('/rewards/{reward}/approve', [ReferralController::class, 'approve'])->whereNumber('reward')->name('rewards.approve');
                Route::post('/rewards/{reward}/void', [ReferralController::class, 'void'])->whereNumber('reward')->name('rewards.void');
                Route::post('/rewards/{reward}/resolve-case', [ReferralController::class, 'resolveCase'])->whereNumber('reward')->name('rewards.resolve-case');
                Route::post('/codes/{code}/active', [ReferralController::class, 'setCodeActive'])->whereNumber('code')->name('codes.active');
            });
        });
        Route::middleware('admin.permission:calls.view')->prefix('calls')->name('calls.')->group(function (): void {
            Route::get('/', [CallSessionController::class, 'index'])->name('index');
            Route::get('/{call}', [CallSessionController::class, 'show'])->whereNumber('call')->name('show');
            Route::post('/{call}/end', [CallSessionController::class, 'end'])->whereNumber('call')->middleware(['admin.permission:calls.end', 'throttle:20,1', 'admin.mfa.recent'])->name('end');
        });
        Route::middleware(['admin.permission:conversations.view', 'admin.no-store'])->prefix('chat-monitoring')->name('chat-monitoring.')->group(function (): void {
            Route::get('/', [ChatMonitoringController::class, 'index'])->middleware('throttle:60,1,admin-chatmon-pages')->name('index');
            Route::get('/{conversation}', [ChatMonitoringController::class, 'show'])->whereNumber('conversation')->middleware('throttle:60,1,admin-chatmon-pages')->name('show');
            Route::get('/{conversation}/messages', [ChatMonitoringController::class, 'messages'])->whereNumber('conversation')->middleware(['admin.permission:conversations.evidence.view', 'admin.mfa.recent', 'throttle:120,1,admin-chatmon-messages'])->name('messages');
            Route::get('/{conversation}/messages/search', [ChatMonitoringController::class, 'search'])->whereNumber('conversation')->middleware(['admin.permission:conversations.evidence.view', 'admin.mfa.recent', 'throttle:30,1,admin-chatmon-search'])->name('search');
        });
        Route::middleware('admin.permission:gifts.view')->prefix('gift-catalog')->name('gift-catalog.')->group(function (): void {
            Route::get('/', [GiftCatalogController::class, 'index'])->name('index');
            Route::middleware(['admin.permission:gifts.settings.manage', 'admin.mfa.recent', 'throttle:30,1,admin-gift-catalog'])->group(function (): void {
                Route::post('/', [GiftCatalogController::class, 'store'])->name('store');
                Route::patch('/order', [GiftCatalogController::class, 'reorder'])->name('reorder');
                Route::patch('/{gift}', [GiftCatalogController::class, 'update'])->whereNumber('gift')->name('update');
                Route::delete('/{gift}', [GiftCatalogController::class, 'destroy'])->whereNumber('gift')->name('destroy');
            });
        });
        Route::middleware('admin.permission:gifts.view')->prefix('gifts')->name('gifts.')->group(function (): void {
            Route::get('/', [GiftController::class, 'index'])->name('index');
            Route::post('/export', [GiftController::class, 'export'])->middleware(['admin.permission:exports.create', 'throttle:10,1', 'admin.mfa.recent'])->name('export');
            Route::patch('/settings', [GiftController::class, 'updateSettings'])->middleware(['admin.permission:gifts.settings.manage', 'throttle:10,1,admin-gift-settings', 'admin.mfa.recent'])->name('settings');
        });
        Route::middleware('admin.permission:accounts_analytics.view')->prefix('accounts-analytics')->name('accounts-analytics.')->group(function (): void {
            Route::get('/', [AccountsAnalyticsController::class, 'index'])->name('index');
            Route::get('/sync-status', [AccountsAnalyticsController::class, 'syncStatus'])->middleware('throttle:120,1')->name('sync-status');
            Route::post('/providers/{provider}/sync', [AccountsAnalyticsController::class, 'sync'])->where('provider', '[a-z0-9_]{2,20}')->middleware(['admin.permission:accounts_analytics.sync', 'throttle:10,1'])->name('sync');
            Route::put('/providers/{provider}/settings', [AccountsAnalyticsController::class, 'updateSettings'])->where('provider', '[a-z0-9_]{2,20}')->middleware(['admin.permission:accounts_analytics.manage', 'throttle:20,1', 'admin.mfa.recent'])->name('settings');
            Route::patch('/alerts/{alert}/acknowledge', [AccountsAnalyticsController::class, 'acknowledgeAlert'])->whereNumber('alert')->middleware('admin.permission:accounts_analytics.sync')->name('alerts.acknowledge');
            Route::post('/export', [AccountsAnalyticsController::class, 'export'])->middleware(['admin.permission:exports.create', 'throttle:10,1', 'admin.mfa.recent'])->name('export');
            // Live Razorpay transaction table (cached, rate limited).
            Route::get('/razorpay/transactions', AccountsAnalyticsRazorpayTransactionsController::class)->middleware('throttle:30,1')->name('razorpay.transactions');
        });
        Route::middleware('admin.permission:admins.manage')->group(function (): void {
            Route::get('/administrators', [AdminManagementController::class, 'index'])->name('administrators.index');
            Route::patch('/administrators/{admin}/role', [AdminManagementController::class, 'assignRole'])->whereNumber('admin')->middleware('admin.mfa.recent')->name('administrators.role');
            Route::post('/administrators/{admin}/mfa-reset', [AdminMfaController::class, 'reset'])->whereNumber('admin')->middleware(['admin.permission:admins.mfa.reset', 'admin.mfa.recent'])->name('administrators.mfa-reset');
            Route::patch('/administrators/roles/{role}/permissions', [AdminManagementController::class, 'updateRolePermissions'])->whereNumber('role')->middleware('admin.mfa.recent')->name('administrators.roles.permissions');
        });
        Route::get('/audit-logs', [AdminAuditController::class, 'index'])->middleware('admin.permission:audit_logs.view')->name('audit.index');
    });
});
