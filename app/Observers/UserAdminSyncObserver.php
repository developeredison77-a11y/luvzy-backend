<?php

declare(strict_types=1);

namespace App\Observers;

use App\Events\AdminUsersUpdated;
use App\Models\User;

/**
 * Single dispatch point that tells open admin member pages when a member row changes, whoever changed it (admin page,
 * website, app, job). Only an allowlist of columns counts: heartbeats (last_seen_at), updated_at, remember_token and
 * password changes never fire. The event carries field names only. Writes through the query builder bypass this
 * observer and dispatch explicitly.
 */
final class UserAdminSyncObserver
{
    /** @var list<string> */
    public const FIELDS = [
        'status', 'is_verified', 'presence_status', 'explore_visible', 'video_call_enabled', 'audio_call_enabled',
        'chat_enabled', 'is_paid_host', 'host_call_plan_id', 'earnings_held_at', 'coin_spending_paused_at',
        'profile_image_moderation_status', 'profile_image_path', 'pending_profile_image_path', 'order_number',
        'name', 'phone_number',
    ];

    public function created(User $user): void
    {
        AdminUsersUpdated::dispatch([$user->getKey()], ['created']);
    }

    public function updated(User $user): void
    {
        $fields = array_values(array_intersect(array_keys($user->getChanges()), self::FIELDS));
        // The login phone is contact data: every `users.view` subscriber would see its field name, so it is broadcast generically.
        $fields = array_values(array_unique(array_map(static fn (string $field): string => $field === 'phone_number' ? 'account' : $field, $fields)));
        if ($fields !== []) {
            AdminUsersUpdated::dispatch([$user->getKey()], $fields);
        }
    }

    public function deleted(User $user): void
    {
        AdminUsersUpdated::dispatch([$user->getKey()], ['deleted']);
    }
}
