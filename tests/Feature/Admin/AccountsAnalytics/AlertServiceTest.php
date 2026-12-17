<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\AccountsAnalytics;

use App\Models\AccountAnalyticsAlert;
use App\Models\AdminAuditLog;
use App\Services\Admin\AccountsAnalytics\AlertService;
use Illuminate\Support\Facades\Log;

final class AlertServiceTest extends AccountsAnalyticsTestCase
{
    private function raise(string $key = 'fake:quota:50', string $severity = 'info', array $context = ['percent' => 51.5]): AccountAnalyticsAlert
    {
        return app(AlertService::class)->raise('fake', 'quota', $key, $severity, 'Quota', 'Message', $context);
    }

    public function test_repeated_raises_keep_one_open_row_and_count_occurrences(): void
    {
        $first = $this->raise();
        $this->travel(5)->minutes();
        $second = $this->raise(severity: 'warning');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, AccountAnalyticsAlert::query()->count());
        $this->assertSame([2, 'warning', 'open'], [$second->occurrences, $second->severity, $second->status]);
        $this->assertTrue($second->last_seen_at->greaterThan($second->first_seen_at));
    }

    public function test_the_log_line_is_written_only_when_an_alert_opens(): void
    {
        Log::spy();

        $this->raise();
        $this->raise();
        Log::shouldHaveReceived('warning')->once();

        app(AlertService::class)->resolve('fake:quota:50');
        $this->raise();
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_a_resolved_alert_reopens_and_loses_its_acknowledgement(): void
    {
        $admin = $this->loginAs('finance-manager');
        $alerts = app(AlertService::class);
        $alert = $this->raise();
        $alerts->acknowledge($alert, $admin);
        $this->assertNotNull($alert->refresh()->acknowledged_at);

        $alerts->resolve('fake:quota:50');
        $this->assertSame('resolved', $alert->refresh()->status);
        $this->assertNotNull($alert->resolved_at);

        $this->raise();
        $alert->refresh();
        $this->assertSame(['open', null, null, null], [$alert->status, $alert->resolved_at, $alert->acknowledged_at, $alert->acknowledged_by_admin_id]);
        $this->assertSame(1, AccountAnalyticsAlert::query()->count());
    }

    public function test_resolve_where_closes_only_keys_outside_the_keep_list(): void
    {
        $alerts = app(AlertService::class);
        $this->raise('fake:quota:50:2026-11');
        $this->raise('fake:quota:50:2026-12');
        $alerts->raise('fake', 'other', 'fake:other', 'info', 'T', 'M');

        $alerts->resolveWhere('fake', 'quota', ['fake:quota:50:2026-12']);

        $open = AccountAnalyticsAlert::query()->where('status', 'open')->pluck('dedupe_key')->sort()->values()->all();
        $this->assertSame(['fake:other', 'fake:quota:50:2026-12'], $open);

        $alerts->resolveWhere('fake', 'quota', static fn (string $key): bool => false);
        $this->assertSame(['fake:other'], AccountAnalyticsAlert::query()->where('status', 'open')->pluck('dedupe_key')->all());
    }

    public function test_context_keeps_numbers_only_and_text_is_truncated(): void
    {
        $alert = app(AlertService::class)->raise('fake', 'r', 'fake:r', 'bogus', str_repeat('t', 300), str_repeat('m', 900), ['n' => 5, 'f' => 1.5, 'secret' => 'abc', 'nested' => ['x' => 1]]);

        // MySQL JSON columns reorder object keys, so compare without key order.
        $this->assertEquals(['n' => 5, 'f' => 1.5], $alert->refresh()->context);
        $this->assertSame([160, 500, 'warning'], [mb_strlen($alert->title), mb_strlen($alert->message), $alert->severity]);
    }

    public function test_open_lists_the_most_severe_first_and_respects_the_limit(): void
    {
        $this->raise('fake:a', 'info');
        $this->raise('fake:b', 'critical');
        $this->raise('fake:c', 'warning');
        app(AlertService::class)->resolve('fake:c');

        $open = app(AlertService::class)->open(10);

        $this->assertSame(['critical', 'info'], array_column($open, 'severity'));
        $this->assertCount(1, app(AlertService::class)->open(1));
        $this->assertSame(['id', 'provider', 'rule', 'severity', 'status', 'title', 'message', 'firstSeenAt', 'lastSeenAt', 'occurrences', 'acknowledgedAt'], array_keys($open[0]));
    }

    public function test_acknowledging_over_http_is_audited(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view', 'accounts_analytics.sync']);
        $alert = $this->raise();

        $this->patch('/admin/accounts-analytics/alerts/'.$alert->id.'/acknowledge')->assertRedirect();

        $this->assertNotNull($alert->refresh()->acknowledged_at);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'accounts_analytics.alert_acknowledged')->count());
    }
}
