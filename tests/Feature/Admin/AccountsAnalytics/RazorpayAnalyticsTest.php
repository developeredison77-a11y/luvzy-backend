<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\AccountsAnalytics;

use App\Models\AccountAnalyticsAlert;
use App\Models\AccountAnalyticsSnapshot;
use App\Models\AdminAuditLog;
use App\Models\CoinPurchase;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsOverviewService;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsSettingsService;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsSyncService;
use App\Services\Admin\AccountsAnalytics\AlertService;
use App\Services\Admin\AccountsAnalytics\Contracts\AnalyticsProvider;
use App\Services\Admin\AccountsAnalytics\Contracts\ProvidesOverviewSeries;
use App\Services\Admin\AccountsAnalytics\ProviderRegistry;
use App\Services\Admin\AccountsAnalytics\Razorpay\RazorpayAnalyticsProvider;
use App\Services\Admin\AccountsAnalytics\SnapshotService;
use App\Services\Admin\AccountsAnalytics\Support\Period;
use App\Services\Admin\AccountsAnalytics\Support\ProviderNotConfigured;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSettings;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSyncException;
use App\Services\Admin\AccountsAnalytics\Support\SyncContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;

final class RazorpayAnalyticsTest extends RazorpayTestCase
{
    private function provider(): RazorpayAnalyticsProvider
    {
        return app(ProviderRegistry::class)->get('razorpay');
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $state
     */
    private function settings(array $config = [], array $state = []): ProviderSettings
    {
        return new ProviderSettings('razorpay', true, $config + $this->provider()->defaultConfig(), $state, null, null, null, null, 0, null, null);
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $state
     */
    private function context(?int $days = 1, array $config = [], array $state = []): SyncContext
    {
        return SyncContext::start('razorpay', $this->settings($config + ['backfill_days' => 1], $state), 1, 'command', $days);
    }

    /** @return array<string, float> metric => value of one synced day */
    private function day(string $date, string $scope = 'test'): array
    {
        return AccountAnalyticsSnapshot::query()->where('provider', 'razorpay')->where('scope', $scope)->where('date', $date)
            ->pluck('value', 'metric')->map(fn ($value): float => (float) $value)->all();
    }

    /** @param  array<string, int>  $metrics */
    private function seedDay(string $date, array $metrics, string $scope = 'test'): void
    {
        $rows = [];
        foreach ($metrics as $key => $value) {
            $rows[$key] = ['value' => $value, 'unit' => str_contains($key, 'paise') ? 'paise' : 'count'];
        }
        app(SnapshotService::class)->replaceDay('razorpay', $scope, $date, 'provider', $rows);
    }

    /** @return list<array<string, string>> the query strings of the recorded list requests for one endpoint, from index $after on */
    private function queries(string $endpoint, int $after = 0): array
    {
        $queries = [];
        foreach (Http::recorded()->slice($after) as [$request]) {
            if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), $endpoint)) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $queries[] = $query;
            }
        }

        return $queries;
    }

    public function test_the_provider_is_registered_and_feeds_the_overview_series(): void
    {
        $configured = require base_path('config/accounts_analytics.php');
        $this->assertSame(RazorpayAnalyticsProvider::class, $configured['providers']['razorpay']);

        $provider = $this->provider();
        $this->assertInstanceOf(AnalyticsProvider::class, $provider);
        $this->assertInstanceOf(ProvidesOverviewSeries::class, $provider);
        $this->assertSame('razorpay', $provider->key());
        $this->assertSame('test', $provider->scope());
        $this->assertSame([], $provider->configurationIssues());
    }

    public function test_sync_aggregates_payments_fees_tax_refunds_and_settlements_without_any_write_request(): void
    {
        $this->fakeRazorpay(
            [
                $this->payment('pay_1', '2026-12-17 09:00:00', 'captured', 10000, 'upi', ['fee' => 236, 'tax' => 36]),
                $this->payment('pay_2', '2026-12-17 09:05:00', 'captured', 5000, 'card', ['fee' => 118, 'tax' => 18]),
                $this->payment('pay_3', '2026-12-17 09:10:00', 'refunded', 20000, 'upi', ['fee' => 472, 'tax' => 72, 'amount_refunded' => 20000, 'refund_status' => 'full']),
                $this->payment('pay_4', '2026-12-17 09:15:00', 'failed', 7000, 'card'),
                $this->payment('pay_5', '2026-12-17 09:20:00', 'authorized', 3000, 'card'),
            ],
            [
                ['id' => 'rfnd_1', 'amount' => 20000, 'currency' => 'INR', 'status' => 'processed', 'created_at' => $this->ist('2026-12-17 10:00:00')],
                ['id' => 'rfnd_2', 'amount' => 1000, 'currency' => 'INR', 'status' => 'pending', 'created_at' => $this->ist('2026-12-17 10:05:00')],
                ['id' => 'rfnd_3', 'amount' => 200, 'currency' => 'INR', 'status' => 'failed', 'created_at' => $this->ist('2026-12-17 10:10:00')],
            ],
            [['id' => 'setl_1', 'amount' => 30000, 'fees' => 700, 'tax' => 100, 'status' => 'processed', 'created_at' => $this->ist('2026-12-17 11:00:00')]],
        );

        $result = $this->provider()->sync($this->context(1));

        $this->assertSame('succeeded', $result->status);
        $this->assertSame(3, $result->apiCalls);
        $this->assertSame('test', $result->statePatch['mode']);
        $day = $this->day('2026-12-17');
        $this->assertSame(35000.0, $day['payments.captured_paise']);
        $this->assertSame(3.0, $day['payments.captured_count']);
        $this->assertSame(1.0, $day['payments.failed_count']);
        $this->assertSame(4.0, $day['payments.attempted_count']);
        // Fee already includes GST: the two are summed separately and never added together.
        $this->assertSame(826.0, $day['payments.fee_paise']);
        $this->assertSame(126.0, $day['payments.tax_paise']);
        $this->assertSame(3.0, $day['payments.fee_known_count']);
        $this->assertSame(20000.0, $day['payments.amount_refunded_paise']);
        $this->assertSame(1.0, $day['payments.status.authorized']);
        $this->assertSame(3.0, $day['payments.method.card.count']);
        $this->assertSame(5000.0, $day['payments.method.card.paise']);
        $this->assertSame(30000.0, $day['payments.method.upi.paise']);
        $this->assertSame([20000.0, 1.0, 1000.0, 1.0, 200.0, 1.0], [
            $day['refunds.processed.paise'], $day['refunds.processed.count'], $day['refunds.pending.paise'], $day['refunds.pending.count'], $day['refunds.failed.paise'], $day['refunds.failed.count'],
        ]);
        $this->assertSame([1.0, 30000.0, 700.0, 100.0], [$day['settlements.count'], $day['settlements.paise'], $day['settlements.fees_paise'], $day['settlements.tax_paise']]);

        // Aggregates only: no metric carries a payment id, and every figure is a provider figure.
        $this->assertSame([], AccountAnalyticsSnapshot::query()->pluck('metric')->filter(fn ($metric): bool => str_contains((string) $metric, 'pay_'))->all());
        $this->assertSame(['provider'], AccountAnalyticsSnapshot::query()->distinct()->pluck('source')->all());
        $this->assertOnlyReadRequests();
        $this->assertNoWriteRequests();
        Http::assertSent(fn (Request $r): bool => str_starts_with($r->header('Authorization')[0] ?? '', 'Basic '));
    }

    public function test_sync_pages_with_count_and_skip_until_a_short_page(): void
    {
        $payments = [];
        for ($i = 1; $i <= 250; $i++) {
            $payments[] = $this->payment('pay_'.$i, '2026-12-17 09:00:00', 'captured', 100);
        }
        $this->fakeRazorpay($payments);

        $result = $this->provider()->sync($this->context(1));

        $this->assertSame(5, $result->apiCalls);
        $paging = array_map(fn (array $q): array => [$q['skip'], $q['count']], $this->queries('/payments'));
        $this->assertSame([['0', '100'], ['100', '100'], ['200', '100']], $paging);
        $this->assertSame(250.0, $this->day('2026-12-17')['payments.captured_count']);
        $this->assertSame(25000.0, $this->day('2026-12-17')['payments.captured_paise']);
        $this->assertOnlyReadRequests();
    }

    public function test_an_exact_multiple_of_a_page_asks_once_more_and_stops_on_the_empty_page(): void
    {
        $payments = [];
        for ($i = 1; $i <= 100; $i++) {
            $payments[] = $this->payment('pay_'.$i, '2026-12-17 09:00:00', 'captured', 100);
        }
        $this->fakeRazorpay($payments);

        $result = $this->provider()->sync($this->context(1));

        $this->assertSame(4, $result->apiCalls);
        $this->assertSame(100.0, $this->day('2026-12-17')['payments.captured_count']);
    }

    public function test_the_call_cap_gives_a_partial_run_with_a_cursor_that_the_next_run_continues_from(): void
    {
        config(['accounts_analytics.razorpay.max_api_calls_per_run' => 7]);
        $this->fakeRazorpay();

        // Recent window 1 day, backfill down to 5 days: day 0 uses 3 calls, day 1 uses 3, day 2 runs out of calls.
        $first = $this->provider()->sync($this->context(1, ['backfill_days' => 5]));

        $this->assertSame('partial', $first->status);
        $this->assertSame(7, $first->apiCalls);
        $this->assertSame('2026-12-16', $first->statePatch['backfilled_from']);
        $this->assertSame('test', $first->statePatch['backfilled_mode']);
        $dates = AccountAnalyticsSnapshot::query()->orderBy('date')->distinct()->pluck('date')->map(fn ($d): string => substr((string) $d, 0, 10))->all();
        $this->assertSame(['2026-12-16', '2026-12-17'], $dates);
        $this->assertSame(['2026-12-16', '2026-12-17'], [$first->windowFrom, $first->windowTo]);

        // The next run (full budget) re-syncs today and then resumes at day 2, not at day 1.
        config(['accounts_analytics.razorpay.max_api_calls_per_run' => 60]);
        $before = Http::recorded()->count();
        $second = $this->provider()->sync($this->context(1, ['backfill_days' => 5], $first->statePatch));

        $this->assertSame('succeeded', $second->status);
        $starts = array_map(fn (array $q): int => (int) $q['from'], $this->queries('/payments', $before));
        $expected = array_map(fn (string $date): int => $this->ist($date.' 00:00:00'), ['2026-12-17', '2026-12-15', '2026-12-14', '2026-12-13']);
        $this->assertSame($expected, $starts);
        $this->assertSame('2026-12-13', $second->statePatch['backfilled_from']);
    }

    public function test_a_long_resync_finishes_over_several_runs_and_reads_every_day_once_after_its_first_pass(): void
    {
        // 10 days per run (3 calls per day). The 35-day resync restarts at day 0 only when it is run explicitly.
        config(['accounts_analytics.razorpay.max_api_calls_per_run' => 30]);
        $this->fakeRazorpay();
        $reads = [];
        $state = [];
        $apply = static function (array $state, array $patch): array {
            return array_filter(array_replace($state, $patch), static fn (mixed $value): bool => $value !== null);
        };
        $offsetOf = fn (array $q): int => (int) round(($this->ist('2026-12-17 00:00:00') - (int) $q['from']) / 86400);

        $before = Http::recorded()->count();
        $first = $this->provider()->sync($this->context(35, [], $state));
        $this->assertSame('partial', $first->status);
        $this->assertSame('2026-12-07', $first->statePatch['resync_resume_date']);
        $this->assertSame('2026-11-13', $first->statePatch['resync_until_date']);
        $this->assertSame('test', $first->statePatch['resync_mode']);
        foreach ($this->queries('/payments', $before) as $q) {
            $reads[$offsetOf($q)] = ($reads[$offsetOf($q)] ?? 0) + 1;
        }
        $state = $apply($state, $first->statePatch);

        // Later runs (the 30-minute ones, no explicit days): own 3-day window first, then the pending resync days.
        for ($run = 0; $run < 6; $run++) {
            $before = Http::recorded()->count();
            $result = $this->provider()->sync($this->context(null, [], $state));
            $state = $apply($state, $result->statePatch);
            foreach ($this->queries('/payments', $before) as $q) {
                $offset = $offsetOf($q);
                if ($offset >= 3) {
                    $reads[$offset] = ($reads[$offset] ?? 0) + 1;
                }
            }
            if ($result->status === 'succeeded') {
                break;
            }
        }

        $this->assertSame('succeeded', $result->status);
        $this->assertArrayNotHasKey('resync_resume_date', $state);
        $this->assertArrayNotHasKey('resync_mode', $state);
        $this->assertSame(range(3, 34), array_values(array_filter(array_keys($reads), static fn (int $o): bool => $o >= 3 && $o <= 34)));
        foreach (range(3, 34) as $offset) {
            $this->assertSame(1, $reads[$offset], "Day offset {$offset} was read ".($reads[$offset] ?? 0).' times.');
        }
    }

    public function test_a_raised_resync_window_under_the_call_cap_finishes_over_several_runs_and_then_backfill_starts(): void
    {
        // resync_days 30 needs 90 calls but a run has 60: it used to stop at day 20 every run and never reach day 29.
        config(['accounts_analytics.razorpay.max_api_calls_per_run' => 60]);
        $this->fakeRazorpay();
        $config = ['resync_days' => 30, 'backfill_days' => 45];
        $offsetOf = fn (array $q): int => (int) round(($this->ist('2026-12-17 00:00:00') - (int) $q['from']) / 86400);
        $state = [];
        $reads = [];

        for ($run = 0; $run < 4; $run++) {
            $before = Http::recorded()->count();
            $result = $this->provider()->sync(SyncContext::start('razorpay', $this->settings($config, $state), 1, 'scheduler', null));
            $state = array_filter(array_replace($state, $result->statePatch), static fn (mixed $value): bool => $value !== null);
            foreach ($this->queries('/payments', $before) as $q) {
                $reads[$offsetOf($q)] = ($reads[$offsetOf($q)] ?? 0) + 1;
            }
            if ($run === 0) {
                $this->assertSame('partial', $result->status);
                $this->assertSame('2026-11-27', $state['resync_resume_date']);
                $this->assertSame('2026-11-18', $state['resync_until_date']);
            }
            if ($result->status === 'succeeded') {
                break;
            }
        }

        $this->assertSame('succeeded', $result->status);
        $this->assertArrayNotHasKey('resync_resume_date', $state);
        $this->assertArrayNotHasKey('resync_mode', $state);
        // Days 20-29 of the raised window were refreshed and the older backfill days (30-44) were reached.
        foreach (range(20, 44) as $offset) {
            $this->assertArrayHasKey($offset, $reads, "Day offset {$offset} was never read.");
            if ($offset >= 30) {
                // The resync window (0-29) is refreshed again on every full cycle; backfill days are read once only.
                $this->assertSame(1, $reads[$offset], "Backfill day offset {$offset} was read ".$reads[$offset].' times, expected once.');
            }
        }
        $this->assertSame('2026-11-03', $state['backfilled_from']);
    }

    public function test_a_pending_resync_cursor_survives_an_ist_midnight_without_a_skipped_or_repeated_day(): void
    {
        config(['accounts_analytics.razorpay.max_api_calls_per_run' => 30]);
        $this->fakeRazorpay();

        $first = $this->provider()->sync($this->context(35, [], []));
        $this->assertSame('partial', $first->status);
        $this->assertSame('2026-12-07', $first->statePatch['resync_resume_date']);
        $state = array_filter(array_replace([], $first->statePatch), static fn (mixed $value): bool => $value !== null);

        // One day later the same dates are one offset further back: resume at 2026-12-07 (offset 11), end at 2026-11-13 (offset 35).
        $this->travelTo(CarbonImmutable::parse('2026-12-18 00:30:00', 'Asia/Kolkata'));
        $before = Http::recorded()->count();
        $second = $this->provider()->sync($this->context(null, ['backfill_days' => 1], $state));

        $dates = array_map(static fn (array $q): string => CarbonImmutable::createFromTimestamp((int) $q['from'], 'Asia/Kolkata')->toDateString(), $this->queries('/payments', $before));
        $this->assertSame(['2026-12-18', '2026-12-17', '2026-12-16'], array_slice($dates, 0, 3), 'The recent window (3 days) is read first.');
        $pendingDates = array_slice($dates, 3);
        $this->assertSame(array_values(array_unique($pendingDates)), $pendingDates, 'No day is read twice.');
        $this->assertSame('2026-12-07', $pendingDates[0], 'The pending range resumes at the stored date, not one day later.');
        $this->assertSame('partial', $second->status);
        $this->assertSame('2026-11-30', $second->statePatch['resync_resume_date']);
        $this->assertSame('2026-11-13', $second->statePatch['resync_until_date']);
        // 2026-12-07 .. 2026-12-01 were read in the run after midnight: seven consecutive days, newest first.
        $this->assertSame(['2026-12-07', '2026-12-06', '2026-12-05', '2026-12-04', '2026-12-03', '2026-12-02', '2026-12-01'], $pendingDates);

        // Finish the pending range on the new day: every date up to the stored end is covered exactly once overall.
        $covered = $pendingDates;
        $state = array_filter(array_replace($state, $second->statePatch), static fn (mixed $value): bool => $value !== null);
        $result = $second;
        for ($run = 0; $run < 6 && $result->status !== 'succeeded'; $run++) {
            $before = Http::recorded()->count();
            $result = $this->provider()->sync($this->context(null, ['backfill_days' => 1], $state));
            $state = array_filter(array_replace($state, $result->statePatch), static fn (mixed $value): bool => $value !== null);
            foreach ($this->queries('/payments', $before) as $q) {
                $date = CarbonImmutable::createFromTimestamp((int) $q['from'], 'Asia/Kolkata')->toDateString();
                if ($date <= '2026-12-07' && $date >= '2026-11-13') {
                    $covered[] = $date;
                }
            }
        }

        $this->assertSame('succeeded', $result->status);
        $this->assertArrayNotHasKey('resync_resume_date', $state);
        $expectedDates = [];
        for ($d = CarbonImmutable::parse('2026-12-07'); $d->toDateString() >= '2026-11-13'; $d = $d->subDay()) {
            $expectedDates[] = $d->toDateString();
        }
        $this->assertSame($expectedDates, $covered, 'Every pending day from the stored resume date to the stored end is read once, in order.');
    }

    public function test_a_resync_cursor_from_another_mode_is_ignored(): void
    {
        $this->fakeRazorpay();

        $before = Http::recorded()->count();
        $this->provider()->sync($this->context(null, ['resync_days' => 1], ['resync_resume_date' => '2026-12-12', 'resync_until_date' => '2026-12-08', 'resync_mode' => 'live']));

        $this->assertCount(1, $this->queries('/payments', $before));
    }

    public function test_a_shorter_explicit_run_leaves_a_longer_pending_cursor_in_place(): void
    {
        $this->fakeRazorpay();
        $cursor = ['resync_resume_date' => '2026-11-27', 'resync_until_date' => '2026-11-13', 'resync_mode' => 'test'];

        $result = $this->provider()->sync($this->context(2, [], $cursor));

        $this->assertSame('succeeded', $result->status);
        // No cursor keys in the patch: mergeState keeps the stored 35-day cursor untouched.
        $this->assertArrayNotHasKey('resync_resume_date', $result->statePatch);
        $this->assertArrayNotHasKey('resync_until_date', $result->statePatch);
        $this->assertArrayNotHasKey('resync_mode', $result->statePatch);

        // An explicit run that covers the whole pending range does clear it.
        $covering = $this->provider()->sync($this->context(35, ['backfill_days' => 35], $cursor + ['resync_until_date' => '2026-12-14']));
        $this->assertArrayHasKey('resync_resume_date', $covering->statePatch);
    }

    public function test_a_pending_cursor_inside_the_window_still_refreshes_today_and_yesterday(): void
    {
        $this->fakeRazorpay();
        $before = Http::recorded()->count();

        $this->provider()->sync($this->context(null, ['resync_days' => 30], ['resync_resume_date' => '2026-11-27', 'resync_until_date' => '2026-11-18', 'resync_mode' => 'test']));

        $days = array_map(static fn (array $query): string => date('Y-m-d', (int) $query['from'] + 19800), $this->queries('/payments', $before));
        $this->assertSame(['2026-12-17', '2026-12-16'], array_slice($days, 0, 2));
        $this->assertSame('2026-11-27', $days[2]);
    }

    public function test_a_transient_error_after_finished_days_keeps_them_and_returns_partial(): void
    {
        $payments = 0;
        Http::fake(function (Request $request) use (&$payments) {
            if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/payments') && ++$payments === 2) {
                return Http::response(['error' => ['code' => 'SERVER_ERROR']], 503);
            }

            return Http::response(['entity' => 'collection', 'count' => 0, 'items' => []]);
        });

        $result = $this->provider()->sync($this->context(3, ['backfill_days' => 3]));

        $this->assertSame('partial', $result->status);
        $this->assertSame(1, $result->meta['days_synced']);
        $this->assertSame('provider_error', $result->meta['interrupted_by']);
        $this->assertSame(1, AccountAnalyticsSnapshot::query()->where('scope', 'test')->distinct()->count('date'));
        $this->assertSame('2026-12-17', $result->statePatch['backfilled_from']);
        $this->assertSame('2026-12-16', $result->statePatch['resync_resume_date']);
    }

    public function test_a_transient_error_with_nothing_done_is_still_thrown(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 'SERVER_ERROR']], 503)]);

        $this->expectException(ProviderSyncException::class);
        $this->provider()->sync($this->context(2));
    }

    public function test_overview_series_is_empty_when_razorpay_is_not_configured_and_unsynced_days_are_null(): void
    {
        $this->seedDay('2026-12-16', ['payments.captured_paise' => 700]);
        $overview = app(AccountsAnalyticsOverviewService::class);
        $period = Period::fromInput('last_7_days');

        $row = collect($overview->build($period)['dailyRevenue'])->keyBy('date');
        $this->assertSame(700, $row['2026-12-16']['capturedPaise']);
        $this->assertNull($row['2026-12-15']['capturedPaise']);
        $this->assertNull($row['2026-12-17']['capturedPaise']);

        config(['services.razorpay.key_id' => '']);
        app()->forgetInstance(ProviderRegistry::class);
        app()->forgetInstance(RazorpayAnalyticsProvider::class);
        $this->assertSame([], $this->provider()->overviewSeries($period));
        $this->assertNull(collect(app(AccountsAnalyticsOverviewService::class)->build($period)['dailyRevenue'])->first()['capturedPaise']);
    }

    public function test_a_cursor_from_another_mode_is_ignored(): void
    {
        $this->fakeRazorpay();

        $this->provider()->sync($this->context(1, ['backfill_days' => 3], ['backfilled_from' => '2026-12-15', 'backfilled_mode' => 'live']));

        $this->assertSame(3, AccountAnalyticsSnapshot::query()->where('scope', 'test')->distinct()->count('date'));
    }

    public function test_sync_stops_when_the_time_budget_is_spent_and_keeps_no_half_day(): void
    {
        $this->fakeRazorpay();
        $expired = new SyncContext('razorpay', $this->settings(), 1, 'command', CarbonImmutable::now()->subSecond(), 3);

        $result = $this->provider()->sync($expired);

        $this->assertSame('partial', $result->status);
        $this->assertSame(0, $result->apiCalls);
        $this->assertSame(0, AccountAnalyticsSnapshot::query()->count());
        $this->assertArrayNotHasKey('backfilled_from', $result->statePatch);
    }

    public function test_days_are_bucketed_by_ist_not_utc(): void
    {
        // 23:59:59 IST on the 16th is 18:29:59 UTC the same day; 00:00:01 IST on the 17th is 18:30:01 UTC on the 16th.
        $this->fakeRazorpay([
            $this->payment('pay_late', '2026-12-16 23:59:59', 'captured', 1000),
            $this->payment('pay_early', '2026-12-17 00:00:01', 'captured', 2000),
        ]);

        $this->provider()->sync($this->context(2));

        $this->assertSame([1000.0, 1.0], [$this->day('2026-12-16')['payments.captured_paise'], $this->day('2026-12-16')['payments.captured_count']]);
        $this->assertSame([2000.0, 1.0], [$this->day('2026-12-17')['payments.captured_paise'], $this->day('2026-12-17')['payments.captured_count']]);
        // The request window of a day is IST midnight to 23:59:59.
        $first = $this->queries('/payments')[0];
        $this->assertSame([$this->ist('2026-12-17 00:00:00'), $this->ist('2026-12-17 23:59:59')], [(int) $first['from'], (int) $first['to']]);
    }

    public function test_snapshots_are_scoped_by_mode(): void
    {
        $this->seedDay('2026-12-17', ['payments.captured_paise' => 99999, 'payments.captured_count' => 9], 'live');
        $this->fakeRazorpay([$this->payment('pay_1', '2026-12-17 09:00:00', 'captured', 5000)]);

        $this->provider()->sync($this->context(1));

        $this->assertSame(5000.0, $this->day('2026-12-17', 'test')['payments.captured_paise']);
        $this->assertSame(99999.0, $this->day('2026-12-17', 'live')['payments.captured_paise']);
        $this->assertSame(['capturedPaise' => ['2026-12-17' => 5000]], $this->provider()->overviewSeries(Period::fromInput('today')));
    }

    public function test_sync_is_idempotent(): void
    {
        $this->fakeRazorpay([$this->payment('pay_1', '2026-12-17 09:00:00')]);

        $this->provider()->sync($this->context(1));
        $count = AccountAnalyticsSnapshot::query()->count();
        $this->provider()->sync($this->context(1));

        $this->assertSame($count, AccountAnalyticsSnapshot::query()->count());
        $this->assertSame(10000.0, $this->day('2026-12-17')['payments.captured_paise']);
    }

    public function test_missing_credentials_skip_the_sync_without_any_http_call(): void
    {
        Http::fake();
        config(['services.razorpay.key_id' => '', 'services.razorpay.key_secret' => '']);

        try {
            $this->provider()->sync($this->context(1));
            $this->fail('Expected ProviderNotConfigured.');
        } catch (ProviderNotConfigured $e) {
            $this->assertSame('not_configured', $e->errorCode());
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
        }

        Http::assertNothingSent();
        $this->assertNotEmpty($this->provider()->configurationIssues());
    }

    /** @return array<string, array{int, string, bool}> */
    public static function failures(): array
    {
        return [
            'rate limit' => [429, 'rate_limited', true],
            'bad credentials' => [401, 'auth_failed', false],
            'forbidden' => [403, 'auth_failed', false],
            'server error' => [502, 'provider_error', true],
            'rejected' => [400, 'provider_error', false],
        ];
    }

    #[DataProvider('failures')]
    public function test_provider_errors_map_to_safe_exceptions(int $status, string $code, bool $transient): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 'X', 'description' => 'secret detail '.self::SECRET]], $status)]);

        try {
            $this->provider()->sync($this->context(1));
            $this->fail('Expected ProviderSyncException.');
        } catch (ProviderSyncException $e) {
            $this->assertSame([$code, $transient], [$e->errorCode(), $e->transient()]);
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
            $this->assertStringNotContainsString('rzp_test_abc123', $e->getMessage());
            $this->assertStringNotContainsString('razorpay.test', $e->getMessage());
        }
        $this->assertSame(0, AccountAnalyticsSnapshot::query()->count());
    }

    public function test_a_connection_failure_is_transient(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error with https://api.razorpay.test and '.self::SECRET));

        try {
            $this->provider()->sync($this->context(1));
            $this->fail('Expected ProviderSyncException.');
        } catch (ProviderSyncException $e) {
            $this->assertSame(['unreachable', true], [$e->errorCode(), $e->transient()]);
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
        }
    }

    public function test_a_failure_rate_alert_fires_once_per_day_and_resolves_when_the_rate_recovers(): void
    {
        $alerts = app(AlertService::class);
        $this->seedDay('2026-12-17', ['payments.captured_count' => 10, 'payments.failed_count' => 30, 'payments.attempted_count' => 40]);

        $this->provider()->evaluateAlerts($this->settings(), $alerts);
        $this->provider()->evaluateAlerts($this->settings(), $alerts);

        $alert = AccountAnalyticsAlert::query()->where('dedupe_key', 'razorpay:failure_rate:2026-12-17')->sole();
        $this->assertSame(['open', 'critical', 2, 'razorpay'], [$alert->status, $alert->severity, $alert->occurrences, $alert->provider]);
        $this->assertSame(1, AccountAnalyticsAlert::query()->count());

        $this->seedDay('2026-12-17', ['payments.captured_count' => 38, 'payments.failed_count' => 2, 'payments.attempted_count' => 40]);
        $this->provider()->evaluateAlerts($this->settings(), $alerts);
        $this->assertSame('resolved', $alert->refresh()->status);
    }

    public function test_the_failure_alert_needs_the_minimum_number_of_attempts(): void
    {
        $this->seedDay('2026-12-17', ['payments.captured_count' => 0, 'payments.failed_count' => 5, 'payments.attempted_count' => 5]);

        $this->provider()->evaluateAlerts($this->settings(), app(AlertService::class));

        $this->assertSame(0, AccountAnalyticsAlert::query()->count());
    }

    public function test_an_old_day_alert_is_closed_on_the_next_evaluation(): void
    {
        $alerts = app(AlertService::class);
        $alerts->raise('razorpay', 'failure_rate', 'razorpay:failure_rate:2026-12-01', 'warning', 'Old', 'Old');

        $this->provider()->evaluateAlerts($this->settings(), $alerts);

        $this->assertSame('resolved', AccountAnalyticsAlert::query()->where('dedupe_key', 'razorpay:failure_rate:2026-12-01')->value('status'));
    }

    public function test_unusual_refunds_alert_by_share_of_volume_and_dedupes(): void
    {
        $alerts = app(AlertService::class);
        $this->seedDay('2026-12-17', ['payments.captured_paise' => 100000, 'refunds.processed.count' => 6, 'refunds.processed.paise' => 30000, 'refunds.pending.count' => 0]);

        $this->provider()->evaluateAlerts($this->settings(), $alerts);
        $this->provider()->evaluateAlerts($this->settings(), $alerts);

        $alert = AccountAnalyticsAlert::query()->where('dedupe_key', 'razorpay:unusual_refunds:2026-12-17')->sole();
        $this->assertSame([2, 'open', 'unusual_refunds'], [$alert->occurrences, $alert->status, $alert->rule]);
        $this->assertSame(1, AccountAnalyticsAlert::query()->count());
    }

    public function test_unusual_refunds_alert_by_count_against_the_trailing_mean_only_with_history(): void
    {
        $alerts = app(AlertService::class);
        // Share is tiny (0.1%), so only the count rule can fire.
        $this->seedDay('2026-12-17', ['payments.captured_paise' => 100000000, 'refunds.processed.count' => 6, 'refunds.processed.paise' => 100000]);

        $this->provider()->evaluateAlerts($this->settings(), $alerts);
        $this->assertSame(0, AccountAnalyticsAlert::query()->count(), 'No history: the mean is unknown.');

        foreach (['2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13'] as $date) {
            $this->seedDay($date, ['payments.captured_paise' => 1000, 'refunds.processed.count' => 1]);
        }
        $this->provider()->evaluateAlerts($this->settings(), $alerts);
        $this->assertSame(1, AccountAnalyticsAlert::query()->where('dedupe_key', 'razorpay:unusual_refunds:2026-12-17')->where('status', 'open')->count());

        // A busier history (mean 3) makes 6 refunds ordinary again: 6 is not above 3 x 3.
        foreach (['2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13'] as $date) {
            $this->seedDay($date, ['payments.captured_paise' => 1000, 'refunds.processed.count' => 3]);
        }
        $this->provider()->evaluateAlerts($this->settings(), $alerts);
        $this->assertSame('resolved', AccountAnalyticsAlert::query()->where('dedupe_key', 'razorpay:unusual_refunds:2026-12-17')->value('status'));
    }

    public function test_overview_metrics_have_correct_kinds_sources_and_reasons(): void
    {
        $period = Period::fromInput('today');
        $empty = collect($this->provider()->overview($period, $this->settings()))->keyBy('key');
        $this->assertNull($empty['razorpay.volume']['value']);
        $this->assertSame('No Razorpay data has been synced for this period yet.', $empty['razorpay.volume']['unavailableReason']);

        $this->seedDay('2026-12-17', [
            'payments.captured_paise' => 35000, 'payments.captured_count' => 3, 'payments.failed_count' => 1, 'payments.fee_paise' => 826, 'payments.tax_paise' => 126,
            'payments.fee_known_count' => 3, 'refunds.processed.paise' => 5000,
        ]);
        $metrics = collect($this->provider()->overview($period, $this->settings()))->keyBy('key');

        $volume = $metrics['razorpay.volume'];
        $this->assertSame([35000, 'paise', 'provider', 'revenue'], [$volume['value'], $volume['unit'], $volume['source'], $volume['kind']]);
        $this->assertSame(30000, $metrics['razorpay.net_volume']['value']);
        $fees = $metrics['razorpay.fees'];
        $this->assertSame([826, 'billed', 'expense'], [$fees['value'], $fees['source'], $fees['kind']]);
        $this->assertSame(75.0, $metrics['razorpay.success_rate']['value']);
        $this->assertArrayNotHasKey('razorpay.tax', $metrics->all());
    }

    public function test_a_fee_the_api_did_not_report_is_unavailable_not_zero(): void
    {
        $this->seedDay('2026-12-17', ['payments.captured_paise' => 1000, 'payments.captured_count' => 1, 'payments.fee_known_count' => 0]);

        $fees = collect($this->provider()->overview(Period::fromInput('today'), $this->settings()))->firstWhere('key', 'razorpay.fees');

        $this->assertNull($fees['value']);
        $this->assertSame('Razorpay reported no fee on these payments.', $fees['unavailableReason']);
    }

    public function test_the_tab_matches_the_frontend_contract_and_reconciles_with_local_purchases(): void
    {
        $admin = $this->loginWithPermissions(['accounts_analytics.view']);
        $this->seedDay('2026-12-17', [
            'payments.captured_paise' => 15000, 'payments.captured_count' => 2, 'payments.failed_count' => 1, 'payments.attempted_count' => 3, 'payments.fee_paise' => 354,
            'payments.tax_paise' => 54, 'payments.fee_known_count' => 2, 'payments.method.upi.count' => 2, 'payments.method.upi.paise' => 15000, 'payments.status.captured' => 2,
            'payments.status.failed' => 1, 'refunds.processed.count' => 1, 'refunds.processed.paise' => 500, 'settlements.count' => 1, 'settlements.paise' => 9000,
            'settlements.fees_paise' => 100, 'settlements.tax_paise' => 18, 'settlements.status.processed' => 1,
        ]);
        $user = $this->member();
        // 08:00 IST on the 17th (02:30 UTC), test mode, credited.
        $this->purchase($user, ['amount_minor' => 10000, 'mode' => 'test', 'paid_at' => CarbonImmutable::parse('2026-12-17 08:00:00', 'Asia/Kolkata')->utc()]);
        $this->purchase($user, ['amount_minor' => 77700, 'mode' => 'live', 'paid_at' => CarbonImmutable::parse('2026-12-17 08:00:00', 'Asia/Kolkata')->utc()]);
        $this->purchase($user, ['amount_minor' => 55500, 'mode' => 'test', 'status' => CoinPurchase::FAILED, 'paid_at' => null]);
        // 03:00 IST on the 16th: not synced, so no API figure and no difference.
        $this->purchase($user, ['amount_minor' => 4000, 'mode' => 'test', 'paid_at' => CarbonImmutable::parse('2026-12-16 03:00:00', 'Asia/Kolkata')->utc()]);

        $tab = $this->provider()->tab(Period::fromInput('last_7_days'), $this->settings(), $admin, []);

        $this->assertSame(['settings', 'mode', 'dataThrough', 'currency', 'metrics', 'daily', 'byMethod', 'byStatus', 'refunds', 'settlements', 'reconciliation', 'transactions'], array_keys($tab));
        $this->assertSame(['test', '2026-12-17', 'INR'], [$tab['mode'], $tab['dataThrough'], $tab['currency']]);
        $this->assertCount(7, $tab['daily']);
        $this->assertSame(['date', 'capturedPaise', 'capturedCount', 'failedCount', 'attemptedCount', 'refundsProcessedPaise', 'feePaise', 'taxPaise'], array_keys($tab['daily'][6]));
        $this->assertSame([['method' => 'upi', 'count' => 2, 'amountPaise' => 15000]], $tab['byMethod']);
        $this->assertSame([['status' => 'captured', 'count' => 2], ['status' => 'failed', 'count' => 1]], $tab['byStatus']);
        $this->assertSame([['status' => 'processed', 'count' => 1, 'amountPaise' => 500]], $tab['refunds']);
        $this->assertSame(['count' => 1, 'amountPaise' => 9000, 'feesPaise' => 100, 'taxPaise' => 18, 'byStatus' => [['status' => 'processed', 'count' => 1]]], $tab['settlements']);
        $this->assertSame(['endpoint', 'statuses', 'methods', 'maxDays', 'cap'], array_keys($tab['transactions']));
        $this->assertSame('/admin/accounts-analytics/razorpay/transactions', $tab['transactions']['endpoint']);
        $this->assertSame(31, $tab['transactions']['maxDays']);

        $this->assertSame([
            ['date' => '2026-12-16', 'apiCapturedPaise' => null, 'apiCapturedCount' => null, 'appPaidPaise' => 4000, 'appPaidCount' => 1, 'diffPaise' => null, 'diffCount' => null],
            ['date' => '2026-12-17', 'apiCapturedPaise' => 15000, 'apiCapturedCount' => 2, 'appPaidPaise' => 10000, 'appPaidCount' => 1, 'diffPaise' => 5000, 'diffCount' => 1],
        ], $tab['reconciliation']['rows']);
        // The unsynced 16th (4000 paise) is in neither header total, so the totals subtract to diffPaise.
        $this->assertSame(['apiCapturedPaise' => 15000, 'appPaidPaise' => 10000, 'diffPaise' => 5000], $tab['reconciliation']['totals']);
        $totals = $tab['reconciliation']['totals'];
        $this->assertSame($totals['diffPaise'], $totals['apiCapturedPaise'] - $totals['appPaidPaise']);
        $this->assertNotSame('', $tab['reconciliation']['note']);

        $volume = collect($tab['metrics'])->firstWhere('key', 'razorpay.volume');
        $this->assertSame(15000, $volume['value']);
    }

    public function test_the_page_renders_the_razorpay_tab_and_no_secret_reaches_the_props(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        $this->seedDay('2026-12-17', ['payments.captured_paise' => 100, 'payments.captured_count' => 1]);
        Http::fake();

        $response = $this->get('/admin/accounts-analytics?tab=razorpay&preset=last_7_days');

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('tab', 'razorpay')->where('overview', null)
            ->where('razorpay.mode', 'test')
            ->where('razorpay.settings.config.resync_days', 3)
            ->has('razorpay.daily', 7)
            ->where('providers.0.provider', 'razorpay')->where('providers.0.mode', 'test'));
        $this->assertStringNotContainsString(self::SECRET, (string) $response->getContent());
        $this->assertStringNotContainsString('rzp_test_abc123', (string) $response->getContent());
        Http::assertNothingSent();
    }

    public function test_the_overview_renders_revenue_and_the_daily_series_without_calling_razorpay(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        Http::fake();
        $this->seedDay('2026-12-17', ['payments.captured_paise' => 12300, 'payments.captured_count' => 1, 'payments.fee_paise' => 100, 'payments.fee_known_count' => 1]);

        $this->get('/admin/accounts-analytics?preset=today')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('overview.revenue.0.key', 'razorpay.volume')->where('overview.revenue.0.value', 12300)
            ->where('overview.billed.0.key', 'razorpay.fees')
            ->where('overview.dailyRevenue.0', ['date' => '2026-12-17', 'capturedPaise' => 12300]));
        Http::assertNothingSent();
    }

    public function test_config_rules_validate_the_razorpay_settings(): void
    {
        $rules = collect($this->provider()->configRules())->mapWithKeys(fn ($rule, $key): array => ['config.'.$key => $rule])->all();
        $valid = validator(['config' => ['backfill_days' => 30, 'failure_rate_pct' => 25.5]], $rules);
        $invalid = validator(['config' => ['backfill_days' => 0, 'failure_rate_pct' => 500, 'resync_days' => 'x']], $rules);

        $this->assertTrue($valid->passes());
        $this->assertEqualsCanonicalizing(['config.backfill_days', 'config.failure_rate_pct', 'config.resync_days'], array_keys($invalid->errors()->toArray()));
    }

    public function test_a_queued_sync_runs_the_whole_pipeline_with_get_requests_only(): void
    {
        $this->fakeRazorpay(array_merge(
            array_map(fn (int $i): array => $this->payment('pay_ok'.$i, '2026-12-17 09:00:00', 'captured', 1000), range(1, 10)),
            array_map(fn (int $i): array => $this->payment('pay_bad'.$i, '2026-12-17 09:30:00', 'failed', 1000, 'card'), range(1, 30)),
        ));

        $admin = $this->loginWithPermissions(['accounts_analytics.manage']);
        app(AccountsAnalyticsSettingsService::class)->update('razorpay', true, ['backfill_days' => 1], $admin);

        $result = app(AccountsAnalyticsSyncService::class)->request('razorpay', 'command', null, 1);

        $this->assertFalse($result['alreadyRunning']);
        $log = $result['log']->refresh();
        $this->assertSame('succeeded', $log->status);
        $this->assertSame(3, $log->api_calls);
        $this->assertNotNull(AccountAnalyticsAlert::query()->where('dedupe_key', 'razorpay:failure_rate:2026-12-17')->first());
        $this->assertSame('test', app(AccountsAnalyticsSettingsService::class)->for('razorpay')->state['mode']);
        $this->assertOnlyReadRequests();
        $this->assertNoWriteRequests();
    }

    public function test_exports_are_audited_and_the_transactions_csv_is_masked(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view', 'exports.create']);
        $this->seedDay('2026-12-17', ['payments.captured_paise' => 15000, 'payments.captured_count' => 2]);
        $this->fakeRazorpay([$this->payment('pay_1', '2026-12-17 09:00:00', 'captured', 10000)]);

        $daily = $this->post('/admin/accounts-analytics/export', ['dataset' => 'razorpay_daily', 'preset' => 'last_7_days', 'reason' => 'Month close']);
        $daily->assertOk();
        $lines = explode("\r\n", trim($daily->streamedContent()));
        $this->assertStringStartsWith('date,mode,captured_paise,captured_count', $lines[0]);
        $this->assertStringStartsWith('2026-12-17,test,15000,2,', $lines[1]);

        $recon = $this->post('/admin/accounts-analytics/export', ['dataset' => 'razorpay_reconciliation', 'preset' => 'last_7_days', 'reason' => 'Month close']);
        $this->assertStringStartsWith('date,api_captured_paise', explode("\r\n", $recon->streamedContent())[0]);

        $tx = $this->post('/admin/accounts-analytics/export', ['dataset' => 'razorpay_transactions', 'preset' => 'last_7_days', 'reason' => 'Month close']);
        $tx->assertOk();
        $csv = $tx->streamedContent();
        $this->assertStringContainsString('pay_1', $csv);
        $this->assertStringContainsString('j***@example.com', $csv);
        $this->assertStringContainsString('••••••••3210', $csv);
        $this->assertStringNotContainsString('jane.doe', $csv);
        $this->assertStringNotContainsString('9876543210', $csv);
        $this->assertSame(3, AdminAuditLog::query()->where('action', 'accounts_analytics.exported')->count());
        $this->assertOnlyReadRequests();
    }

    public function test_the_transactions_export_refuses_a_range_over_the_live_limit(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view', 'exports.create']);
        Http::fake(['*' => Http::response(['entity' => 'collection', 'items' => []])]);

        $this->post('/admin/accounts-analytics/export', ['dataset' => 'razorpay_transactions', 'preset' => 'last_30_days', 'reason' => 'x'])->assertOk();
        Http::assertSentCount(1);

        $this->post('/admin/accounts-analytics/export', ['dataset' => 'razorpay_transactions', 'preset' => 'this_year', 'reason' => 'x'])->assertStatus(422);
        Http::assertSentCount(1);
    }

    public function test_export_needs_the_exports_permission(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);

        $this->post('/admin/accounts-analytics/export', ['dataset' => 'razorpay_daily', 'preset' => 'last_7_days', 'reason' => 'x'])->assertForbidden();
    }
}
