<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\AccountsAnalytics;

use App\Services\Admin\AccountsAnalytics\Support\IstDate;
use App\Services\Admin\AccountsAnalytics\Support\Period;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

final class PeriodTest extends AccountsAnalyticsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // 2026-12-17 22:00 UTC is already 2026-12-18 03:30 in India.
        $this->travelTo(CarbonImmutable::parse('2026-12-17 22:00:00', 'UTC'));
    }

    /** @return array<string, array{string, string, string, int}> */
    public static function presets(): array
    {
        return [
            'today' => ['today', '2026-12-18', '2026-12-18', 1],
            'yesterday' => ['yesterday', '2026-12-17', '2026-12-17', 1],
            'last_7_days' => ['last_7_days', '2026-12-12', '2026-12-18', 7],
            'last_30_days' => ['last_30_days', '2026-11-19', '2026-12-18', 30],
            'this_month' => ['this_month', '2026-12-01', '2026-12-18', 18],
            'last_month' => ['last_month', '2026-11-01', '2026-11-30', 30],
            'this_year' => ['this_year', '2026-01-01', '2026-12-18', 352],
        ];
    }

    #[DataProvider('presets')]
    public function test_every_preset_resolves_in_ist(string $preset, string $from, string $to, int $days): void
    {
        $period = Period::fromInput($preset);

        $this->assertSame([$from, $to, $days], [$period->fromDate(), $period->toDate(), $period->days()]);
        $this->assertSame('Asia/Kolkata', $period->from->timezone->getName());
        $this->assertCount($days, $period->dates());
        $this->assertSame('2026-12-18', $period->toArray()['maxDate']);
    }

    public function test_utc_bounds_are_shifted_by_five_and_a_half_hours(): void
    {
        $period = Period::fromInput('yesterday');

        $this->assertSame('2026-12-16 18:30:00', $period->utcStart()->toDateTimeString());
        $this->assertSame('2026-12-17 18:29:59', $period->utcEnd()->toDateTimeString());
    }

    public function test_default_custom_and_unknown_input(): void
    {
        $this->assertSame('last_30_days', Period::fromInput(null)->preset);
        $this->assertSame('last_30_days', Period::fromInput('bogus')->preset);
        $this->assertSame('last_30_days', Period::fromInput('custom')->preset);
        $custom = Period::fromInput(null, '2026-12-01', '2026-12-03');
        $this->assertSame(['custom', '2026-12-01', '2026-12-03', 3], [$custom->preset, $custom->fromDate(), $custom->toDate(), $custom->days()]);
        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-03'], $custom->dates());
    }

    public function test_invalid_custom_ranges_are_rejected_by_the_request(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);

        $this->get('/admin/accounts-analytics?preset=custom&from=2025-01-01&to=2026-12-17')->assertSessionHasErrors('to');
        $this->get('/admin/accounts-analytics?preset=custom&from=2026-12-10&to=2026-12-19')->assertSessionHasErrors('to');
        $this->get('/admin/accounts-analytics?preset=custom&from=2026-12-10&to=2026-12-01')->assertSessionHasErrors('to');
        $this->get('/admin/accounts-analytics?preset=custom&from=2019-12-10&to=2020-01-05')->assertSessionHasErrors('from');
        $this->get('/admin/accounts-analytics?preset=custom')->assertSessionHasErrors(['from', 'to']);
        // Today in India is 2026-12-18, so it is allowed; a 366 day span is the longest accepted.
        $this->get('/admin/accounts-analytics?preset=custom&from=2026-12-01&to=2026-12-18')->assertSessionHasNoErrors();
        $this->get('/admin/accounts-analytics?preset=custom&from=2025-12-18&to=2026-12-18')->assertSessionHasNoErrors();
    }

    public function test_ist_date_sql_buckets_by_indian_day(): void
    {
        DB::statement('create table ist_probe (at text)');
        DB::table('ist_probe')->insert([['at' => '2026-12-17 18:29:59'], ['at' => '2026-12-17 18:30:00']]);

        $days = DB::table('ist_probe')->selectRaw(IstDate::sql('at').' as d')->orderBy('at')->pluck('d')->all();

        $this->assertSame(['2026-12-17', '2026-12-18'], $days);
    }
}
