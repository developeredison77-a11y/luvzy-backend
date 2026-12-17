<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\AccountsAnalytics;

use App\Models\AdminAuditLog;
use Tests\Support\FakeAnalyticsProvider;

final class ExportTest extends AccountsAnalyticsTestCase
{
    public function test_export_needs_exports_permission_and_a_reason(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view', 'exports.create']);
        $payload = ['dataset' => 'fake_daily', 'preset' => 'last_7_days', 'reason' => 'Monthly review'];

        $this->post('/admin/accounts-analytics/export', array_diff_key($payload, ['reason' => 1]))->assertSessionHasErrors('reason');
        $this->post('/admin/accounts-analytics/export', ['dataset' => 'nope'] + $payload)->assertSessionHasErrors('dataset');
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'accounts_analytics.exported')->count());
    }

    public function test_export_streams_a_formula_safe_csv_and_writes_an_audit_row(): void
    {
        $admin = $this->loginWithPermissions(['accounts_analytics.view', 'exports.create']);

        $response = $this->post('/admin/accounts-analytics/export', ['dataset' => 'fake_daily', 'preset' => 'last_7_days', 'reason' => 'Monthly review']);

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $lines = explode("\r\n", trim($response->streamedContent()));
        $this->assertSame('date,note,value', $lines[0]);
        $this->assertCount(8, $lines);
        $this->assertStringEndsWith(",'=SUM(1),-5", $lines[1]);

        $log = AdminAuditLog::query()->where('action', 'accounts_analytics.exported')->firstOrFail();
        $this->assertSame([$admin->id, 'Monthly review'], [$log->admin_user_id, $log->reason]);
        $this->assertSame(['fake_daily', 7], [$log->after_values['dataset'], $log->after_values['row_count']]);
    }

    public function test_an_oversized_export_is_refused_with_413_and_not_audited(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view', 'exports.create']);
        config(['accounts_analytics.export_row_cap' => 3]);

        $this->post('/admin/accounts-analytics/export', ['dataset' => 'fake_daily', 'preset' => 'last_7_days', 'reason' => 'Big one'])->assertStatus(413);

        $this->assertSame(0, AdminAuditLog::query()->where('action', 'accounts_analytics.exported')->count());
        $this->assertSame(0, FakeAnalyticsProvider::$syncCalls);
    }
}
