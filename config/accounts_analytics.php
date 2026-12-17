<?php

declare(strict_types=1);

use App\Services\Admin\AccountsAnalytics\Agora\AgoraAnalyticsProvider;
use App\Services\Admin\AccountsAnalytics\ApiTxt\ApiTxtAnalyticsProvider;
use App\Services\Admin\AccountsAnalytics\Razorpay\RazorpayAnalyticsProvider;

return [
    // Day buckets for filters and finance data (India has no daylight saving).
    'timezone' => 'Asia/Kolkata',

    // Provider key => class, in tab order. The registry skips a class that does not exist yet.
    'providers' => [
        'agora' => AgoraAnalyticsProvider::class,
        'razorpay' => RazorpayAnalyticsProvider::class,
        'apitxt' => ApiTxtAnalyticsProvider::class,
    ],

    // Seconds a rendered tab stays cached (the key carries each provider's version, which every sync bumps).
    'cache_ttl' => 600,

    // A queued or running sync older than this is marked failed (stale) so a new one can start.
    'stale_minutes' => 10,
    // Time budget of one sync run. The job timeout is 75 s and retry_after is 90 s, so the budget plus one worst-case
    // provider call (http_timeout) plus bookkeeping stays well under 75 s.
    'sync_time_budget_seconds' => 45,

    // Timeouts (seconds) of every analytics HTTP client (Agora, Razorpay, APITxT). Separate from the payment client config.
    'http_timeout' => 10,
    'http_connect_timeout' => 5,

    'razorpay' => [
        'max_api_calls_per_run' => 60,
        'transactions_cap' => 1000,
        'transactions_cache_seconds' => 300,
        'transactions_max_days' => 31,
        // Live Razorpay fetches (cache misses) allowed per minute across all admins.
        'transactions_live_per_minute' => 20,
    ],

    'export_row_cap' => 10000,
];
