<?php

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Services\Admin\DashboardAnalyticsService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DashboardTrendQueryTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{string, string, int}> UTC instant, direction, units */
    private const ENTRIES = [
        ['2026-11-30 23:59:59', 'credit', 10],
        ['2026-12-01 00:00:00', 'credit', 20],
        ['2026-12-01 18:29:59', 'debit', 5],
        ['2026-12-01 18:30:00', 'debit', 7],
        ['2026-12-01 23:59:59', 'credit', 1],
        ['2026-12-02 00:00:00', 'credit', 2],
        ['2026-12-03 12:00:00', 'debit', 9],
        ['2026-12-05 23:59:59', 'credit', 4],
    ];

    private ?AdminUser $admin = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->admin = AdminUser::query()->create([
            'name' => 'Trend Admin', 'email' => 'trend@example.test', 'password' => Hash::make('correct-horse-battery-staple'), 'is_active' => true,
        ]);
        $this->admin->roles()->attach(AdminRole::query()->where('slug', 'super-admin')->value('id'));
        $this->admin->hasPermission('wallets.view');
        $accountId = DB::table('wallet_accounts')->insertGetId([
            'asset_type' => 'coins', 'unit_code' => 'COIN', 'balance_units' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (self::ENTRIES as $i => [$at, $direction, $units]) {
            DB::table('wallet_ledger_entries')->insert([
                'wallet_account_id' => $accountId, 'direction' => $direction, 'units' => $units, 'balance_after' => 0,
                'idempotency_key' => 'trend-'.$i, 'reason' => 'seed', 'created_at' => $at,
            ]);
            User::factory()->create(['created_at' => $at]);
        }
    }

    /** Independent oracle: each entry placed in its local day one row at a time.
     * @return array<string, array{int, int, string, string}>
     */
    private function expected(string $timezone, string $from, string $to): array
    {
        $days = [];
        for ($d = Carbon::parse($from, $timezone); $d->lte(Carbon::parse($to, $timezone)); $d->addDay()) {
            $days[$d->toDateString()] = [0, 0, '0', '0'];
        }
        foreach (self::ENTRIES as [$at, $direction, $units]) {
            $day = Carbon::parse($at, 'UTC')->setTimezone($timezone)->toDateString();
            if (! isset($days[$day])) {
                continue;
            }
            $slot = $direction === 'credit' ? 0 : 1;
            $days[$day][$slot]++;
            $days[$day][$slot + 2] = (string) ((int) $days[$day][$slot + 2] + $units);
        }

        return $days;
    }

    /** @return array{array<string, mixed>, list<array<string, mixed>>} */
    private function build(string $timezone, string $from, string $to): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = app(DashboardAnalyticsService::class)->build($this->admin, [
            'timezone' => $timezone, 'from' => $from, 'to' => $to, 'breakdown' => 'daily',
        ]);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return [$result, $queries];
    }

    /** @param array<string, mixed> $result */
    private function assertMatchesOracle(array $result, string $timezone): void
    {
        $points = $result['walletLedgerTrend'][0]['points'];
        $expected = $this->expected($timezone, '2026-11-30', '2026-12-06');
        $this->assertSame(array_keys($expected), array_column($points, 'bucket'));
        foreach ($points as $point) {
            $this->assertSame($expected[$point['bucket']], [$point['credits'], $point['debits'], $point['creditedUnits'], $point['debitedUnits']]);
        }
    }

    public function test_utc_groups_by_day_in_sql_with_identical_output(): void
    {
        [$result, $queries] = $this->build('UTC', '2026-11-30', '2026-12-06');

        $this->assertMatchesOracle($result, 'UTC');
        $regs = array_column($result['registrations'], 'registrations', 'bucket');
        $this->assertSame(1, $regs['2026-11-30']);
        $this->assertSame(4, $regs['2026-12-01']);
        $this->assertSame(1, $regs['2026-12-02']);
        $this->assertSame(1, $regs['2026-12-03']);
        $sql = implode("\n", array_column($queries, 'query'));
        $this->assertStringContainsString("'+0 hours'", $sql);
        $this->assertStringNotContainsString('printf', $sql);
    }

    public function test_half_hour_zone_keeps_quarter_hour_path_with_identical_output(): void
    {
        [$result, $queries] = $this->build('Asia/Kolkata', '2026-11-30', '2026-12-06');

        $this->assertMatchesOracle($result, 'Asia/Kolkata');
        $this->assertStringContainsString('printf', implode("\n", array_column($queries, 'query')));
    }

    public function test_other_whole_hour_zone_matches_the_oracle(): void
    {
        [$result, $queries] = $this->build('Asia/Dubai', '2026-11-30', '2026-12-06');

        $this->assertMatchesOracle($result, 'Asia/Dubai');
        $this->assertStringContainsString("'+4 hours'", implode("\n", array_column($queries, 'query')));
    }

    public function test_dst_zone_across_a_transition_keeps_quarter_hour_path(): void
    {
        [, $queries] = $this->build('Europe/London', '2026-03-20', '2026-04-05');

        $this->assertStringContainsString('printf', implode("\n", array_column($queries, 'query')));
    }

    public function test_trend_query_count_does_not_grow_with_range_length(): void
    {
        [, $short] = $this->build('UTC', '2026-12-01', '2026-12-02');
        [$result, $long] = $this->build('UTC', '2025-12-01', '2026-12-06');

        $this->assertCount(count($short), $long);
        $this->assertLessThanOrEqual(8, count($long));
        $this->assertNotEmpty($result['walletLedgerTrend']);
    }
}
