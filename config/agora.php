<?php

return [
    /*
    | Agora RTC credentials. The certificate is server-only and must never be logged or returned to clients.
    | Calling reports itself disabled until both values are present and valid.
    */
    'app_id' => env('AGORA_APP_ID'),
    'app_certificate' => env('AGORA_APP_CERTIFICATE'),

    /*
    | Agora RESTful API credentials (Console > RESTful API customer key/secret). Used only to ban a call's channel
    | once the call is over. Server-only: never logged or returned to clients. Banning is off until both are set.
    */
    'rest' => [
        'customer_id' => env('AGORA_CUSTOMER_ID'),
        'customer_secret' => env('AGORA_CUSTOMER_SECRET'),
        'base_url' => env('AGORA_REST_BASE_URL', 'https://api.agora.io'),
    ],

    // Explicit operational confirmation that paid-call media enforcement has been verified.
    'paid_enforcement_verified' => env('AGORA_PAID_ENFORCEMENT_VERIFIED', false),

    // Signing secret of the Agora Notifications (NCS) webhook. The webhook answers 404 until this is set.
    'ncs_secret' => env('AGORA_NCS_SECRET'),

    // RTC token lifetime in seconds; clients renew through POST /api/v1/calls/{call}/token.
    'token_ttl' => (int) env('AGORA_TOKEN_TTL_SECONDS', 3600),

    // Seconds an unanswered ringing call stays answerable before it becomes "missed".
    'ring_timeout' => (int) env('CALL_RING_TIMEOUT_SECONDS', 45),

    // Cadence clients should use for POST /api/v1/calls/{call}/heartbeat.
    'heartbeat_interval' => (int) env('CALL_HEARTBEAT_INTERVAL_SECONDS', 15),

    // Paid calls fund the next minute this many seconds before it starts, so the RTC token horizon extends before
    // Agora's token-will-expire renewal (30 s before expiry). Always clamped to 35..55 and cannot be disabled; empty or
    // non-numeric means 40. Minutes that never started are refunded when the call ends.
    'billing_lookahead' => is_numeric($lookahead = env('CALL_BILLING_LOOKAHEAD_SECONDS')) ? (int) $lookahead : 40,

    // A participant silent for this many seconds ends an ongoing call with "connection_lost".
    'heartbeat_stale' => (int) env('CALL_HEARTBEAT_STALE_SECONDS', 60),
];
