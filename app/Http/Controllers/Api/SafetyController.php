<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Events\AdminChildSafetyReportReceived;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Safety\ListBlockedUsersRequest;
use App\Http\Requests\Api\Safety\StoreUserReportRequest;
use App\Models\ChatMessage;
use App\Models\StoryComment;
use App\Models\User;
use App\Models\UserInteraction;
use App\Models\UserReport;
use App\Models\UserReportMessage;
use App\Services\Safety\UserBlockService;
use App\Support\MemberPhoto;
use App\Support\Safety\ReportCategories;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class SafetyController extends Controller
{
    private const HIDDEN_MEMBER_NAME = 'Member';

    public function blocked(ListBlockedUsersRequest $request, UserBlockService $blocks): JsonResponse
    {
        $page = UserInteraction::query()
            ->where('user_id', $request->user()->getKey())
            ->where(function ($types) use ($request): void {
                $types->where('type', UserBlockService::FULL);
                // Opt-in: messages-only blocks, except for a member who is also fully blocked (listed once, as `all`).
                if ($request->query('include') === 'chat') {
                    $types->orWhere(fn ($chat) => $chat->where('type', UserBlockService::CHAT)->whereNotExists(function ($full): void {
                        $full->selectRaw('1')->from('user_interactions as full_blocks')
                            ->where('full_blocks.type', UserBlockService::FULL)
                            ->whereColumn('full_blocks.user_id', 'user_interactions.user_id')
                            ->whereColumn('full_blocks.target_user_id', 'user_interactions.target_user_id');
                    }));
                }
            })
            ->with(['target.profile', 'target.hostCallPlan'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 20));

        $viewer = $request->user()->loadMissing('profile');

        return response()->json([
            'data' => $page->getCollection()->filter(fn (UserInteraction $block): bool => $block->target !== null)->map(function (UserInteraction $block) use ($viewer, $blocks): array {
                // A block can outlive visibility, so details are shown only for members the blocker could open now.
                $visible = $blocks->couldSee($viewer, $block->target);

                return [
                    'id' => $block->target->id,
                    'name' => $visible ? $block->target->name : self::HIDDEN_MEMBER_NAME,
                    'age' => $visible ? $block->target->displayAge() : null,
                    'photo' => $visible ? MemberPhoto::url($block->target) : null,
                    'scope' => $block->type === UserBlockService::CHAT ? 'chat' : 'all',
                    'blocked_at' => $block->created_at?->toISOString(),
                ];
            })->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Idempotent: unblocking someone who is not blocked (or no longer exists) still answers 200.
     * `?scope=chat` removes only the messages block; the default removes the full block.
     */
    public function unblock(Request $request, int $user, UserBlockService $blocks): JsonResponse
    {
        $scope = $request->validate(['scope' => ['sometimes', 'nullable', 'string', 'in:chat,all']])['scope'] ?? 'all';
        $blocks->remove((int) $request->user()->getKey(), $user, $scope === 'chat' ? UserBlockService::CHAT : UserBlockService::FULL);

        return response()->json(['active' => false]);
    }

    public function report(StoreUserReportRequest $request, UserBlockService $blocks): JsonResponse
    {
        $reporter = $request->user();
        $targetId = (int) $request->validated('user_id');
        $category = $request->validated('category');
        $details = trim(strip_tags((string) $request->validated('details', '')));
        $block = (bool) $request->validated('block', false);
        $blockScope = $block ? ($request->validated('block_scope') ?? 'all') : null;
        $conversationId = $request->validated('conversation_id');
        $messageIds = array_values(array_unique(array_map('intval', $request->validated('message_ids') ?? [])));

        $callId = $request->validated('call_id') === null ? null : (int) $request->validated('call_id');
        $commentId = $request->validated('story_comment_id') === null ? null : (int) $request->validated('story_comment_id');
        $source = match (true) {
            $commentId !== null => UserReport::SOURCE_STORY_COMMENT,
            default => $request->validated('source') ?? ($callId !== null ? UserReport::SOURCE_CALL : null),
        };

        [$report, $created] = DB::transaction(function () use ($reporter, $targetId, $category, $details, $block, $blockScope, $conversationId, $messageIds, $blocks, $callId, $commentId, $source): array {
            // Serialises this member's reports so concurrent identical requests cannot both create a row. Both members are
            // locked in ascending id order, the same order blocking and calls use, so they cannot deadlock each other.
            User::query()->whereKey([$reporter->getKey(), $targetId])->orderBy('id')->lockForUpdate()->get(['id']);

            // A report of another comment or another call is separate evidence, never a duplicate.
            $report = UserReport::query()
                ->where('reporter_user_id', $reporter->getKey())
                ->where('reported_user_id', $targetId)
                ->where('category', $category)
                ->whereIn('status', ['open', 'under_review'])
                ->when($commentId !== null, fn ($query) => $query->where('source', UserReport::SOURCE_STORY_COMMENT)->where('source_reference_id', $commentId))
                ->when($callId !== null, fn ($query) => $query->where(fn ($call) => $call->whereNull('call_session_id')->orWhere('call_session_id', $callId)))
                ->orderBy('id')
                ->first();
            $created = $report === null;
            $report ??= UserReport::query()->create([
                'reporter_user_id' => $reporter->getKey(),
                'reported_user_id' => $targetId,
                'category' => $category,
                'description' => $details === '' ? null : $details,
                'status' => 'open',
                'priority' => ReportCategories::priorityFor($category),
                'is_sensitive' => ReportCategories::isSensitive($category),
                'source' => $source,
                'source_reference_id' => $commentId,
                'call_session_id' => $callId,
                // Kept so the evidence survives the author deleting the comment.
                'content_snapshot' => $commentId === null ? null : StoryComment::query()->whereKey($commentId)->value('body'),
            ]);
            if (! $created && $callId !== null && $report->call_session_id === null) {
                $report->update(['call_session_id' => $callId]);
            }

            if ($conversationId !== null && $messageIds !== []) {
                $already = UserReportMessage::query()->where('user_report_id', $report->id)->whereIn('chat_message_id', $messageIds)->pluck('chat_message_id')->all();
                foreach (ChatMessage::query()->whereIn('id', array_diff($messageIds, $already))->orderBy('id')->get() as $message) {
                    UserReportMessage::query()->create([
                        'user_report_id' => $report->id,
                        'chat_message_id' => $message->id,
                        'conversation_id' => $message->conversation_id,
                        'sender_id' => $message->sender_id,
                        'body_snapshot' => $message->body,
                        'sent_at' => $message->created_at,
                    ]);
                }
            }

            if ($block) {
                $blocks->add((int) $reporter->getKey(), $targetId, $blockScope === 'chat' ? UserBlockService::CHAT : UserBlockService::FULL);
            }

            return [$report, $created];
        });

        if ($created) {
            // Ids only: report text is evidence and never goes to the logs.
            Log::info('Member report received.', ['report_id' => $report->id]);
            if ($report->is_sensitive || $report->priority === 'urgent') {
                AdminChildSafetyReportReceived::announce($report);
            }
        }

        return response()->json([
            'data' => [
                'id' => $report->id,
                'status' => $report->status,
                'created_at' => $report->created_at?->toISOString(),
            ],
            'duplicate' => ! $created,
            'blocked' => $block,
            'block_scope' => $blockScope,
        ], $created ? 201 : 200);
    }
}
