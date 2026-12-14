<?php

return [
    // Coins the sender must keep after a gift. Gift prices live in the `gifts` catalog (admin "Gift management").
    'reserve_coins' => (int) env('CALL_GIFT_RESERVE_COINS', 100),

    // Seconds a gift request stays answerable.
    'request_ttl_seconds' => (int) env('CALL_GIFT_REQUEST_TTL_SECONDS', 60),

    // Seconds a host waits after a declined or expired request before asking again.
    'request_cooldown_seconds' => (int) env('CALL_GIFT_REQUEST_COOLDOWN_SECONDS', 20),

    // Defaults for the daily gift caps; an admin revision (gifts.daily_cap_* settings) overrides them at once.
    'daily_cap_per_sender_coins' => 2000,
    'daily_cap_per_pair_coins' => 1000,

    // The caps reset at local midnight in this zone.
    'daily_cap_timezone' => 'Asia/Kolkata',
];
