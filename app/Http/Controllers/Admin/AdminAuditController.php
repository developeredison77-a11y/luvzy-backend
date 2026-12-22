<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminAuditIndexRequest;
use App\Models\AdminAuditLog;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

final class AdminAuditController extends Controller
{
    public function index(AdminAuditIndexRequest $request): Response
    {
        $filters = $request->filters();
        $actor = $request->user('admin');
        $isSuperAdmin = $actor->roles()->where('slug', 'super-admin')->exists();
        $allowedActions = [];
        $scopes = [];
        if ($actor->hasPermission('wallets.view')) {
            $allowedActions = array_merge($allowedActions, ['wallets.%', 'withdrawals.%', 'coin_packages.%']);
            $scopes[] = 'finance';
        }
        if ($actor->hasPermission('payments.view')) {
            $allowedActions[] = 'payments.%';
            // Payment events belong to the finance scope; label them separately only for payment-only roles.
            if (! in_array('finance', $scopes, true)) {
                $scopes[] = 'payments';
            }
        }
        if ($actor->hasPermission('reports.review')) {
            $allowedActions = array_merge($allowedActions, ['reports.%', 'story_reports.%', 'stories.%']);
            $scopes[] = 'moderation';
        }
        if ($actor->hasPermission('notifications.templates.manage')) {
            $allowedActions = array_merge($allowedActions, ['notification_templates.%', 'notification.campaign%']);
            $scopes[] = 'notifications';
        }
        // Each remaining module's events are visible to the permission that owns the module.
        foreach ([
            'host_plans.manage' => ['host_plans.%', 'finance'],
            'coin_revenue.manage' => ['coin_revenue.%', 'finance'],
            'gifts.settings.manage' => ['gifts.catalog.%', 'finance'],
            'accounts_analytics.view' => ['accounts_analytics.%', 'accounts analytics'],
            'spotlight.view' => ['spotlight.%', 'spotlight'],
            'referrals.view' => ['referrals.%', 'referrals'],
        ] as $permission => [$pattern, $scope]) {
            if ($actor->hasPermission($permission)) {
                $allowedActions[] = $pattern;
                if (! in_array($scope, $scopes, true)) {
                    $scopes[] = $scope;
                }
            }
        }
        $query = AdminAuditLog::query()->with('actor:id,name')
            ->when(! $isSuperAdmin, static function ($builder) use ($allowedActions): void {
                if ($allowedActions === []) {
                    $builder->whereRaw('1 = 0');

                    return;
                }

                $builder->where(static function ($scope) use ($allowedActions): void {
                    foreach ($allowedActions as $index => $pattern) {
                        $method = $index === 0 ? 'whereRaw' : 'orWhereRaw';
                        // "!" is the escape character (portable across MySQL and SQLite), so "_" matches only itself.
                        $scope->{$method}("action like ? escape '!'", [str_replace('_', '!_', $pattern)]);
                    }
                });
            })
            ->when($filters['action'] ?? null, fn ($builder, string $action) => $builder->where('action', $action))
            ->when($filters['result'] ?? null, fn ($builder, string $result) => $builder->where('result', $result))
            ->when($filters['actor_id'] ?? null, fn ($builder, int $adminId) => $builder->where('admin_user_id', $adminId))
            ->when($filters['search'] ?? null, function ($builder, string $search): void {
                $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $pattern = '%'.$term.'%';
                $builder->where(static fn ($nested) => $nested
                    ->where('action', 'like', $pattern)
                    ->orWhere('subject_type', 'like', $pattern)
                    ->orWhere('subject_id', 'like', $pattern)
                    ->orWhereHas('actor', fn ($admin) => $admin->where('name', 'like', $pattern)));
            });

        $from = Carbon::parse($filters['from'] ?? now()->subDays(13)->toDateString())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();
        $query->when($filters['from'] ?? null, fn ($builder) => $builder->where('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($builder) => $builder->where('created_at', '<=', $to));

        $sorts = ['created_at' => 'created_at', 'action' => 'action', 'result' => 'result'];
        $logs = (clone $query)->orderBy($sorts[$filters['sort'] ?? 'created_at'], $filters['direction'] ?? 'desc')
            ->paginate((int) ($filters['per_page'] ?? 10))->withQueryString()
            ->through(static fn (AdminAuditLog $log): array => [
                'id' => $log->id,
                'action' => $log->action,
                'result' => $log->result,
                // No admin id: a system action (for example a story auto-rejected after 7 days unreviewed).
                'actor' => $log->admin_user_id === null ? 'System' : ($log->actor?->name ?? 'Removed administrator'),
                'subjectType' => $log->subject_type,
                'subjectId' => $log->subject_id,
                'createdAt' => $log->created_at?->toISOString(),
            ]);

        $summary = (clone $query)->reorder()->selectRaw('result, COUNT(*) as total')->groupBy('result')->pluck('total', 'result');
        $daily = (clone $query)->reorder()->whereBetween('created_at', [$from, $to])->selectRaw('DATE(created_at) as day, result, COUNT(*) as total')->groupBy('day', 'result')->get()
            ->keyBy(static fn ($row): string => $row->day.'|'.$row->result);
        $trend = [];
        for ($date = $from->copy()->startOfDay(); $date->lte($to->copy()->startOfDay()); $date->addDay()) {
            $day = $date->toDateString();
            $trend[] = [
                'date' => $day,
                'succeeded' => (int) ($daily->get($day.'|succeeded')?->total ?? 0),
                'failed' => (int) ($daily->get($day.'|failed')?->total ?? 0),
                'denied' => (int) ($daily->get($day.'|denied')?->total ?? 0),
            ];
        }

        return Inertia::render('Admin/Audit/Index', [
            'logs' => $logs,
            'filters' => $filters,
            'analytics' => [
                'summary' => ['succeeded' => (int) ($summary['succeeded'] ?? 0), 'failed' => (int) ($summary['failed'] ?? 0), 'denied' => (int) ($summary['denied'] ?? 0)],
                'trend' => $trend,
                'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            ],
            'scope' => $isSuperAdmin ? 'all' : (implode('-and-', $scopes) ?: 'none'),
        ]);
    }
}
