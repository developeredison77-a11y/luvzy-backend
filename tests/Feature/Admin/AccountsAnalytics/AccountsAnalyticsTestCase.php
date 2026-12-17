<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\AccountsAnalytics;

use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\Support\FakeAnalyticsProvider;
use Tests\TestCase;

abstract class AccountsAnalyticsTestCase extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        config([
            'accounts_analytics.providers' => ['fake' => FakeAnalyticsProvider::class],
            'inertia.testing.ensure_pages_exist' => false,
        ]);
        FakeAnalyticsProvider::reset();
        $this->seed(AdminAccessSeeder::class);
    }
}
