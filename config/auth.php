<?php

use App\Models\AdminUser;
use App\Models\User;

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option defines the default authentication "guard" and password
    | reset "broker" for your application. You may change these values
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | which utilizes session storage plus the Eloquent user provider.
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | Supported: "session"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
        'admin' => [
            'driver' => 'session',
            'provider' => 'admin_users',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | If you have multiple user tables or models you may configure multiple
    | providers to represent the model / table. These providers may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', User::class),
        ],
        'admin_users' => [
            'driver' => 'eloquent',
            'model' => AdminUser::class,
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | These configuration options specify the behavior of Laravel's password
    | reset functionality, including the table utilized for token storage
    | and the user provider that is invoked to actually retrieve users.
    |
    | The expiry time is the number of minutes that each reset token will be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    | The throttle setting is the number of seconds a user must wait before
    | generating more password reset tokens. This prevents the user from
    | quickly generating a very large amount of password reset tokens.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],
        'admin_users' => [
            'provider' => 'admin_users',
            'table' => 'admin_password_reset_tokens',
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the number of seconds before a password confirmation
    | window expires and users are asked to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

    /*
    | OTP: the demo code 123456 works only with this opt-in, APP_ENV local/testing and a dev APP_URL host.
    | Hourly send caps are counted per phone number and across the whole app (cost control).
    */

    'demo_otp_enabled' => (bool) env('LUVZY_DEMO_OTP', false),
    'otp_phone_hourly_limit' => (int) env('OTP_PHONE_HOURLY_LIMIT', 10),
    // App-wide cap on SMS codes per hour to numbers without an active account (cost control, warns at 80% and when hit);
    // 0 disables it. Numbers of active accounts are exempt, so it cannot be used to block existing members.
    'otp_global_hourly_limit' => (int) env('OTP_GLOBAL_HOURLY_LIMIT', 20000),
    // Hard caps are per (phone, requester IP): codes per 24 h, and verification attempts per 24 h (a lockout for that IP only).
    'otp_requester_daily_limit' => (int) env('OTP_REQUESTER_DAILY_LIMIT', 20),
    // Codes per 24 h for one requester IP (IPv6 /64) across ALL phone numbers; 0 disables it. Owner default 500 (2026-12-11):
    // high enough for carrier-grade NAT, where many real users share one public IP.
    'otp_requester_all_numbers_daily_limit' => (int) env('OTP_REQUESTER_ALL_NUMBERS_DAILY_LIMIT', 500),
    'otp_phone_failed_limit' => (int) env('OTP_PHONE_FAILED_LIMIT', 10),
    // Per phone across every requester there is no hard lock (a stranger could lock the owner out). Only a generous
    // ceiling on codes per 24 h (not applied to the number of an active account), and a soft brake: after this many wrong codes in 24 h, one verification per interval
    // and every further wrong code voids its challenge.
    'otp_phone_daily_ceiling' => (int) env('OTP_PHONE_DAILY_CEILING', 50),
    'otp_phone_brake_threshold' => (int) env('OTP_PHONE_BRAKE_THRESHOLD', 10),
    'otp_phone_brake_interval' => (int) env('OTP_PHONE_BRAKE_INTERVAL', 60),
    // Reserved for a human/device check (Play Integrity, Turnstile): see App\Services\Auth\OtpHumanCheck. Null = none.
    'otp_human_check_provider' => env('OTP_HUMAN_CHECK_PROVIDER'),
    // An unconsumed code younger than this is never cancelled by a newer request (so a stranger cannot void the owner's code).
    'otp_keep_pending_seconds' => (int) env('OTP_KEEP_PENDING_SECONDS', 120),
    // Legacy email/password sign-in and sign-up (no phone verification). No client uses it; off unless re-enabled.
    // Phone-OTP registration (app + website) requires date_of_birth and enforces 18+. Set false only to fall back to the placeholder adult date.
    'registration_requires_date_of_birth' => (bool) env('REGISTRATION_REQUIRES_DOB', true),
    'legacy_email_auth_enabled' => (bool) env('LEGACY_EMAIL_AUTH_ENABLED', false),
    'legacy_login_failed_limit' => (int) env('LEGACY_LOGIN_FAILED_LIMIT', 10),

    // Google Play reviewer login (OFF by default, never enable without owner approval; see docs/ai/latest-audit/play-reviewer-access.md).
    // Active only when enabled AND expires_at is a future date-time AND code_hash is set. Works only for allowlisted phones that
    // already belong to an active account. code_hash is a bcrypt/argon hash (Hash::make) of the reviewer code, never the plain code.
    'play_reviewer' => [
        'enabled' => (bool) env('PLAY_REVIEWER_LOGIN_ENABLED', false),
        'phones' => env('PLAY_REVIEWER_PHONES', ''),
        'code_hash' => env('PLAY_REVIEWER_CODE_HASH', ''),
        'expires_at' => env('PLAY_REVIEWER_LOGIN_EXPIRES_AT', ''),
    ],

];
