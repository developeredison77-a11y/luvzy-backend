<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\AppSettings\AppSettingsService;
use PHPUnit\Framework\TestCase;

/** effectiveMinimum must itself honour the switch, not only rely on the payload nulling the versions. */
final class AppSettingsEffectiveMinimumTest extends TestCase
{
    public function test_disabled_has_no_floor_even_when_versions_are_present(): void
    {
        self::assertNull(AppSettingsService::effectiveMinimum(['enabled' => false, 'mode' => 'mandatory', 'latest_version' => '2.0.0', 'minimum_version' => '1.5.0']));
        self::assertNull(AppSettingsService::effectiveMinimum(['enabled' => false, 'mode' => 'optional', 'latest_version' => '2.0.0', 'minimum_version' => '1.5.0']));
    }

    public function test_mandatory_blocks_below_the_latest_else_the_minimum(): void
    {
        self::assertSame('2.0.0', AppSettingsService::effectiveMinimum(['enabled' => true, 'mode' => 'mandatory', 'latest_version' => '2.0.0', 'minimum_version' => '1.5.0']));
        self::assertSame('2.0.0', AppSettingsService::effectiveMinimum(['mode' => 'mandatory', 'latest_version' => '2.0.0']));
        self::assertSame('1.5.0', AppSettingsService::effectiveMinimum(['enabled' => true, 'mode' => 'mandatory', 'latest_version' => null, 'minimum_version' => '1.5.0']));
        self::assertSame('1.5.0', AppSettingsService::effectiveMinimum(['enabled' => true, 'mode' => 'mandatory', 'latest_version' => '', 'minimum_version' => '1.5.0']));
        self::assertNull(AppSettingsService::effectiveMinimum(['enabled' => true, 'mode' => 'mandatory', 'latest_version' => null, 'minimum_version' => null]));
    }

    public function test_optional_or_an_unknown_mode_never_blocks(): void
    {
        self::assertNull(AppSettingsService::effectiveMinimum(['enabled' => true, 'mode' => 'optional', 'latest_version' => '2.0.0', 'minimum_version' => '1.5.0']));
        self::assertNull(AppSettingsService::effectiveMinimum(['enabled' => true, 'mode' => 'optional', 'latest_version' => null, 'minimum_version' => '1.5.0']));
        self::assertNull(AppSettingsService::effectiveMinimum(['enabled' => true, 'latest_version' => '2.0.0', 'minimum_version' => '1.5.0']));
        self::assertNull(AppSettingsService::effectiveMinimum(['enabled' => true, 'mode' => 'weird', 'minimum_version' => '1.5.0']));
    }

    public function test_target_version_is_the_latest_else_the_minimum(): void
    {
        self::assertSame('2.0.0', AppSettingsService::targetVersion('2.0.0', '1.5.0'));
        self::assertSame('1.5.0', AppSettingsService::targetVersion(null, '1.5.0'));
        self::assertSame('1.5.0', AppSettingsService::targetVersion('', '1.5.0'));
        self::assertNull(AppSettingsService::targetVersion(null, null));
    }
}
