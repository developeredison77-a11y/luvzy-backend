<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Website;

use App\Events\AdminChildSafetyReportReceived;
use App\Events\StoryCommented;
use App\Events\StoryReacted;
use App\Events\StoryReplied;
use App\Events\StoryReported;
use App\Events\StorySubmitted;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Website\Home\CreateStoryCommentRequest;
use App\Http\Requests\Api\Website\Home\StoryFeedRequest;
use App\Http\Requests\Api\Website\Home\StoryReportRequest;
use App\Http\Requests\Api\Website\Home\UpdateStoryReactionRequest;
use App\Http\Requests\Api\Website\Home\UploadStoryRequest;
use App\Listeners\AutoHideReportedStory;
use App\Models\Story;
use App\Models\StoryComment;
use App\Models\StoryReport;
use App\Models\StorySetting;
use App\Models\StoryStatusHistory;
use App\Models\StoryView;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\UserReport;
use App\Services\Media\MediaMetadataStripper;
use App\Services\Stories\StoryAccessService;
use App\Services\Stories\StoryFeedService;
use App\Services\Stories\StoryMediaInspector;
use App\Services\Stories\StoryPurger;
use App\Services\Stories\StoryUploadLimits;
use App\Support\MemberPhoto;
use App\Support\Safety\ReportCategories;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class StoryController extends Controller
{
    public function index(StoryFeedRequest $request, StoryFeedService $feed): JsonResponse
    {
        $data = $request->validated();
        $stories = $feed->feed($request->user(), $data['filter'] ?? 'all', $data['cursor'] ?? null);

        return response()->json([
            'data' => collect($stories->items())->map(fn (Story $story): array => $feed->payload($story, $request->user())),
            'next_cursor' => $stories->nextCursor()?->encode(),
        ]);
    }

    public function settings(Request $request, StoryUploadLimits $limits): JsonResponse
    {
        abort_unless($request->user()->status === 'active', 403);
        $settings = StorySetting::current();
        $dailyLimit = (int) $settings->daily_submission_limit;

        return response()->json([
            'enabled' => $settings->enabled,
            'comments_enabled' => $settings->comments_enabled,
            'reactions_enabled' => $settings->reactions_enabled,
            // False only for a member who may not use stories (a saved date of birth under 18); the feed and uploads answer 403.
            'eligible' => app(StoryAccessService::class)->mayDiscover($request->user()),
            // Effective limits: the configured story limits capped by what PHP will actually accept.
            ...$limits->forMembers($settings),
            // The same upload policy (sizes and accepted types) the profile photo status returns.
            'upload_limits' => $limits->uploadLimits($settings),
            // The daily upload cap and what is left of it today, so apps can hide "Add story" once it is used up.
            // Counted the same way as the upload check below: a story the member deleted gives its upload back.
            'daily_submission_limit' => $dailyLimit,
            'submissions_remaining_today' => max(0, $dailyLimit - $this->submittedToday($request->user())),
        ]);
    }

    public function mine(Request $request, StoryFeedService $feed): JsonResponse
    {
        abort_unless($request->user()->status === 'active', 403);

        return response()->json(['data' => collect($feed->mine($request->user()))->map(fn (Story $story): array => $feed->payload($story, $request->user()))]);
    }

    public function store(UploadStoryRequest $request, StoryMediaInspector $inspector, MediaMetadataStripper $stripper, StoryFeedService $feed): JsonResponse
    {
        $owner = $request->user();
        abort_unless($owner->status === 'active', 403);
        app(StoryAccessService::class)->assertMayDiscover($owner);
        $settings = StorySetting::current();
        abort_unless($settings->enabled, 403, __('errors.stories.uploads_disabled'));
        $file = $request->file('media');
        abort_unless($file !== null, 422);
        // Cheap early check so a member over the daily cap never costs an ffprobe/ffmpeg/image run. It is repeated
        // under the owner lock below, which is the one that actually guarantees the cap.
        $this->assertWithinDailyLimit($owner, $settings);
        $videoDuration = $inspector->inspect($file, $settings->max_video_duration_seconds);
        // Strip EXIF/GPS and other embedded metadata; a failure rejects the upload (422) instead of storing raw media.
        $clean = $stripper->strip($file, 'media', $settings->max_video_duration_seconds);
        $storedPath = null;

        try {
            $story = DB::transaction(function () use ($file, $clean, $owner, $request, $settings, &$storedPath): Story {
                $lockedOwner = User::query()->lockForUpdate()->findOrFail($owner->id);
                $this->assertWithinDailyLimit($lockedOwner, $settings);

                $storedPath = Storage::disk('local')->putFileAs('website/stories', $clean->file(), Str::random(40).'.'.$clean->extension);
                if (! is_string($storedPath)) {
                    throw new \RuntimeException('Unable to store story media.');
                }

                $isVideo = str_starts_with((string) $file->getMimeType(), 'video/');
                // Every story waits for an admin. Approval (StoryModerationService) sets published_at and
                // expires_at, so the expiry countdown starts at approval, not at upload. The
                // media_review_required setting only governs member profile photos.
                $story = $lockedOwner->stories()->create([
                    'media_type' => $isVideo ? 'video' : 'image',
                    'media_size_bytes' => $clean->size(),
                    'media_path' => $storedPath,
                    'caption' => $request->validated('caption') ? trim($request->validated('caption')) : null,
                    'status' => 'pending',
                    'approved_at' => null,
                    'published_at' => null,
                    'expires_at' => null,
                ]);
                event(new StorySubmitted($story));

                return $story;
            });
        } catch (Throwable $exception) {
            if ($storedPath !== null) {
                Storage::disk('local')->delete($storedPath);
            }
            throw $exception;
        } finally {
            $clean->discard();
        }

        return response()->json([
            'data' => $feed->payload($story->load('user.profile'), $owner),
            'moderation_status' => $story->status,
            'video_duration_seconds' => $videoDuration,
        ], 201);
    }

    /**
     * Stories posted today. A story the owner deletes is purged, so it frees its upload. Hidden, reported and
     * moderator-removed stories still count (an owner-deleted one that was hidden or reported is kept, so it counts
     * too), so moderation cannot be dodged by re-posting. An admin delete purges the story, so it no longer counts.
     */
    private function submittedToday(User $owner): int
    {
        return $owner->stories()->withTrashed()
            ->where('created_at', '>=', now('UTC')->startOfDay())
            ->where(fn ($query) => $query->where('status', '!=', 'removed')
                ->orWhereNotNull('hidden_at')
                ->orWhereHas('reports')
                ->orWhereDoesntHave('statusHistories', fn ($history) => $history
                    ->where('to_status', 'removed')->whereNull('admin_user_id')))
            ->count();
    }

    private function assertWithinDailyLimit(User $owner, StorySetting $settings): void
    {
        if ($this->submittedToday($owner) >= $settings->daily_submission_limit) {
            throw new HttpException(429, __('errors.stories.daily_limit'));
        }
    }

    public function show(Request $request, Story $story, StoryAccessService $access, StoryFeedService $feed): JsonResponse
    {
        abort_unless($access->mayView($request->user(), $story), 404);

        return response()->json(['data' => $feed->payload($story, $request->user())]);
    }

    public function media(Request $request, Story $story, StoryAccessService $access): BinaryFileResponse
    {
        abort_unless($access->mayView($request->user(), $story), 404);
        abort_unless(Storage::disk('local')->exists($story->media_path), 404);

        return response()->file(Storage::disk('local')->path($story->media_path), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function destroy(Request $request, Story $story, StoryPurger $purger): JsonResponse
    {
        abort_unless($story->user_id === $request->user()->id, 404);
        abort_if($story->status === 'removed', 404);

        // A reported or hidden story stays (status removed, media kept) until an administrator reviews and deletes it.
        // The purger re-checks that under its own row lock, so a report landing meanwhile is not lost.
        DB::transaction(function () use ($story, $purger): void {
            $locked = Story::query()->lockForUpdate()->find($story->id);
            abort_if($locked === null || $locked->status === 'removed', 404);
            if ($purger->purge($locked)) {
                return;
            }
            $before = $locked->status;
            $locked->forceFill(['status' => 'removed'])->save();
            StoryStatusHistory::query()->create([
                'story_id' => $locked->id,
                'admin_user_id' => null,
                'from_status' => $before,
                'to_status' => 'removed',
                'reason' => 'Deleted by story owner.',
            ]);
        });

        return response()->json(['message' => __('stories.api.story_deleted')]);
    }

    public function viewed(Request $request, Story $story, StoryAccessService $access): JsonResponse
    {
        abort_unless($access->mayView($request->user(), $story, false), 404);
        StoryView::query()->insertOrIgnore(['story_id' => $story->id, 'user_id' => $request->user()->id, 'viewed_at' => now('UTC')]);

        return response()->json(['viewed' => true]);
    }

    /**
     * Owner-only list of who viewed the story, newest first. Other members (and a removed story) get the same 404 as
     * destroy(), so the route does not reveal that a story exists. Members blocked either way with the owner vanish, as
     * in the comment thread; the owner's own view is not listed.
     */
    public function viewers(Request $request, Story $story, StoryAccessService $access): JsonResponse
    {
        abort_unless($story->user_id === $request->user()->id, 404);
        abort_if($story->status === 'removed', 404);
        // Same age rule as the comment endpoints (StoryAccessService::mayView): an author whose saved birth date is under 18 gets the same 404.
        $request->user()->loadMissing('profile');
        abort_unless($request->user()->meetsAgeRule(), 404);

        $views = StoryView::query()
            ->where('story_views.story_id', $story->id)
            ->where('story_views.user_id', '!=', $story->user_id)
            // Inner join + status check: a suspended, deactivated or deleted account (or a missing user row) is not listed.
            ->join('users', 'users.id', '=', 'story_views.user_id')->where('users.status', 'active')
            // Only confirmed adult viewers are listed, by the site's shared age rule.
            ->leftJoin('user_profiles', 'user_profiles.user_id', '=', 'story_views.user_id')
            ->tap(fn ($query) => UserProfile::whereAgeAllowed($query->getQuery(), 'user_profiles.date_of_birth'))
            ->tap(fn ($query) => $access->excludeBlocked($query, $request->user(), 'story_views.user_id'))
            ->leftJoin('story_reactions', fn ($join) => $join->on('story_reactions.story_id', '=', 'story_views.story_id')->on('story_reactions.user_id', '=', 'story_views.user_id'))
            ->select('story_views.*', 'story_reactions.reaction as reaction')
            ->with('user:id,name,profile_image_path')
            ->orderByDesc('story_views.viewed_at')->orderByDesc('story_views.id')
            ->paginate(20);

        return response()->json(['data' => $views->through(fn (StoryView $view): array => [
            'id' => $view->id,
            'viewer' => ['id' => $view->user->id, 'name' => $view->user->name, 'photo' => MemberPhoto::url($view->user)],
            'viewed_at' => $view->viewed_at?->toISOString(),
            'reaction' => $view->reaction,
        ])]);
    }

    public function reaction(UpdateStoryReactionRequest $request, Story $story, StoryAccessService $access): JsonResponse
    {
        $viewer = $request->user();
        abort_unless($access->mayView($viewer, $story, false), 404);
        abort_unless(StorySetting::current()->reactions_enabled, 403, __('errors.stories.reactions_disabled'));
        $data = $request->validated();

        if ($data['active']) {
            DB::table('story_reactions')->updateOrInsert(
                ['story_id' => $story->id, 'user_id' => $viewer->id],
                ['reaction' => $data['reaction'], 'created_at' => now(), 'updated_at' => now()],
            );
        } else {
            DB::table('story_reactions')->where('story_id', $story->id)->where('user_id', $viewer->id)->delete();
        }
        event(new StoryReacted($story, $viewer, $data['active'] ? $data['reaction'] : null));

        return response()->json([
            'active' => $data['active'],
            'reaction' => $data['active'] ? $data['reaction'] : null,
            'reaction_count' => $story->reactions()->count(),
        ]);
    }

    public function comments(Request $request, Story $story, StoryAccessService $access): JsonResponse
    {
        abort_unless($access->mayView($request->user(), $story, false), 404);
        abort_unless(StorySetting::current()->comments_enabled, 403, __('errors.stories.comments_disabled'));
        // Members blocked either way with the viewer vanish from the thread, and reply counts exclude their replies.
        $comments = $story->comments()->whereNull('parent_id')
            ->tap(fn ($query) => $access->excludeBlocked($query, $request->user(), 'story_comments.user_id'))
            ->with('user:id,name,profile_image_path')
            ->addSelect(['replies_count' => $this->visibleRepliesCount($access, $request->user())])
            ->latest()->latest('id')->paginate(20);

        return response()->json(['data' => $comments->through(fn (StoryComment $comment): array => $this->commentPayload($comment, $request->user()))]);
    }

    public function storeComment(CreateStoryCommentRequest $request, Story $story, StoryAccessService $access): JsonResponse
    {
        abort_unless($access->mayView($request->user(), $story, false), 404);
        abort_unless(StorySetting::current()->comments_enabled, 403, __('errors.stories.comments_disabled'));
        $body = trim(strip_tags($request->validated('body')));
        if ($body === '') {
            throw ValidationException::withMessages(['body' => __('errors.stories.comment_required')]);
        }
        $key = $request->validated('idempotency_key');
        $prior = $key === null ? null : StoryComment::query()->where('story_id', $story->id)->where('user_id', $request->user()->id)->where('idempotency_key', $key)->first();
        if ($prior) {
            abort_unless($prior->parent_id === null && $prior->body === $body, 409, __('errors.stories.comment_key_reused'));

            return response()->json(['data' => $this->commentPayload($prior->load('user:id,name,profile_image_path'), $request->user()), 'duplicate' => true]);
        }
        $created = $key === null || DB::table('story_comments')->insertOrIgnore([
            'story_id' => $story->id,
            'user_id' => $request->user()->id,
            'parent_id' => null,
            'idempotency_key' => $key,
            'body' => $body,
            'created_at' => now(),
            'updated_at' => now(),
        ]) === 1;
        $comment = $key === null
            ? StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $request->user()->id, 'body' => $body])
            : StoryComment::query()->where('story_id', $story->id)->where('user_id', $request->user()->id)->where('idempotency_key', $key)->firstOrFail();
        $comment->load('user:id,name,profile_image_path');
        if (! $created) {
            abort_unless($comment->parent_id === null && $comment->body === $body, 409, __('errors.stories.comment_key_reused'));

            return response()->json(['data' => $this->commentPayload($comment, $request->user()), 'duplicate' => true]);
        }
        event(new StoryCommented($story, $comment));

        return response()->json(['data' => $this->commentPayload($comment, $request->user())], 201);
    }

    public function replies(Request $request, Story $story, StoryComment $comment, StoryAccessService $access): JsonResponse
    {
        abort_unless($access->mayView($request->user(), $story, false), 404);
        abort_unless($comment->story_id === $story->id && $comment->parent_id === null, 404);
        abort_if($this->isBlockedAuthor($access, $request->user(), $comment), 404);
        $replies = $comment->replies()->tap(fn ($query) => $access->excludeBlocked($query, $request->user(), 'story_comments.user_id'))->with('user:id,name,profile_image_path')->paginate(20);

        return response()->json(['data' => $replies->through(fn (StoryComment $reply): array => $this->commentPayload($reply, $request->user()))]);
    }

    public function storeReply(CreateStoryCommentRequest $request, Story $story, StoryComment $comment, StoryAccessService $access): JsonResponse
    {
        abort_unless($access->mayView($request->user(), $story, false), 404);
        abort_unless($comment->story_id === $story->id && $comment->parent_id === null, 404);
        abort_if($this->isBlockedAuthor($access, $request->user(), $comment), 404);
        abort_unless(StorySetting::current()->comments_enabled, 403, __('errors.stories.comments_disabled'));
        $body = trim(strip_tags($request->validated('body')));
        if ($body === '') {
            throw ValidationException::withMessages(['body' => __('errors.stories.reply_required')]);
        }
        $key = $request->validated('idempotency_key');
        $prior = $key === null ? null : StoryComment::query()->where('story_id', $story->id)->where('user_id', $request->user()->id)->where('idempotency_key', $key)->first();
        if ($prior) {
            abort_unless($prior->parent_id === $comment->id && $prior->body === $body, 409, __('errors.stories.reply_key_reused'));

            return response()->json(['data' => $this->commentPayload($prior->load('user:id,name,profile_image_path'), $request->user()), 'duplicate' => true]);
        }
        $created = $key === null || DB::table('story_comments')->insertOrIgnore([
            'story_id' => $story->id,
            'user_id' => $request->user()->id,
            'parent_id' => $comment->id,
            'idempotency_key' => $key,
            'body' => $body,
            'created_at' => now(),
            'updated_at' => now(),
        ]) === 1;
        $reply = $key === null
            ? StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $request->user()->id, 'parent_id' => $comment->id, 'body' => $body])
            : StoryComment::query()->where('story_id', $story->id)->where('user_id', $request->user()->id)->where('idempotency_key', $key)->firstOrFail();
        $reply->load('user:id,name,profile_image_path');
        if (! $created) {
            abort_unless($reply->parent_id === $comment->id && $reply->body === $body, 409, __('errors.stories.reply_key_reused'));

            return response()->json(['data' => $this->commentPayload($reply, $request->user()), 'duplicate' => true]);
        }
        event(new StoryReplied($story, $reply));

        return response()->json(['data' => $this->commentPayload($reply, $request->user())], 201);
    }

    public function destroyComment(Request $request, Story $story, StoryComment $comment): JsonResponse
    {
        abort_unless($comment->story_id === $story->id && $comment->user_id === $request->user()->id, 404);
        DB::transaction(function () use ($comment): void {
            if ($comment->parent_id === null) {
                $comment->replies()->update(['deleted_at' => now()]);
            }
            $comment->delete();
        });

        return response()->json(['message' => __('stories.api.comment_deleted')]);
    }

    public function report(StoryReportRequest $request, Story $story, StoryAccessService $access): JsonResponse
    {
        $key = hash('sha256', $story->id.':'.$request->user()->id);
        // Answered before the visibility check: a sensitive report hides the story, and a retry must not turn into a 404.
        if (StoryReport::query()->where('dedupe_key', $key)->exists()) {
            return response()->json(['message' => __('stories.api.already_reported'), 'duplicate' => true]);
        }
        abort_unless($access->mayView($request->user(), $story, false), 404);
        abort_if($story->user_id === $request->user()->id, 422, __('errors.stories.report_own_story'));

        $category = $request->validated('category');
        $sensitive = ReportCategories::isSensitive($category);
        $reporterId = (int) $request->user()->id;

        [$report, $safetyReport] = DB::transaction(function () use ($request, $story, $key, $category, $sensitive, $reporterId): array {
            if ($sensitive) {
                // Ascending id order, as every other two-member write.
                User::query()->whereKey([$reporterId, $story->user_id])->orderBy('id')->lockForUpdate()->get(['id']);
            }
            $created = DB::table('story_reports')->insertOrIgnore([
                'story_id' => $story->id,
                'reporter_user_id' => $reporterId,
                'category' => $category,
                'description' => $request->validated('description'),
                'status' => 'open',
                'priority' => ReportCategories::priorityFor($category),
                'is_sensitive' => $sensitive,
                'dedupe_key' => $key,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($created === 0) {
                return [null, null];
            }
            if ($sensitive) {
                // One child safety report is enough: members stop seeing the story until a reviewer decides.
                app(AutoHideReportedStory::class)->hide($story, 'Hidden automatically pending review.');
            }

            return [
                StoryReport::query()->where('dedupe_key', $key)->firstOrFail(),
                // Child safety reports are reviewed in the restricted queue, which works on member reports.
                $sensitive ? UserReport::query()->create([
                    'reporter_user_id' => $reporterId,
                    'reported_user_id' => $story->user_id,
                    'category' => $category,
                    'description' => $request->validated('description'),
                    'status' => 'open',
                    'priority' => ReportCategories::priorityFor($category),
                    'is_sensitive' => true,
                    'source' => UserReport::SOURCE_STORY,
                    'source_reference_id' => $story->id,
                ]) : null,
            ];
        });
        if ($report === null) {
            return response()->json(['message' => __('stories.api.already_reported'), 'duplicate' => true]);
        }
        event(new StoryReported($story, $report));
        if ($safetyReport !== null) {
            Log::info('Member report received.', ['report_id' => $safetyReport->id]);
            AdminChildSafetyReportReceived::announce($safetyReport);
        }

        return response()->json(['message' => __('stories.api.reported'), 'duplicate' => false], 201);
    }

    private function isBlockedAuthor(StoryAccessService $access, User $viewer, StoryComment $comment): bool
    {
        $author = $comment->user;

        return $author !== null && $access->isBlockedEitherWay($viewer, $author);
    }

    /** Subquery counting a comment's replies that the viewer may see (not authored by a member blocked either way). */
    private function visibleRepliesCount(StoryAccessService $access, User $viewer): Builder
    {
        $count = DB::table('story_comments as visible_replies')
            ->selectRaw('count(*)')
            ->whereColumn('visible_replies.parent_id', 'story_comments.id')
            ->whereNull('visible_replies.deleted_at');
        $access->excludeBlocked($count, $viewer, 'visible_replies.user_id');

        return $count;
    }

    private function commentPayload(StoryComment $comment, User $viewer): array
    {
        return [
            'id' => $comment->id,
            'parent_id' => $comment->parent_id,
            'body' => $comment->body,
            'created_at' => $comment->created_at?->toISOString(),
            'can_delete' => $comment->user_id === $viewer->id,
            'reply_count' => (int) ($comment->replies_count ?? $comment->replies()->count()),
            'author' => ['id' => $comment->user->id, 'name' => $comment->user->name, 'photo' => MemberPhoto::url($comment->user)],
        ];
    }
}
