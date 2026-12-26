<?php

declare(strict_types=1);

$webOrigin = collect(explode(',', (string) env('LUVZY_WEB_ORIGINS', '')))
    ->map(static fn (string $origin): string => trim($origin))
    ->first(static fn (string $origin): bool => $origin !== '' && $origin !== '*');

return [
    /*
    | Base of the shareable sign-up link: "{base}/register?ref={code}".
    | REFERRAL_SHARE_BASE_URL, else the first LUVZY_WEB_ORIGINS entry, else APP_URL.
    */
    'share_base_url' => rtrim((string) (env('REFERRAL_SHARE_BASE_URL') ?: $webOrigin ?: env('APP_URL', 'http://localhost')), '/'),

    /*
    | Key for the HMAC of risk-signal values (never stored raw). Falls back to a key derived from APP_KEY.
    | Changing it makes older signals stop matching new ones.
    */
    'signal_key' => env('REFERRAL_SIGNAL_KEY') ?: hash_hmac('sha256', 'referral-risk-signals', (string) env('APP_KEY', '')),

    // True only when REFERRAL_SIGNAL_KEY is set; production deployments must set it (security:check-deployment).
    'signal_key_explicit' => (string) env('REFERRAL_SIGNAL_KEY') !== '',

    'qr_error_correction' => 'M',

    /** How many of the referrer's latest eligible purchases get their payment signals collected at attribution. */
    'payment_signal_backfill' => 5,

    /*
    | Owner rule: once a referrer already has this many Play-qualified friends (friends whose Razorpay payments alone did
    | not reach the threshold), every further Play-qualified referral reward waits for admin review. The friend's purchase
    | is never blocked or delayed. Voided and reversed rewards still count. 0 holds every Play-qualified reward.
    */
    'play_qualified_review_after' => 3,
];
