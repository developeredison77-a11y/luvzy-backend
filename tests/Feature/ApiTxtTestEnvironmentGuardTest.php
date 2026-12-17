<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/** The local .env may hold a live APITxT key: phpunit.xml must force the provider off for every test run. */
final class ApiTxtTestEnvironmentGuardTest extends TestCase
{
    public function test_phpunit_forces_apitxt_off_and_the_key_empty(): void
    {
        $this->assertFalse((bool) config('services.apitxt.enabled'));
        $this->assertSame('', (string) config('services.apitxt.auth_key'));
    }
}
