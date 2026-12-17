<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Agora;

use App\Models\AccountAnalyticsSnapshot;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsSettingsService;
use App\Services\Admin\AccountsAnalytics\AlertService;
use App\Services\Admin\AccountsAnalytics\Contracts\AnalyticsProvider;
use App\Services\Admin\AccountsAnalytics\Contracts\ProvidesOverviewSeries;
use App\Services\Admin\AccountsAnalytics\SnapshotService;
use App\Services\Admin\AccountsAnalytics\Support\IstDate;
use App\Services\Admin\AccountsAnalytics\Support\Metric;
use App\Services\Admin\AccountsAnalytics\Support\Period;
use App\Services\Admin\AccountsAnalytics\Support\ProviderNotConfigured;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSettings;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSyncException;
use App\Services\Admin\AccountsAnalytics\Support\SyncContext;
use App\Services\Admin\AccountsAnalytics\Support\SyncResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Agora usage analytics. Provider data (usage seconds per field, UTC days) comes from the Agora Console usage API and is
 * stored as daily snapshots. Standard minutes, list value and billable minutes are ESTIMATES built from configuration
 * (tier map, ratios, prices): Agora has no billing or remaining-quota API. App call activity (`call_sessions`) is a
 * separate "app" source and is never mixed into the provider figures.
 */
final class AgoraAnalyticsProvider implements AnalyticsProvider, ProvidesOverviewSeries
{
    private const PROVIDER = 'agora';

    private const FIRST_RUN_DAYS = 90;

    private const RESYNC_DAYS = 35;

    private const TIER_KEYS = ['audio' => 'audio', 'hd' => 'hd', 'fhd' => 'fhd', '2k' => 'k2', '2k_plus' => 'k2Plus'];

    public function __construct(
        private readonly AgoraAnalyticsClient $client,
        private readonly SnapshotService $snapshots,
    ) {}

    public function key(): string
    {
        return self::PROVIDER;
    }

    public function label(): string
    {
        return 'Agora';
    }

    public function configurationIssues(): array
    {
        return $this->client->configurationIssues();
    }

    public function defaultConfig(): array
    {
        return [
            'package' => 'free',
            'free_minutes_per_month' => 10000,
            'standard_ratios' => ['audio' => 1, 'hd' => 4, 'fhd' => 9, '2k' => 16, '2k_plus' => 36],
            'prices_usd_per_1000' => ['audio' => 0.99, 'hd' => 3.99, 'fhd' => 8.99, '2k' => 15.99, '2k_plus' => 35.99],
            'overage_usd_per_1000_standard' => 0.99,
            'field_tier_map' => [
                'durationAudioAll' => 'audio',
                'durationVideoHd' => 'hd',
                'durationVideoHdp' => 'fhd',
                'durationVideo1080P' => 'fhd',
                'durationVideo2K' => '2k',
                'durationVideo4K' => '2k_plus',
            ],
            'usd_to_inr' => null,
            'quota_alert_thresholds' => [50, 75, 90, 100],
        ];
    }

    public function configRules(): array
    {
        $rules = [
            'package' => ['sometimes', 'string', Rule::in(['free', 'paid'])],
            'free_minutes_per_month' => ['sometimes', 'numeric', 'min:0', 'max:100000000'],
            'standard_ratios' => ['sometimes', 'array'],
            'prices_usd_per_1000' => ['sometimes', 'array'],
            'overage_usd_per_1000_standard' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'field_tier_map' => ['sometimes', 'array', 'max:30', static function (string $attribute, mixed $value, \Closure $fail): void {
                foreach (array_keys((array) $value) as $name) {
                    if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,59}$/', (string) $name) !== 1) {
                        $fail('The usage field names may only use letters, digits and underscores.');

                        return;
                    }
                }
            }],
            'field_tier_map.*' => ['string', Rule::in(AgoraUsageCalculator::TIERS)],
            'usd_to_inr' => ['sometimes', 'nullable', 'numeric', 'min:0.0001', 'max:100000'],
            'quota_alert_thresholds' => ['sometimes', 'array', 'max:8'],
            'quota_alert_thresholds.*' => ['integer', 'min:1', 'max:1000'],
        ];
        foreach (AgoraUsageCalculator::TIERS as $tier) {
            $rules['standard_ratios.'.$tier] = ['sometimes', 'numeric', 'min:0', 'max:1000'];
            $rules['prices_usd_per_1000.'.$tier] = ['sometimes', 'numeric', 'min:0', 'max:100000'];
        }

        return $rules;
    }

    public function scope(): string
    {
        return $this->scopeOf($this->settings());
    }

    // ---------------------------------------------------------------- sync

    public function sync(SyncContext $ctx): SyncResult
    {
        if ($this->client->configurationIssues() !== []) {
            throw new ProviderNotConfigured('Agora RESTful credentials or the App ID are not configured.');
        }

        $apiCalls = 0;
        $state = $ctx->settings->state;
        $project = $this->cachedProject($state);
        $appId = $this->client->appId();
        $last4 = substr($appId, -4);
        if ($project === null || $project['app_id_last4'] !== $last4) {
            $apiCalls++;
            $match = null;
            foreach ($this->client->projects() as $candidate) {
                if ($candidate['vendor_key'] !== '' && hash_equals($candidate['vendor_key'], $appId)) {
                    $match = $candidate;
                    break;
                }
            }
            if ($match === null) {
                throw new ProviderSyncException('project_not_found', 'No Agora project matches the configured App ID.');
            }
            $project = ['id' => $match['id'], 'name' => $match['name'], 'app_id_last4' => $last4];
        }

        $today = CarbonImmutable::now('UTC')->startOfDay();
        $backfilled = is_string($state['backfilled_from'] ?? null) ? $state['backfilled_from'] : null;
        $days = $ctx->days ?? ($backfilled === null ? self::FIRST_RUN_DAYS : self::RESYNC_DAYS);
        $from = $today->subDays(max(1, min(366, $days)) - 1);

        // Newest month first, so a run that runs out of time still has the recent data.
        $chunks = [];
        for ($end = $today; $end->greaterThanOrEqualTo($from);) {
            $start = $end->startOfMonth()->greaterThan($from) ? $end->startOfMonth() : $from;
            $chunks[] = [$start, $end];
            $end = $start->subDay();
        }

        $records = 0;
        $written = 0;
        $done = 0;
        $earliest = null;
        foreach ($chunks as [$start, $end]) {
            if (! $ctx->hasTimeLeft()) {
                break;
            }
            $apiCalls++;
            $payload = $this->client->usage($project['id'], $start->toDateString(), $end->toDateString());
            foreach ($payload['usages'] as $row) {
                $written += $this->snapshots->replaceDay(self::PROVIDER, $project['id'], $row['date'], 'provider', $this->snapshotMetrics($row['usage'], $payload['meta']));
                $records++;
            }
            $done++;
            $earliest = $start->toDateString();
        }

        $partial = $done < count($chunks);
        $patch = ['project' => $project];
        if (! $partial && $ctx->days === null) {
            $patch['backfilled_from'] = $backfilled === null || $backfilled > $from->toDateString() ? $from->toDateString() : $backfilled;
        }

        return new SyncResult(
            status: $partial ? 'partial' : 'succeeded',
            windowFrom: $earliest,
            windowTo: $done > 0 ? $today->toDateString() : null,
            recordsFetched: $records,
            apiCalls: $apiCalls,
            snapshotsWritten: $written,
            meta: ['chunks_done' => $done, 'chunks_total' => count($chunks)],
            statePatch: $patch,
        );
    }

    /**
     * @param  array<string, float>  $usage
     * @param  array<string, mixed>  $meta
     * @return array<string, array{value: float, unit: string, meta: array<string, mixed>}>
     */
    private function snapshotMetrics(array $usage, array $meta): array
    {
        $metrics = [];
        foreach ($usage as $field => $value) {
            $info = is_array($meta[$field] ?? null) ? $meta[$field] : [];
            $rawUnit = is_string($info['unit'] ?? null) ? mb_substr($info['unit'], 0, 20) : 'second';
            $label = $info['en'] ?? $info['label'] ?? null;
            $seconds = AgoraUsageCalculator::toSeconds($value, $rawUnit);
            $metrics['usage.'.$field] = [
                'value' => $seconds ?? $value,
                'unit' => $seconds === null ? 'raw' : 'seconds',
                'meta' => ['label' => is_string($label) ? mb_substr($label, 0, 80) : $field, 'raw_unit' => $rawUnit],
            ];
        }

        return $metrics;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{id: string, name: string, app_id_last4: string}|null
     */
    private function cachedProject(array $state): ?array
    {
        $project = $state['project'] ?? null;
        if (! is_array($project) || ! is_string($project['id'] ?? null) || $project['id'] === '') {
            return null;
        }

        return ['id' => $project['id'], 'name' => (string) ($project['name'] ?? ''), 'app_id_last4' => (string) ($project['app_id_last4'] ?? '')];
    }

    // ---------------------------------------------------------------- alerts

    public function evaluateAlerts(ProviderSettings $settings, AlertService $alerts): void
    {
        $cfg = $this->config($settings->config);
        $scope = $this->scopeOf($settings);
        $now = CarbonImmutable::now('UTC');
        $month = $now->format('Y-m');
        $keep = [];

        if ($cfg['package'] === 'free' && $cfg['free'] > 0 && $scope !== '') {
            $used = array_sum(array_column($this->dailyTiers($scope, $now->startOfMonth()->toDateString(), $now->toDateString(), $cfg), 'standard'));
            $percent = $used / $cfg['free'] * 100;
            foreach ($cfg['thresholds'] as $threshold) {
                if ($percent < $threshold) {
                    continue;
                }
                $key = 'agora:quota:'.$threshold.':'.$month;
                $keep[] = $key;
                $alerts->raise(
                    self::PROVIDER, 'quota', $key,
                    $threshold >= 100 ? 'critical' : ($threshold >= 75 ? 'warning' : 'info'),
                    'Agora free quota at '.$threshold.'%',
                    sprintf('Estimated %s of %s free standard minutes used in %s (UTC). Estimate from usage data and configured ratios, not Agora billing.', number_format($used, 1), number_format($cfg['free']), $month),
                    ['threshold' => $threshold, 'percent' => round($percent, 2), 'used_standard_minutes' => round($used, 2), 'free_minutes' => $cfg['free']],
                );
            }
        }

        // Earlier months, thresholds no longer reached and a paid package all resolve.
        $alerts->resolveWhere(self::PROVIDER, 'quota', $keep);
    }

    // ---------------------------------------------------------------- overview

    public function overview(Period $period, ProviderSettings $settings): array
    {
        $cfg = $this->config($settings->config);
        $scope = $this->scopeOf($settings);
        $est = $this->estimates($scope, $period, $cfg);
        $quota = $this->quota($scope, $cfg);
        $calls = $this->callTotals($period);
        $none = 'No Agora usage has been synced for this period.';

        return [
            Metric::make('agora.minutes.total', 'Agora usage', $est['hasData'] ? round($est['totalMinutes'], 2) : null, 'minutes', 'provider', 'usage', 'Agora UTC days, all tiers.', $est['hasData'] ? null : $none),
            Metric::make('agora.standard_minutes', 'Agora standard minutes', $est['hasData'] ? round($est['standard'], 2) : null, 'standard_minutes', 'estimate', 'usage', 'Estimate from configured ratios.', $est['hasData'] ? null : $none),
            Metric::make('agora.quota_percent', 'Agora free quota used', $quota['percent'], 'percent', 'estimate', 'rate', 'Estimate, current UTC month.', $quota['percent'] === null ? $this->quotaReason($cfg, $quota) : null),
            Metric::make('agora.list_value_usd', 'Agora usage at list price', $est['hasData'] ? round($est['listUsd'], 2) : null, 'usd', 'estimate', 'expense', 'Estimate at list prices, before free minutes.', $est['hasData'] ? null : $none),
            $this->billedMetric(),
            Metric::make('agora.app_calls', 'App calls', $calls['total'], 'count', 'app', 'activity', 'From LUVZY call records (IST days).'),
        ];
    }

    public function overviewSeries(Period $period): array
    {
        $settings = $this->settings();
        $series = [];
        foreach ($this->dailyTiers($this->scopeOf($settings), $period->fromDate(), $period->toDate(), $this->config($settings->config)) as $date => $row) {
            $series[$date] = round($row['standard'], 2);
        }

        return ['agoraStandardMinutes' => $series];
    }

    // ---------------------------------------------------------------- tab

    public function tab(Period $period, ProviderSettings $settings, AdminUser $admin, array $filters): array
    {
        $cfg = $this->config($settings->config);
        $scope = $this->scopeOf($settings);
        $project = $this->cachedProject($settings->state);
        $est = $this->estimates($scope, $period, $cfg);
        $quota = $this->quota($scope, $cfg);
        $none = 'No Agora usage has been synced for this period.';
        $dataThrough = $scope === '' ? null : $this->snapshots->latestDate(self::PROVIDER, $scope, 'usage.');

        $usage = [];
        $labels = ['audio' => 'Audio', 'hd' => 'HD video', 'fhd' => 'Full HD video', '2k' => '2K video', '2k_plus' => '2K+ video'];
        foreach ($labels as $tier => $label) {
            $usage[] = Metric::make('agora.minutes.'.$tier, $label.' minutes', $est['hasData'] ? round($est['tiers'][$tier], 2) : null, 'minutes', 'provider', 'usage', null, $est['hasData'] ? null : $none);
        }
        if ($est['tiers'][AgoraUsageCalculator::UNMAPPED] > 0) {
            $usage[] = Metric::make('agora.minutes.unmapped', 'Unmapped minutes', round($est['tiers'][AgoraUsageCalculator::UNMAPPED], 2), 'minutes', 'provider', 'usage', 'Usage fields without a tier in settings.');
        }
        $usage[] = Metric::make('agora.minutes.total', 'Total minutes', $est['hasData'] ? round($est['totalMinutes'], 2) : null, 'minutes', 'provider', 'usage', null, $est['hasData'] ? null : $none);

        $estimates = [
            Metric::make('agora.free_minutes', 'Free standard minutes per month', $cfg['package'] === 'free' ? $cfg['free'] : null, 'standard_minutes', 'config', 'usage', 'From settings, not read from Agora.', $cfg['package'] === 'free' ? null : 'The package is set to paid.'),
            Metric::make('agora.standard_minutes', 'Standard minutes', $est['hasData'] ? round($est['standard'], 2) : null, 'standard_minutes', 'estimate', 'usage', 'Tier minutes times the configured ratios.', $est['hasData'] ? null : $none),
            Metric::make('agora.quota_percent', 'Free quota used this month', $quota['percent'], 'percent', 'estimate', 'rate', 'Current UTC month, not the selected period.', $quota['percent'] === null ? $this->quotaReason($cfg, $quota) : null),
            Metric::make('agora.list_value_usd', 'Usage at list price (USD)', $est['hasData'] ? round($est['listUsd'], 2) : null, 'usd', 'estimate', 'expense', 'Configured list prices, before free minutes.', $est['hasData'] ? null : $none),
            $this->inrMetric('agora.list_value_inr', 'Usage at list price (INR)', $est['hasData'] ? $est['listUsd'] : null, $cfg, $est['hasData'] ? null : $none),
            Metric::make('agora.billable_minutes', 'Billable standard minutes after free minutes', $est['billableMinutes'] === null ? null : round($est['billableMinutes'], 2), 'standard_minutes', 'estimate', 'usage', $cfg['package'] === 'free' ? 'Free allowance spent cumulatively per UTC month.' : 'Package is paid: no free allowance applied.', $est['billableMinutes'] === null ? $none : null),
            Metric::make('agora.billable_usd', 'Estimated cost after free minutes (USD)', $est['billableUsd'] === null ? null : round($est['billableUsd'], 2), 'usd', 'estimate', 'expense', 'Billable standard minutes at the configured overage price.', $est['billableUsd'] === null ? $none : null),
            $this->inrMetric('agora.billable_inr', 'Estimated cost after free minutes (INR)', $est['billableUsd'], $cfg, $est['billableUsd'] === null ? $none : null),
            $this->billedMetric(),
        ];

        $calls = $this->callTotals($period);
        $appMinutes = $calls['durationMinutes'];
        $participantMinutes = $appMinutes * 2;
        $ratio = $est['hasData'] && $participantMinutes > 0 ? round($est['totalMinutes'] / $participantMinutes, 4) : null;

        return [
            'settings' => $settings->toArray(),
            'project' => $project === null ? null : ['id' => $project['id'], 'name' => $project['name']],
            'dataThrough' => $dataThrough,
            'quota' => [
                'month' => $quota['month'],
                'applicable' => $cfg['package'] === 'free',
                'freeMinutes' => $cfg['free'],
                'usedStandardMinutes' => $quota['used'] === null ? null : round($quota['used'], 2),
                'percent' => $quota['percent'],
                'remainingMinutes' => $quota['remaining'] === null ? null : round($quota['remaining'], 2),
                'projectedStandardMinutes' => $quota['projected'] === null ? null : round($quota['projected'], 2),
            ],
            'usage' => $usage,
            'estimates' => $estimates,
            'estimateComplete' => $est['complete'],
            'notes' => $this->notes($cfg, $est),
            'daily' => $this->dailyRows($scope, $period, $cfg),
            'calls' => [
                'metrics' => [
                    Metric::make('app.calls.total', 'Calls', $calls['total'], 'count', 'app', 'activity', 'Created in the period (IST days).'),
                    Metric::make('app.calls.completed', 'Completed calls', $calls['completed'], 'count', 'app', 'activity', 'Answered and ended.'),
                    Metric::make('app.calls.audio', 'Audio calls', $calls['audio'], 'count', 'app', 'activity'),
                    Metric::make('app.calls.video', 'Video calls', $calls['video'], 'count', 'app', 'activity'),
                    Metric::make('app.calls.duration', 'Call duration', round($appMinutes, 2), 'minutes', 'app', 'usage', 'Answered to ended, completed calls.'),
                    Metric::make('app.calls.billed_minutes', 'Billed minutes', $calls['billedMinutes'], 'minutes', 'app', 'usage', 'Minutes charged to callers.'),
                    Metric::make('app.calls.coins', 'Coins charged', $calls['coins'], 'count', 'app', 'activity'),
                ],
                'daily' => $this->callDaily($period),
            ],
            'comparison' => [
                'agoraMinutes' => $est['hasData'] ? round($est['totalMinutes'], 2) : null,
                'appParticipantMinutes' => round($participantMinutes, 2),
                'ratio' => $ratio,
                'note' => $est['hasData']
                    ? 'Estimate. Agora minutes (UTC days) divided by app call minutes times 2 participants (IST days). A ratio near 1 means the two sources agree; it is not a billing check.'
                    : 'No Agora usage has been synced for this period, so there is nothing to compare with.',
            ],
        ];
    }

    // ---------------------------------------------------------------- export

    public function exportDatasets(): array
    {
        return [
            'agora_daily' => 'Agora daily usage (minutes per tier, UTC days)',
            'agora_calls_daily' => 'App calls per day (IST days)',
        ];
    }

    public function exportRows(string $dataset, Period $period, AdminUser $admin): array
    {
        if ($dataset === 'agora_daily') {
            $settings = $this->settings();
            $rows = [];
            foreach ($this->dailyTiers($this->scopeOf($settings), $period->fromDate(), $period->toDate(), $this->config($settings->config)) as $date => $row) {
                $rows[] = [$date, ...array_map(static fn (string $tier): float => round($row['tiers'][$tier], 4), [...AgoraUsageCalculator::TIERS, AgoraUsageCalculator::UNMAPPED]), round($row['standard'], 4)];
            }

            return [
                'headers' => ['date_utc', 'audio_minutes', 'hd_minutes', 'fhd_minutes', '2k_minutes', '2k_plus_minutes', 'unmapped_minutes', 'standard_minutes_estimate'],
                'rows' => $rows,
            ];
        }
        if ($dataset === 'agora_calls_daily') {
            $rows = [];
            foreach ($this->callDaily($period) as $row) {
                if ($row['total'] > 0) {
                    $rows[] = [$row['date'], $row['total'], $row['completed'], $row['audio'], $row['video'], $row['durationMinutes'], $row['billedMinutes']];
                }
            }

            return ['headers' => ['date_ist', 'calls', 'completed', 'audio', 'video', 'duration_minutes', 'billed_minutes'], 'rows' => $rows];
        }

        throw new InvalidArgumentException('Unknown Agora export dataset.');
    }

    // ---------------------------------------------------------------- calculations

    private function settings(): ProviderSettings
    {
        return app(AccountsAnalyticsSettingsService::class)->for(self::PROVIDER);
    }

    /**
     * Normalised, type-safe view of the config.
     *
     * @param  array<string, mixed>  $config
     * @return array{package: string, free: float, ratios: array<string, mixed>, prices: array<string, mixed>, overage: float, map: array<string, mixed>, rate: float|null, thresholds: list<int>}
     */
    private function config(array $config): array
    {
        $thresholds = [];
        foreach ((array) ($config['quota_alert_thresholds'] ?? []) as $value) {
            if (is_numeric($value) && (int) $value >= 1 && (int) $value <= 1000) {
                $thresholds[] = (int) $value;
            }
        }
        sort($thresholds);
        $rate = $config['usd_to_inr'] ?? null;

        return [
            'package' => ($config['package'] ?? 'free') === 'paid' ? 'paid' : 'free',
            'free' => max(0.0, (float) ($config['free_minutes_per_month'] ?? 0)),
            'ratios' => (array) ($config['standard_ratios'] ?? []),
            'prices' => (array) ($config['prices_usd_per_1000'] ?? []),
            'overage' => max(0.0, (float) ($config['overage_usd_per_1000_standard'] ?? 0)),
            'map' => (array) ($config['field_tier_map'] ?? []),
            'rate' => is_numeric($rate) && (float) $rate > 0 ? (float) $rate : null,
            'thresholds' => array_values(array_unique($thresholds)),
        ];
    }

    private function scopeOf(ProviderSettings $settings): string
    {
        $project = $this->cachedProject($settings->state);

        return $project === null ? '' : $project['id'];
    }

    /**
     * Per UTC day: minutes per tier and standard minutes, from the synced usage snapshots. Only days with data appear.
     *
     * @param  array<string, mixed>  $cfg
     * @return array<string, array{tiers: array<string, float>, standard: float, raw: bool}>
     */
    private function dailyTiers(string $scope, string $from, string $to, array $cfg): array
    {
        if ($scope === '') {
            return [];
        }
        $byDay = [];
        $raw = [];
        AccountAnalyticsSnapshot::query()
            ->where('provider', self::PROVIDER)->where('scope', $scope)
            ->where('metric', 'like', 'usage.%')
            ->whereBetween('date', [$from, $to])
            ->orderBy('date')
            ->toBase()
            ->get(['date', 'metric', 'value', 'unit'])
            ->each(static function (object $row) use (&$byDay, &$raw): void {
                $date = substr((string) $row->date, 0, 10);
                $byDay[$date] ??= [];
                if ((string) $row->unit === 'seconds') {
                    $byDay[$date][substr((string) $row->metric, 6)] = (float) $row->value;
                } else {
                    $raw[$date] = true;
                }
            });

        $days = [];
        foreach ($byDay as $date => $fields) {
            $tiers = AgoraUsageCalculator::tierMinutes($fields, $cfg['map']);
            $days[$date] = ['tiers' => $tiers, 'standard' => AgoraUsageCalculator::standardMinutes($tiers, $cfg['ratios']), 'raw' => isset($raw[$date])];
        }
        ksort($days);

        return $days;
    }

    /**
     * Period totals and cost estimates (Agora UTC days; the period's dates are applied as UTC dates).
     *
     * @param  array<string, mixed>  $cfg
     * @return array{hasData: bool, tiers: array<string, float>, totalMinutes: float, standard: float, listUsd: float, billableMinutes: float|null, billableUsd: float|null, complete: bool, raw: bool}
     */
    private function estimates(string $scope, Period $period, array $cfg): array
    {
        $days = $this->dailyTiers($scope, $period->fromDate(), $period->toDate(), $cfg);
        $tiers = array_fill_keys([...AgoraUsageCalculator::TIERS, AgoraUsageCalculator::UNMAPPED], 0.0);
        $raw = false;
        foreach ($days as $day) {
            foreach ($day['tiers'] as $tier => $minutes) {
                $tiers[$tier] += $minutes;
            }
            $raw = $raw || $day['raw'];
        }
        $result = [
            'hasData' => $days !== [], 'tiers' => $tiers, 'totalMinutes' => array_sum($tiers),
            'standard' => AgoraUsageCalculator::standardMinutes($tiers, $cfg['ratios']),
            'listUsd' => AgoraUsageCalculator::listValueUsd($tiers, $cfg['prices']),
            'billableMinutes' => null, 'billableUsd' => null, 'complete' => true, 'raw' => $raw,
        ];
        if ($days === []) {
            return $result;
        }

        // The free allowance is spent from the first of each UTC month, so read whole months up to the period end.
        $monthStart = CarbonImmutable::parse($period->fromDate(), 'UTC')->startOfMonth()->toDateString();
        $standard = array_map(static fn (array $day): float => $day['standard'], $this->dailyTiers($scope, $monthStart, $period->toDate(), $cfg));
        $billable = AgoraUsageCalculator::billableStandardMinutes($standard, $cfg['package'] === 'free' ? $cfg['free'] : 0.0, $period->fromDate(), $period->toDate(), $this->dataStart($scope));
        $result['billableMinutes'] = $billable['minutes'];
        $result['billableUsd'] = $billable['minutes'] / 1000 * $cfg['overage'];
        $result['complete'] = $billable['complete'];

        return $result;
    }

    /** Earliest day we hold complete data for: the start of the last full backfill, else the first snapshot. */
    private function dataStart(string $scope): ?string
    {
        $from = $this->settings()->state['backfilled_from'] ?? null;
        if (is_string($from) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1) {
            return $from;
        }
        $first = AccountAnalyticsSnapshot::query()->where('provider', self::PROVIDER)->where('scope', $scope)->where('metric', 'like', 'usage.%')->min('date');

        return $first === null ? null : substr((string) $first, 0, 10);
    }

    /**
     * Free quota of the current UTC month (independent of the selected period).
     *
     * @param  array<string, mixed>  $cfg
     * @return array{month: string, used: float|null, percent: float|null, remaining: float|null, projected: float|null}
     */
    private function quota(string $scope, array $cfg): array
    {
        $now = CarbonImmutable::now('UTC');
        $days = $this->dailyTiers($scope, $now->startOfMonth()->toDateString(), $now->toDateString(), $cfg);
        $out = ['month' => $now->format('Y-m'), 'used' => null, 'percent' => null, 'remaining' => null, 'projected' => null];
        if ($days === []) {
            return $out;
        }
        $used = array_sum(array_column($days, 'standard'));
        $out['used'] = $used;
        $out['projected'] = $used / max(1, $now->day) * $now->daysInMonth;
        if ($cfg['package'] === 'free' && $cfg['free'] > 0) {
            $out['percent'] = round($used / $cfg['free'] * 100, 2);
            $out['remaining'] = max(0.0, $cfg['free'] - $used);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  array<string, mixed>  $quota
     */
    private function quotaReason(array $cfg, array $quota): string
    {
        return $cfg['package'] !== 'free'
            ? 'The package is set to paid, so no free quota applies.'
            : ($quota['used'] === null ? 'No Agora usage has been synced for this month yet.' : 'The free minutes per month are not set.');
    }

    /** @return array<string, mixed> */
    private function billedMetric(): array
    {
        return Metric::make('agora.billed', 'Agora actual billed', null, 'usd', 'billed', 'expense', null, 'Agora has no billing API. See the Agora Console invoice for the real charge.');
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @return array<string, mixed>
     */
    private function inrMetric(string $key, string $label, ?float $usd, array $cfg, ?string $noDataReason): array
    {
        if ($usd === null) {
            return Metric::make($key, $label, null, 'inr', 'estimate', 'expense', null, $noDataReason);
        }
        if ($cfg['rate'] === null) {
            return Metric::make($key, $label, null, 'inr', 'estimate', 'expense', null, 'Set a USD to INR rate in the Agora settings to see rupees.');
        }

        return Metric::make($key, $label, round($usd * $cfg['rate'], 2), 'inr', 'estimate', 'expense', 'USD estimate times the configured rate '.$cfg['rate'].'.');
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  array<string, mixed>  $est
     * @return list<string>
     */
    private function notes(array $cfg, array $est): array
    {
        $notes = [
            'Agora has no billing or remaining-quota API. Standard minutes, list price and billable figures are estimates from usage data and the settings.',
            'Which usage field belongs to which tier is an assumption (Agora does not document it). Edit the field-to-tier map in settings if it is wrong.',
            'Ratios, prices and the free minutes per month are configuration, not values read from Agora.',
            'Agora days and months are UTC. The period dates are applied to Agora days as they are, so the edges can differ from IST by up to a day. Today is partial.',
            'The free quota month is assumed to be the UTC calendar month.',
            'App call figures come from LUVZY call records and are a separate source from Agora usage.',
        ];
        if ($cfg['package'] !== 'free') {
            $notes[] = 'The package is set to paid: no free allowance is applied to the billable estimate.';
        }
        if ($cfg['rate'] === null) {
            $notes[] = 'No USD to INR rate is set, so rupee estimates are unavailable.';
        }
        if ($est['tiers'][AgoraUsageCalculator::UNMAPPED] > 0) {
            $notes[] = 'Some usage fields have no tier in the field-to-tier map. They are shown as unmapped and are left out of standard minutes and prices.';
        }
        if ($est['raw']) {
            $notes[] = 'Some usage values came with a unit other than seconds or minutes and are not converted. They are left out of the figures.';
        }

        return $notes;
    }

    /**
     * One row per period date (UTC dates); null cells where no usage was synced for that day.
     *
     * @param  array<string, mixed>  $cfg
     * @return list<array<string, float|string|null>>
     */
    private function dailyRows(string $scope, Period $period, array $cfg): array
    {
        $days = $this->dailyTiers($scope, $period->fromDate(), $period->toDate(), $cfg);
        $rows = [];
        foreach ($period->dates() as $date) {
            $day = $days[$date] ?? null;
            $row = ['date' => $date];
            foreach (self::TIER_KEYS as $tier => $key) {
                $row[$key] = $day === null ? null : round($day['tiers'][$tier], 2);
            }
            $row['unmapped'] = $day === null ? null : round($day['tiers'][AgoraUsageCalculator::UNMAPPED], 2);
            $row['standard'] = $day === null ? null : round($day['standard'], 2);
            $rows[] = $row;
        }

        return $rows;
    }

    // ---------------------------------------------------------------- app calls

    private function completedSql(): string
    {
        return "(answered_at IS NOT NULL AND ended_at IS NOT NULL AND status = 'ended')";
    }

    private function durationSecondsSql(): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? '((julianday(ended_at) - julianday(answered_at)) * 86400.0)'
            : '(TIMESTAMPDIFF(MICROSECOND, answered_at, ended_at) / 1000000)';
    }

    /** @return list<object> grouped call rows per IST day */
    private function callGroups(Period $period): array
    {
        $done = $this->completedSql();
        $secs = $this->durationSecondsSql();

        return CallSession::query()
            ->whereBetween('created_at', [$period->utcStart(), $period->utcEnd()])
            ->toBase()
            ->selectRaw(IstDate::sql('created_at').' as d, COUNT(*) as total'
                .", SUM(CASE WHEN {$done} THEN 1 ELSE 0 END) as completed"
                .", SUM(CASE WHEN type = 'audio' THEN 1 ELSE 0 END) as audio"
                .", SUM(CASE WHEN type = 'video' THEN 1 ELSE 0 END) as video"
                .", COALESCE(SUM(CASE WHEN {$done} THEN {$secs} ELSE 0 END), 0) as secs"
                .', COALESCE(SUM(billed_minutes), 0) as billed, COALESCE(SUM(coins_charged), 0) as coins')
            ->groupBy('d')->orderBy('d')
            ->get()->all();
    }

    /** @return array{total: int, completed: int, audio: int, video: int, durationMinutes: float, billedMinutes: int, coins: int} */
    private function callTotals(Period $period): array
    {
        $totals = ['total' => 0, 'completed' => 0, 'audio' => 0, 'video' => 0, 'durationMinutes' => 0.0, 'billedMinutes' => 0, 'coins' => 0];
        foreach ($this->callGroups($period) as $row) {
            $totals['total'] += (int) $row->total;
            $totals['completed'] += (int) $row->completed;
            $totals['audio'] += (int) $row->audio;
            $totals['video'] += (int) $row->video;
            $totals['durationMinutes'] += (float) $row->secs / 60;
            $totals['billedMinutes'] += (int) $row->billed;
            $totals['coins'] += (int) $row->coins;
        }

        return $totals;
    }

    /** @return list<array{date: string, total: int, completed: int, audio: int, video: int, durationMinutes: float, billedMinutes: int}> */
    private function callDaily(Period $period): array
    {
        $byDay = [];
        foreach ($this->callGroups($period) as $row) {
            $byDay[substr((string) $row->d, 0, 10)] = $row;
        }
        $rows = [];
        foreach ($period->dates() as $date) {
            $row = $byDay[$date] ?? null;
            $rows[] = [
                'date' => $date,
                'total' => (int) ($row->total ?? 0),
                'completed' => (int) ($row->completed ?? 0),
                'audio' => (int) ($row->audio ?? 0),
                'video' => (int) ($row->video ?? 0),
                'durationMinutes' => round((float) ($row->secs ?? 0) / 60, 2),
                'billedMinutes' => (int) ($row->billed ?? 0),
            ];
        }

        return $rows;
    }
}
