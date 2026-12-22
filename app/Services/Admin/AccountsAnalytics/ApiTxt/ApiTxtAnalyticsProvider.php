<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\ApiTxt;

use App\Models\AdminUser;
use App\Models\SmsSendLog;
use App\Services\Admin\AccountsAnalytics\AlertService;
use App\Services\Admin\AccountsAnalytics\Contracts\AnalyticsProvider;
use App\Services\Admin\AccountsAnalytics\Contracts\ProvidesOverviewSeries;
use App\Services\Admin\AccountsAnalytics\SnapshotService;
use App\Services\Admin\AccountsAnalytics\Support\IstDate;
use App\Services\Admin\AccountsAnalytics\Support\Metric;
use App\Services\Admin\AccountsAnalytics\Support\Period;
use App\Services\Admin\AccountsAnalytics\Support\ProviderNotConfigured;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSettings;
use App\Services\Admin\AccountsAnalytics\Support\SyncContext;
use App\Services\Admin\AccountsAnalytics\Support\SyncResult;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * APITxT has a Balance API and nothing else: there is no SMS list or report API. Counts, delivery results and cost
 * therefore come from LUVZY's own sms_send_logs (cost as reported by the provider per send; delivery from its webhook).
 */
final class ApiTxtAnalyticsProvider implements AnalyticsProvider, ProvidesOverviewSeries
{
    private const PER_PAGE_OPTIONS = [10, 25, 50, 100];

    public function __construct(private readonly ApiTxtAnalyticsClient $client, private readonly SnapshotService $snapshots) {}

    public function key(): string
    {
        return 'apitxt';
    }

    public function label(): string
    {
        return 'APITxT';
    }

    public function configurationIssues(): array
    {
        return $this->client->configurationIssues();
    }

    public function defaultConfig(): array
    {
        return ['low_balance_threshold' => 200, 'daily_sms_threshold' => 500, 'unusual_multiplier' => 3, 'unusual_min_count' => 50];
    }

    public function configRules(): array
    {
        return [
            'low_balance_threshold' => ['sometimes', 'numeric', 'min:0', 'max:10000000'],
            'daily_sms_threshold' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'unusual_multiplier' => ['sometimes', 'numeric', 'min:1.5', 'max:100'],
            'unusual_min_count' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ];
    }

    public function scope(): string
    {
        return '';
    }

    public function sync(SyncContext $ctx): SyncResult
    {
        if ($this->client->configurationIssues() !== []) {
            throw new ProviderNotConfigured;
        }

        $result = $this->client->balance();
        $today = Period::today()->toDateString();
        $currency = $this->currencyInfo($result['balance'], $result['currency']);
        $written = 0;
        if ($currency['supported']) {
            // An unsupported currency is kept in the state only: a snapshot needs a unit the UI can show.
            $meta = $result['currency'] === null ? ['currency' => null, 'assumed_currency' => 'INR'] : ['currency' => $result['currency']];
            $this->snapshots->put('apitxt', '', $today, 'balance', $result['balance'], $currency['unit'], 'provider', $meta);
            $written = 1;
        }

        return new SyncResult(
            status: 'succeeded',
            windowFrom: $today,
            windowTo: $today,
            recordsFetched: 1,
            apiCalls: 1,
            snapshotsWritten: $written,
            statePatch: ['balance' => ['value' => $result['balance'], 'currency' => $result['currency'], 'fetched_at' => now()->toIso8601String()]],
        );
    }

    public function evaluateAlerts(ProviderSettings $settings, AlertService $alerts): void
    {
        $today = Period::today()->toDateString();
        $config = $settings->config;

        // Low balance.
        $balance = $this->balance($settings);
        $threshold = (float) $config['low_balance_threshold'];
        if (! $this->currencyInfo($balance['value'], $balance['currency'])['supported']) {
            // A balance in a currency the threshold does not apply to is neither low nor fine.
            $balance['value'] = null;
        }
        if ($balance['value'] !== null && $balance['value'] < $threshold) {
            $alerts->raise(
                'apitxt', 'low_balance', 'apitxt:low_balance', $balance['value'] <= 0 ? 'critical' : 'warning',
                'APITxT balance is low',
                'The SMS balance is below the alert threshold. Top it up so OTP delivery does not stop.',
                ['balance' => $balance['value'], 'threshold' => $threshold],
            );
        } elseif ($balance['value'] !== null) {
            $alerts->resolve('apitxt:low_balance');
        }

        $sentToday = (int) ($this->daily(Period::fromInput('today'))[$today]['sent'] ?? 0);

        // High daily usage.
        $highKey = "apitxt:high_usage:{$today}";
        $limit = (int) $config['daily_sms_threshold'];
        if ($sentToday > $limit) {
            $alerts->raise('apitxt', 'high_usage', $highKey, 'warning', 'High SMS usage today', 'More SMS were sent today than the daily threshold allows.', ['sent_today' => $sentToday, 'threshold' => $limit]);
        } else {
            $alerts->resolve($highKey);
        }
        $alerts->resolveWhere('apitxt', 'high_usage', [$highKey]);

        // Unusual usage: today against the mean of the previous 7 IST days that had any sends (needs 3 such days).
        $unusualKey = "apitxt:unusual_usage:{$today}";
        $history = $this->daily(Period::fromInput('custom', Period::today()->subDays(7)->toDateString(), Period::today()->subDay()->toDateString()));
        $counts = array_values(array_filter(array_map(static fn (array $row): int => (int) $row['sent'], $history), static fn (int $count): bool => $count > 0));
        $multiplier = (float) $config['unusual_multiplier'];
        $unusual = false;
        if (count($counts) >= 3) {
            $mean = array_sum($counts) / count($counts);
            $unusual = $sentToday >= (int) $config['unusual_min_count'] && $sentToday > $multiplier * $mean;
            if ($unusual) {
                $alerts->raise('apitxt', 'unusual_usage', $unusualKey, 'warning', 'Unusual SMS volume today', 'Today\'s SMS count is far above the recent daily average.', ['sent_today' => $sentToday, 'daily_mean' => round($mean, 2), 'multiplier' => $multiplier]);
            }
        }
        if (! $unusual) {
            $alerts->resolve($unusualKey);
        }
        $alerts->resolveWhere('apitxt', 'unusual_usage', $unusual ? [$unusualKey] : []);
    }

    public function overview(Period $period, ProviderSettings $settings): array
    {
        $totals = $this->totals($this->daily($period));
        $balance = $this->balance($settings);
        $currency = $this->currencyInfo($balance['value'], $balance['currency']);
        $costUnit = $currency['unit'];
        $noCost = 'No SMS with a provider-reported cost in this period.';
        $costReason = $currency['reason'] ?? ($totals['costed'] > 0 ? null : $noCost);
        $costValue = $totals['costed'] > 0 && $currency['supported'];

        return [
            Metric::make('sms_sent', 'SMS sent', $totals['sent'], 'count', 'app', 'usage', 'Counted by LUVZY when the provider accepted the message.'),
            Metric::make('sms_delivery_rate', 'SMS delivery rate', $totals['deliveryRate'], 'percent', 'provider', 'rate', null, $totals['deliveryRate'] === null ? 'No delivery reports received in this period.' : null),
            Metric::make('sms_cost', 'SMS cost charged', $costValue ? $totals['cost'] : null, $costUnit, 'billed', 'expense', 'Cost reported by the provider for each send.', $costReason),
            Metric::make('sms_net_cost', 'Net SMS cost', $costValue ? $totals['netCost'] : null, $costUnit, 'estimate', 'expense', 'Excludes messages reported as failed: APITxT refunds failed deliveries.', $costReason),
            Metric::make('apitxt_balance', 'APITxT balance', $currency['supported'] ? $balance['value'] : null, $costUnit, 'provider', 'balance', $currency['note'], $currency['reason'] ?? ($balance['value'] === null ? 'No balance synced yet, or the provider is not configured.' : null)),
        ];
    }

    public function overviewSeries(Period $period): array
    {
        $series = [];
        foreach ($this->daily($period) as $date => $row) {
            $series[$date] = (int) $row['sent'];
        }

        return ['smsSent' => $series];
    }

    public function tab(Period $period, ProviderSettings $settings, AdminUser $admin, array $filters): array
    {
        $daily = $this->daily($period);
        $totals = $this->totals($daily);
        $balance = $this->balance($settings);
        $currency = $this->currencyInfo($balance['value'], $balance['currency']);
        $costUnit = $currency['unit'];
        $costReason = $currency['reason'];
        $costValue = $currency['supported'];
        $webhookConfigured = $this->webhookConfigured();
        // Without the webhook no delivery report can arrive, so zero counts would only look like provider data. Reports already
        // stored (for example before the token was removed) are still shown, with a note.
        $hasReports = $totals['delivered'] + $totals['deliveryFailed'] + $totals['unknown'] > 0;
        $deliveryMissing = 'The delivery webhook is not configured, so delivery results are not received.';
        $deliveryReason = ! $webhookConfigured && ! $hasReports ? $deliveryMissing : null;
        $deliveryNote = ! $webhookConfigured && $hasReports ? $deliveryMissing : null;
        $delivery = static fn (int $count): ?int => $deliveryReason === null ? $count : null;
        $noCost = 'No SMS with a provider-reported cost in this period.';

        $metrics = [
            Metric::make('sms_sent', 'SMS sent', $totals['sent'], 'count', 'app', 'usage', 'Counted by LUVZY when the provider accepted the message.'),
            Metric::make('sms_send_failed', 'Send failed', $totals['sendFailed'], 'count', 'app', 'usage', 'The provider refused or did not answer.'),
            Metric::make('sms_delivered', 'Delivered', $delivery($totals['delivered']), 'count', 'provider', 'activity', $deliveryNote, $deliveryReason),
            Metric::make('sms_delivery_failed', 'Delivery failed', $delivery($totals['deliveryFailed']), 'count', 'provider', 'activity', $deliveryNote, $deliveryReason),
            Metric::make('sms_pending', 'Delivery pending', $delivery($totals['pending']), 'count', 'provider', 'activity', $deliveryNote ?? 'Sent, with no delivery report yet.', $deliveryReason),
            Metric::make('sms_unknown', 'Delivery unknown', $delivery($totals['unknown']), 'count', 'provider', 'activity', $deliveryNote ?? 'The provider reported a status LUVZY does not recognise.', $deliveryReason),
            Metric::make('sms_delivery_rate', 'Delivery rate', $totals['deliveryRate'], 'percent', 'provider', 'rate', 'Delivered / (delivered + failed).', $totals['deliveryRate'] === null ? 'No delivered or failed reports in this period.' : null),
            Metric::make('sms_cost', 'SMS cost charged', $totals['costed'] > 0 && $costValue ? $totals['cost'] : null, $costUnit, 'billed', 'expense', 'Sum of the cost the provider reported for each sent message.', $costReason ?? ($totals['costed'] > 0 ? null : $noCost)),
            Metric::make('sms_net_cost', 'Net SMS cost', $totals['costed'] > 0 && $costValue ? $totals['netCost'] : null, $costUnit, 'estimate', 'expense', 'Excludes messages reported as failed: APITxT refunds failed deliveries.', $costReason ?? ($totals['costed'] > 0 ? null : $noCost)),
        ];

        $dailyRows = [];
        foreach ($period->dates() as $date) {
            $row = $daily[$date] ?? null;
            $dailyRows[] = [
                'date' => $date,
                'sent' => (int) ($row['sent'] ?? 0),
                'sendFailed' => (int) ($row['sendFailed'] ?? 0),
                'delivered' => (int) ($row['delivered'] ?? 0),
                'deliveryFailed' => (int) ($row['deliveryFailed'] ?? 0),
                'pending' => (int) ($row['pending'] ?? 0),
                'unknown' => (int) ($row['unknown'] ?? 0),
                'cost' => round((float) ($row['cost'] ?? 0), 4),
            ];
        }

        $history = [];
        foreach ($this->snapshots->series('apitxt', '', ['balance'], $period->fromDate(), $period->toDate()) as $date => $values) {
            $history[] = ['date' => $date, 'balance' => (float) ($values['balance'] ?? 0)];
        }

        $byPurpose = $this->base($period)->where('status', 'sent')
            ->selectRaw('COALESCE(purpose, ?) as purpose, COUNT(*) as aggregate', ['unknown'])
            ->groupBy('purpose')->orderByDesc('aggregate')->toBase()->get()
            ->map(static fn (object $row): array => ['purpose' => (string) $row->purpose, 'count' => (int) $row->aggregate])->all();

        $perPage = (int) ($filters['per_page'] ?? 25);
        $perPage = in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : 25;
        $page = max(1, (int) ($filters['sms_page'] ?? 1));
        $paginator = $this->logQuery($period, $filters)->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage, ['*'], 'sms_page', $page);

        return [
            'settings' => $settings->toArray(),
            'balance' => ['value' => $currency['supported'] ? $balance['value'] : null, 'currency' => $balance['currency'], 'fetchedAt' => $balance['fetchedAt']]
                + ($currency['note'] === null ? [] : ['note' => $currency['note']])
                + ($currency['reason'] === null ? [] : ['unavailableReason' => $currency['reason']]),
            'metrics' => $metrics,
            'daily' => $dailyRows,
            'balanceHistory' => $history,
            'byPurpose' => $byPurpose,
            'logs' => [
                'data' => $paginator->getCollection()->map(fn (SmsSendLog $row): array => $this->logRow($row))->values()->all(),
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'logFilters' => array_intersect_key($filters, array_flip(['sms_status', 'sms_delivery', 'sms_purpose', 'sms_last4'])),
            'webhook' => $this->webhookPayload($webhookConfigured, $this->stateString($settings->state['webhook_last_received_at'] ?? null)),
        ];
    }

    public function exportDatasets(): array
    {
        return ['apitxt_daily' => 'APITxT daily SMS', 'apitxt_sms_logs' => 'APITxT SMS log (last 4 digits only)'];
    }

    public function exportRows(string $dataset, Period $period, AdminUser $admin): array
    {
        if ($dataset === 'apitxt_daily') {
            $daily = $this->daily($period);
            $rows = [];
            foreach ($period->dates() as $date) {
                $row = $daily[$date] ?? [];
                $rows[] = [$date, (int) ($row['sent'] ?? 0), (int) ($row['sendFailed'] ?? 0), (int) ($row['delivered'] ?? 0), (int) ($row['deliveryFailed'] ?? 0), (int) ($row['pending'] ?? 0), (int) ($row['unknown'] ?? 0), round((float) ($row['cost'] ?? 0), 4)];
            }

            return ['headers' => ['Date (IST)', 'Sent', 'Send failed', 'Delivered', 'Delivery failed', 'Pending', 'Unknown', 'Cost charged'], 'rows' => $rows];
        }

        $cap = (int) config('accounts_analytics.export_row_cap', 10000);
        $query = $this->logQuery($period, [])->orderBy('id')->limit($cap + 1);

        return [
            'headers' => ['Time (IST)', 'Provider', 'Purpose', 'Phone', 'Send status', 'Provider status', 'Request ID', 'Cost', 'Currency', 'Delivery status', 'Delivery raw status', 'Delivery reported at (UTC)'],
            'rows' => (function () use ($query): Generator {
                foreach ($query->cursor() as $row) {
                    yield [
                        $row->created_at?->copy()->setTimezone(Period::TIMEZONE)->format('Y-m-d H:i:s'), $row->provider, $row->purpose, $this->mask($row->phone_last4),
                        $row->status, $row->provider_status, $row->request_id, $row->cost, $row->currency, $row->delivery_status, $row->delivery_raw_status,
                        $row->delivery_reported_at?->format('Y-m-d H:i:s'),
                    ];
                }
            })(),
        ];
    }

    /** @return Builder<SmsSendLog> */
    private function base(Period $period): Builder
    {
        // sms_send_logs also holds Twilio sends: this module is about APITxT only.
        return SmsSendLog::query()->where('provider', 'apitxt')->whereBetween('created_at', [$period->utcStart(), $period->utcEnd()]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<SmsSendLog>
     */
    private function logQuery(Period $period, array $filters): Builder
    {
        $query = $this->base($period);
        foreach (['sms_status' => 'status', 'sms_delivery' => 'delivery_status', 'sms_purpose' => 'purpose', 'sms_last4' => 'phone_last4'] as $filter => $column) {
            $value = $filters[$filter] ?? null;
            if (is_string($value) && $value !== '') {
                $query->where($column, $value);
            }
        }

        return $query;
    }

    /**
     * Per IST day counts and cost, from the app's own log.
     *
     * @return array<string, array{sent: int, sendFailed: int, delivered: int, deliveryFailed: int, pending: int, unknown: int, cost: float, costed: int, netCost: float}>
     */
    private function daily(Period $period): array
    {
        $day = IstDate::sql('created_at');
        $rows = $this->base($period)->toBase()->selectRaw(
            "{$day} as day,
            SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) as sent,
            SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as send_failed,
            SUM(CASE WHEN status = 'sent' AND delivery_status = 'delivered' THEN 1 ELSE 0 END) as delivered,
            SUM(CASE WHEN status = 'sent' AND delivery_status = 'failed' THEN 1 ELSE 0 END) as delivery_failed,
            SUM(CASE WHEN status = 'sent' AND delivery_status = 'pending' THEN 1 ELSE 0 END) as pending,
            SUM(CASE WHEN status = 'sent' AND delivery_status = 'unknown' THEN 1 ELSE 0 END) as unknown_count,
            SUM(CASE WHEN status = 'sent' THEN COALESCE(cost, 0) ELSE 0 END) as cost,
            SUM(CASE WHEN status = 'sent' AND cost IS NOT NULL THEN 1 ELSE 0 END) as costed,
            SUM(CASE WHEN status = 'sent' AND COALESCE(delivery_status, '') <> 'failed' THEN COALESCE(cost, 0) ELSE 0 END) as net_cost",
        )->groupBy(DB::raw($day))->get();

        $daily = [];
        foreach ($rows as $row) {
            $daily[substr((string) $row->day, 0, 10)] = [
                'sent' => (int) $row->sent, 'sendFailed' => (int) $row->send_failed, 'delivered' => (int) $row->delivered,
                'deliveryFailed' => (int) $row->delivery_failed, 'pending' => (int) $row->pending, 'unknown' => (int) $row->unknown_count,
                'cost' => (float) $row->cost, 'costed' => (int) $row->costed, 'netCost' => (float) $row->net_cost,
            ];
        }

        return $daily;
    }

    /**
     * @param  array<string, array<string, int|float>>  $daily
     * @return array{sent: int, sendFailed: int, delivered: int, deliveryFailed: int, pending: int, unknown: int, cost: float, costed: int, netCost: float, deliveryRate: float|null}
     */
    private function totals(array $daily): array
    {
        $totals = ['sent' => 0, 'sendFailed' => 0, 'delivered' => 0, 'deliveryFailed' => 0, 'pending' => 0, 'unknown' => 0, 'cost' => 0.0, 'costed' => 0, 'netCost' => 0.0];
        foreach ($daily as $row) {
            foreach ($totals as $key => $value) {
                $totals[$key] = $value + $row[$key];
            }
        }
        $reported = $totals['delivered'] + $totals['deliveryFailed'];
        $totals['deliveryRate'] = $reported > 0 ? round($totals['delivered'] / $reported * 100, 1) : null;
        $totals['cost'] = round((float) $totals['cost'], 4);
        $totals['netCost'] = round((float) $totals['netCost'], 4);

        return $totals;
    }

    /** @return array{value: float|null, currency: string|null, fetchedAt: string|null} */
    private function balance(ProviderSettings $settings): array
    {
        $state = $settings->state['balance'] ?? null;
        if (! is_array($state) || ! isset($state['value']) || ! is_numeric($state['value'])) {
            return ['value' => null, 'currency' => null, 'fetchedAt' => null];
        }

        return [
            'value' => (float) $state['value'],
            'currency' => is_string($state['currency'] ?? null) ? $state['currency'] : null,
            'fetchedAt' => $this->stateString($state['fetched_at'] ?? null),
        ];
    }

    /** @return array<string, mixed> */
    private function logRow(SmsSendLog $row): array
    {
        return [
            'id' => (int) $row->id,
            'createdAt' => $row->created_at?->toIso8601String(),
            'provider' => $row->provider,
            'purpose' => $row->purpose,
            'phone' => $this->mask($row->phone_last4),
            'status' => $row->status,
            'providerStatus' => $row->provider_status,
            'providerMessage' => $row->provider_message,
            'requestId' => $row->request_id,
            'cost' => $row->cost,
            'currency' => $row->currency,
            'deliveryStatus' => $row->delivery_status,
            'deliveryRawStatus' => $row->delivery_raw_status,
            'deliveryDescription' => $row->delivery_description,
            'deliveryFailedReason' => $row->delivery_failed_reason,
            'deliveryReportedAt' => $row->delivery_reported_at?->toIso8601String(),
        ];
    }

    private function mask(?string $last4): string
    {
        return str_repeat('•', 6).($last4 ?? '••••');
    }

    /**
     * Silent when the webhook is configured, SMS that can be matched (they carry a request id) were sent in the last 24 hours,
     * and no delivery report arrived in those 24 hours.
     *
     * @return array{configured: bool, lastReceivedAt: string|null, silent: bool, silentMessage: string|null}
     */
    private function webhookPayload(bool $configured, ?string $lastReceivedAt): array
    {
        $silent = false;
        if ($configured) {
            // Sends from the last hour do not count: their report may simply not have arrived yet.
            $since = now()->subDay();
            $received = null;
            if ($lastReceivedAt !== null) {
                try {
                    $received = CarbonImmutable::parse($lastReceivedAt);
                } catch (Throwable) {
                    $received = null;
                }
            }
            $silent = ($received === null || $received->lessThan($since))
                && SmsSendLog::query()->where('provider', 'apitxt')->where('status', 'sent')->whereNotNull('request_id')
                    ->whereBetween('created_at', [$since, now()->subHour()])->exists();
        }

        return [
            'configured' => $configured,
            'lastReceivedAt' => $lastReceivedAt,
            'silent' => $silent,
            'silentMessage' => $silent ? 'SMS were sent in the last 24 hours but no delivery report arrived. Check the callback URL registered in the APITxT dashboard and APITXT_WEBHOOK_TOKEN.' : null,
        ];
    }

    private function webhookConfigured(): bool
    {
        $token = config('services.apitxt.webhook_token');

        return is_string($token) && strlen($token) >= 32;
    }

    /**
     * Unit and caveats of the balance (and the cost figures shown beside it). INR and USD are shown as they are. A missing
     * currency is shown as INR with an explicit assumption note. Any other currency has no unit the UI can render, so its
     * values are unavailable with a reason.
     *
     * @return array{unit: string, supported: bool, note: string|null, reason: string|null}
     */
    private function currencyInfo(float|int|null $value, ?string $currency): array
    {
        $code = strtoupper(trim((string) $currency));
        if ($code === 'USD') {
            return ['unit' => 'usd', 'supported' => true, 'note' => null, 'reason' => null];
        }
        if ($code === 'INR' || $value === null) {
            return ['unit' => 'inr', 'supported' => true, 'note' => null, 'reason' => null];
        }
        if ($code === '') {
            return ['unit' => 'inr', 'supported' => true, 'note' => 'Currency not reported by APITxT; assumed INR.', 'reason' => null];
        }

        return ['unit' => 'inr', 'supported' => false, 'note' => null, 'reason' => "Balance currency {$code} is not supported."];
    }

    private function stateString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
