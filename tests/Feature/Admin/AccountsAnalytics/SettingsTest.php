<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\AccountsAnalytics;

use App\Models\AccountAnalyticsSetting;
use App\Models\AccountAnalyticsSnapshot;
use App\Models\AdminAuditLog;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsSettingsService;
use App\Services\Admin\AccountsAnalytics\SnapshotService;

final class SettingsTest extends AccountsAnalyticsTestCase
{
    public function test_defaults_apply_until_overridden_and_unknown_keys_are_dropped(): void
    {
        $admin = $this->loginWithPermissions(['accounts_analytics.view', 'accounts_analytics.manage']);
        $service = app(AccountsAnalyticsSettingsService::class);
        $this->assertSame(['threshold' => 10, 'ratios' => ['a' => 1, 'b' => 2], 'levels' => [50, 75]], $service->for('fake')->config);

        $result = $service->update('fake', false, ['threshold' => 20, 'ratios' => ['a' => 3, 'zzz' => 9], 'bogus' => 1, 'levels' => [10]], $admin);

        $this->assertSame(['threshold' => 20, 'ratios' => ['a' => 3, 'b' => 2], 'levels' => [10]], $result['after']['config']);
        $this->assertSame(10, $result['before']['config']['threshold']);
        $settings = $service->for('fake');
        $this->assertFalse($settings->enabled);
        $this->assertSame($admin->name, $settings->updatedBy);
        $this->assertSame(['threshold' => 20, 'ratios' => ['a' => 3, 'b' => 2], 'levels' => [10]], $settings->config);
        // Only values that differ from the defaults are stored.
        // MySQL JSON columns reorder object keys, so compare without key order.
        $this->assertEquals(['threshold' => 20, 'ratios' => ['a' => 3, 'b' => 2], 'levels' => [10]], AccountAnalyticsSetting::query()->firstOrFail()->config);
        $service->update('fake', true, ['threshold' => 10], $admin);
        $this->assertNull(AccountAnalyticsSetting::query()->firstOrFail()->config);
    }

    public function test_saving_settings_over_http_validates_and_audits_before_and_after(): void
    {
        $admin = $this->loginWithPermissions(['accounts_analytics.view', 'accounts_analytics.manage']);

        $this->put('/admin/accounts-analytics/providers/fake/settings', ['enabled' => true, 'config' => ['threshold' => 0], 'reason' => 'r'])->assertSessionHasErrors('config.threshold');
        $this->put('/admin/accounts-analytics/providers/fake/settings', ['enabled' => true, 'config' => ['threshold' => 5]])->assertSessionHasErrors('reason');
        $this->put('/admin/accounts-analytics/providers/nope/settings', ['enabled' => true, 'reason' => 'r'])->assertNotFound();
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'accounts_analytics.settings_updated')->count());

        $this->put('/admin/accounts-analytics/providers/fake/settings', ['enabled' => false, 'config' => ['threshold' => 5, 'unknown' => 1], 'reason' => 'Cut noise'])->assertRedirect();

        $log = AdminAuditLog::query()->where('action', 'accounts_analytics.settings_updated')->firstOrFail();
        $this->assertSame($admin->id, $log->admin_user_id);
        $this->assertSame('Cut noise', $log->reason);
        $this->assertSame(10, $log->before_values['config']['threshold']);
        $this->assertSame([5, false], [$log->after_values['config']['threshold'], $log->after_values['enabled']]);
        $this->assertArrayNotHasKey('unknown', $log->after_values['config']);
    }

    public function test_last_changed_reflects_only_admin_settings_saves(): void
    {
        $admin = $this->loginWithPermissions(['accounts_analytics.view', 'accounts_analytics.manage']);
        $service = app(AccountsAnalyticsSettingsService::class);

        // A page view creates the row, and sync bookkeeping touches it; neither is a settings change.
        $service->for('fake');
        $service->recordAttempt('fake');
        $service->mergeState('fake', ['cursor' => '2026-01-01']);
        $service->recordSuccess('fake');
        $this->assertNull($service->for('fake')->updatedAt);

        $this->travelTo('2026-12-17 09:00:00');
        $service->update('fake', true, ['threshold' => 20], $admin);
        $this->travelTo('2026-12-17 09:35:00');
        $service->recordAttempt('fake');
        $service->mergeState('fake', ['cursor' => '2026-01-02']);
        $service->recordSuccess('fake');

        $settings = $service->for('fake');
        $this->assertSame('2026-12-17 09:00:00', $settings->updatedAt?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame($admin->name, $settings->updatedBy);
        $this->assertSame('2026-01-02', $settings->state['cursor']);
    }

    public function test_state_merge_is_shallow_and_null_clears_a_key(): void
    {
        $service = app(AccountsAnalyticsSettingsService::class);
        $service->mergeState('fake', ['mode' => 'test', 'cursor' => '2026-01-01']);
        $service->mergeState('fake', ['cursor' => null, 'seen' => 1]);

        $this->assertSame(['mode' => 'test', 'seen' => 1], $service->for('fake')->state);
    }

    public function test_health_counters(): void
    {
        $service = app(AccountsAnalyticsSettingsService::class);
        $service->recordFailure('fake', 'x', str_repeat('m', 500));
        $service->recordFailure('fake', 'x', 'again');
        $this->assertSame(2, $service->for('fake')->consecutiveFailures);
        $service->recordFailure('fake', 'y', str_repeat('m', 500));
        $this->assertSame(300, mb_strlen((string) $service->for('fake')->lastErrorMessage));

        $service->recordAttempt('fake');
        $service->recordSuccess('fake');
        $settings = $service->for('fake');
        $this->assertSame([0, null, null], [$settings->consecutiveFailures, $settings->lastErrorCode, $settings->lastErrorMessage]);
        $this->assertNotNull($settings->lastSuccessAt);
        $this->assertNotNull($settings->lastAttemptAt);
    }

    public function test_snapshots_replace_a_day_and_upsert_single_values(): void
    {
        $snapshots = app(SnapshotService::class);
        $written = $snapshots->replaceDay('fake', 's', '2026-12-10', 'provider', ['a' => ['value' => 10, 'unit' => 'count'], 'b' => ['value' => 2.5, 'unit' => 'seconds', 'meta' => ['label' => 'B']]]);
        $this->assertSame(2, $written);
        $snapshots->replaceDay('fake', 's', '2026-12-10', 'provider', ['a' => ['value' => 11, 'unit' => 'count']]);
        $snapshots->replaceDay('fake', 's', '2026-12-11', 'provider', ['a' => ['value' => 4, 'unit' => 'count']]);
        $snapshots->put('fake', 's', '2026-12-11', 'bal', 99.5, 'inr', 'provider');
        $snapshots->put('fake', 's', '2026-12-11', 'bal', 80, 'inr', 'provider');
        $snapshots->put('fake', 'other', '2026-12-11', 'a', 1000, 'count', 'provider');

        $series = $snapshots->series('fake', 's', ['a', 'bal'], '2026-12-01', '2026-12-31');

        $this->assertSame(['2026-12-10' => ['a' => 11.0], '2026-12-11' => ['a' => 4.0, 'bal' => 80.0]], $series);
        $this->assertSame('2026-12-11', $snapshots->latestDate('fake', 's'));
        $this->assertSame('2026-12-11', $snapshots->latestDate('fake', 's', 'ba'));
        $this->assertNull($snapshots->latestDate('fake', 's', 'zz'));
        $this->assertSame(3, AccountAnalyticsSnapshot::query()->where('scope', 's')->count());
    }
}
