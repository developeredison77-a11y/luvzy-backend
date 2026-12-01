<?php

// Member wallet, coin packages and Razorpay coin purchases. Loaded from routes/api.php.

use App\Http\Controllers\Api\RazorpayWebhookController;
use App\Http\Controllers\Api\WalletController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::middleware(['auth:sanctum', 'member.active', 'member.verified', 'member.page-updates', 'throttle:api'])->prefix('wallet')->name('api.wallet.')->group(function (): void {
        Route::get('/', [WalletController::class, 'show'])->name('show');
        Route::get('/packages', [WalletController::class, 'packages'])->name('packages');
        Route::get('/transactions', [WalletController::class, 'transactions'])->name('transactions');
        Route::get('/orders', [WalletController::class, 'orders'])->name('orders.index');
        Route::post('/orders', [WalletController::class, 'createOrder'])->middleware('throttle:wallet-order')->name('orders.store');
        Route::post('/demo-purchases', [WalletController::class, 'createDemoPurchase'])->middleware('throttle:wallet-order')->name('demo-purchases.store');
        Route::get('/orders/{order}', [WalletController::class, 'showOrder'])->whereNumber('order')->name('orders.show');
        Route::post('/orders/{order}/verify', [WalletController::class, 'verifyOrder'])->whereNumber('order')->middleware('throttle:wallet-verify')->name('orders.verify');
        Route::post('/orders/{order}/failure', [WalletController::class, 'recordFailure'])->whereNumber('order')->middleware('throttle:wallet-failure')->name('orders.failure');
    });

    // Server-to-server: no session or CSRF (the api group is not session-stateful without a browser Origin), signature-verified.
    Route::post('/payments/razorpay/webhook', RazorpayWebhookController::class)
        ->middleware('throttle:600,1,razorpay-webhook')
        ->name('api.payments.razorpay.webhook');
});
