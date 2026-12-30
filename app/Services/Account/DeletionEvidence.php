<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Models\StoryReport;
use App\Models\User;
use App\Models\UserReport;
use App\Models\UserStatusHistory;

/** Why a deleted member's evidence is kept. Shared by the deletion request and the erasure that runs after it. */
final class DeletionEvidence
{
    public static function hasHold(int $userId): bool
    {
        return UserReport::query()->evidenceHold()->where('reported_user_id', $userId)->exists()
            || StoryReport::query()->evidenceHold()->whereHas('story', fn ($story) => $story->where('user_id', $userId))->exists();
    }

    /** The latest suspension was an administrator's decision. */
    public static function lastSuspensionByAdmin(int $userId): bool
    {
        return UserStatusHistory::query()
            ->where('user_id', $userId)
            ->where('to_status', 'suspended')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->value('admin_user_id') !== null;
    }

    /** For a deleted account: suspended by an administrator when it was deleted, read from the status history. */
    public static function suspendedAtDeletion(int $userId): bool
    {
        $statusBeforeDeletion = UserStatusHistory::query()
            ->where('user_id', $userId)
            ->where('to_status', User::STATUS_DELETED)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->value('from_status');

        return $statusBeforeDeletion === 'suspended' && self::lastSuspensionByAdmin($userId);
    }
}
