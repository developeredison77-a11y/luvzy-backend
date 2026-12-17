<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\AdminUser;
use App\Services\Admin\AccountsAnalytics\AlertService;
use App\Services\Admin\AccountsAnalytics\Contracts\AnalyticsProvider;
use App\Services\Admin\AccountsAnalytics\Contracts\ProvidesOverviewSeries;
use App\Services\Admin\AccountsAnalytics\Support\Metric;
use App\Services\Admin\AccountsAnalytics\Support\Period;
use App\Services\Admin\AccountsAnalytics\Support\ProviderNotConfigured;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSettings;
use App\Services\Admin\AccountsAnalytics\Support\SyncContext;
use App\Services\Admin\AccountsAnalytics\Support\SyncResult;
use RuntimeException;

/** Test double: behaviour is steered through static switches, reset with reset(). */
final class FakeAnalyticsProvider implements AnalyticsProvider, ProvidesOverviewSeries
{
    /** @var list<string> */
    public static array $issues = [];

    /** @var callable|null fn(SyncContext): SyncResult */
    public static $onSync = null;

    public static int $syncCalls = 0;

    public static bool $alertsEvaluated = false;

    public static function reset(): void
    {
        self::$issues = [];
        self::$onSync = null;
        self::$syncCalls = 0;
        self::$alertsEvaluated = false;
    }

    public function key(): string
    {
        return 'fake';
    }

    public function label(): string
    {
        return 'Fake';
    }

    public function configurationIssues(): array
    {
        return self::$issues;
    }

    public function defaultConfig(): array
    {
        return ['threshold' => 10, 'ratios' => ['a' => 1, 'b' => 2], 'levels' => [50, 75]];
    }

    public function configRules(): array
    {
        return ['threshold' => ['sometimes', 'integer', 'min:1', 'max:1000'], 'ratios' => ['sometimes', 'array'], 'ratios.a' => ['sometimes', 'numeric'], 'levels' => ['sometimes', 'array'], 'levels.*' => ['integer']];
    }

    public function scope(): string
    {
        return 'test';
    }

    public function sync(SyncContext $ctx): SyncResult
    {
        self::$syncCalls++;
        if (self::$issues !== []) {
            throw new ProviderNotConfigured;
        }
        if (self::$onSync !== null) {
            return (self::$onSync)($ctx);
        }

        return new SyncResult('succeeded', '2026-12-01', '2026-12-17', 5, 1, 3, ['note' => 1], ['mode' => 'test', 'seen' => true]);
    }

    public function evaluateAlerts(ProviderSettings $settings, AlertService $alerts): void
    {
        self::$alertsEvaluated = true;
    }

    public function overview(Period $period, ProviderSettings $settings): array
    {
        return [
            Metric::make('fake.revenue', 'Revenue', 100, 'paise', 'provider', 'revenue'),
            Metric::make('fake.fee', 'Fees', 5, 'paise', 'billed', 'expense'),
            Metric::make('fake.est', 'Estimate', null, 'usd', 'estimate', 'expense', null, 'No rate set'),
            Metric::make('fake.balance', 'Balance', 9, 'inr', 'provider', 'balance'),
            Metric::make('fake.calls', 'Calls', 2, 'count', 'app', 'activity'),
        ];
    }

    public function overviewSeries(Period $period): array
    {
        return ['capturedPaise' => [$period->fromDate() => 700]];
    }

    public function tab(Period $period, ProviderSettings $settings, AdminUser $admin, array $filters): array
    {
        return ['settings' => $settings->toArray(), 'filters' => $filters];
    }

    public function exportDatasets(): array
    {
        return ['fake_daily' => 'Fake daily'];
    }

    public function exportRows(string $dataset, Period $period, AdminUser $admin): array
    {
        if ($dataset !== 'fake_daily') {
            throw new RuntimeException('unknown');
        }

        return ['headers' => ['date', 'note', 'value'], 'rows' => (function () use ($period) {
            foreach ($period->dates() as $date) {
                yield [$date, '=SUM(1)', -5];
            }
        })()];
    }
}
