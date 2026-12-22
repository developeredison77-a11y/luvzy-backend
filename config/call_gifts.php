<?php

return [
    // Coins the sender must keep after a gift. Gift prices live in the `gifts` catalog (admin "Gift management").
    'reserve_coins' => (int) env('CALL_GIFT_RESERVE_COINS', 100),

    // Seconds a gift request stays answerable.
    'request_ttl_seconds' => (int) env('CALL_GIFT_REQUEST_TTL_SECONDS', 60),

    // Seconds a host waits after a declined or expired request before asking again.
    'request_cooldown_seconds' => (int) env('CALL_GIFT_REQUEST_COOLDOWN_SECONDS', 20),

    // Most gifts one call may carry (admin revision of gifts.per_call_max_count overrides it at once).
    'per_call_max_gifts' => 50,
];
