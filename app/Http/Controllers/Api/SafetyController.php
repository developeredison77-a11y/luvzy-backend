<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Safety\ListBlockedUsersRequest;
use App\Http\Requests\Api\Safety\StoreUserReportRequest;
use App\Models\User;
use App\Models\UserInteraction;
use App\Models\UserReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SafetyController extends Controller
{
    public function blocked(ListBlockedUsersRequest $request): JsonResponse
    {
        $page = UserInteraction::query()
            ->where('user_id', $request->user()->getKey())
            ->where('type', 'block')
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

    /** Idempotent: unblocking someone who is not blocked (or no longer exists) still answers 200. */
    public function unblock(Request $request, int $user): JsonResponse
    {
        UserInteraction::query()
            ->where('user_id', $request->user()->getKey())
            ->where('target_user_id', $user)
            ->where('type', 'block')
            ->delete();

        return response()->json(['active' => false]);
    }

    public function report(StoreUserReportRequest $request): JsonResponse
    {
        $reporter = $request->user();
        $targetId = (int) $request->validated('user_id');
        $category = $request->validated('category');
        $details = trim(strip_tags((string) $request->validated('details', '')));
        $block = (bool) $request->validated('block', false);

        [$report, $created] = DB::transaction(function () use ($reporter, $targetId, $category, $details, $block): array {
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

            if ($block) {
                DB::table('user_interactions')->insertOrIgnore([
                    'user_id' => $reporter->getKey(),
                    'target_user_id' => $targetId,
                    'type' => 'block',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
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
        ], $created ? 201 : 200);
    }
}
