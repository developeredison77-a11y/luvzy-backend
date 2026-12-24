<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Host payment alerts (alerts only: nothing is ever blocked)
    |--------------------------------------------------------------------------
    | Read hourly by `payments:detect-anomalies`. Each rule raises ONE PaymentAlert per host per window (a repeat inside the
    | window refreshes the open alert). The alert's user is the host. Gifts are not capped by design (owner decision); these
    | are review signals for the withdrawal reviewer. The rules cover gifts, call minutes and chat packs (earnings credits paired
    | with the paying member). All counts are COINS paid by the member unless stated. Defaults are conservative.
    |
    |  pair_coins_24h              one payer sent one host at least `threshold` coins in 24 hours (alert count = coins).
    |  host_single_payer_share_7d  in 7 days the host received at least `min_total_coins` coins in gifts and one payer sent
    |                              at least `share_percent` percent of them, or the two largest payers together at least
    |                              `top_two_share_percent` percent (alert count = the percent).
    |  new_payer_to_host           a payer account younger than `account_age_days` sent a host he had never gifted before at
    |                              least `threshold` coins in 24 hours (alert count = coins).
    |  host_earnings_spike         the host's earnings (gifts, calls, chat packs) in the last 24 hours are at least `min_paise` AND at least
    |                              `multiplier` times her daily average of the 7 days before (alert count = rupees).
    |  host_short_paid_calls_24h   a host answered at least `threshold` billable calls of at most `max_seconds` in 24 hours (alert
    |                              count = calls). Such calls are refunded to the caller; many of them are a review signal.
    */
    'host_gift_alerts' => [
        'pair_coins_24h' => [
            'enabled' => (bool) env('FRAUD_PAIR_COINS_ENABLED', true),
            // 2026-12-22: 5000 -> 10000. 5000 coins is about 83 min of Standard video, an ordinary heavy day with one favourite host.
            // Seed/config-derived, not validated on production traffic: docs/ai/latest-audit/alert-thresholds-2026-12-22.md.
            'threshold' => (int) env('FRAUD_PAIR_COINS_THRESHOLD', 10000),
            'window_minutes' => 1440,
        ],
        'host_single_payer_share_7d' => [
            'enabled' => (bool) env('FRAUD_SINGLE_PAYER_ENABLED', true),
            // 2026-12-22: 3000 -> 5000. At launch most hosts have one or two fans, so a 3000-coin week is mostly noise.
            'min_total_coins' => (int) env('FRAUD_SINGLE_PAYER_MIN_TOTAL_COINS', 5000),
            'share_percent' => (int) env('FRAUD_SINGLE_PAYER_SHARE_PERCENT', 80),
            'top_two_share_percent' => (int) env('FRAUD_TOP_TWO_PAYERS_SHARE_PERCENT', 95),
            'window_minutes' => 10080,
        ],
        'new_payer_to_host' => [
            'enabled' => (bool) env('FRAUD_NEW_PAYER_ENABLED', true),
            'threshold' => (int) env('FRAUD_NEW_PAYER_THRESHOLD', 1500),
            'account_age_days' => (int) env('FRAUD_NEW_PAYER_ACCOUNT_AGE_DAYS', 7),
            'window_minutes' => 1440,
        ],
        'host_earnings_spike' => [
            'enabled' => (bool) env('FRAUD_EARNINGS_SPIKE_ENABLED', true),
            'min_paise' => (int) env('FRAUD_EARNINGS_SPIKE_MIN_PAISE', 500000),
            'multiplier' => (int) env('FRAUD_EARNINGS_SPIKE_MULTIPLIER', 5),
            'window_minutes' => 1440,
        ],
        'host_short_paid_calls_24h' => [
            'enabled' => (bool) env('FRAUD_SHORT_PAID_CALLS_ENABLED', true),
            'threshold' => (int) env('FRAUD_SHORT_PAID_CALLS_THRESHOLD', 10),
            // Defaults to the call grace window (CALL_GRACE_SECONDS, see config/agora.php): a paid call that short is refunded to the caller.
            'max_seconds' => (int) env('FRAUD_SHORT_PAID_CALLS_MAX_SECONDS', is_numeric($grace = env('CALL_GRACE_SECONDS')) ? max(0, min(30, (int) $grace)) : 10),
            'window_minutes' => 1440,
        ],
    ],
];
