<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminStoryReportIndexRequest;
use App\Http\Requests\Admin\UpdateStoryReportRequest;
use App\Models\StoryReport;
use App\Models\StoryReportStatusHistory;
use App\Services\Admin\StoryReportReviewService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

final class StoryReportController extends Controller
{
    public function index(AdminStoryReportIndexRequest $request): Response
    {
        $filters = $request->filters();
        $from = Carbon::parse($filters['from'] ?? now()->subDays(13)->toDateString())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();
        // Child safety reports are never part of the ordinary queue.
        $query = StoryReport::query()
            ->where('is_sensitive', false)
            ->select(['id', 'story_id', 'category', 'status', 'priority', 'created_at'])
            ->when($filters['search'] ?? null, function ($builder, string $search): void {
                $builder->where(static function ($nested) use ($search): void {
                    if (ctype_digit($search)) {
                        $nested->where('id', (int) $search)->orWhere('story_id', (int) $search);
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
        $reports = (clone $query)->orderBy($sortColumns[$sort], $direction)
            ->paginate((int) ($filters['per_page'] ?? 10))
            ->withQueryString()
            ->through(static fn (StoryReport $report): array => [
                'id' => $report->id,
                'storyId' => $report->story_id,
                'category' => $report->category,
                'status' => $report->status,
                'priority' => $report->priority,
                'createdAt' => $report->created_at?->toISOString(),
            ]);

        $summary = [
            'matchingReports' => (clone $query)->count('id'),
            'openReports' => (clone $query)->where('status', 'open')->count('id'),
            'urgentReports' => (clone $query)->whereIn('priority', ['high', 'urgent'])->whereNotIn('status', ['resolved', 'dismissed'])->count('id'),
            'resolvedInRange' => StoryReportStatusHistory::query()->where('to_status', 'resolved')->whereHas('report', fn ($report) => $report->where('is_sensitive', false))->whereBetween('created_at', [$from, $to])->count(),
        ];
        $trendCounts = StoryReport::query()->where('is_sensitive', false)->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->whereBetween('created_at', [$from, $to])->groupBy('day')->pluck('total', 'day');
        $trend = [];
        for ($date = $from->copy()->startOfDay(); $date->lte($to->copy()->startOfDay()); $date->addDay()) {
            $key = $date->toDateString();
            $trend[] = ['date' => $key, 'reports' => (int) ($trendCounts[$key] ?? 0)];
        }
        $statuses = (clone $query)->reorder()->select('status')->selectRaw('COUNT(*) as total')->groupBy('status')->pluck('total', 'status')
            ->map(static fn ($count, $status): array => ['status' => $status, 'count' => (int) $count])->values();

        return Inertia::render('Admin/StoryReports/Index', [
            'reports' => $reports,
            'filters' => $filters,
            'can' => ['viewStories' => $request->user('admin')?->hasPermission('stories.view') ?? false],
            'analytics' => ['summary' => $summary, 'trend' => $trend, 'statuses' => $statuses, 'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()]],
        ]);
    }

    public function show(AdminStoryReportIndexRequest $request, StoryReport $report): Response
    {
        abort_if($report->is_sensitive, 404);

        return $this->renderReport($report, $request->filters());
    }

    public function updateStatus(UpdateStoryReportRequest $request, StoryReport $report, StoryReportReviewService $service): RedirectResponse
    {
        abort_if($report->is_sensitive, 404);
        $service->transition(
            $request,
            $request->user('admin'),
            $report,
            $request->string('status')->toString(),
            $request->string('reason')->trim()->toString(),
        );

        return back()->with('success', 'Story report updated and review action recorded.');
    }

    private function renderReport(StoryReport $report, array $filters): Response
    {
        $report->load([
            'story:id,user_id,status,media_type',
            'story.user:id,name',
            'statusHistories' => fn ($query) => $query->with('actor:id,name')->limit(20),
        ]);
        $admin = auth('admin')->user();

        return Inertia::render('Admin/StoryReports/Show', [
            'report' => [
                'id' => $report->id,
                'storyId' => $report->story_id,
                'reportedUserId' => $report->story?->user_id,
                'reportedUserName' => $report->story?->user?->name,
                'storyStatus' => $report->story?->status,
                'category' => $report->category,
                'description' => $report->description,
                'status' => $report->status,
                'priority' => $report->priority,
                'createdAt' => $report->created_at?->toISOString(),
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
                'viewStories' => $admin?->hasPermission('stories.view') ?? false,
            ],
        ]);
    }
}
