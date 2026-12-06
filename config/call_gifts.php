<?php

return [
    // Smallest gift in coins, sent directly or by accepting a request.
    'min_coins' => (int) env('CALL_GIFT_MIN_COINS', 50),

    // Coins the sender must keep after a gift.
    'reserve_coins' => (int) env('CALL_GIFT_RESERVE_COINS', 100),

    // Quick-pick amounts shown by the apps.
    'packages' => [100, 300, 500],

    // Seconds a gift request stays answerable.
    'request_ttl_seconds' => (int) env('CALL_GIFT_REQUEST_TTL_SECONDS', 60),

    // Seconds a host waits after a declined or expired request before asking again.
    'request_cooldown_seconds' => (int) env('CALL_GIFT_REQUEST_COOLDOWN_SECONDS', 20),

    // Sanity cap for a requested amount.
    'request_max_coins' => 100000,
];
