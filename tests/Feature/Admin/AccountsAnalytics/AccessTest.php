<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\AccountsAnalytics;

use App\Models\AccountAnalyticsAlert;
use App\Models\AdminRole;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

final class AccessTest extends AccountsAnalyticsTestCase
{
    public function test_permissions_go_to_super_admin_and_finance_manager_only(): void
    {
        $roles = fn (string $slug): array => AdminRole::query()->where('slug', $slug)->firstOrFail()->permissions()->pluck('slug')->all();
        foreach (['accounts_analytics.view', 'accounts_analytics.sync', 'accounts_analytics.manage'] as $slug) {
            $this->assertContains($slug, $roles('super-admin'));
            $this->assertContains($slug, $roles('finance-manager'));
            foreach (['operations-admin', 'customer-support', 'content-moderator', 'analytics-viewer'] as $other) {
                $this->assertNotContains($slug, $roles($other));
            }
        }
    }

    public function test_pages_need_the_view_permission(): void
    {
        $this->loginAs('customer-support');
        $this->get('/admin/accounts-analytics')->assertForbidden();
        $this->get('/admin/accounts-analytics/sync-status')->assertForbidden();
    }

    public function test_viewer_sees_the_overview_with_contract_props(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);

        $this->get('/admin/accounts-analytics')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/AccountsAnalytics/Index')
            ->where('tab', 'overview')
            ->where('tabs', [['key' => 'overview', 'label' => 'Overview'], ['key' => 'fake', 'label' => 'Fake']])
            ->where('period.preset', 'last_30_days')
            ->where('period.timezone', 'Asia/Kolkata')
            ->where('can', ['sync' => false, 'manage' => false, 'export' => false, 'viewUsers' => false])
            ->where('exportDatasets', [])
            ->where('agora', null)->where('razorpay', null)->where('apitxt', null)
            ->has('overview.revenue', 1)->has('overview.billed', 1)->has('overview.estimates', 1)
            ->has('overview.usage', 1)->has('overview.balances', 1)
            ->has('overview.dailyRevenue', 30)
            ->where('providers.0.provider', 'fake')
            ->where('providers.0.connection', 'never_synced'));
    }

    public function test_a_provider_tab_renders_only_that_tab(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view', 'accounts_analytics.manage', 'exports.create']);

        $this->get('/admin/accounts-analytics?tab=fake&preset=last_7_days')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('tab', 'fake')->where('overview', null)->where('period.days', 7)
            ->where('fake.settings.config.threshold', 10)
            ->where('can.manage', true)
            ->where('exportDatasets', [['key' => 'fake_daily', 'label' => 'Fake daily', 'provider' => 'fake']]));
        $this->get('/admin/accounts-analytics?tab=nope')->assertSessionHasErrors('tab');
    }

    public function test_open_alerts_are_listed(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        AccountAnalyticsAlert::query()->create([
            'provider' => 'fake', 'rule' => 'r', 'dedupe_key' => 'fake:r', 'severity' => 'critical', 'status' => 'open', 'title' => 'T', 'message' => 'M',
            'occurrences' => 1, 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);

        $this->get('/admin/accounts-analytics')->assertInertia(fn (Assert $page) => $page->has('alerts', 1)->where('alerts.0.severity', 'critical')->where('alerts.0.acknowledgedAt', null));
    }

    public function test_sync_settings_and_export_have_the_documented_guards(): void
    {
        $middleware = static fn (string $name): array => Route::getRoutes()->getByName($name)->gatherMiddleware();

        $this->assertContains('admin.permission:accounts_analytics.sync', $middleware('admin.accounts-analytics.sync'));
        $this->assertContains('admin.permission:accounts_analytics.manage', $middleware('admin.accounts-analytics.settings'));
        $this->assertContains('admin.mfa.recent', $middleware('admin.accounts-analytics.settings'));
        $this->assertContains('admin.permission:exports.create', $middleware('admin.accounts-analytics.export'));
        $this->assertContains('admin.mfa.recent', $middleware('admin.accounts-analytics.export'));
        $this->assertContains('admin.permission:accounts_analytics.sync', $middleware('admin.accounts-analytics.alerts.acknowledge'));
    }

    public function test_write_routes_are_forbidden_with_view_only(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        $this->postJson('/admin/accounts-analytics/providers/fake/sync')->assertForbidden();
        $this->put('/admin/accounts-analytics/providers/fake/settings', ['enabled' => true, 'reason' => 'x'])->assertForbidden();
        $this->post('/admin/accounts-analytics/export', ['dataset' => 'fake_daily', 'reason' => 'x'])->assertForbidden();
    }
}
