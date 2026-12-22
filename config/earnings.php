<?php

declare(strict_types=1);

return [
    // Informational suggested payout window in days (request date + N). Since 2026-12-21 it no longer holds earnings
    // back from withdrawal and never blocks or expires a request.
    // Admins override this on the coin economy page (setting key finance.earnings_hold_days).
    'hold_days' => (int) env('EARNINGS_HOLD_DAYS', 7),
];
