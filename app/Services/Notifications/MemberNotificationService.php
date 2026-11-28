<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Events\MemberPageUpdated;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Single writer for system notifications in a member's inbox (`user_notifications`, campaign_run_id NULL).
 *
 * `user_profiles.notifications_enabled` is the member's in-app notifications switch (Settings): when it is off,
 * nothing is written for them here (and admin campaigns and online alerts skip them too).
 */
final class MemberNotificationService
{
    /**
     * Fixed English system text, stored in the notification row for every client.
     *
     * @param  array<string, scalar|null>  $params  values for the `{name}` placeholders of both keys (member names, excerpts)
     * @param  array<string, scalar|null>  $data  small, non-sensitive ids for client deep links
     */
    public function notifyKey(
        User|int $recipient,
        string $titleKey,
        string $messageKey,
        array $params,
        string $type,
        array $data = [],
        ?string $dedupeKey = null,
        User|int|null $actor = null,
        bool $coalesceWhileUnread = false,
    ): ?UserNotification {
        return $this->notify(
            $recipient,
            self::english($titleKey, $params),
            self::english($messageKey, $params),
            $type,
            $data,
            $dedupeKey,
            $actor,
            $coalesceWhileUnread,
        );
    }

    /**
     * English text of a catalogue key with its placeholders filled (notify() cleans and limits it like every stored text).
     *
     * @param  array<string, scalar|null>  $params
     */
    public static function english(string $key, array $params = []): string
    {
        return (string) __($key, $params, 'en');
    }

    /** @return array{title: string, message: string} */
    public static function render(UserNotification $notification): array
    {
        return ['title' => (string) $notification->title, 'message' => (string) $notification->message];
    }

    /**
     * @param  array<string, scalar|null>  $data  small, non-sensitive ids for client deep links
     * @param  User|int|null  $actor  member who caused the event: never notified about their own action, and
     *                                no notification is written when either member has blocked the other
     * @param  string|null  $dedupeKey  at most one row per (recipient, key); with $coalesceWhileUnread the key
     *                                  only suppresses new rows while a previous one is still unread
     */
    public function notify(
        User|int $recipient,
        string $title,
        string $message,
        string $type,
        array $data = [],
        ?string $dedupeKey = null,
        User|int|null $actor = null,
        bool $coalesceWhileUnread = false,
    ): ?UserNotification {
        $recipientId = $recipient instanceof User ? (int) $recipient->getKey() : $recipient;
        $actorId = $actor instanceof User ? (int) $actor->getKey() : $actor;

        if ($actorId !== null && ($actorId === $recipientId || $this->blockedBetween($actorId, $recipientId))) {
            return null;
        }
        if (! self::wantsNotifications($recipientId)) {
            return null;
        }

        if ($dedupeKey !== null) {
            $existing = UserNotification::query()
                ->where('user_id', $recipientId)
                ->where('dedupe_key', $dedupeKey)
                ->when($coalesceWhileUnread, fn ($query) => $query->whereNull('read_at'))
                ->exists();
            if ($existing) {
                return null;
            }
        }

        $notification = UserNotification::query()->create([
            'campaign_run_id' => null,
            'user_id' => $recipientId,
            'title' => self::clean($title, 160),
            'message' => self::clean($message, 500),
            'type' => $type,
            'data' => $data === [] ? null : $data,
            'dedupe_key' => $dedupeKey,
        ]);

        try {
            event(new MemberPageUpdated($recipientId, ['notifications', 'home']));
        } catch (Throwable $exception) {
            // Notifications must remain committed if the realtime transport is unavailable.
            report($exception);
        }

        return $notification;
    }

    /** False only when the member switched in-app notifications off (no profile row counts as on). */
    public static function wantsNotifications(int $userId): bool
    {
        return DB::table('user_profiles')->where('user_id', $userId)->where('notifications_enabled', false)->doesntExist();
    }

    private static function clean(string $text, int $limit): string
    {
        return Str::limit(trim(strip_tags($text)), $limit, '');
    }

    private function blockedBetween(int $first, int $second): bool
    {
        return DB::table('user_interactions')
            ->where('type', 'block')
            ->where(fn ($query) => $query
                ->where(fn ($pair) => $pair->where('user_id', $first)->where('target_user_id', $second))
                ->orWhere(fn ($pair) => $pair->where('user_id', $second)->where('target_user_id', $first)))
            ->exists();
    }
}
