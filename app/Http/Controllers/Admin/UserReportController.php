<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminReportIndexRequest;
use App\Http\Requests\Admin\UpdateUserReportRequest;
use App\Models\UserReport;
use App\Models\UserReportStatusHistory;
use App\Services\Admin\UserReportReviewService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

final class UserReportController extends Controller
{
    public function index(AdminReportIndexRequest $request): Response
    {
        $filters = $request->filters();
        $from = Carbon::parse($filters['from'] ?? now()->subDays(13)->toDateString())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();
        // Child safety reports are never part of the ordinary queue, whatever the admin may see elsewhere.
        $query = UserReport::query()
            ->where('is_sensitive', false)
            ->select(['id', 'reported_user_id', 'category', 'status', 'priority', 'created_at'])
            ->when($filters['search'] ?? null, function ($builder, string $search): void {
                $builder->where(static function ($nested) use ($search): void {
                    if (ctype_digit($search)) {
                        $nested->where('id', (int) $search)->orWhere('reported_user_id', (int) $search);
                    } else {
                        $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                        $nested->where('category', 'like', '%'.$term.'%');
                    }
                });
            })
            ->when($filters['status'] ?? null, fn ($builder, string $status) => $builder->where('status', $status))
            ->when($filters['priority'] ?? null, fn ($builder, string $priority) => $builder->where('priority', $priority))
            ->when($filters['from'] ?? null, fn ($builder) => $builder->where('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($builder) => $builder->where('created_at', '<=', $to));
        $sortColumns = ['created_at' => 'created_at', 'status' => 'status', 'priority' => 'priority', 'category' => 'category'];
        $sort = $filters['sort'] ?? 'created_at';
        $direction = $filters['direction'] ?? 'desc';

        $reports = (clone $query)->withCount('messages')->orderBy($sortColumns[$sort], $direction)
            ->paginate((int) ($filters['per_page'] ?? 10))
            ->withQueryString()
            ->through(static fn (UserReport $report): array => [
                'id' => $report->id,
                'reportedUserId' => $report->reported_user_id,
                'category' => $report->category,
                'status' => $report->status,
                'priority' => $report->priority,
                'messageCount' => (int) $report->messages_count,
                'createdAt' => $report->created_at?->toISOString(),
            ]);

        $summary = [
            'matchingReports' => (clone $query)->count('id'),
            'openReports' => (clone $query)->where('status', 'open')->count('id'),
            'urgentReports' => (clone $query)->whereIn('priority', ['high', 'urgent'])->whereNotIn('status', ['resolved', 'dismissed'])->count('id'),
            'resolvedInRange' => UserReportStatusHistory::query()->where('to_status', 'resolved')->whereHas('report', fn ($report) => $report->where('is_sensitive', false))->whereBetween('created_at', [$from, $to])->count(),
        ];

        $trendCounts = UserReport::query()->where('is_sensitive', false)->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->whereBetween('created_at', [$from, $to])->groupBy('day')->pluck('total', 'day');
        $trend = [];
        for ($date = $from->copy()->startOfDay(); $date->lte($to->copy()->startOfDay()); $date->addDay()) {
            $key = $date->toDateString();
            $trend[] = ['date' => $key, 'reports' => (int) ($trendCounts[$key] ?? 0)];
        }

        $statuses = (clone $query)->reorder()->select('status')->selectRaw('COUNT(*) as total')->groupBy('status')->pluck('total', 'status')
            ->map(static fn ($count, $status): array => ['status' => $status, 'count' => (int) $count])->values();

        return Inertia::render('Admin/Reports/Index', [
            'reports' => $reports,
            'filters' => $filters,
            'analytics' => ['summary' => $summary, 'trend' => $trend, 'statuses' => $statuses, 'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()]],
            'can' => ['review' => true],
        ]);
    }

    public function show(AdminReportIndexRequest $request, UserReport $report): Response
    {
        abort_if($report->is_sensitive, 404);

        return $this->renderReport($report, $request->filters());
    }

    private function renderReport(UserReport $report, array $filters): Response
    {
        $admin = auth('admin')->user();
        $report->load([
            'reportedUser:id,name',
            'messages.sender:id,name',
            'statusHistories' => fn ($query) => $query->with('actor:id,name')->limit(20),
        ]);

        return Inertia::render('Admin/Reports/Show', [
            'report' => [
                'id' => $report->id,
                'reportedUserId' => $report->reported_user_id,
                'reportedUserName' => $report->reportedUser?->name,
                'category' => $report->category,
                'description' => $report->description,
                'status' => $report->status,
                'priority' => $report->priority,
                'createdAt' => $report->created_at?->toISOString(),
                'messages' => $report->messages->map(static fn ($message): array => [
                    'id' => $message->id,
                    'conversationId' => $message->conversation_id,
                    'chatMessageId' => $message->chat_message_id,
                    'senderId' => $message->sender_id,
                    'senderName' => $message->sender?->name,
                    'body' => $message->body_snapshot,
                    'sentAt' => $message->sent_at?->toISOString(),
                ])->values(),
                'history' => $report->statusHistories->map(static fn ($history): array => [
                    'from' => $history->from_status,
                    'to' => $history->to_status,
                    'reason' => $history->reason,
                    'actor' => $history->actor?->name ?? 'Administrator removed',
                    'createdAt' => $history->created_at?->toISOString(),
                ])->values(),
            ],
            'filters' => $filters,
            'can' => [
                'viewUsers' => $admin?->hasPermission('users.view') ?? false,
                'viewConversation' => $admin?->hasPermission('conversations.view') ?? false,
            ],
        ]);
    }

    public function updateStatus(UpdateUserReportRequest $request, UserReport $report, UserReportReviewService $service): RedirectResponse
    {
        abort_if($report->is_sensitive, 404);
        $service->transition(
            $request,
            $request->user('admin'),
            $report,
            $request->string('status')->toString(),
            $request->string('reason')->trim()->toString(),
        );

        return back()->with('success', 'Report review status updated and recorded.');
    }
}
