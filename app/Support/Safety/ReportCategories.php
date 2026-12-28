<?php

declare(strict_types=1);

namespace App\Support\Safety;

/** Report categories accepted from members, and how urgent and how restricted each one is. */
final class ReportCategories
{
    private const MEMBER = [
        'spam', 'harassment', 'impersonation', 'inappropriate_content', 'other',
        'minor_involved', 'child_exploitation', 'csam', 'grooming_solicitation', 'serious_safety', 'offline_meeting_solicitation',
    ];

    private const STORY = [
        'inappropriate_media', 'nudity', 'harassment', 'spam', 'fake_or_misleading', 'other',
        'minor_involved', 'child_exploitation', 'csam', 'serious_safety',
    ];

    /** Child safety: only admins with `reports.child_safety.review` may see these reports. */
    private const SENSITIVE = ['minor_involved', 'child_exploitation', 'csam', 'grooming_solicitation'];

    /** @return list<string> */
    public static function memberCategories(): array
    {
        return self::MEMBER;
    }

    /** @return list<string> */
    public static function storyCategories(): array
    {
        return self::STORY;
    }

    public static function isSensitive(string $category): bool
    {
        return in_array($category, self::SENSITIVE, true);
    }

    /** One of the report queue priorities: `urgent`, `high` or `normal`. */
    public static function priorityFor(string $category): string
    {
        return match (true) {
            self::isSensitive($category), $category === 'serious_safety' => 'urgent',
            $category === 'offline_meeting_solicitation' => 'high',
            default => 'normal',
        };
    }
}
