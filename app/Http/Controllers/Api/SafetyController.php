<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Safety\ListBlockedUsersRequest;
use App\Http\Requests\Api\Safety\StoreUserReportRequest;
use App\Models\ChatMessage;
use App\Models\User;
use App\Models\UserInteraction;
use App\Models\UserReport;
use App\Models\UserReportMessage;
use App\Services\Safety\UserBlockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SafetyController extends Controller
{
    public function blocked(ListBlockedUsersRequest $request): JsonResponse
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
            ->with(['target' => fn ($query) => $query->select(['id', 'name', 'profile_image_path']), 'target.profile:id,user_id,date_of_birth'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 20));

        return response()->json([
            'data' => $page->getCollection()->filter(fn (UserInteraction $block): bool => $block->target !== null)->map(fn (UserInteraction $block): array => [
                'id' => $block->target->id,
                'name' => $block->target->name,
                'age' => $block->target->displayAge(),
                'photo' => $block->target->profile_image_path !== null
                    ? route('api.website.home.profile-photo', ['user' => $block->target->id])
                    : null,
                'scope' => $block->type === UserBlockService::CHAT ? 'chat' : 'all',
                'blocked_at' => $block->created_at?->toISOString(),
            ])->values(),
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

        [$report, $created] = DB::transaction(function () use ($reporter, $targetId, $category, $details, $block, $blockScope, $conversationId, $messageIds, $blocks): array {
            // Serialise this member's reports so concurrent identical requests cannot both create a row.
            User::query()->whereKey($reporter->getKey())->lockForUpdate()->first();

            $report = UserReport::query()
                ->where('reporter_user_id', $reporter->getKey())
                ->where('reported_user_id', $targetId)
                ->where('category', $category)
                ->whereIn('status', ['open', 'under_review'])
                ->orderBy('id')
                ->first();
            $created = $report === null;
            $report ??= UserReport::query()->create([
                'reporter_user_id' => $reporter->getKey(),
                'reported_user_id' => $targetId,
                'category' => $category,
                'description' => $details === '' ? null : $details,
                'status' => 'open',
                'priority' => 'normal',
            ]);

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
