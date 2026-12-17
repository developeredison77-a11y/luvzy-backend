<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\AccountsAnalytics;

use App\Models\AccountAnalyticsAlert;
use App\Models\AdminAuditLog;
use Illuminate\Routing\Middleware\ThrottleRequests;

/** Verifier additions: guests, the acknowledge permission, the Razorpay table permission and the real sync throttle. */
final class RouteGuardsTest extends AccountsAnalyticsTestCase
{
    private function openAlert(): AccountAnalyticsAlert
    {
        return AccountAnalyticsAlert::query()->create([
            'provider' => 'fake', 'rule' => 'r', 'dedupe_key' => 'fake:r', 'severity' => 'critical', 'status' => 'open', 'title' => 'T', 'message' => 'M',
            'occurrences' => 1, 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
    }

    public function test_guests_cannot_reach_any_accounts_analytics_route(): void
    {
        $alert = $this->openAlert();
        $requests = [
            ['GET', '/admin/accounts-analytics'],
            ['GET', '/admin/accounts-analytics/sync-status'],
            ['GET', '/admin/accounts-analytics/razorpay/transactions'],
            ['POST', '/admin/accounts-analytics/providers/fake/sync'],
            ['PUT', '/admin/accounts-analytics/providers/fake/settings'],
            ['PATCH', '/admin/accounts-analytics/alerts/'.$alert->id.'/acknowledge'],
            ['POST', '/admin/accounts-analytics/export'],
        ];

        foreach ($requests as [$method, $uri]) {
            $status = $this->call($method, $uri)->getStatusCode();
            $this->assertContains($status, [301, 302, 401, 403], "{$method} {$uri} answered {$status} to a guest");
        }
        $this->assertSame('open', $alert->refresh()->status);
    }

    public function test_acknowledging_an_alert_is_forbidden_with_view_only_and_allowed_with_sync(): void
    {
        $alert = $this->openAlert();
        $this->loginWithPermissions(['accounts_analytics.view']);

        $this->patch('/admin/accounts-analytics/alerts/'.$alert->id.'/acknowledge')->assertForbidden();
        $this->assertNull($alert->refresh()->acknowledged_at);

        $this->post('/admin/logout');
        $this->loginWithPermissions(['accounts_analytics.view', 'accounts_analytics.sync'], 'syncer@finance.example.test');
        $this->patch('/admin/accounts-analytics/alerts/'.$alert->id.'/acknowledge')->assertRedirect();

        $this->assertNotNull($alert->refresh()->acknowledged_at);
        $this->assertTrue(AdminAuditLog::query()->where('action', 'accounts_analytics.alert_acknowledged')->exists());
    }

    public function test_the_razorpay_transactions_table_needs_the_view_permission(): void
    {
        $this->loginWithPermissions(['wallets.view']);

        $this->getJson('/admin/accounts-analytics/razorpay/transactions')->assertForbidden();
    }

    public function test_sync_now_is_throttled_to_ten_requests_a_minute(): void
    {
        $this->withMiddleware(ThrottleRequests::class);
        $this->loginWithPermissions(['accounts_analytics.view', 'accounts_analytics.sync']);

        $statuses = [];
        for ($i = 0; $i < 11; $i++) {
            $statuses[] = $this->postJson('/admin/accounts-analytics/providers/fake/sync')->getStatusCode();
        }

        $this->assertSame(429, $statuses[10], 'the 11th sync request in a minute must be throttled: '.implode(',', $statuses));
        $this->assertNotContains(429, array_slice($statuses, 0, 10));
    }
}
