<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics;

use App\Services\Admin\AccountsAnalytics\Contracts\ProvidesOverviewSeries;
use App\Services\Admin\AccountsAnalytics\Support\Period;
use Illuminate\Support\Facades\Log;
use Throwable;

/** The Overview tab: every provider's headline metrics sorted into the five groups of the contract. */
final class AccountsAnalyticsOverviewService
{
    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly AccountsAnalyticsSettingsService $settings,
    ) {}

    /** @return array<string, mixed> */
    public function build(Period $period): array
    {
        $groups = ['revenue' => [], 'billed' => [], 'estimates' => [], 'usage' => [], 'balances' => []];
        $series = [];

        foreach ($this->registry->all() as $provider) {
            try {
                $settings = $this->settings->for($provider->key());
                foreach ($provider->overview($period, $settings) as $metric) {
                    $groups[$this->group($metric)][] = $metric;
                }
                if ($provider instanceof ProvidesOverviewSeries) {
                    foreach ($provider->overviewSeries($period) as $name => $byDate) {
                        $series[$name] = $byDate;
                    }
                }
            } catch (Throwable $e) {
                // One broken provider must not blank the whole page.
                Log::warning('Accounts analytics overview failed for a provider.', ['provider' => $provider->key(), 'exception' => $e::class]);
            }
        }

        // A day that was never synced is null (a gap in the chart), never a made-up zero.
        $dailyRevenue = [];
        $dailyUsage = [];
        foreach ($period->dates() as $date) {
            $dailyRevenue[] = [
                'date' => $date,
                'capturedPaise' => isset($series['capturedPaise'][$date]) ? (int) $series['capturedPaise'][$date] : null,
            ];
            $dailyUsage[] = [
                'date' => $date,
                // App-recorded SMS data is complete, so a day without rows is a real 0 while the provider reports the series.
                'smsSent' => isset($series['smsSent']) ? (int) ($series['smsSent'][$date] ?? 0) : null,
                'agoraStandardMinutes' => isset($series['agoraStandardMinutes'][$date]) ? (float) $series['agoraStandardMinutes'][$date] : null,
            ];
        }

        return $groups + ['dailyRevenue' => $dailyRevenue, 'dailyUsage' => $dailyUsage];
    }

    /** @param  array<string, mixed>  $metric */
    private function group(array $metric): string
    {
        return match (true) {
            ($metric['kind'] ?? null) === 'balance' => 'balances',
            ($metric['source'] ?? null) === 'billed' => 'billed',
            ($metric['source'] ?? null) === 'estimate' => 'estimates',
            ($metric['kind'] ?? null) === 'revenue' => 'revenue',
            default => 'usage',
        };
    }
}
