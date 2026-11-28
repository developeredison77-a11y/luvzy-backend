<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Website;

use App\Events\StoryApproved;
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
use App\Models\Story;
use App\Models\StoryComment;
use App\Models\StoryReport;
use App\Models\StorySetting;
use App\Models\StoryStatusHistory;
use App\Models\StoryView;
use App\Models\User;
use App\Services\Media\MediaMetadataStripper;
use App\Services\Stories\StoryAccessService;
use App\Services\Stories\StoryFeedService;
use App\Services\Stories\StoryMediaInspector;
use App\Services\Stories\StoryUploadLimits;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

        return response()->json([
            'enabled' => $settings->enabled,
            'comments_enabled' => $settings->comments_enabled,
            'reactions_enabled' => $settings->reactions_enabled,
            // False only for a member who may not use stories (a saved date of birth under 18); the feed and uploads answer 403.
            'eligible' => app(StoryAccessService::class)->mayDiscover($request->user()),
            // Effective limits: the configured story limits capped by what PHP will actually accept.
            ...$limits->forMembers($settings),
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
                // Stories are published instantly. Admins moderate afterwards (hide, show, delete); the
                // media_review_required setting only governs member profile photos.
                $publishedAt = now('UTC');
                $story = $lockedOwner->stories()->create([
                    'media_type' => $isVideo ? 'video' : 'image',
                    'media_size_bytes' => $clean->size(),
                    'media_path' => $storedPath,
                    'caption' => $request->validated('caption') ? trim($request->validated('caption')) : null,
                    'status' => 'approved',
                    'approved_at' => $publishedAt,
                    'published_at' => $publishedAt,
                    'expires_at' => $publishedAt->copy()->addDays($settings->expiration_days),
                ]);
                event(new StorySubmitted($story));
                StoryStatusHistory::query()->create([
                    'story_id' => $story->id,
                    'admin_user_id' => null,
                    'from_status' => 'pending',
                    'to_status' => 'approved',
                    'reason' => 'Published instantly. Member stories are not held for review.',
                ]);
                event(new StoryApproved($story));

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

    private function assertWithinDailyLimit(User $owner, StorySetting $settings): void
    {
        $submittedToday = $owner->stories()->withTrashed()->where('created_at', '>=', now('UTC')->startOfDay())->count();
        if ($submittedToday >= $settings->daily_submission_limit) {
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

    public function destroy(Request $request, Story $story): JsonResponse
    {
        abort_unless($story->user_id === $request->user()->id, 404);
        abort_if($story->status === 'removed', 404);

        DB::transaction(function () use ($story): void {
            $locked = Story::query()->lockForUpdate()->findOrFail($story->id);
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
        if ($story->media_path !== null) {
            $disk = Storage::disk('local');
            if ($disk->delete($story->media_path) || ! $disk->exists($story->media_path)) {
                $story->forceFill(['media_path' => null])->save();
            }
        }

        return response()->json(['message' => __('stories.api.story_deleted')]);
    }

    public function viewed(Request $request, Story $story, StoryAccessService $access): JsonResponse
    {
        abort_unless($access->mayView($request->user(), $story, false), 404);
        StoryView::query()->insertOrIgnore(['story_id' => $story->id, 'user_id' => $request->user()->id, 'viewed_at' => now('UTC')]);

        return response()->json(['viewed' => true]);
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
            ->with('user:id,name')
            ->addSelect(['replies_count' => $this->visibleRepliesCount($access, $request->user())])
            ->latest()->paginate(20);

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

            return response()->json(['data' => $this->commentPayload($prior->load('user:id,name'), $request->user()), 'duplicate' => true]);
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
        $comment->load('user:id,name');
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
        $replies = $comment->replies()->tap(fn ($query) => $access->excludeBlocked($query, $request->user(), 'story_comments.user_id'))->with('user:id,name')->paginate(20);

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

            return response()->json(['data' => $this->commentPayload($prior->load('user:id,name'), $request->user()), 'duplicate' => true]);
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
        $reply->load('user:id,name');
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
        abort_unless($access->mayView($request->user(), $story, false), 404);
        abort_if($story->user_id === $request->user()->id, 422, __('errors.stories.report_own_story'));
        $key = hash('sha256', $story->id.':'.$request->user()->id);
        $existing = StoryReport::query()->where('dedupe_key', $key)->first();
        if ($existing) {
            return response()->json(['message' => __('stories.api.already_reported'), 'duplicate' => true]);
        }

        $created = DB::table('story_reports')->insertOrIgnore([
            'story_id' => $story->id,
            'reporter_user_id' => $request->user()->id,
            'category' => $request->validated('category'),
            'description' => $request->validated('description'),
            'status' => 'open',
            'priority' => 'normal',
            'dedupe_key' => $key,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($created === 0) {
            return response()->json(['message' => __('stories.api.already_reported'), 'duplicate' => true]);
        }
        $report = StoryReport::query()->where('dedupe_key', $key)->firstOrFail();
        event(new StoryReported($story, $report));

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
            'author' => ['id' => $comment->user->id, 'name' => $comment->user->name],
        ];
    }
}
