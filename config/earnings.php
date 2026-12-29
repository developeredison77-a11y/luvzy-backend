<?php

declare(strict_types=1);

return [
    // Informational suggested payout window in days (request date + N). Since 2026-12-21 it no longer holds earnings
    // back from withdrawal and never blocks or expires a request.
    // Admins override this on the coin economy page (setting key finance.earnings_hold_days).
    'hold_days' => (int) env('EARNINGS_HOLD_DAYS', 7),

    // Service fee on host withdrawals (500 basis points = 5% of the gross amount; handling charge in paise). OFF by default:
    // switching it on in production needs owner and lawyer approval. Host Terms 2026-12-30 is the first version that
    // discloses the fee, so set `terms_version` to 2026-12-30 once the fee is approved. Even when on, it applies only to hosts who accepted the Host Terms version that first discloses the
    // fee (`terms_version`, YYYY-MM-DD) or a later one. No or an invalid `terms_version` means no fee.
    'withdrawal_service_fee' => [
        'enabled' => (bool) env('WITHDRAWAL_SERVICE_FEE_ENABLED', false),
        'terms_version' => env('WITHDRAWAL_SERVICE_FEE_TERMS_VERSION'),
        'basis_points' => (int) env('WITHDRAWAL_SERVICE_FEE_BASIS_POINTS', 500),
        'handling_charge_minor' => (int) env('WITHDRAWAL_HANDLING_CHARGE_MINOR', 0),
    ],
];
