<?php

// Agora Notifications webhook (server-to-server). Loaded from routes/api.php; member call routes are in routes/api/member.php.

use App\Http\Controllers\Api\AgoraNotificationController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    // Agora Notifications (NCS) webhook: no member auth, authenticated by its HMAC signature (404 while no secret is configured).
    // No route-level throttle on purpose: it could block genuine Agora deliveries. The controller rate-limits only
    // failed signature checks, per IP. API routes carry no CSRF middleware.
    Route::post('/agora/notifications', AgoraNotificationController::class)->name('api.agora.notifications');
});
