<?php

// APITxT OTP delivery webhook (server-to-server). Loaded from routes/api.php.

use App\Http\Controllers\Api\ApiTxtDeliveryWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    // No member auth: the secret token in the path (services.apitxt.webhook_token, 32+ characters) is the credential.
    // A wrong or unset token answers 404; failed attempts are rate-limited per IP inside the controller.
    Route::post('/sms/apitxt/delivery-reports/{token}', ApiTxtDeliveryWebhookController::class)
        ->where('token', '[A-Za-z0-9_-]{32,128}')
        ->middleware('throttle:600,1,apitxt-webhook')
        ->name('api.sms.apitxt.delivery-reports');
});
