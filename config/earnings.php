<?php

declare(strict_types=1);

return [
    // Days new host earnings stay "pending" (not withdrawable) so a chargeback or refund can still recover from them.
    // Admins override this on the coin economy page (setting key finance.earnings_hold_days).
    'hold_days' => (int) env('EARNINGS_HOLD_DAYS', 7),
];
