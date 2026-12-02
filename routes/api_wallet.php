<?php

// Razorpay payment webhook (server-to-server). Loaded from routes/api.php; member wallet routes are in routes/api/member.php.

use App\Http\Controllers\Api\RazorpayWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    // Server-to-server: no session or CSRF (the api group is not session-stateful without a browser Origin), signature-verified.
    Route::post('/payments/razorpay/webhook', RazorpayWebhookController::class)
        ->middleware('throttle:600,1,razorpay-webhook')
        ->name('api.payments.razorpay.webhook');
});
