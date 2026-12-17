<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * SQL that turns a UTC timestamp column into its Asia/Kolkata calendar day. India has no daylight saving, so a fixed
 * +05:30 offset is exact, and it needs no MySQL timezone tables. The column is a code constant, never request input.
 */
final class IstDate
{
    public static function sql(string $column): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $column) !== 1) {
            throw new InvalidArgumentException('Unsafe column name.');
        }

        return match (DB::connection()->getDriverName()) {
            'sqlite' => "date({$column},'+330 minutes')",
            default => "DATE(CONVERT_TZ({$column},'+00:00','+05:30'))",
        };
    }
}
