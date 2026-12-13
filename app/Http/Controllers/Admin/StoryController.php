<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminStoryIndexRequest;
use App\Http\Requests\Admin\DeleteStoryRequest;
use App\Http\Requests\Admin\RemoveStoryCommentRequest;
use App\Http\Requests\Admin\UpdateStoryStatusRequest;
use App\Http\Requests\Admin\UpdateStoryVisibilityRequest;
use App\Listeners\AutoHideReportedStory;
use App\Models\Story;
use App\Models\StoryComment;
use App\Models\StoryReport;
use App\Models\StorySetting;
use App\Models\StoryStatusHistory;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\StoryModerationService;
use App\Services\Stories\StoryPageUpdates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class StoryController extends Controller
{
    public function index(AdminStoryIndexRequest $request): Response
    {
        $filters = $request->filters();
        // The list covers every story by default; the date range is an optional filter. Without one, the summary
        // tiles are all-time and only the submissions chart is limited to the last 14 days.
        $hasRange = isset($filters['from']) || isset($filters['to']);
        $from = Carbon::parse($filters['from'] ?? now()->subDays(13)->toDateString())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();
        $onlyDeleted = ($filters['deleted'] ?? 'without') === 'only';
        $newQuery = static fn () => $onlyDeleted ? Story::onlyTrashed() : Story::query();
        $query = $newQuery()
            ->with(['user:id,name', 'latestHideHistory'])
            ->withCount(['reports', 'reactions', 'comments', 'views'])
            ->when($filters['search'] ?? null, function ($builder, string $search): void {
                $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $builder->where(function ($nested) use ($search, $term): void {
                    if (ctype_digit($search)) {
                        $nested->where('id', (int) $search)->orWhere('user_id', (int) $search);
                    }
                    $nested->orWhereHas('user', fn ($user) => $user->where('name', 'like', '%'.$term.'%'));
                });
            })
            ->when($filters['status'] ?? null, function ($builder, string $status): void {
                match ($status) {
                    'active' => $builder->whereIn('status', ['approved', 'active'])->where('expires_at', '>', now()),
                    'expired' => $builder->whereIn('status', ['approved', 'active'])->whereNotNull('expires_at')->where('expires_at', '<=', now()),
                    'approved' => $builder->whereIn('status', ['approved', 'active'])->where('expires_at', '>', now()),
                    default => $builder->where('status', $status),
                };
            })
            ->when($filters['visibility'] ?? null, function ($builder, string $visibility): void {
                match ($visibility) {
                    'hidden' => $builder->whereNotNull('hidden_at'),
                    'visible' => $builder->whereNull('hidden_at'),
                    default => null,
                };
            })
            ->when($filters['from'] ?? null, fn ($builder) => $builder->where('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($builder) => $builder->where('created_at', '<=', $to));

        $sortColumns = ['created_at' => 'created_at', 'media_type' => 'media_type', 'user' => 'user_id'];
        $sort = $filters['sort'] ?? 'created_at';
        // The pending queue defaults to oldest first so the longest-waiting story is reviewed first.
        $direction = $filters['direction'] ?? (($filters['status'] ?? null) === 'pending' ? 'asc' : 'desc');
        $storiesQuery = clone $query;
        if ($sort === 'status') {
            $storiesQuery->orderByRaw("CASE WHEN status IN ('approved','active') AND expires_at <= ? THEN 'expired' ELSE status END {$direction}", [now()]);
        } else {
            $storiesQuery->orderBy($sortColumns[$sort], $direction);
        }
        $stories = $storiesQuery->orderBy('id', $direction)
            ->paginate((int) ($filters['per_page'] ?? 10))
            ->withQueryString()
            ->through(fn (Story $story): array => $this->row($story));

        $summaryQuery = $newQuery()->when($hasRange, fn ($builder) => $builder->whereBetween('created_at', [$from, $to]));
        $trendQuery = $newQuery()->whereBetween('created_at', [$from, $to]);
        // One conditional-aggregate query instead of one count per tile; the same figures feed the status chart.
        $published = "status IN ('approved','active')";
        $counts = (clone $summaryQuery)->toBase()->selectRaw(
            "COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN hidden_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS hidden,
            COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) AS pending,
            COALESCE(SUM(CASE WHEN {$published} AND expires_at > ? THEN 1 ELSE 0 END), 0) AS live,
            COALESCE(SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END), 0) AS rejected,
            COALESCE(SUM(CASE WHEN {$published} AND expires_at IS NOT NULL AND expires_at <= ? THEN 1 ELSE 0 END), 0) AS expired,
            COALESCE(SUM(CASE WHEN status = 'removed' THEN 1 ELSE 0 END), 0) AS removed",
            [now(), now()],
        )->first();
        $summary = [
            'totalStories' => (int) $counts->total,
            'hiddenStories' => (int) $counts->hidden,
            'deletedStories' => Story::onlyTrashed()->when($hasRange, fn ($builder) => $builder->whereBetween('created_at', [$from, $to]))->count(),
            'pendingStories' => (int) $counts->pending,
            'approvedStories' => (int) $counts->live,
            'activeStories' => (int) $counts->live,
            'rejectedStories' => (int) $counts->rejected,
            'expiredStories' => (int) $counts->expired,
            'removedStories' => (int) $counts->removed,
            // Reports on the stories this summary covers, so the tile follows the deleted filter and date range.
            'reportedStories' => StoryReport::query()->whereIn('story_id', (clone $summaryQuery)->select('id'))->distinct()->count('story_id'),
            'totalViews' => DB::table('story_views')->whereIn('story_id', (clone $summaryQuery)->select('id'))->count(),
            'totalReactions' => DB::table('story_reactions')->whereIn('story_id', (clone $summaryQuery)->select('id'))->count(),
            'totalComments' => DB::table('story_comments')->whereIn('story_id', (clone $summaryQuery)->select('id'))->whereNull('deleted_at')->count(),
        ];
        $dailyCounts = (clone $trendQuery)->selectRaw('DATE(created_at) as day, COUNT(*) as total')->groupBy('day')->orderBy('day')->pluck('total', 'day');
        $trend = [];
        for ($date = $from->copy()->startOfDay(); $date->lte($to->copy()->startOfDay()); $date->addDay()) {
            $key = $date->toDateString();
            $trend[] = ['date' => $key, 'stories' => (int) ($dailyCounts[$key] ?? 0)];
        }
        $statusDistribution = collect([
            'pending' => $counts->pending, 'approved' => $counts->live, 'rejected' => $counts->rejected,
            'removed' => $counts->removed, 'expired' => $counts->expired,
        ])->map(fn ($count, string $status): array => ['status' => $status, 'count' => (int) $count])->values();

        return Inertia::render('Admin/Stories/Index', [
            'stories' => $stories,
            'filters' => $filters,
            'can' => [
                'approve' => $request->user('admin')->hasPermission('stories.approve'),
                'reject' => $request->user('admin')->hasPermission('stories.reject'),
                'remove' => $request->user('admin')->hasPermission('stories.remove'),
                'settings' => $request->user('admin')->hasPermission('stories.settings.manage'),
                'reports' => $request->user('admin')->hasPermission('reports.review'),
            ],
            'analytics' => [
                'summary' => $summary,
                'trend' => $trend,
                'statusDistribution' => $statusDistribution,
                'mediaTypes' => (clone $summaryQuery)->selectRaw('media_type as mediaType, COUNT(*) as count')->groupBy('media_type')->orderBy('media_type')->get(),
                'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
                'summaryScope' => $hasRange ? 'range' : 'all',
                'timezone' => config('app.timezone'),
            ],
        ]);
    }

    public function show(AdminStoryIndexRequest $request, Story $story): Response
    {
        $story->load(['user:id,name', 'latestHideHistory', 'approver:id,name', 'hiddenByAdmin:id,name', 'deletedByAdmin:id,name', 'statusHistories' => fn ($query) => $query->with('actor:id,name')->limit(30)]);
        $admin = $request->user('admin');

        return Inertia::render('Admin/Stories/Show', [
            'story' => [
                ...$this->row($story),
                'rejectionReason' => $story->rejection_reason,
                // Days a story stays live after approval (the countdown starts at approval, not upload).
                'lifetimeDays' => (int) StorySetting::current()->expiration_days,
                'approvedAt' => $story->approved_at?->toISOString(),
                'publishedAt' => $story->published_at?->toISOString(),
                'approvedBy' => $story->approver?->name,
                'hiddenBy' => $story->hiddenByAdmin?->name,
                'hiddenBySystem' => $this->hiddenBySystem($story),
                'deletedBy' => $story->deletedByAdmin?->name,
                'mediaUrl' => route('admin.stories.media', ['story' => $story->id]),
                // The file can be gone even when media_path is set; check the disk once for the detail page.
                'mediaAvailable' => $story->media_path !== null && Storage::disk('local')->exists($story->media_path),
                'comments' => $story->comments()->whereNull('parent_id')->with('user:id,name')->withCount('replies')->latest()->limit(50)->get()->map(static fn (StoryComment $comment): array => [
                    'id' => $comment->id,
                    'userName' => $comment->user?->name ?? 'Deleted user',
                    'body' => $comment->body,
                    'replyCount' => (int) $comment->replies_count,
                    'createdAt' => $comment->created_at?->toISOString(),
                ])->values(),
                'history' => $story->statusHistories->map(fn ($history): array => [
                    'from' => $history->from_status,
                    'to' => $history->to_status,
                    'reason' => $history->reason,
                    'actor' => $history->actor?->name ?? $this->systemActorLabel($history),
                    'createdAt' => $history->created_at?->toISOString(),
                ])->values(),
            ],
            'can' => [
                'approve' => $admin->hasPermission('stories.approve'),
                'reject' => $admin->hasPermission('stories.reject'),
                'remove' => $admin->hasPermission('stories.remove'),
            ],
            'filters' => $request->filters(),
            'timezone' => config('app.timezone'),
        ]);
    }

    public function media(Request $request, Story $story): BinaryFileResponse
    {
        abort_unless($request->user('admin')?->hasPermission('stories.view'), 403);
        abort_unless($story->media_path !== null && Storage::disk('local')->exists($story->media_path), 404);

        return response()->file(Storage::disk('local')->path($story->media_path), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function updateStatus(UpdateStoryStatusRequest $request, Story $story, StoryModerationService $service): RedirectResponse
    {
        $status = $request->string('status')->toString();
        $service->transition($request, $request->user('admin'), $story, $status, $request->string('reason')->trim()->toString());

        return back()->with('success', match ($status) {
            'approved' => 'Story approved and published.',
            'rejected' => 'Story rejected and reason recorded.',
            default => 'Story removed and moderation action recorded.',
        });
    }

    public function updateVisibility(UpdateStoryVisibilityRequest $request, Story $story, StoryModerationService $service): RedirectResponse
    {
        $hidden = $request->boolean('hidden');
        $service->setVisibility($request, $request->user('admin'), $story, $hidden, $request->string('reason')->trim()->toString());

        return back()->with('success', $hidden ? 'Story hidden from members.' : 'Story is visible to members again.');
    }

    public function destroy(DeleteStoryRequest $request, Story $story, StoryModerationService $service): RedirectResponse
    {
        $service->softDelete($request, $request->user('admin'), $story, $request->string('reason')->trim()->toString());

        // The detail page of a deleted story no longer exists; go to the list instead of back to it.
        $detail = parse_url(route('admin.stories.show', $story), PHP_URL_PATH);
        $redirect = parse_url(url()->previous(), PHP_URL_PATH) === $detail ? to_route('admin.stories.index') : back();

        return $redirect->with('success', 'Story deleted permanently.');
    }

    public function removeComment(RemoveStoryCommentRequest $request, Story $story, StoryComment $comment, AdminAuditService $audit): RedirectResponse
    {
        abort_unless($comment->story_id === $story->id, 404);
        DB::transaction(function () use ($request, $story, $comment, $audit): void {
            $locked = StoryComment::query()->lockForUpdate()->findOrFail($comment->id);
            abort_if($locked->trashed(), 404);
            if ($locked->parent_id === null) {
                $locked->replies()->update(['deleted_at' => now()]);
            }
            $locked->delete();
            $audit->record($request, 'stories.comment_removed', 'succeeded', $request->user('admin'), StoryComment::class, $locked->id,
                $request->string('reason')->trim()->toString(), ['story_id' => $story->id], ['deleted' => true]);
            app(StoryPageUpdates::class)->storyChanged($story);
        });

        return back()->with('success', 'Comment and its replies were removed.');
    }

    /** History rows without an administrator were written by the system or by the story owner. */
    private function systemActorLabel(StoryStatusHistory $history): string
    {
        return match (true) {
            $history->to_status === AutoHideReportedStory::HISTORY_TO_STATUS => 'System (auto-hidden after reports)',
            $history->to_status === 'removed' => 'Story owner or removed administrator',
            in_array($history->to_status, ['approved', 'active'], true) => 'System (instant publish)',
            default => 'System',
        };
    }

    /** The latest hide was recorded by the system (a history row without an administrator), not by a person. */
    private function hiddenBySystem(Story $story): bool
    {
        if ($story->hidden_at === null) {
            return false;
        }
        $hide = $story->latestHideHistory;

        return $hide !== null && $hide->admin_user_id === null;
    }

    private function row(Story $story): array
    {
        $status = $story->status;
        if (in_array($status, ['approved', 'active'], true) && $story->expires_at?->isPast()) {
            $status = 'expired';
        } elseif ($status === 'active') {
            $status = 'approved';
        }

        return [
            'id' => $story->id,
            'userId' => $story->user_id,
            'userName' => $story->user?->name,
            'mediaUrl' => route('admin.stories.media', ['story' => $story->id]),
            'mediaAvailable' => $story->media_path !== null,
            'mediaType' => $story->media_type,
            'mediaSizeBytes' => $story->media_size_bytes,
            'caption' => $story->caption,
            'status' => $status,
            'hidden' => $story->hidden_at !== null,
            'hiddenAt' => $story->hidden_at?->toISOString(),
            'hiddenReason' => $story->hidden_at !== null ? $story->hidden_reason : null,
            'hiddenBySystem' => $this->hiddenBySystem($story),
            'deleted' => $story->trashed(),
            'deletedAt' => $story->deleted_at?->toISOString(),
            'createdAt' => $story->created_at?->toISOString(),
            'publishedAt' => $story->published_at?->toISOString(),
            'expiresAt' => $story->expires_at?->toISOString(),
            'reportsCount' => (int) ($story->reports_count ?? $story->reports()->count()),
            'viewsCount' => (int) ($story->views_count ?? $story->views()->count()),
            'reactionsCount' => (int) ($story->reactions_count ?? $story->reactions()->count()),
            'commentsCount' => (int) ($story->comments_count ?? $story->comments()->count()),
        ];
    }
}
