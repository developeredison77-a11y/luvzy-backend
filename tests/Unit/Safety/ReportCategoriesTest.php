<?php

declare(strict_types=1);

namespace Tests\Unit\Safety;

use App\Support\Safety\ReportCategories;
use PHPUnit\Framework\TestCase;

final class ReportCategoriesTest extends TestCase
{
    public function test_lists_keep_the_existing_categories_and_add_safety_ones(): void
    {
        self::assertSame(
            ['spam', 'harassment', 'impersonation', 'inappropriate_content', 'other', 'minor_involved', 'child_exploitation', 'csam', 'grooming_solicitation', 'serious_safety', 'offline_meeting_solicitation'],
            ReportCategories::memberCategories(),
        );
        self::assertSame(
            ['inappropriate_media', 'nudity', 'harassment', 'spam', 'fake_or_misleading', 'other', 'minor_involved', 'child_exploitation', 'csam', 'serious_safety'],
            ReportCategories::storyCategories(),
        );
    }

    public function test_sensitivity_and_priority(): void
    {
        foreach (['minor_involved', 'child_exploitation', 'csam', 'grooming_solicitation'] as $category) {
            self::assertTrue(ReportCategories::isSensitive($category), $category);
            self::assertSame('urgent', ReportCategories::priorityFor($category), $category);
        }
        self::assertFalse(ReportCategories::isSensitive('serious_safety'));
        self::assertSame('urgent', ReportCategories::priorityFor('serious_safety'));
        self::assertFalse(ReportCategories::isSensitive('offline_meeting_solicitation'));
        self::assertSame('high', ReportCategories::priorityFor('offline_meeting_solicitation'));
        self::assertSame('normal', ReportCategories::priorityFor('spam'));
    }
}
