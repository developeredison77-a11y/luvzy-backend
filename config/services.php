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

    // APITxT SMS OTP delivery. Off by default: the demo code (local) or Twilio is used. The auth key stays server-side only.
    'apitxt' => [
        'enabled' => (bool) env('APITXT_API_ENABLE', false),
        'auth_key' => env('APITXT_AUTH_KEY'),
        'base_url' => env('APITXT_BASE_URL', 'https://apitxt.com'),
        'otp_endpoint' => env('APITXT_OTP_ENDPOINT', '/api/sendOTP'),
        'channel' => env('APITXT_OTP_CHANNEL', 'sms'),
        'template_id' => env('APITXT_OTP_TEMPLATE_ID'),
        'country' => env('APITXT_OTP_COUNTRY', '91'),
        // Balance API (POST, authkey form field; the header form is rejected live) and the secret path token of the delivery webhook (32+ characters).
        'balance_endpoint' => env('APITXT_BALANCE_ENDPOINT', '/api/balance'),
        'webhook_token' => env('APITXT_WEBHOOK_TOKEN'),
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
        // A refund request stuck CREATING/UNKNOWN that Razorpay has no record of is failed (hold released) after this many hours.
        'refund_unconfirmed_fail_hours' => (int) env('RAZORPAY_REFUND_UNCONFIRMED_FAIL_HOURS', 24),
        // Test keys are refused in production unless this is set (for a deliberate production smoke test only).
        'allow_test_in_production' => (bool) env('RAZORPAY_ALLOW_TEST_IN_PRODUCTION', false),
        // Debug/sideloaded app builds only: lets the app channel buy coins in Razorpay TEST mode without the Android/iOS
        // gates or a Play external transaction token. Strict literal true only; honoured only with APP_ENV local/testing, a dev-host APP_URL, test mode and an rzp_test_ key.
        'sideload_test_checkout' => env('RAZORPAY_SIDELOAD_TEST_CHECKOUT', false) === true,
        // Webhook bodies larger than this are refused with 413 before any signature or JSON work.
        'webhook_max_bytes' => (int) env('RAZORPAY_WEBHOOK_MAX_BYTES', 262144),
        // Monitoring thresholds per user (alerts only, nothing is blocked).
        'alerts' => [
            'failed_orders_24h' => (int) env('RAZORPAY_ALERT_FAILED_24H', 5),
            'orders_1h' => (int) env('RAZORPAY_ALERT_ORDERS_1H', 10),
            'amount_24h_minor' => (int) env('RAZORPAY_ALERT_AMOUNT_24H_MINOR', 1000000),
            'signature_failures_1h' => (int) env('RAZORPAY_ALERT_SIGNATURE_FAILURES_1H', 3),
        ],
        // Fraud controls. Restriction rules pause NEW coin orders for a member for a cooldown (reversible by an admin, never touching
        // balances, spending or an existing order). Only the high-confidence rules are on by default. The other rules are alerts only.
        'fraud' => [
            'signature_failures' => [
                'enabled' => (bool) env('RAZORPAY_FRAUD_SIGNATURE_ENABLED', true),
                'threshold' => (int) env('RAZORPAY_FRAUD_SIGNATURE_THRESHOLD', 5),
                'cooldown_minutes' => (int) env('RAZORPAY_FRAUD_SIGNATURE_COOLDOWN_MINUTES', 60),
            ],
            'failed_payments' => [
                'enabled' => (bool) env('RAZORPAY_FRAUD_FAILED_PAYMENTS_ENABLED', false),
                'threshold' => (int) env('RAZORPAY_FRAUD_FAILED_PAYMENTS_THRESHOLD', 8),
                'cooldown_minutes' => (int) env('RAZORPAY_FRAUD_FAILED_PAYMENTS_COOLDOWN_MINUTES', 30),
            ],
            'order_burst' => [
                'enabled' => (bool) env('RAZORPAY_FRAUD_ORDER_BURST_ENABLED', true),
                'threshold' => (int) env('RAZORPAY_FRAUD_ORDER_BURST_THRESHOLD', 15),
                'cooldown_minutes' => (int) env('RAZORPAY_FRAUD_ORDER_BURST_COOLDOWN_MINUTES', 30),
            ],
            'recharge_frequency_24h' => [
                'enabled' => (bool) env('RAZORPAY_FRAUD_RECHARGE_ENABLED', true),
                'threshold' => (int) env('RAZORPAY_FRAUD_RECHARGE_THRESHOLD', 6),
            ],
            'spend_after_large_credit' => [
                'enabled' => (bool) env('RAZORPAY_FRAUD_SPEND_ENABLED', true),
                'large_credit_coins' => (int) env('RAZORPAY_FRAUD_SPEND_LARGE_CREDIT_COINS', 5000),
                'window_minutes' => (int) env('RAZORPAY_FRAUD_SPEND_WINDOW_MINUTES', 15),
                'spend_percent' => (int) env('RAZORPAY_FRAUD_SPEND_PERCENT', 80),
            ],
            'refunds_disputes_90d' => [
                'enabled' => (bool) env('RAZORPAY_FRAUD_REFUNDS_ENABLED', true),
                'threshold' => (int) env('RAZORPAY_FRAUD_REFUNDS_THRESHOLD', 3),
            ],
            'admin_adjustment_volume' => [
                'enabled' => (bool) env('RAZORPAY_FRAUD_ADMIN_VOLUME_ENABLED', true),
                'threshold' => (int) env('RAZORPAY_FRAUD_ADMIN_VOLUME_THRESHOLD', 10),
            ],
            'admin_adjustment_large' => [
                'enabled' => (bool) env('RAZORPAY_FRAUD_ADMIN_LARGE_ENABLED', true),
                'threshold_units' => (int) env('RAZORPAY_FRAUD_ADMIN_LARGE_UNITS', 10000),
            ],
        ],
    ],

    'google_play' => [
        'alternative_billing_enrolled' => (bool) env('GOOGLE_PLAY_ALTERNATIVE_BILLING_ENROLLED', false),
        'package_name' => env('GOOGLE_PLAY_PACKAGE_NAME'),
        'service_account_json' => env('GOOGLE_PLAY_SERVICE_ACCOUNT_JSON'),
        // Play Billing (in-app coin packs). Off until the service account and Play Console products exist.
        'billing_enabled' => (bool) env('GOOGLE_PLAY_BILLING_ENABLED', false),
        'base_url' => env('GOOGLE_PLAY_API_BASE_URL', 'https://androidpublisher.googleapis.com/androidpublisher/v3'),
        'timeout' => (int) env('GOOGLE_PLAY_TIMEOUT', 15),
        // Accept Play license-tester purchases (stored with mode=test, never reported to Google). Local, staging and testing only:
        // the production server refuses every test purchase whatever this says (GooglePlayPurchaseService).
        'accept_test_purchases' => (bool) env('GOOGLE_PLAY_ACCEPT_TEST_PURCHASES', true),
        'voided_lookback_days' => (int) env('GOOGLE_PLAY_VOIDED_LOOKBACK_DAYS', 30),
        'report_max_attempts' => (int) env('GOOGLE_PLAY_REPORT_MAX_ATTEMPTS', 20),
        // Indian state (Google's administrativeArea list) sent when reporting; LUVZY collects no state, null blocks reporting.
        'external_tx_admin_area_fallback' => env('GOOGLE_PLAY_EXTERNAL_TX_ADMIN_AREA_FALLBACK'),
    ],

    // FCM HTTP v1 pushes (incoming-call ring). Off by default; credentials is a service-account JSON file path, never inlined.
    'fcm' => [
        'enabled' => (bool) env('FCM_ENABLED', false),
        'project_id' => env('FIREBASE_PROJECT_ID'),
        'credentials' => env('FIREBASE_CREDENTIALS'),
        // Base of the signed Decline URL sent to phones; falls back to APP_URL when unset.
        'public_base_url' => env('FCM_PUBLIC_BASE_URL'),
    ],

    'coin_purchases' => [
        'dummy_enabled' => (bool) env('COIN_PURCHASES_DUMMY_ENABLED', in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),
    ],

    'admin' => [
        'email' => env('ADMIN_MAIL'),
        'password' => env('ADMIN_PASSWORD'),
    ],

];
