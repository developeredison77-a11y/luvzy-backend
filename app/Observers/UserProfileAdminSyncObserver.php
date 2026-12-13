<?php

declare(strict_types=1);

namespace App\Observers;

use App\Events\AdminUsersUpdated;
use App\Models\UserProfile;

/** Tells open admin member pages when a member's profile fields that those pages show change. Field names only. */
final class UserProfileAdminSyncObserver
{
    /** @var list<string> */
    public const FIELDS = ['account_type', 'notifications_enabled', 'city', 'date_of_birth', 'occupation', 'bio', 'interests'];

    /** A new profile row (for example an admin edit of a member who had none) has no "changes", so name its filled fields. */
    public function created(UserProfile $profile): void
    {
        $fields = array_values(array_intersect(array_keys(array_filter($profile->getAttributes(), static fn (mixed $value): bool => $value !== null)), self::FIELDS));
        if ($fields !== []) {
            AdminUsersUpdated::dispatch([$profile->user_id], $fields);
        }
    }

    public function saved(UserProfile $profile): void
    {
        $fields = array_values(array_intersect(array_keys($profile->getChanges()), self::FIELDS));
        if ($fields !== []) {
            AdminUsersUpdated::dispatch([$profile->user_id], $fields);
        }
    }
}
