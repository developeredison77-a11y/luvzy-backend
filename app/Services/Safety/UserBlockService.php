<?php

declare(strict_types=1);

namespace App\Services\Safety;

use Illuminate\Support\Facades\DB;

/**
 * One place that writes block rows in user_interactions. `block` hides the members from each other everywhere;
 * `chat_block` only stops messages in their existing conversation.
 */
final class UserBlockService
{
    public const FULL = 'block';

    public const CHAT = 'chat_block';

    /** Idempotent. Returns true when a new row was created. */
    public function add(int $userId, int $targetId, string $type = self::FULL): bool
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
