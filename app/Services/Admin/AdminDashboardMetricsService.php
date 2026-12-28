<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\Story;
use App\Models\StoryReport;
use App\Models\UserReport;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

final class AdminDashboardMetricsService
{
    public function __construct(
        private readonly FinanceUsageMetricsService $usage,
        private readonly PlatformEarningsService $earnings,
    ) {}

    public function for(AdminUser $admin, Carbon $from, Carbon $to): array
    {
        $metrics = [];

        if ($admin->hasPermission('reports.review')) {
            // Child safety reports stay out of the general dashboard.
            $userReports = UserReport::query()->where('is_sensitive', false);
            $storyReports = StoryReport::query()->where('is_sensitive', false);

            $metrics['moderation'] = [
                'openUserReports' => (clone $userReports)->whereNotIn('status', ['resolved', 'dismissed'])->count(),
                'openStoryReports' => (clone $storyReports)->whereNotIn('status', ['resolved', 'dismissed'])->count(),
                'urgentUserReports' => (clone $userReports)->whereIn('priority', ['high', 'urgent'])->whereNotIn('status', ['resolved', 'dismissed'])->count(),
                'urgentStoryReports' => (clone $storyReports)->whereIn('priority', ['high', 'urgent'])->whereNotIn('status', ['resolved', 'dismissed'])->count(),
                'userReportsInPeriod' => (clone $userReports)->whereBetween('created_at', [$from, $to])->count(),
                'storyReportsInPeriod' => (clone $storyReports)->whereBetween('created_at', [$from, $to])->count(),
                'userReportStatuses' => $this->statusCounts(clone $userReports),
                'storyReportStatuses' => $this->statusCounts(clone $storyReports),
            ];
        }

        if ($admin->hasPermission('stories.moderate')) {
            $metrics['stories'] = [
                // Same semantics as the admin Stories index: published (approved/active) and not yet expired; hidden
                // stories are not "active" because members cannot see them.
                'active' => Story::query()->whereIn('status', ['approved', 'active'])->whereNull('hidden_at')->where('expires_at', '>', now())->count(),
                'expired' => Story::query()->whereIn('status', ['approved', 'active'])->whereNotNull('expires_at')->where('expires_at', '<=', now())->count(),
                'removed' => Story::query()->where('status', 'removed')->count(),
                'createdInPeriod' => Story::withTrashed()->whereBetween('created_at', [$from, $to])->count(),
            ];
        }

        if ($admin->hasPermission('wallets.view')) {
            $balances = WalletAccount::query()
                ->selectRaw('asset_type, unit_code, SUM(balance_units) AS balance_units')
                ->groupBy('asset_type', 'unit_code')
                ->orderBy('asset_type')
                ->orderBy('unit_code')
                ->get()
                ->map(static fn (WalletAccount $account): array => [
                    'assetType' => $account->asset_type,
                    'unitCode' => $account->unit_code,
                    'balanceUnits' => (string) $account->getRawOriginal('balance_units'),
                ])->values()->all();

            $ledgerCounts = WalletLedgerEntry::query()
                ->whereBetween('created_at', [$from, $to])
                ->selectRaw('direction, COUNT(*) AS total')
                ->groupBy('direction')
                ->pluck('total', 'direction')
                ->map(static fn ($count): int => (int) $count)
                ->all();

            $metrics['finance']['wallets'] = [
                'balances' => $balances,
                'ledgerEntriesInPeriod' => (int) array_sum($ledgerCounts),
                'creditsInPeriod' => (int) ($ledgerCounts['credit'] ?? 0),
                'debitsInPeriod' => (int) ($ledgerCounts['debit'] ?? 0),
            ];
        }

        if ($admin->hasPermission('withdrawals.review')) {
            $pending = WithdrawalRequest::query()->where('status', 'pending');
            $withdrawalStatuses = WithdrawalRequest::query()
                ->selectRaw('status, COUNT(*) AS request_count')
                ->groupBy('status')
                ->orderBy('status')
                ->pluck('request_count', 'status')
                ->map(static fn ($count): int => (int) $count)
                ->all();
            $pendingByCurrency = (clone $pending)
                ->selectRaw('currency, COUNT(*) AS request_count, SUM(amount_minor) AS amount_minor')
                ->groupBy('currency')
                ->orderBy('currency')
                ->get()
                ->map(static fn (WithdrawalRequest $request): array => [
                    'currency' => $request->currency,
                    'requestCount' => (int) $request->request_count,
                    'amountMinor' => (string) $request->getRawOriginal('amount_minor'),
                ])->values()->all();

            $metrics['finance']['withdrawals'] = [
                'pendingCount' => (clone $pending)->count(),
                'statusCounts' => $withdrawalStatuses,
                'pendingByCurrency' => $pendingByCurrency,
                'requestedInPeriod' => WithdrawalRequest::query()->whereBetween('requested_at', [$from, $to])->count(),
            ];
        }

        if ($admin->hasPermission('payments.view')) {
            $metrics['finance']['payments'] = $this->usage->payments($from, $to);
        }

        if ($admin->hasPermission('wallets.view')) {
            $metrics['finance']['usage'] = $this->usage->ledgerUsage($from, $to);
            $metrics['finance']['earnings'] = $this->earnings->summary($from, $to);
        }

        if ($admin->hasPermission('calls.view')) {
            $metrics['calls'] = $this->usage->calls($from, $to);
        }

        return $metrics;
    }

    /** @return array<string, int> */
    private function statusCounts(Builder $query): array
    {
        return $query->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->orderBy('status')
            ->pluck('total', 'status')
            ->map(static fn ($count): int => (int) $count)
            ->all();
    }
}
