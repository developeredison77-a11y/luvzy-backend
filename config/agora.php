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

    // A host is set offline after her calls rang out unanswered from this many different members in a row (each caller counts once per streak; declines and cancels are neutral). 0 turns it off.
    'host_auto_offline_after_missed' => (int) env('CALL_HOST_AUTO_OFFLINE_AFTER_MISSED', 3),

    // Cadence clients should use for POST /api/v1/calls/{call}/heartbeat.
    'heartbeat_interval' => (int) env('CALL_HEARTBEAT_INTERVAL_SECONDS', 15),

    // Paid calls fund the next minute this many seconds before it starts, so the RTC token horizon extends before
    // Agora's token-will-expire renewal (30 s before expiry). Always clamped to 35..55 and cannot be disabled; empty or
    // non-numeric means 40. Minutes that never started are refunded when the call ends.
    'billing_lookahead' => is_numeric($lookahead = env('CALL_BILLING_LOOKAHEAD_SECONDS')) ? (int) $lookahead : 40,

    // Short paid call refund: a billable call that ends within this many seconds of being answered (inclusive) gets its
    // first minute refunded to the caller and the host's earning for it reversed. Clamped to 0..30; 0 disables; empty or
    // non-numeric means 10. Gifts are never refunded.
    'call_grace_seconds' => max(0, min(30, is_numeric($grace = env('CALL_GRACE_SECONDS')) ? (int) $grace : 10)),

    // At most this many short call refunds per caller per Asia/Kolkata day (counted by posting time); 0 disables.
    'call_grace_daily_limit' => max(0, is_numeric($graceLimit = env('CALL_GRACE_DAILY_LIMIT')) ? (int) $graceLimit : 3),

    // A participant silent for this many seconds ends an ongoing call with "connection_lost".
    'heartbeat_stale' => (int) env('CALL_HEARTBEAT_STALE_SECONDS', 60),

    // Callee reachability (App\Services\Calls\CalleeReachability): a host can be called while she is switched
    // online on an active, verified account. The windows below no longer gate that rule: the fresh window only sets how
    // recent a web-session row must be for CalleeReachability::hasLiveSession (logout), the push window is unused.
    'callee_fresh_window_minutes' => max(1, (int) env('CALL_CALLEE_FRESH_WINDOW_MINUTES', 15)),

    // Backgrounded window: with a push device registered on a live token, activity (an API call or a device
    // registration) within this many hours keeps her callable, because FCM can wake her app.
    'callee_push_window_hours' => max(1, (int) env('CALL_CALLEE_PUSH_WINDOW_HOURS', 24)),

    // Ring-capable phone rule (CalleeReachability): a girl counts as reachable only while she has a push device that can
    // ring (Android, live token, notifications not denied, incoming-call channel not blocked, seen within the fresh days).
    // Off by default (owner decision 2026-12-21: the stored online value is enough). Never turn it on without asking the owner.
    'require_ring_device' => filter_var(env('CALLS_REQUIRE_RING_DEVICE', false), FILTER_VALIDATE_BOOLEAN),
    'ring_device_fresh_days' => max(1, (int) env('CALLS_RING_DEVICE_FRESH_DAYS', 30)),
];
