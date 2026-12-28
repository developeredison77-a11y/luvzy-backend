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
use App\Models\StorySetting;
use App\Models\StoryStatusHistory;
use App\Models\UserReport;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\StoryModerationService;
use App\Services\Stories\StoryPageUpdates;
use App\Services\Stories\StoryPurger;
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
        // The list covers every story by default; the date range is an optional filter.
        $from = Carbon::parse($filters['from'] ?? now()->subDays(13)->toDateString())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();
        $onlyDeleted = ($filters['deleted'] ?? 'without') === 'only';
        $newQuery = static fn () => $onlyDeleted ? Story::onlyTrashed() : Story::query();
        $query = $newQuery()
            ->with(['user:id,name', 'latestHideHistory'])
            ->withExists(['reports as under_safety_review' => fn ($reports) => $reports->openSensitive()])
            // Child safety reports are only counted in their own restricted queue.
            ->withCount(['reports' => fn ($reports) => $reports->where('is_sensitive', false), 'reactions', 'comments', 'views'])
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
            ->through(fn (Story $story): array => $this->row($story, (bool) $story->under_safety_review
                && $request->user('admin')->hasPermission(UserReport::CHILD_SAFETY_PERMISSION) !== true));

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
            'timezone' => config('app.timezone'),
        ]);
    }

    public function show(AdminStoryIndexRequest $request, Story $story): Response
    {
        $this->refuseRestricted($request, $story);
        $story->load(['user:id,name', 'latestHideHistory', 'approver:id,name', 'hiddenByAdmin:id,name', 'deletedByAdmin:id,name', 'statusHistories' => fn ($query) => $query->with('actor:id,name')->limit(30)]);
        $story->loadCount(['reports' => fn ($reports) => $reports->where('is_sensitive', false), 'reactions', 'comments', 'views']);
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
        $this->refuseRestricted($request, $story);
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
        if (! $hidden) {
            $this->refuseRestricted($request, $story);
        }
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

    /** A story with an unresolved child safety report is only for child safety reviewers. */
    private function refuseRestricted(Request $request, Story $story): void
    {
        abort_if(
            app(StoryPurger::class)->isUnderSafetyReview($story)
                && $request->user('admin')?->hasPermission(UserReport::CHILD_SAFETY_PERMISSION) !== true,
            404,
        );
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

    /** @param  bool  $restricted  under child safety review and hidden from this admin: reads like any hidden story. */
    private function row(Story $story, bool $restricted = false): array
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
            'mediaAvailable' => ! $restricted && $story->media_path !== null,
            'mediaType' => $story->media_type,
            'mediaSizeBytes' => $story->media_size_bytes,
            'caption' => $restricted ? null : $story->caption,
            'status' => $status,
            'hidden' => $story->hidden_at !== null,
            'hiddenAt' => $story->hidden_at?->toISOString(),
            'hiddenReason' => ! $restricted && $story->hidden_at !== null ? $story->hidden_reason : null,
            'hiddenBySystem' => ! $restricted && $this->hiddenBySystem($story),
            'deleted' => $story->trashed(),
            'deletedAt' => $story->deleted_at?->toISOString(),
            'createdAt' => $story->created_at?->toISOString(),
            'publishedAt' => $story->published_at?->toISOString(),
            'expiresAt' => $story->expires_at?->toISOString(),
            'reportsCount' => (int) ($story->reports_count ?? $story->reports()->where('is_sensitive', false)->count()),
            'viewsCount' => (int) ($story->views_count ?? $story->views()->count()),
            'reactionsCount' => (int) ($story->reactions_count ?? $story->reactions()->count()),
            'commentsCount' => (int) ($story->comments_count ?? $story->comments()->count()),
        ];
    }
}
