<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Razorpay;

use App\Models\AccountAnalyticsSnapshot;
use App\Models\AdminUser;
use App\Models\CoinPurchase;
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

/**
 * Razorpay analytics. Read-only: it pulls payments, refunds and settlements (GET only) into one snapshot row set per IST
 * day and mode, and keeps nothing per payment. Amounts are integer paise. Payment volume is revenue; the fee Razorpay
 * reports (which already includes GST) is the only expense, taken from the API and never estimated.
 */
final class RazorpayAnalyticsProvider implements AnalyticsProvider, ProvidesOverviewSeries
{
    public const KEY = 'razorpay';

    private const DAY_SECONDS = 86400;

    public function __construct(
        private readonly RazorpayAnalyticsClient $client,
        private readonly RazorpayDailyAggregator $aggregator,
        private readonly SnapshotService $snapshots,
        private readonly RazorpayTransactionsService $transactions,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Razorpay';
    }

    public function configurationIssues(): array
    {
        return $this->client->configurationIssues();
    }

    public function defaultConfig(): array
    {
        return [
            'backfill_days' => 90,
            'resync_days' => 3,
            'failure_rate_pct' => 30,
            'failure_min_attempts' => 20,
            'refund_alert_min_count' => 5,
            'refund_alert_pct' => 10,
            'refund_alert_multiplier' => 3,
        ];
    }

    public function configRules(): array
    {
        return [
            'backfill_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'resync_days' => ['sometimes', 'integer', 'min:1', 'max:60'],
            'failure_rate_pct' => ['sometimes', 'numeric', 'min:1', 'max:100'],
            'failure_min_attempts' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'refund_alert_min_count' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'refund_alert_pct' => ['sometimes', 'numeric', 'min:0.1', 'max:100'],
            'refund_alert_multiplier' => ['sometimes', 'numeric', 'min:1', 'max:100'],
        ];
    }

    /** Snapshot scope: the configured Razorpay mode, so test and live figures never mix. */
    public function scope(): string
    {
        return strtolower(trim((string) config('services.razorpay.mode', 'test')));
    }

    // -- sync ---------------------------------------------------------------------------------------------------------

    public function sync(SyncContext $ctx): SyncResult
    {
        $issues = $this->client->configurationIssues();
        if ($issues !== []) {
            throw new ProviderNotConfigured('Razorpay is not configured: '.implode('; ', $issues).'.');
        }

        $mode = $this->scope();
        $currency = $this->client->currency();
        $config = $ctx->settings->config;
        $maxCalls = max(1, (int) config('accounts_analytics.razorpay.max_api_calls_per_run', 60));
        $today = Period::today();

        $explicit = $ctx->days !== null;
        $recent = max(1, min(400, $ctx->days ?? (int) ($config['resync_days'] ?? 3)));
        $backfill = max($recent, min(400, (int) ($config['backfill_days'] ?? 90)));
        $cursorOffset = $this->cursorOffset($ctx->settings->state, $mode, $today);

        // Pending part of an earlier long resync (a run that stopped inside its own range). An explicit `--days` run ignores
        // it and starts its own range. The cursor stores dates, so it stays right after an IST midnight.
        $stored = $this->resyncCursor($ctx->settings->state, $mode, $today);
        $pending = $explicit ? null : $stored;
        $resyncUntil = $explicit ? $recent - 1 : ($pending['until'] ?? $recent - 1);
        // A shorter explicit run must not clear or shorten a longer pending resync (for example the nightly 35 days).
        $keepStoredCursor = $explicit && $stored !== null && $stored['until'] > $resyncUntil;

        // Days as offsets back from today: the recent window, then the pending resync days, then the older backfill days
        // that are not synced yet. The list is ascending, so a day is never read twice in one run. A pending cursor that
        // sits inside the recent window means that window did not fit one run: only today and yesterday are re-read
        // (yesterday so a day that just closed and its alerts do not stay stale), and the rest of the budget goes to the
        // days still waiting.
        $window = $pending !== null && $pending['resume'] < $recent ? min($recent, 2) : $recent;
        $offsets = range(0, $window - 1);
        $next = $recent;
        if ($pending !== null) {
            for ($offset = max($pending['resume'], $window); $offset <= $pending['until']; $offset++) {
                $offsets[] = $offset;
            }
            $next = max($next, $pending['until'] + 1);
        }
        $firstBackfill = $cursorOffset !== null && $cursorOffset >= $next ? $cursorOffset + 1 : $next;
        for ($offset = $firstBackfill; $offset < $backfill; $offset++) {
            $offsets[] = $offset;
        }

        $calls = 0;
        $records = 0;
        $written = 0;
        $daysSynced = 0;
        $doneOffset = null;
        $oldestDone = null;
        $partial = false;
        $stoppedAt = null;
        $interrupted = null;

        foreach ($offsets as $offset) {
            $day = $today->subDays($offset);
            $fromUnix = $day->timestamp;
            $toUnix = $day->endOfDay()->timestamp;

            try {
                $payments = $this->collect(fn (int $skip): array => $this->client->listPayments($fromUnix, $toUnix, $skip), $ctx, $calls, $maxCalls);
                $refunds = $payments === null ? null : $this->collect(fn (int $skip): array => $this->client->listRefunds($fromUnix, $toUnix, $skip), $ctx, $calls, $maxCalls);
                $settlements = $refunds === null ? null : $this->collect(fn (int $skip): array => $this->client->listSettlements($fromUnix, $toUnix, $skip), $ctx, $calls, $maxCalls);
            } catch (ProviderSyncException $e) {
                // A transient error after some finished days keeps that progress; with nothing done the run fails as before.
                if (! $e->transient() || $daysSynced === 0) {
                    throw $e;
                }
                $partial = true;
                $stoppedAt = $offset;
                $interrupted = $e->errorCode();
                break;
            }
            if ($payments === null || $refunds === null || $settlements === null) {
                // Out of time or calls: an unfinished day is discarded and the next run starts it again.
                $partial = true;
                $stoppedAt = $offset;
                break;
            }

            $records += count($payments) + count($refunds) + count($settlements);
            $written += $this->snapshots->replaceDay(self::KEY, $mode, $day->toDateString(), 'provider', $this->aggregator->aggregate($payments, $refunds, $settlements, $currency, $fromUnix, $toUnix));
            $oldestDone = $day->toDateString();
            $doneOffset = $offset;
            $daysSynced++;
        }

        $statePatch = ['mode' => $mode];
        if ($doneOffset !== null) {
            // Cursor: the oldest day that is synced without a gap back from today. The next run continues just before it.
            $statePatch['backfilled_from'] = $today->subDays(max($cursorOffset ?? -1, $doneOffset))->toDateString();
            $statePatch['backfilled_mode'] = $mode;
        }
        $statePatch += $keepStoredCursor
            ? ['resync_resume_offset' => null, 'resync_until_offset' => null]
            : $this->resyncPatch($today, $resyncUntil, $stoppedAt, $mode);

        return new SyncResult(
            status: $partial ? 'partial' : 'succeeded',
            windowFrom: $oldestDone,
            windowTo: $oldestDone === null ? null : $today->toDateString(),
            recordsFetched: $records,
            apiCalls: $calls,
            snapshotsWritten: $written,
            meta: ['mode' => $mode, 'days_planned' => count($offsets), 'days_synced' => $daysSynced] + ($interrupted === null ? [] : ['interrupted_by' => $interrupted]),
            statePatch: $statePatch,
        );
    }

    /**
     * State change for the resync cursor. A run that stops inside its resync range stores the date to go on from; a run
     * that finished the range (or stopped past it) clears it. The offset keys of the first version are always cleared.
     *
     * @return array<string, mixed>
     */
    private function resyncPatch(CarbonImmutable $today, int $resyncUntil, ?int $stoppedAt, string $mode): array
    {
        $legacy = ['resync_resume_offset' => null, 'resync_until_offset' => null];
        if ($stoppedAt === null || $stoppedAt > $resyncUntil) {
            return $legacy + ['resync_resume_date' => null, 'resync_until_date' => null, 'resync_mode' => null];
        }

        return $legacy + [
            'resync_resume_date' => $today->subDays($stoppedAt)->toDateString(),
            'resync_until_date' => $today->subDays($resyncUntil)->toDateString(),
            'resync_mode' => $mode,
        ];
    }

    /**
     * The stored resync cursor as offsets back from today, or null when none exists, it is malformed or it belongs to
     * another mode.
     *
     * @param  array<string, mixed>  $state
     * @return array{resume: int, until: int}|null
     */
    private function resyncCursor(array $state, string $mode, CarbonImmutable $today): ?array
    {
        if (($state['resync_mode'] ?? null) !== $mode) {
            return null;
        }
        $resume = $this->dateOffset($state['resync_resume_date'] ?? null, $today);
        $until = $this->dateOffset($state['resync_until_date'] ?? null, $today);
        if ($resume === null || $until === null || $until < $resume || $until > 400) {
            return null;
        }

        return ['resume' => $resume, 'until' => $until];
    }

    /**
     * Pages through one list until a short page. Returns null when the call or time budget ran out first, so a half-read
     * day is never stored.
     *
     * @param  callable(int): list<array<string, mixed>>  $fetch
     * @return list<array<string, mixed>>|null
     *
     * @throws ProviderSyncException
     */
    private function collect(callable $fetch, SyncContext $ctx, int &$calls, int $maxCalls): ?array
    {
        $items = [];
        $skip = 0;
        while (true) {
            if ($calls >= $maxCalls || ! $ctx->hasTimeLeft()) {
                return null;
            }
            $calls++;
            $page = $fetch($skip);
            array_push($items, ...$page);
            if (count($page) < RazorpayAnalyticsClient::PAGE_SIZE) {
                return $items;
            }
            $skip += count($page);
        }
    }

    /**
     * Days back from today of the oldest day that is synced without a gap, or null (also after a mode change).
     *
     * @param  array<string, mixed>  $state
     */
    private function cursorOffset(array $state, string $mode, CarbonImmutable $today): ?int
    {
        if (($state['backfilled_mode'] ?? null) !== $mode) {
            return null;
        }

        return $this->dateOffset($state['backfilled_from'] ?? null, $today);
    }

    /** Days back from today of an IST `Y-m-d` date, or null when it is malformed or in the future. */
    private function dateOffset(mixed $value, CarbonImmutable $today): ?int
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, Period::TIMEZONE);
        if ($date === false || $date->greaterThan($today)) {
            return null;
        }

        return intdiv($today->timestamp - $date->timestamp, self::DAY_SECONDS);
    }

    // -- alerts -------------------------------------------------------------------------------------------------------

    public function evaluateAlerts(ProviderSettings $settings, AlertService $alerts): void
    {
        $mode = $this->scope();
        $today = Period::today();
        $days = $this->loadDays($mode, $today->subDays(16)->toDateString(), $today->toDateString());
        $config = $settings->config;

        $failureKeys = [];
        $refundKeys = [];
        foreach ([$today->toDateString(), $today->subDay()->toDateString()] as $date) {
            if (! isset($days[$date])) {
                continue;
            }
            $m = $days[$date];

            $captured = (int) ($m['payments.captured_count'] ?? 0);
            $failed = (int) ($m['payments.failed_count'] ?? 0);
            $attempts = $captured + $failed;
            $failurePct = $attempts > 0 ? $failed / $attempts * 100 : 0.0;
            if ($attempts >= (int) $config['failure_min_attempts'] && $failurePct > (float) $config['failure_rate_pct']) {
                $key = 'razorpay:failure_rate:'.$date;
                $failureKeys[] = $key;
                $alerts->raise(
                    self::KEY, 'failure_rate', $key, $failurePct >= 50 ? 'critical' : 'warning', 'High Razorpay payment failure rate',
                    sprintf('%s: %d of %d payment attempts failed (%.1f%%, limit %s%%).', $date, $failed, $attempts, $failurePct, $this->plain((float) $config['failure_rate_pct'])),
                    ['attempts' => $attempts, 'failed' => $failed, 'failure_rate_pct' => round($failurePct, 1), 'threshold_pct' => (float) $config['failure_rate_pct']],
                );
            }

            $count = (int) ($m['refunds.processed.count'] ?? 0) + (int) ($m['refunds.pending.count'] ?? 0);
            $amount = (int) ($m['refunds.processed.paise'] ?? 0) + (int) ($m['refunds.pending.paise'] ?? 0);
            $capturedPaise = (int) ($m['payments.captured_paise'] ?? 0);
            if ($count >= (int) $config['refund_alert_min_count']) {
                $sharePct = $capturedPaise > 0 ? $amount / $capturedPaise * 100 : ($amount > 0 ? 100.0 : 0.0);
                $mean = $this->trailingRefundMean($days, $date);
                $highShare = $sharePct >= (float) $config['refund_alert_pct'];
                $aboveMean = $mean !== null && $count > (float) $config['refund_alert_multiplier'] * $mean;
                if ($highShare || $aboveMean) {
                    $key = 'razorpay:unusual_refunds:'.$date;
                    $refundKeys[] = $key;
                    $alerts->raise(
                        self::KEY, 'unusual_refunds', $key, 'warning', 'Unusual Razorpay refunds',
                        sprintf('%s: %d refunds worth %s paise (%.1f%% of captured volume).', $date, $count, number_format($amount), $sharePct),
                        ['refund_count' => $count, 'refund_paise' => $amount, 'refund_share_pct' => round($sharePct, 1), 'trailing_mean_count' => $mean === null ? 0.0 : round($mean, 1)],
                    );
                }
            }
        }

        // A day that no longer breaches, and every older day, closes.
        $alerts->resolveWhere(self::KEY, 'failure_rate', $failureKeys);
        $alerts->resolveWhere(self::KEY, 'unusual_refunds', $refundKeys);
    }

    /**
     * Mean daily refund count of the synced days in the 14 days before $date, or null when fewer than 3 synced days exist.
     *
     * @param  array<string, array<string, float>>  $days
     */
    private function trailingRefundMean(array $days, string $date): ?float
    {
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $date, Period::TIMEZONE)->subDays(14)->toDateString();
        $sum = 0.0;
        $n = 0;
        foreach ($days as $day => $metrics) {
            if ($day >= $from && $day < $date) {
                $sum += ($metrics['refunds.processed.count'] ?? 0) + ($metrics['refunds.pending.count'] ?? 0);
                $n++;
            }
        }

        return $n >= 3 ? $sum / $n : null;
    }

    // -- overview -----------------------------------------------------------------------------------------------------

    public function overview(Period $period, ProviderSettings $settings): array
    {
        $days = $this->loadDays($this->scope(), $period->fromDate(), $period->toDate());

        return array_values(array_filter(
            $this->metrics($days, $this->unavailableBase($days)),
            static fn (array $metric): bool => in_array($metric['key'], ['razorpay.volume', 'razorpay.net_volume', 'razorpay.success_rate', 'razorpay.fees', 'razorpay.refunds_processed'], true),
        ));
    }

    public function overviewSeries(Period $period): array
    {
        // Not configured: no series key, so the overview shows its empty state instead of zeros.
        if ($this->client->configurationIssues() !== []) {
            return [];
        }

        $series = [];
        foreach ($this->loadDays($this->scope(), $period->fromDate(), $period->toDate()) as $date => $metrics) {
            $series[$date] = (int) ($metrics['payments.captured_paise'] ?? 0);
        }

        return ['capturedPaise' => $series];
    }

    // -- tab ----------------------------------------------------------------------------------------------------------

    public function tab(Period $period, ProviderSettings $settings, AdminUser $admin, array $filters): array
    {
        $mode = $this->scope();
        $days = $this->loadDays($mode, $period->fromDate(), $period->toDate());

        $daily = [];
        foreach ($period->dates() as $date) {
            $m = $days[$date] ?? [];
            $daily[] = [
                'date' => $date,
                'capturedPaise' => (int) ($m['payments.captured_paise'] ?? 0),
                'capturedCount' => (int) ($m['payments.captured_count'] ?? 0),
                'failedCount' => (int) ($m['payments.failed_count'] ?? 0),
                'attemptedCount' => (int) ($m['payments.attempted_count'] ?? 0),
                'refundsProcessedPaise' => (int) ($m['refunds.processed.paise'] ?? 0),
                'feePaise' => (int) ($m['payments.fee_paise'] ?? 0),
                'taxPaise' => (int) ($m['payments.tax_paise'] ?? 0),
            ];
        }

        $methods = [];
        $statuses = [];
        $settlementStatuses = [];
        foreach ($days as $metrics) {
            foreach ($metrics as $key => $value) {
                $key = (string) $key;
                if (preg_match('/^payments\.method\.([a-z0-9_]+)\.(count|paise)$/', $key, $hit) === 1) {
                    $methods[$hit[1]][$hit[2]] = ($methods[$hit[1]][$hit[2]] ?? 0) + (int) $value;
                } elseif (str_starts_with($key, 'payments.status.')) {
                    $statuses[substr($key, 16)] = ($statuses[substr($key, 16)] ?? 0) + (int) $value;
                } elseif (str_starts_with($key, 'settlements.status.')) {
                    $settlementStatuses[substr($key, 19)] = ($settlementStatuses[substr($key, 19)] ?? 0) + (int) $value;
                }
            }
        }
        $byMethod = [];
        foreach ($methods as $method => $v) {
            $byMethod[] = ['method' => (string) $method, 'count' => (int) ($v['count'] ?? 0), 'amountPaise' => (int) ($v['paise'] ?? 0)];
        }
        usort($byMethod, static fn (array $a, array $b): int => [$b['amountPaise'], $b['count']] <=> [$a['amountPaise'], $a['count']]);
        arsort($statuses);
        arsort($settlementStatuses);

        $refunds = [];
        foreach (RazorpayDailyAggregator::REFUND_STATUSES as $status) {
            $count = (int) $this->sum($days, "refunds.{$status}.count");
            if ($count > 0) {
                $refunds[] = ['status' => $status, 'count' => $count, 'amountPaise' => (int) $this->sum($days, "refunds.{$status}.paise")];
            }
        }

        return [
            'settings' => $settings->toArray(),
            'mode' => in_array($mode, ['test', 'live'], true) ? $mode : null,
            'dataThrough' => $this->snapshots->latestDate(self::KEY, $mode),
            'currency' => $this->client->currency(),
            'metrics' => $this->metrics($days, $this->unavailableBase($days)),
            'daily' => $daily,
            'byMethod' => $byMethod,
            'byStatus' => $this->countRows($statuses, 'status'),
            'refunds' => $refunds,
            'settlements' => [
                'count' => (int) $this->sum($days, 'settlements.count'),
                'amountPaise' => (int) $this->sum($days, 'settlements.paise'),
                'feesPaise' => (int) $this->sum($days, 'settlements.fees_paise'),
                'taxPaise' => (int) $this->sum($days, 'settlements.tax_paise'),
                'byStatus' => $this->countRows($settlementStatuses, 'status'),
            ],
            'reconciliation' => $this->reconciliation($period, $days, $mode),
            'transactions' => [
                'endpoint' => route('admin.accounts-analytics.razorpay.transactions', [], false),
                'statuses' => RazorpayTransactionsService::STATUSES,
                'methods' => RazorpayTransactionsService::METHODS,
                'maxDays' => RazorpayTransactionsService::maxDays(),
                'cap' => RazorpayTransactionsService::cap(),
            ],
        ];
    }

    /**
     * @param  array<array-key, int|float>  $counts
     * @return list<array<string, mixed>>
     */
    private function countRows(array $counts, string $label): array
    {
        $rows = [];
        foreach ($counts as $name => $count) {
            $rows[] = [$label => (string) $name, 'count' => (int) $count];
        }

        return $rows;
    }

    /**
     * Why a figure has no value, or null when data exists for the period.
     *
     * @param  array<string, array<string, float>>  $days
     */
    private function unavailableBase(array $days): ?string
    {
        if ($days !== []) {
            return null;
        }

        return $this->client->configurationIssues() !== []
            ? 'Razorpay is not configured.'
            : 'No Razorpay data has been synced for this period yet.';
    }

    /**
     * @param  array<string, array<string, float>>  $days
     * @return list<array<string, mixed>>
     */
    private function metrics(array $days, ?string $noData): array
    {
        $captured = (int) $this->sum($days, 'payments.captured_count');
        $failed = (int) $this->sum($days, 'payments.failed_count');
        $capturedPaise = (int) $this->sum($days, 'payments.captured_paise');
        $processed = (int) $this->sum($days, 'refunds.processed.paise');
        $feeKnown = (int) $this->sum($days, 'payments.fee_known_count');
        $settleCount = (int) $this->sum($days, 'settlements.count');
        $attempts = $captured + $failed;

        $feeReason = $noData ?? ($captured === 0 ? 'No captured payments in this period.' : ($feeKnown === 0 ? 'Razorpay reported no fee on these payments.' : null));
        $rateReason = $noData ?? ($attempts === 0 ? 'No captured or failed payments in this period.' : null);
        $settleReason = $noData ?? ($settleCount === 0 ? 'No settlements in this period (Razorpay test mode has none).' : null);

        return [
            Metric::make('razorpay.volume', 'Payment volume (captured)', $noData === null ? $capturedPaise : null, 'paise', 'provider', 'revenue', 'Revenue received from members, as captured by Razorpay.', $noData),
            Metric::make('razorpay.net_volume', 'Net volume after refunds', $noData === null ? $capturedPaise - $processed : null, 'paise', 'provider', 'revenue', 'Captured volume minus processed refunds.', $noData),
            Metric::make('razorpay.captured_count', 'Captured payments', $noData === null ? $captured : null, 'count', 'provider', 'activity', null, $noData),
            Metric::make('razorpay.failed_count', 'Failed payments', $noData === null ? $failed : null, 'count', 'provider', 'activity', null, $noData),
            Metric::make('razorpay.success_rate', 'Payment success rate', $rateReason === null ? round($captured / $attempts * 100, 1) : null, 'percent', 'provider', 'rate', 'Captured divided by captured plus failed.', $rateReason),
            Metric::make('razorpay.fees', 'Gateway charges (billed)', $feeReason === null ? (int) $this->sum($days, 'payments.fee_paise') : null, 'paise', 'billed', 'expense', 'Fee reported by Razorpay on captured payments. It includes GST.', $feeReason),
            Metric::make('razorpay.tax', 'Of which GST', $feeReason === null ? (int) $this->sum($days, 'payments.tax_paise') : null, 'paise', 'billed', 'expense', 'Already included in gateway charges. Never add it on top.', $feeReason),
            Metric::make('razorpay.refunds_processed', 'Refunds processed', $noData === null ? $processed : null, 'paise', 'provider', 'activity', null, $noData),
            Metric::make('razorpay.refunds_pending', 'Refunds pending', $noData === null ? (int) $this->sum($days, 'refunds.pending.count') : null, 'count', 'provider', 'activity', null, $noData),
            Metric::make('razorpay.refunds_failed', 'Refunds failed', $noData === null ? (int) $this->sum($days, 'refunds.failed.count') : null, 'count', 'provider', 'activity', null, $noData),
            Metric::make('razorpay.settled', 'Amount settled', $settleReason === null ? (int) $this->sum($days, 'settlements.paise') : null, 'paise', 'provider', 'activity', 'Settlements Razorpay created in this period.', $settleReason),
        ];
    }

    /**
     * API captured vs LUVZY credited purchases, per IST day. A day that was never synced has no API figure, so no difference.
     *
     * @param  array<string, array<string, float>>  $days
     * @return array<string, mixed>
     */
    private function reconciliation(Period $period, array $days, string $mode): array
    {
        $app = [];
        $query = CoinPurchase::query()
            ->where('provider', 'razorpay')->where('mode', $mode)->where('currency', $this->client->currency())
            ->whereIn('status', CoinPurchase::CREDITED_STATUSES)
            ->whereNotNull('paid_at')->where('paid_at', '>=', $period->utcStart())->where('paid_at', '<=', $period->utcEnd())
            ->selectRaw(IstDate::sql('paid_at').' as day, COUNT(*) as purchases, COALESCE(SUM(amount_minor), 0) as paise')
            ->groupBy('day')
            ->toBase()->get();
        foreach ($query as $row) {
            $app[substr((string) $row->day, 0, 10)] = ['count' => (int) $row->purchases, 'paise' => (int) $row->paise];
        }

        $rows = [];
        $apiTotal = null;
        $appTotal = 0;
        $diffTotal = null;
        foreach ($period->dates() as $date) {
            $synced = isset($days[$date]);
            if (! $synced && ! isset($app[$date])) {
                continue;
            }
            $apiPaise = $synced ? (int) ($days[$date]['payments.captured_paise'] ?? 0) : null;
            $apiCount = $synced ? (int) ($days[$date]['payments.captured_count'] ?? 0) : null;
            $appPaise = $app[$date]['paise'] ?? 0;
            $appCount = $app[$date]['count'] ?? 0;
            $rows[] = [
                'date' => $date,
                'apiCapturedPaise' => $apiPaise,
                'apiCapturedCount' => $apiCount,
                'appPaidPaise' => $appPaise,
                'appPaidCount' => $appCount,
                'diffPaise' => $apiPaise === null ? null : $apiPaise - $appPaise,
                'diffCount' => $apiCount === null ? null : $apiCount - $appCount,
            ];
            if ($apiPaise !== null) {
                $appTotal += $appPaise;
                $apiTotal = ($apiTotal ?? 0) + $apiPaise;
                $diffTotal = ($diffTotal ?? 0) + ($apiPaise - $appPaise);
            }
        }

        return [
            'rows' => $rows,
            'totals' => ['apiCapturedPaise' => $apiTotal, 'appPaidPaise' => $appTotal, 'diffPaise' => $diffTotal],
            'note' => 'Only '.$mode.' mode purchases are compared, and the difference counts only days already synced from Razorpay. LUVZY counts a purchase on the day it was credited and Razorpay on the day the payment was created, so a payment near midnight can differ by a day.',
        ];
    }

    // -- export -------------------------------------------------------------------------------------------------------

    public function exportDatasets(): array
    {
        return [
            'razorpay_daily' => 'Razorpay daily totals',
            'razorpay_reconciliation' => 'Razorpay reconciliation',
            'razorpay_transactions' => 'Razorpay transactions (live from Razorpay, masked)',
        ];
    }

    public function exportRows(string $dataset, Period $period, AdminUser $admin): array
    {
        $mode = $this->scope();

        if ($dataset === 'razorpay_transactions') {
            if ($period->days() > RazorpayTransactionsService::maxDays()) {
                abort(422, 'Razorpay transactions can be exported for at most '.RazorpayTransactionsService::maxDays().' days.');
            }
            try {
                $payload = $this->transactions->load($period);
            } catch (ProviderSyncException $e) {
                abort(503, $e->getMessage());
            }

            return [
                'headers' => ['payment_id', 'order_id', 'created_at', 'amount_paise', 'currency', 'status', 'method', 'captured', 'refunded_paise', 'fee_paise', 'tax_paise', 'error_code', 'error_description', 'email_masked', 'contact_masked'],
                'rows' => array_map(static fn (array $r): array => [
                    $r['id'], $r['orderId'], $r['createdAt'], $r['amountPaise'], $r['currency'], $r['status'], $r['method'], $r['captured'] ? 'yes' : 'no',
                    $r['amountRefundedPaise'], $r['feePaise'], $r['taxPaise'], $r['errorCode'], $r['errorDescription'], $r['emailMasked'], $r['contactMasked'],
                ], $payload['rows']),
            ];
        }

        $days = $this->loadDays($mode, $period->fromDate(), $period->toDate());

        if ($dataset === 'razorpay_reconciliation') {
            $rows = [];
            foreach ($this->reconciliation($period, $days, $mode)['rows'] as $r) {
                $rows[] = [$r['date'], $r['apiCapturedPaise'], $r['apiCapturedCount'], $r['appPaidPaise'], $r['appPaidCount'], $r['diffPaise'], $r['diffCount']];
            }

            return ['headers' => ['date', 'api_captured_paise', 'api_captured_count', 'app_paid_paise', 'app_paid_count', 'diff_paise', 'diff_count'], 'rows' => $rows];
        }

        $rows = [];
        foreach ($days as $date => $m) {
            $rows[] = [
                $date, $mode,
                (int) ($m['payments.captured_paise'] ?? 0), (int) ($m['payments.captured_count'] ?? 0), (int) ($m['payments.failed_count'] ?? 0),
                (int) ($m['refunds.processed.paise'] ?? 0), (int) ($m['refunds.processed.count'] ?? 0), (int) ($m['refunds.pending.count'] ?? 0),
                (int) ($m['payments.fee_paise'] ?? 0), (int) ($m['payments.tax_paise'] ?? 0),
                (int) ($m['settlements.count'] ?? 0), (int) ($m['settlements.paise'] ?? 0),
            ];
        }

        return [
            'headers' => ['date', 'mode', 'captured_paise', 'captured_count', 'failed_count', 'refunds_processed_paise', 'refunds_processed_count', 'refunds_pending_count', 'fee_paise', 'tax_paise', 'settlements_count', 'settlements_paise'],
            'rows' => $rows,
        ];
    }

    // -- helpers ------------------------------------------------------------------------------------------------------

    /**
     * Snapshot values of one mode, date => metric => value. A date is present only when it was synced.
     *
     * @return array<string, array<string, float>>
     */
    private function loadDays(string $mode, string $fromDate, string $toDate): array
    {
        $days = [];
        AccountAnalyticsSnapshot::query()
            ->where('provider', self::KEY)->where('scope', $mode)
            ->whereBetween('date', [$fromDate, $toDate])
            ->orderBy('date')
            ->toBase()
            ->get(['date', 'metric', 'value'])
            ->each(static function (object $row) use (&$days): void {
                $days[substr((string) $row->date, 0, 10)][(string) $row->metric] = (float) $row->value;
            });

        return $days;
    }

    /** @param  array<string, array<string, float>>  $days */
    private function sum(array $days, string $metric): float
    {
        $total = 0.0;
        foreach ($days as $metrics) {
            $total += $metrics[$metric] ?? 0;
        }

        return $total;
    }

    private function plain(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }
}
