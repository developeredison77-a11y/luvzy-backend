<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Groups notification types into the Notifications page tabs. Anything not listed (wallet, withdrawals, stories,
 * admin announcements with no type) is "system".
 */
final class NotificationCategories
{
    public const ALL = 'all';

    /** @var array<string, list<string>> */
    public const TYPES = [
        'matches' => ['member_online', 'profile.like', 'profile.interest', 'profile.match'],
        'chats' => ['chat.message'],
        'calls' => ['call.missed', 'call.rated'],
    ];

    public const SYSTEM = 'system';

    /** @return list<string> every tab, in display order */
    public static function tabs(): array
    {
        return [self::ALL, ...array_keys(self::TYPES), self::SYSTEM];
    }

    public static function of(?string $type): string
    {
        foreach (self::TYPES as $category => $types) {
            if (in_array($type, $types, true)) {
                return $category;
            }
        }

        return self::SYSTEM;
    }

    /** Limit a notifications query to one tab. */
    public static function scope(Builder|HasMany $query, string $category): Builder|HasMany
    {
        if ($category === self::SYSTEM) {
            $known = array_merge(...array_values(self::TYPES));

            return $query->where(fn ($system) => $system->whereNull('type')->orWhereNotIn('type', $known));
        }
        if (isset(self::TYPES[$category])) {
            return $query->whereIn('type', self::TYPES[$category]);
        }

        return $query;
    }
}
