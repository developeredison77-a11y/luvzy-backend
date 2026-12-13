<?php

return [
    // Smallest gift in coins, sent directly or by accepting a request.
    'min_coins' => (int) env('CALL_GIFT_MIN_COINS', 50),

    // Coins the sender must keep after a gift.
    'reserve_coins' => (int) env('CALL_GIFT_RESERVE_COINS', 100),

    // Largest gift or gift request, in coins: one cap for every amount, packages included. An admin revision of
    // gifts.manual_max_coins overrides it at once.
    'manual_max_coins' => (int) env('CALL_GIFT_MANUAL_MAX_COINS', 1000),

    // Quick-pick amounts shown by the apps; a package above the maximum is hidden and refused.
    'packages' => [100, 300, 500],

    // Seconds a gift request stays answerable.
    'request_ttl_seconds' => (int) env('CALL_GIFT_REQUEST_TTL_SECONDS', 60),

    // Seconds a host waits after a declined or expired request before asking again.
    'request_cooldown_seconds' => (int) env('CALL_GIFT_REQUEST_COOLDOWN_SECONDS', 20),

    // Sanity cap for a requested amount.
    'request_max_coins' => 100000,

    // Defaults for the daily gift caps; an admin revision (gifts.daily_cap_* settings) overrides them at once.
    'daily_cap_per_sender_coins' => 2000,
    'daily_cap_per_pair_coins' => 1000,

    // The caps reset at local midnight in this zone.
    'daily_cap_timezone' => 'Asia/Kolkata',
];
