<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Contracts;

use App\Models\AdminUser;
use App\Services\Admin\AccountsAnalytics\AlertService;
use App\Services\Admin\AccountsAnalytics\Support\Period;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSettings;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSyncException;
use App\Services\Admin\AccountsAnalytics\Support\SyncContext;
use App\Services\Admin\AccountsAnalytics\Support\SyncResult;

interface AnalyticsProvider
{
    public function key(): string;

    public function label(): string;

    /** Human readable problems with the provider credentials or endpoints. Never contains a secret value. @return list<string> */
    public function configurationIssues(): array;

    /** @return array<string, mixed> */
    public function defaultConfig(): array;

    /** Validation rules for the `config.*` keys (keys are relative to `config.`). @return array<string, mixed> */
    public function configRules(): array;

    /** Snapshot scope: razorpay test|live, agora project id, apitxt ''. */
    public function scope(): string;

    /** @throws ProviderSyncException */
    public function sync(SyncContext $ctx): SyncResult;

    public function evaluateAlerts(ProviderSettings $settings, AlertService $alerts): void;

    /** Metric arrays for the overview tab. @return list<array<string, mixed>> */
    public function overview(Period $period, ProviderSettings $settings): array;

    /**
     * Props of this provider's own tab.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function tab(Period $period, ProviderSettings $settings, AdminUser $admin, array $filters): array;

    /** dataset key => label. @return array<string, string> */
    public function exportDatasets(): array;

    /** @return array{headers: list<string>, rows: iterable<list<scalar|null>>} */
    public function exportRows(string $dataset, Period $period, AdminUser $admin): array;
}
