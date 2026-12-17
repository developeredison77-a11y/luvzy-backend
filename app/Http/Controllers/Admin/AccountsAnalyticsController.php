<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AccountsAnalyticsIndexRequest;
use App\Http\Requests\Admin\ExportAccountsAnalyticsRequest;
use App\Http\Requests\Admin\UpdateAccountsAnalyticsSettingsRequest;
use App\Models\AccountAnalyticsAlert;
use App\Models\AccountAnalyticsSyncLog;
use App\Models\AdminUser;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsCache;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsOverviewService;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsSettingsService;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsSyncService;
use App\Services\Admin\AccountsAnalytics\AlertService;
use App\Services\Admin\AccountsAnalytics\ProviderRegistry;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSyncException;
use App\Services\Admin\AdminAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Read-only module: nothing here writes to Razorpay, Agora or APITxT. */
final class AccountsAnalyticsController extends Controller
{
    public function index(
        AccountsAnalyticsIndexRequest $request,
        ProviderRegistry $registry,
        AccountsAnalyticsSyncService $sync,
        AccountsAnalyticsSettingsService $settings,
        AccountsAnalyticsOverviewService $overview,
        AccountsAnalyticsCache $cache,
        AlertService $alerts,
    ): Response {
        /** @var AdminUser $admin */
        $admin = $request->user('admin');
        $period = $request->period();
        $tab = $request->tab();
        $can = [
            'sync' => $admin->hasPermission('accounts_analytics.sync'),
            'manage' => $admin->hasPermission('accounts_analytics.manage'),
            'export' => $admin->hasPermission('exports.create'),
            'viewUsers' => $admin->hasPermission('users.view'),
        ];

        $tabs = [['key' => 'overview', 'label' => 'Overview']];
        $datasets = [];
        $props = ['overview' => null, 'agora' => null, 'razorpay' => null, 'apitxt' => null];
        foreach ($registry->all() as $provider) {
            $tabs[] = ['key' => $provider->key(), 'label' => $provider->label()];
            $props[$provider->key()] = null;
            if ($can['export']) {
                foreach ($provider->exportDatasets() as $key => $label) {
                    $datasets[] = ['key' => $key, 'label' => $label, 'provider' => $provider->key()];
                }
            }
        }

        if ($tab === 'overview') {
            $props['overview'] = $cache->remember(
                $registry->keys(),
                'overview:'.$period->fromDate().':'.$period->toDate(),
                (int) config('accounts_analytics.cache_ttl', 600),
                static fn (): array => $overview->build($period),
            );
        } else {
            $provider = $registry->get($tab);
            $props[$tab] = $provider->tab($period, $settings->for($tab), $admin, $request->filters());
        }

        return Inertia::render('Admin/AccountsAnalytics/Index', [
            'tab' => $tab,
            'tabs' => $tabs,
            'period' => $period->toArray(),
            'providers' => $sync->status(),
            'alerts' => $alerts->open(50),
            'exportDatasets' => $datasets,
            'generatedAt' => now()->toIso8601String(),
            'can' => $can,
        ] + $props);
    }

    public function syncStatus(Request $request, ProviderRegistry $registry, AccountsAnalyticsSyncService $sync): JsonResponse
    {
        $data = $request->validate(['provider' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', $registry->keys())]]);
        $provider = isset($data['provider']) && $data['provider'] !== '' ? (string) $data['provider'] : null;

        return response()->json([
            'providers' => $sync->status($provider),
            'logs' => $sync->recentLogs($provider, 10),
            'serverTime' => now()->toIso8601String(),
        ]);
    }

    public function sync(Request $request, string $provider, ProviderRegistry $registry, AccountsAnalyticsSyncService $sync, AdminAuditService $audit): JsonResponse
    {
        $registry->get($provider);
        $admin = $request->user('admin');

        try {
            $result = $sync->request($provider, 'manual', $admin);
        } catch (ProviderSyncException $e) {
            $audit->record($request, 'accounts_analytics.sync_requested', 'failed', $admin, AccountAnalyticsSyncLog::class, null, null, null, ['provider' => $provider, 'code' => $e->errorCode()]);

            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode()], 422);
        }

        $audit->record($request, 'accounts_analytics.sync_requested', 'succeeded', $admin, AccountAnalyticsSyncLog::class, $result['log']->id, null, null, [
            'provider' => $provider, 'already_running' => $result['alreadyRunning'],
        ]);

        return response()->json(
            ['sync' => $result['log']->toStatusArray(), 'alreadyRunning' => $result['alreadyRunning']],
            $result['alreadyRunning'] ? 200 : 202,
        );
    }

    public function updateSettings(
        UpdateAccountsAnalyticsSettingsRequest $request,
        string $provider,
        AccountsAnalyticsSettingsService $settings,
        AccountsAnalyticsCache $cache,
        AdminAuditService $audit,
    ): RedirectResponse {
        $payload = $request->payload();
        $admin = $request->user('admin');
        $changed = $settings->update($provider, $payload['enabled'], $payload['config'], $admin);
        $cache->bump($provider);

        $audit->record(
            $request, 'accounts_analytics.settings_updated', 'succeeded', $admin, AccountAnalyticsSyncLog::class, null, $payload['reason'],
            ['provider' => $provider] + $changed['before'], ['provider' => $provider] + $changed['after'],
        );

        return back()->with('success', 'Settings saved.');
    }

    public function acknowledgeAlert(Request $request, AccountAnalyticsAlert $alert, AlertService $alerts, AdminAuditService $audit): RedirectResponse
    {
        $admin = $request->user('admin');
        $alerts->acknowledge($alert, $admin);
        $audit->record($request, 'accounts_analytics.alert_acknowledged', 'succeeded', $admin, AccountAnalyticsAlert::class, $alert->id, null, null, [
            'provider' => $alert->provider, 'rule' => $alert->rule,
        ]);

        return back()->with('success', 'Alert acknowledged.');
    }

    public function export(ExportAccountsAnalyticsRequest $request, ProviderRegistry $registry, AdminAuditService $audit): StreamedResponse
    {
        $dataset = (string) $request->validated('dataset');
        $provider = $registry->providerForDataset($dataset);
        abort_if($provider === null, 404);
        $period = $request->period();
        $cap = (int) config('accounts_analytics.export_row_cap', 10000);

        $export = $provider->exportRows($dataset, $period, $request->user('admin'));
        $rows = [];
        foreach ($export['rows'] as $row) {
            abort_if(count($rows) >= $cap, 413, 'Narrow the period to export at most '.number_format($cap).' rows.');
            $rows[] = $row;
        }

        $audit->record(
            $request, 'accounts_analytics.exported', 'succeeded', $request->user('admin'), AccountAnalyticsSyncLog::class, null,
            trim((string) $request->validated('reason')), null,
            ['dataset' => $dataset, 'from' => $period->fromDate(), 'to' => $period->toDate(), 'row_count' => count($rows)],
        );

        return response()->streamDownload(static function () use ($export, $rows): void {
            $output = fopen('php://output', 'w');
            $write = static function (array $cells) use ($output): void {
                fputcsv($output, array_map(static fn (mixed $cell): string => self::csvSafe($cell), $cells), ',', '"', '\\', "\r\n");
            };
            $write($export['headers']);
            foreach ($rows as $row) {
                $write($row);
            }
            fclose($output);
        }, 'luvzy-'.str_replace('_', '-', $dataset).'-'.now()->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Neutralises spreadsheet formulas in exported text. */
    private static function csvSafe(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        $text = (string) ($value ?? '');

        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$text : $text;
    }
}
