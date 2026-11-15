<?php

use App\Http\Controllers\Admin\AdminAuditController;
use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AdminManagementController;
use App\Http\Controllers\Admin\AdminPasswordResetController;
use App\Http\Controllers\Admin\CityController;
use App\Http\Controllers\Admin\CoinPackageController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\NotificationCampaignController;
use App\Http\Controllers\Admin\NotificationTemplateController;
use App\Http\Controllers\Admin\StoryController;
use App\Http\Controllers\Admin\StoryReportController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\UserReportController;
use App\Http\Controllers\Admin\WalletController;
use App\Http\Controllers\Admin\WithdrawalController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

Route::prefix('admin')->name('admin.')->group(function (): void {
    Route::get('/login', [AdminAuthController::class, 'create'])->name('login');
    Route::post('/login', [AdminAuthController::class, 'store'])->middleware('throttle:admin-login')->name('login.store');
    Route::get('/password/forgot', [AdminPasswordResetController::class, 'requestLink'])->name('password.request');
    Route::post('/password/email', [AdminPasswordResetController::class, 'sendLink'])->middleware('throttle:admin-login')->name('password.email');
    Route::get('/password/reset/{token}', [AdminPasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/password/reset', [AdminPasswordResetController::class, 'reset'])->middleware('throttle:admin-login')->name('password.update');
    Route::middleware('auth:admin')->group(function (): void {
        Route::post('/logout', [AdminAuthController::class, 'destroy'])->name('logout');
        Route::get('/', fn () => redirect()->route('admin.dashboard'))->name('home');
        Route::get('/dashboard', DashboardController::class)->middleware('admin.permission:dashboard.view')->name('dashboard');
        Route::middleware('admin.permission:notifications.templates.manage')->group(function (): void {
            Route::get('/notification-templates', [NotificationTemplateController::class, 'index'])->name('notification-templates.index');
            Route::post('/notification-templates', [NotificationTemplateController::class, 'store'])->name('notification-templates.store');
            Route::patch('/notification-templates/{template}', [NotificationTemplateController::class, 'update'])->whereNumber('template')->name('notification-templates.update');
            Route::get('/notification-campaigns/recipients', [NotificationCampaignController::class, 'recipients'])->name('notification-campaigns.recipients');
            Route::get('/notification-campaigns/recipient-count', [NotificationCampaignController::class, 'count'])->name('notification-campaigns.count');
            Route::post('/notification-campaigns', [NotificationCampaignController::class, 'store'])->name('notification-campaigns.store');
            Route::patch('/notification-campaigns/{campaign}/cancel', [NotificationCampaignController::class, 'cancel'])->whereNumber('campaign')->name('notification-campaigns.cancel');
        });
        Route::middleware('admin.permission:users.view')->group(function (): void {
            Route::get('/users', [UserController::class, 'index'])->name('users.index');
            Route::post('/users/export', [UserController::class, 'export'])->middleware('admin.permission:exports.create')->name('users.export');
            Route::get('/users/{user}', [UserController::class, 'show'])->whereNumber('user')->name('users.show');
            Route::get('/users/{user}/profile-image', [UserController::class, 'profileImage'])
                ->whereNumber('user')
                ->middleware('admin.permission:users.profile.view')
                ->name('users.profile-image');
        });
        Route::middleware('admin.permission:cities.manage')->group(function (): void {
            Route::get('/cities', [CityController::class, 'index'])->name('cities.index');
            Route::post('/cities', [CityController::class, 'store'])->name('cities.store');
            Route::patch('/cities/order', [CityController::class, 'reorder'])->name('cities.reorder');
            Route::patch('/cities/{city}', [CityController::class, 'update'])->whereNumber('city')->name('cities.update');
            Route::delete('/cities/{city}', [CityController::class, 'destroy'])->whereNumber('city')->name('cities.destroy');
        });
        Route::middleware(['admin.permission:users.view', 'admin.permission:users.update', 'admin.permission:users.profile.view'])->group(function (): void {
            Route::get('/users/{user}/edit', [UserController::class, 'edit'])->whereNumber('user')->name('users.edit');
            Route::patch('/users/{user}', [UserController::class, 'update'])->whereNumber('user')->name('users.update');
        });
        Route::middleware('admin.permission:stories.moderate')->group(function (): void {
            Route::get('/stories', [StoryController::class, 'index'])->name('stories.index');
            Route::get('/stories/{story}', [StoryController::class, 'show'])->whereNumber('story')->name('stories.show');
            Route::patch('/stories/{story}/status', [StoryController::class, 'updateStatus'])->whereNumber('story')->name('stories.status');
        });
        Route::middleware('admin.permission:reports.review')->group(function (): void {
            Route::get('/story-reports', [StoryReportController::class, 'index'])->name('story-reports.index');
            Route::get('/story-reports/{report}', [StoryReportController::class, 'show'])->whereNumber('report')->name('story-reports.show');
            Route::patch('/story-reports/{report}/status', [StoryReportController::class, 'updateStatus'])->whereNumber('report')->name('story-reports.status');
        });
        Route::patch('/users/{user}/status', [UserController::class, 'updateStatus'])->whereNumber('user')->middleware('admin.permission:users.suspend')->name('users.status');
        Route::patch('/users/{user}/presence', [UserController::class, 'updatePresence'])->whereNumber('user')->middleware('admin.permission:users.update')->name('users.presence');
        Route::middleware('admin.permission:reports.review')->group(function (): void {
            Route::get('/reports', [UserReportController::class, 'index'])->name('reports.index');
            Route::get('/reports/{report}', [UserReportController::class, 'show'])->whereNumber('report')->name('reports.show');
            Route::patch('/reports/{report}/status', [UserReportController::class, 'updateStatus'])->whereNumber('report')->name('reports.status');
        });
        Route::middleware('admin.permission:coin_packages.manage')->group(function (): void {
            Route::get('/coin-packages', [CoinPackageController::class, 'index'])->name('coin-packages.index');
            Route::get('/coin-packages/{package}', [CoinPackageController::class, 'show'])->whereNumber('package')->name('coin-packages.show');
            Route::post('/coin-packages', [CoinPackageController::class, 'store'])->name('coin-packages.store');
            Route::patch('/coin-packages/order', [CoinPackageController::class, 'reorder'])->name('coin-packages.reorder');
            Route::patch('/coin-packages/{package}', [CoinPackageController::class, 'update'])->whereNumber('package')->name('coin-packages.update');
        });
        Route::middleware('admin.permission:wallets.view')->group(function (): void {
            Route::get('/wallets', [WalletController::class, 'index'])->name('wallets.index');
            Route::get('/wallets/{wallet}', [WalletController::class, 'show'])->whereNumber('wallet')->name('wallets.show');
            Route::patch('/wallets/{wallet}/adjustments', [WalletController::class, 'adjust'])->whereNumber('wallet')->middleware('admin.permission:wallets.adjust')->name('wallets.adjust');
        });
        Route::middleware('admin.permission:withdrawals.review')->group(function (): void {
            Route::get('/withdrawals', [WithdrawalController::class, 'index'])->name('withdrawals.index');
            Route::get('/withdrawals/{withdrawal}', [WithdrawalController::class, 'show'])->whereNumber('withdrawal')->name('withdrawals.show');
            Route::get('/withdrawals/{withdrawal}/payout-details', [WithdrawalController::class, 'payoutDetails'])->whereNumber('withdrawal')->middleware('admin.permission:withdrawals.approve')->name('withdrawals.payout-details');
            Route::patch('/withdrawals/{withdrawal}/status', [WithdrawalController::class, 'updateStatus'])->whereNumber('withdrawal')->name('withdrawals.status');
        });
        Route::middleware('admin.permission:admins.manage')->group(function (): void {
            Route::get('/administrators', [AdminManagementController::class, 'index'])->name('administrators.index');
            Route::patch('/administrators/{admin}/role', [AdminManagementController::class, 'assignRole'])->whereNumber('admin')->name('administrators.role');
            Route::patch('/administrators/roles/{role}/permissions', [AdminManagementController::class, 'updateRolePermissions'])->whereNumber('role')->name('administrators.roles.permissions');
        });
        Route::get('/audit-logs', [AdminAuditController::class, 'index'])->middleware('admin.permission:audit_logs.view')->name('audit.index');
    });
});
