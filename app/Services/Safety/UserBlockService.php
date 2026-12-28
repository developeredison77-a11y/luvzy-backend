<?php

declare(strict_types=1);

namespace App\Services\Safety;

use App\Models\User;
use App\Services\Calls\CallService;
use App\Services\Realtime\PresencePayload;
use Illuminate\Support\Facades\DB;

/**
 * One place that writes block rows in user_interactions. `block` hides the members from each other everywhere;
 * `chat_block` only stops messages in their existing conversation.
 */
final class UserBlockService
{
    public const FULL = 'block';

    public const CHAT = 'chat_block';

    /**
     * The rules of GET /home/profiles/{id}: an active member opening an active, eligible counterpart who has not
     * fully blocked the viewer. The viewer's own block does not count, so the blocked list can still name them.
     * With $forBlocking two rules are dropped: the target's block of the viewer (a member may block back, and the answer
     * must not tell them whether they were blocked) and the usable city (random match offers hosts without one).
     */
    public function couldSee(User $viewer, User $target, bool $forBlocking = false): bool
    {
        $type = $viewer->profile?->account_type;

        return $viewer->status === 'active'
            && in_array($type, ['boy', 'girl'], true)
            && $viewer->meetsAgeRule()
            && $target->status === 'active'
            && $target->is_verified
            && $target->profile?->account_type === ($type === 'boy' ? 'girl' : 'boy')
            && ($forBlocking || PresencePayload::hasUsableCity($target->profile?->city))
            && $target->meetsAgeRule()
            && (! $target->is_paid_host || $target->hostCallPlan !== null)
            && ($forBlocking || ! DB::table('user_interactions')->where('user_id', $target->id)->where('target_user_id', $viewer->id)->where('type', self::FULL)->exists());
    }

    /** The two really met: a chat, a call, or one of them viewed or commented on the other's story. */
    public function hasHadContact(int $first, int $second): bool
    {
        $pair = static fn (string $one, string $other) => static fn ($query) => $query
            ->where(fn ($side) => $side->where($one, $first)->where($other, $second))
            ->orWhere(fn ($side) => $side->where($one, $second)->where($other, $first));

        return DB::table('chat_conversations')->where($pair('boy_user_id', 'girl_user_id'))->exists()
            || DB::table('call_sessions')->where($pair('caller_id', 'callee_id'))->exists()
            || DB::table('story_views')->join('stories', 'stories.id', '=', 'story_views.story_id')
                ->where($pair('stories.user_id', 'story_views.user_id'))->exists()
            || DB::table('story_comments')->join('stories', 'stories.id', '=', 'story_comments.story_id')
                ->where($pair('stories.user_id', 'story_comments.user_id'))->exists();
    }

    /**
     * Idempotent. Returns true when a new row was created. A full block also ends the pair's ringing or ongoing calls
     * once the outermost transaction commits. It takes the same user locks (ascending id) as call create and accept,
     * so either the call is refused because of the block, or the block is written after the call and ends it.
     */
    public function add(int $userId, int $targetId, string $type = self::FULL): bool
    {
        if ($type !== self::FULL) {
            return $this->insert($userId, $targetId, $type);
        }

        return DB::transaction(function () use ($userId, $targetId, $type): bool {
            $ids = [$userId, $targetId];
            sort($ids);
            User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
            $created = $this->insert($userId, $targetId, $type);
            // Guarded: the block is committed and must stand; heartbeat ends a call this step could not.
            DB::afterCommit(static fn () => rescue(
                static fn () => app(CallService::class)->endCallsBetween($userId, $targetId),
                report: true,
            ));

            return $created;
        }, attempts: 3);
    }

    private function insert(int $userId, int $targetId, string $type): bool
    {
        return DB::table('user_interactions')->insertOrIgnore([
            'user_id' => $userId,
            'target_user_id' => $targetId,
            'type' => $type,
            'created_at' => now(),
            'updated_at' => now(),
        ]) > 0;
    }

    public function remove(int $userId, int $targetId, string $type = self::FULL): void
    {
        DB::table('user_interactions')
            ->where('user_id', $userId)
            ->where('target_user_id', $targetId)
            ->where('type', $type)
            ->delete();
    }
}
