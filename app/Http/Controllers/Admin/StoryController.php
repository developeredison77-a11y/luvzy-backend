<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminStoryIndexRequest;
use App\Http\Requests\Admin\UpdateStoryStatusRequest;
use App\Models\Story;
use App\Services\Admin\StoryModerationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

final class StoryController extends Controller
{
    public function index(AdminStoryIndexRequest $request): Response
    {
        $filters = $request->filters();
        $from = Carbon::parse($filters['from'] ?? now()->subDays(13)->toDateString())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();
        $query = Story::query()
            ->select(['id', 'user_id', 'media_type', 'media_size_bytes', 'status', 'expires_at', 'created_at'])
            ->when($filters['search'] ?? null, function ($builder, string $search): void {
                if (ctype_digit($search)) {
                    $builder->where(fn ($nested) => $nested->where('id', (int) $search)->orWhere('user_id', (int) $search));
                }
            })
            ->when($filters['status'] ?? null, function ($builder, string $status): void {
                if ($status === 'expired') {
                    $builder->where('status', 'active')->whereNotNull('expires_at')->where('expires_at', '<=', now());
                } elseif ($status === 'active') {
                    $builder->where('status', 'active')->where(fn ($nested) => $nested->whereNull('expires_at')->orWhere('expires_at', '>', now()));
                } else {
                    $builder->where('status', $status);
                }
            })
            ->when($filters['from'] ?? null, fn ($builder) => $builder->where('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($builder) => $builder->where('created_at', '<=', $to));

        $sortColumns = ['created_at' => 'created_at', 'media_type' => 'media_type'];
        $sort = $filters['sort'] ?? 'created_at';
        $direction = $filters['direction'] ?? 'desc';
        $storiesQuery = clone $query;
        if ($sort === 'status') {
            $storiesQuery->orderByRaw("CASE WHEN status = 'active' AND expires_at IS NOT NULL AND expires_at <= ? THEN 'expired' ELSE status END {$direction}", [now()]);
        } else {
            $storiesQuery->orderBy($sortColumns[$sort], $direction);
        }
        $stories = $storiesQuery->orderBy('id', $direction)
            ->paginate((int) ($filters['per_page'] ?? 10))
            ->withQueryString()
            ->through(static fn (Story $story): array => [
                'id' => $story->id,
                'userId' => $story->user_id,
                'mediaType' => $story->media_type,
                'mediaSizeBytes' => $story->media_size_bytes,
                'status' => $story->status === 'active' && $story->expires_at?->isPast() ? 'expired' : $story->status,
                'createdAt' => $story->created_at?->toISOString(),
                'expiresAt' => $story->expires_at?->toISOString(),
            ]);

        $summary = [
            'activeStories' => Story::query()->where('status', 'active')->where(fn ($builder) => $builder->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count(),
            'expiredStories' => Story::query()->where('status', 'active')->whereNotNull('expires_at')->where('expires_at', '<=', now())->count(),
            'removedStories' => Story::query()->where('status', 'removed')->count(),
        ];
        $dailyMediaCounts = Story::query()
            ->selectRaw('DATE(created_at) as day, media_type, COUNT(*) as total')
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('day', 'media_type')
            ->orderBy('day')
            ->get();
        $dailyCounts = [];
        $mediaTypeCounts = [];
        foreach ($dailyMediaCounts as $row) {
            $day = (string) $row->day;
            $type = (string) $row->media_type;
            $count = (int) $row->total;
            $dailyCounts[$day] = ($dailyCounts[$day] ?? 0) + $count;
            $mediaTypeCounts[$type] = ($mediaTypeCounts[$type] ?? 0) + $count;
        }
        $trend = [];
        for ($date = $from->copy()->startOfDay(); $date->lte($to->copy()->startOfDay()); $date->addDay()) {
            $key = $date->toDateString();
            $trend[] = ['date' => $key, 'stories' => (int) ($dailyCounts[$key] ?? 0)];
        }
        $mediaTypes = collect($mediaTypeCounts)
            ->sortKeys()
            ->map(static fn (int $count, string $mediaType): array => ['mediaType' => $mediaType, 'count' => $count])
            ->values();
        $statusDistribution = [
            ['status' => 'active', 'count' => $summary['activeStories']],
            ['status' => 'expired', 'count' => $summary['expiredStories']],
            ['status' => 'removed', 'count' => $summary['removedStories']],
        ];

        return Inertia::render('Admin/Stories/Index', [
            'stories' => $stories,
            'filters' => $filters,
            'analytics' => ['summary' => $summary, 'trend' => $trend, 'statusDistribution' => $statusDistribution, 'mediaTypes' => $mediaTypes, 'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()], 'timezone' => config('app.timezone')],
        ]);
    }

    public function show(AdminStoryIndexRequest $request, Story $story): Response
    {
        $story->load(['statusHistories' => fn ($query) => $query->with('actor:id,name')->limit(20)]);

        return Inertia::render('Admin/Stories/Show', [
            'story' => [
                'id' => $story->id,
                'userId' => $story->user_id,
                'mediaType' => $story->media_type,
                'mediaSizeBytes' => $story->media_size_bytes,
                'status' => $story->status === 'active' && $story->expires_at?->isPast() ? 'expired' : $story->status,
                'createdAt' => $story->created_at?->toISOString(),
                'expiresAt' => $story->expires_at?->toISOString(),
                'history' => $story->statusHistories->map(static fn ($history): array => [
                    'from' => $history->from_status,
                    'to' => $history->to_status,
                    'reason' => $history->reason,
                    'actor' => $history->actor?->name ?? 'Administrator removed',
                    'createdAt' => $history->created_at?->toISOString(),
                ])->values(),
            ],
            'canRemove' => $story->status === 'active',
            'filters' => $request->filters(),
            'timezone' => config('app.timezone'),
        ]);
    }

    public function updateStatus(UpdateStoryStatusRequest $request, Story $story, StoryModerationService $service): RedirectResponse
    {
        $service->remove($request, $request->user('admin'), $story, $request->string('reason')->trim()->toString());

        return back()->with('success', 'Story removed and moderation action recorded.');
    }
}
