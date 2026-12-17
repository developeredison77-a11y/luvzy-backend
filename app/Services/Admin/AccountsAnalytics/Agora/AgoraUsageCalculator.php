<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Agora;

use Carbon\CarbonImmutable;

/**
 * Pure usage maths. Agora reports seconds per usage field; the field-to-tier map, the standard-minute ratios and the
 * prices are configuration (assumptions), so every figure derived here is an estimate, never provider billing.
 */
final class AgoraUsageCalculator
{
    public const TIERS = ['audio', 'hd', 'fhd', '2k', '2k_plus'];

    public const UNMAPPED = 'unmapped';

    /** Seconds for a raw value in the given unit, or null when the unit is not understood (the value is then unmapped). */
    public static function toSeconds(float $value, ?string $unit): ?float
    {
        return match (strtolower(trim((string) ($unit ?? 'second')))) {
            '', 's', 'sec', 'secs', 'second', 'seconds' => $value,
            'min', 'mins', 'minute', 'minutes' => $value * 60,
            default => null,
        };
    }

    /**
     * Minutes per tier. A field without a (valid) tier goes to `unmapped`.
     *
     * @param  array<string, float|int>  $usageSecondsByField
     * @param  array<string, mixed>  $fieldTierMap
     * @return array<string, float> every tier plus `unmapped`
     */
    public static function tierMinutes(array $usageSecondsByField, array $fieldTierMap): array
    {
        $minutes = array_fill_keys([...self::TIERS, self::UNMAPPED], 0.0);
        foreach ($usageSecondsByField as $field => $seconds) {
            $tier = $fieldTierMap[$field] ?? null;
            $key = is_string($tier) && in_array($tier, self::TIERS, true) ? $tier : self::UNMAPPED;
            $minutes[$key] += max(0.0, (float) $seconds) / 60;
        }

        return $minutes;
    }

    /**
     * @param  array<string, float>  $tierMinutes
     * @param  array<string, mixed>  $ratios
     */
    public static function standardMinutes(array $tierMinutes, array $ratios): float
    {
        $total = 0.0;
        foreach (self::TIERS as $tier) {
            $total += ($tierMinutes[$tier] ?? 0.0) * max(0.0, (float) ($ratios[$tier] ?? 0));
        }

        return $total;
    }

    /**
     * Usage valued at list price (USD per 1000 minutes of each tier).
     *
     * @param  array<string, float>  $tierMinutes
     * @param  array<string, mixed>  $prices
     */
    public static function listValueUsd(array $tierMinutes, array $prices): float
    {
        $total = 0.0;
        foreach (self::TIERS as $tier) {
            $total += ($tierMinutes[$tier] ?? 0.0) / 1000 * max(0.0, (float) ($prices[$tier] ?? 0));
        }

        return $total;
    }

    /**
     * Standard minutes above the monthly free allowance, inside [fromDate, toDate] (UTC Y-m-d). The allowance is spent
     * cumulatively per calendar month: a day's billable part is max(0, cumulativeAfter - max(free, cumulativeBefore)).
     * `complete` is false when a touched month starts before the earliest data we hold (`$dataStart`, default: the first
     * day with data), because earlier usage would have used up part of the allowance.
     *
     * @param  array<string, float|int>  $dailyStandardMinutes  Y-m-d => standard minutes
     * @return array{minutes: float, complete: bool}
     */
    public static function billableStandardMinutes(array $dailyStandardMinutes, float $freeMinutes, string $fromDate, string $toDate, ?string $dataStart = null): array
    {
        ksort($dailyStandardMinutes);
        if ($dailyStandardMinutes === []) {
            return ['minutes' => 0.0, 'complete' => false];
        }
        $dataStart ??= (string) array_key_first($dailyStandardMinutes);
        $free = max(0.0, $freeMinutes);

        $total = 0.0;
        $complete = true;
        $end = CarbonImmutable::parse($toDate, 'UTC');
        for ($month = CarbonImmutable::parse($fromDate, 'UTC')->startOfMonth(); $month->lessThanOrEqualTo($end); $month = $month->addMonthNoOverflow()->startOfMonth()) {
            $monthStart = $month->toDateString();
            $monthEnd = min($month->endOfMonth()->toDateString(), $toDate);
            if ($dataStart > $monthStart) {
                $complete = false;
            }
            $cumulative = 0.0;
            foreach ($dailyStandardMinutes as $date => $minutes) {
                if ($date < $monthStart || $date > $monthEnd) {
                    continue;
                }
                $before = $cumulative;
                $cumulative += max(0.0, (float) $minutes);
                if ($date >= $fromDate) {
                    $total += max(0.0, $cumulative - max($free, $before));
                }
            }
        }

        return ['minutes' => $total, 'complete' => $complete];
    }
}
