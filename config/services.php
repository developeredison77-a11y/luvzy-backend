<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'twilio' => [
        'account_sid' => env('TWILIO_ACCOUNT_SID'),
        'auth_token' => env('TWILIO_AUTH_TOKEN'),
        'from' => env('TWILIO_FROM'),
    ],

    'razorpay' => [
        'key_id' => env('RAZORPAY_KEY_ID'),
        'key_secret' => env('RAZORPAY_KEY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
        'business_name' => env('RAZORPAY_BUSINESS_NAME', 'Luvzy'),
        'base_url' => env('RAZORPAY_BASE_URL', 'https://api.razorpay.com/v1'),
        'timeout' => (int) env('RAZORPAY_TIMEOUT', 15),
        // Fails closed: new purchases need RAZORPAY_ENABLED=true plus valid keys and a matching mode.
        'enabled' => (bool) env('RAZORPAY_ENABLED', false),
        'mode' => strtolower((string) env('RAZORPAY_MODE', 'test')),
        'currency' => strtoupper((string) env('RAZORPAY_CURRENCY', 'INR')),
        'platforms' => [
            'website' => (bool) env('RAZORPAY_WEBSITE_ENABLED', true),
            'android' => (bool) env('RAZORPAY_ANDROID_ENABLED', false),
            'ios' => (bool) env('RAZORPAY_IOS_ENABLED', false),
        ],
        'order_expiry_minutes' => (int) env('RAZORPAY_ORDER_EXPIRY_MINUTES', 1440),
        // The daily provider sweep (payments:sweep-razorpay-refunds-disputes) looks this many days back for Dashboard refunds and disputes.
        'refund_sweep_days' => (int) env('RAZORPAY_REFUND_SWEEP_DAYS', 180),
        // Test keys are refused in production unless this is set (for a deliberate production smoke test only).
        'allow_test_in_production' => (bool) env('RAZORPAY_ALLOW_TEST_IN_PRODUCTION', false),
        // Webhook bodies larger than this are refused with 413 before any signature or JSON work.
        'webhook_max_bytes' => (int) env('RAZORPAY_WEBHOOK_MAX_BYTES', 262144),
        // Monitoring thresholds per user (alerts only, nothing is blocked).
        'alerts' => [
            'failed_orders_24h' => (int) env('RAZORPAY_ALERT_FAILED_24H', 5),
            'orders_1h' => (int) env('RAZORPAY_ALERT_ORDERS_1H', 10),
            'amount_24h_minor' => (int) env('RAZORPAY_ALERT_AMOUNT_24H_MINOR', 1000000),
            'signature_failures_1h' => (int) env('RAZORPAY_ALERT_SIGNATURE_FAILURES_1H', 3),
        ],
    ],

    'google_play' => [
        'alternative_billing_enrolled' => (bool) env('GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED', false),
        'package_name' => env('GOOGLE_PLAY_PACKAGE_NAME'),
        'service_account_json' => env('GOOGLE_PLAY_SERVICE_ACCOUNT_JSON'),
    ],

    'coin_purchases' => [
        'dummy_enabled' => (bool) env('COIN_PURCHASES_DUMMY_ENABLED', in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),
    ],

    'admin' => [
        'email' => env('ADMIN_MAIL'),
        'password' => env('ADMIN_PASSWORD'),
    ],

];
