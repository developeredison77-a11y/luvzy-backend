<?php

return [
    'mfa' => [
        // Mandatory TOTP for every administrator. phpunit.xml sets ADMIN_MFA_ENFORCED=false so the many existing admin tests
        // can keep using actingAs(); tests of MFA itself switch it on explicitly. The flag only has an effect when APP_ENV is
        // local or testing: every other environment ALWAYS enforces MFA (see AdminMfaService::enforced()).
        'enforced' => env('ADMIN_MFA_ENFORCED', true),
        // How long a successful MFA check counts as "recent" for step-up on sensitive financial actions.
        'recent_minutes' => 10,
        'issuer' => env('ADMIN_MFA_ISSUER', 'LUVZY Admin'),
        'recovery_code_count' => 10,
        // Code attempts: per administrator and IP a minute, and per administrator whatever the IP in a window. Exceeding the
        // second limit locks the account's codes for lockout_minutes, doubling for each further lockout within 24 hours.
        'max_attempts' => 5,
        'max_attempts_per_admin' => 10,
        'admin_window_minutes' => 15,
        'lockout_minutes' => 15,
        // Slow guessing: attempts per administrator in 24 hours. The cap locks the account (same escalating lock) and logs a
        // warning; the lower threshold only logs a warning.
        'max_attempts_24h' => 30,
        'alert_attempts_24h' => 15,
    ],
];
