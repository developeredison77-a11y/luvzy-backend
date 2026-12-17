<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Contracts;

use App\Services\Admin\AccountsAnalytics\Support\Period;

/**
 * Optional: a provider that feeds the overview daily charts. Each series maps an IST day (Y-m-d) to a number.
 * Known series: `capturedPaise` (Razorpay), `smsSent` (APITxT), `agoraStandardMinutes` (Agora).
 */
interface ProvidesOverviewSeries
{
    /** @return array<string, array<string, int|float>> series name => (date => value) */
    public function overviewSeries(Period $period): array;
}
