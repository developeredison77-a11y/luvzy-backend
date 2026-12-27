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

    public function test_enabled_keeps_the_existing_floor_rules(): void
    {
        self::assertSame('2.0.0', AppSettingsService::effectiveMinimum(['enabled' => true, 'mode' => 'mandatory', 'latest_version' => '2.0.0', 'minimum_version' => '1.5.0']));
        self::assertSame('1.5.0', AppSettingsService::effectiveMinimum(['enabled' => true, 'mode' => 'optional', 'latest_version' => '2.0.0', 'minimum_version' => '1.5.0']));
        self::assertSame('2.0.0', AppSettingsService::effectiveMinimum(['mode' => 'mandatory', 'latest_version' => '2.0.0']));
    }
}
