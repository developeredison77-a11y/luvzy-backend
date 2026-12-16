<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DashboardFiltersRequest;
use App\Services\Admin\AdminDashboardMetricsService;
use App\Services\Admin\DashboardAnalyticsService;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

final class DashboardController extends Controller
{
    public function __invoke(
        DashboardFiltersRequest $request,
        DashboardAnalyticsService $analytics,
        AdminDashboardMetricsService $dashboardMetrics,
    ): Response {
        $admin = $request->user('admin');
        $filters = $request->validated();
        $timezone = config('app.timezone', 'UTC');
        $today = Carbon::now($timezone)->startOfDay();
        $from = Carbon::parse($filters['from'] ?? $today->copy()->subDays(29)->toDateString(), $timezone)->startOfDay();
        $to = Carbon::parse($filters['to'] ?? $today->toDateString(), $timezone)->endOfDay();

        $can = [
            'usersView' => $admin->hasPermission('users.view'),
            'reportsReview' => $admin->hasPermission('reports.review'),
            'walletsView' => $admin->hasPermission('wallets.view'),
            'withdrawalsReview' => $admin->hasPermission('withdrawals.review'),
            'storiesModerate' => $admin->hasPermission('stories.moderate'),
            'paymentsView' => $admin->hasPermission('payments.view'),
            'callsView' => $admin->hasPermission('calls.view'),
        ];
        $fromUtc = $from->copy()->utc();
        $toUtc = $to->copy()->utc();
        $analyticsData = $analytics->build($admin, [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'timezone' => $timezone,
        ]);
        $metrics = $dashboardMetrics->for($admin, $fromUtc, $toUtc);

        return Inertia::render('Admin/Dashboard', [
            'filters' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'minDate' => $today->copy()->subDays(365)->toDateString(),
                'maxDate' => $today->toDateString(),
            ],
            'range' => $analyticsData['range'],
            'generatedAt' => $analyticsData['generatedAt'],
            'can' => $can,
            'summary' => $analyticsData['summary'],
            'registrations' => $analyticsData['registrations'],
            'walletLedgerTrend' => $analyticsData['walletLedgerTrend'],
            'availability' => $analyticsData['availability'],
            'metrics' => $metrics,
        ]);
    }
}
