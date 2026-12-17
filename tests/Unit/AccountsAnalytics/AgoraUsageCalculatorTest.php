<?php

declare(strict_types=1);

namespace Tests\Unit\AccountsAnalytics;

use App\Services\Admin\AccountsAnalytics\Agora\AgoraUsageCalculator as Calc;
use PHPUnit\Framework\TestCase;

final class AgoraUsageCalculatorTest extends TestCase
{
    private const MAP = ['a' => 'audio', 'v' => 'hd', 'h' => 'fhd', 'k' => '2k', 'p' => '2k_plus'];

    private const RATIOS = ['audio' => 1, 'hd' => 4, 'fhd' => 9, '2k' => 16, '2k_plus' => 36];

    public function test_units_convert_to_seconds_and_unknown_units_are_unmapped(): void
    {
        $this->assertSame(90.0, Calc::toSeconds(90, 'second'));
        $this->assertSame(90.0, Calc::toSeconds(90, null));
        $this->assertSame(120.0, Calc::toSeconds(2, 'minutes'));
        $this->assertNull(Calc::toSeconds(5, 'hour'));
    }

    public function test_tier_minutes_group_by_map_and_send_unknown_fields_to_unmapped(): void
    {
        $tiers = Calc::tierMinutes(['a' => 600, 'v' => 120, 'zzz' => 60, 'k' => 60], ['a' => 'audio', 'v' => 'hd', 'k' => 'bogus_tier']);

        $this->assertSame(10.0, $tiers['audio']);
        $this->assertSame(2.0, $tiers['hd']);
        $this->assertSame(2.0, $tiers['unmapped']);
        $this->assertSame(0.0, $tiers['fhd']);
    }

    public function test_standard_minutes_use_the_ratios_and_leave_out_unmapped(): void
    {
        $tiers = Calc::tierMinutes(['a' => 60 * 100, 'v' => 60 * 10, 'h' => 60 * 10, 'k' => 60 * 1, 'p' => 60 * 1, 'x' => 60 * 999], self::MAP);

        // 100*1 + 10*4 + 10*9 + 1*16 + 1*36
        $this->assertSame(282.0, Calc::standardMinutes($tiers, self::RATIOS));
    }

    public function test_list_value_uses_the_price_per_thousand_minutes(): void
    {
        $tiers = Calc::tierMinutes(['a' => 60 * 1000, 'v' => 60 * 2000], self::MAP);

        $this->assertEqualsWithDelta(0.99 + 2 * 3.99, Calc::listValueUsd($tiers, ['audio' => 0.99, 'hd' => 3.99]), 0.0001);
    }

    public function test_billable_minutes_spend_the_free_allowance_cumulatively_per_month(): void
    {
        $daily = ['2026-11-30' => 9000.0, '2026-12-01' => 6000.0, '2026-12-02' => 3000.0, '2026-12-03' => 500.0];

        // December: day 1 cum 6000, day 2 cum 9000, day 3 cum 9500: all below 10000. Nothing billable.
        $this->assertSame(['minutes' => 0.0, 'complete' => true], Calc::billableStandardMinutes($daily, 10000, '2026-12-01', '2026-12-03', '2026-11-30'));

        // Quota of 7000: day 1 is free (6000), day 2 bills 2000 (9000-7000), day 3 bills 500.
        $result = Calc::billableStandardMinutes($daily, 7000, '2026-12-01', '2026-12-03', '2026-11-30');
        $this->assertSame(2500.0, $result['minutes']);

        // Mid-month window: day 3 only. The earlier December days still count towards the allowance.
        $this->assertSame(500.0, Calc::billableStandardMinutes($daily, 7000, '2026-12-03', '2026-12-03', '2026-11-30')['minutes']);
    }

    public function test_the_allowance_resets_each_calendar_month(): void
    {
        $daily = ['2026-11-30' => 12000.0, '2026-12-01' => 12000.0];

        $result = Calc::billableStandardMinutes($daily, 10000, '2026-11-30', '2026-12-01', '2026-11-01');

        $this->assertSame(4000.0, $result['minutes']);
        $this->assertTrue($result['complete']);
    }

    public function test_the_result_is_incomplete_when_the_month_start_is_not_covered(): void
    {
        $daily = ['2026-12-10' => 5000.0];

        $this->assertFalse(Calc::billableStandardMinutes($daily, 4000, '2026-12-10', '2026-12-10', '2026-12-05')['complete']);
        $this->assertFalse(Calc::billableStandardMinutes($daily, 4000, '2026-12-10', '2026-12-10')['complete']);
        $this->assertFalse(Calc::billableStandardMinutes([], 4000, '2026-12-01', '2026-12-10')['complete']);
    }

    public function test_free_allowance_of_zero_bills_everything(): void
    {
        $this->assertSame(300.0, Calc::billableStandardMinutes(['2026-12-01' => 100.0, '2026-12-02' => 200.0], 0, '2026-12-01', '2026-12-02', '2026-12-01')['minutes']);
    }
}
