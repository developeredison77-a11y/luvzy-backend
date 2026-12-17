<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\AccountsAnalytics;

use App\Jobs\SyncAccountsAnalyticsProvider;
use App\Models\AccountAnalyticsAlert;
use App\Models\AccountAnalyticsSyncLog;
use App\Models\AdminAuditLog;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsCache;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsSettingsService;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsSyncService;
use App\Services\Admin\AccountsAnalytics\Agora\AgoraAnalyticsClient;
use App\Services\Admin\AccountsAnalytics\ApiTxt\ApiTxtAnalyticsClient;
use App\Services\Admin\AccountsAnalytics\Razorpay\RazorpayAnalyticsClient;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSyncException;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\Support\FakeAnalyticsProvider;

final class SyncFrameworkTest extends AccountsAnalyticsTestCase
{
    private function runJob(int $logId): SyncAccountsAnalyticsProvider
    {
        $job = new SyncAccountsAnalyticsProvider('fake', $logId);
        app()->call([$job, 'handle']);

        return $job;
    }

    private function queuedLog(string $status = 'queued'): AccountAnalyticsSyncLog
    {
        return AccountAnalyticsSyncLog::query()->create(['provider' => 'fake', 'trigger' => 'manual', 'status' => $status, 'queued_at' => now(), 'started_at' => $status === 'running' ? now() : null]);
    }

    public function test_a_double_sync_now_dispatches_once(): void
    {
        Bus::fake();
        $this->loginWithPermissions(['accounts_analytics.view', 'accounts_analytics.sync']);

        $first = $this->postJson('/admin/accounts-analytics/providers/fake/sync')->assertStatus(202)->assertJsonPath('alreadyRunning', false)->assertJsonPath('sync.status', 'queued');
        $second = $this->postJson('/admin/accounts-analytics/providers/fake/sync')->assertOk()->assertJsonPath('alreadyRunning', true);

        Bus::assertDispatchedTimes(SyncAccountsAnalyticsProvider::class, 1);
        $this->assertSame($first->json('sync.id'), $second->json('sync.id'));
        $this->assertSame(2, AdminAuditLog::query()->where('action', 'accounts_analytics.sync_requested')->count());
    }

    public function test_sync_is_refused_for_disabled_or_unconfigured_providers_and_unknown_keys(): void
    {
        Bus::fake();
        $this->loginWithPermissions(['accounts_analytics.view', 'accounts_analytics.sync', 'accounts_analytics.manage']);

        FakeAnalyticsProvider::$issues = ['Credentials missing'];
        $this->postJson('/admin/accounts-analytics/providers/fake/sync')->assertStatus(422)->assertJsonPath('code', 'not_configured');
        FakeAnalyticsProvider::$issues = [];
        $this->put('/admin/accounts-analytics/providers/fake/settings', ['enabled' => false, 'reason' => 'pause'])->assertRedirect();
        $this->postJson('/admin/accounts-analytics/providers/fake/sync')->assertStatus(422)->assertJsonPath('code', 'disabled');
        $this->postJson('/admin/accounts-analytics/providers/nope/sync')->assertNotFound();

        Bus::assertNothingDispatched();
        $this->assertSame(0, AccountAnalyticsSyncLog::query()->count());
    }

    public function test_a_stale_active_run_is_failed_and_replaced(): void
    {
        Bus::fake();
        $stale = $this->queuedLog('running');
        $stale->forceFill(['started_at' => now()->subMinutes(30)])->save();

        $result = app(AccountsAnalyticsSyncService::class)->request('fake', 'scheduled', null);

        $this->assertFalse($result['alreadyRunning']);
        $this->assertNotSame($stale->id, $result['log']->id);
        $stale->refresh();
        $this->assertSame(['failed', 'stale'], [$stale->status, $stale->error_code]);
        Bus::assertDispatchedTimes(SyncAccountsAnalyticsProvider::class, 1);
    }

    public function test_the_job_records_a_success_and_bumps_the_cache_version(): void
    {
        $log = $this->queuedLog();
        $seen = [];
        $cache = app(AccountsAnalyticsCache::class);
        $compute = function () use (&$seen, $cache): int {
            return $cache->remember(['fake'], 'k', 60, function () use (&$seen): int {
                $seen[] = 1;

                return count($seen);
            });
        };
        $this->assertSame([1, 1], [$compute(), $compute()]);

        $this->runJob($log->id);

        $log->refresh();
        $this->assertSame(['succeeded', 5, 1, 3, '2026-12-01', '2026-12-17'], [$log->status, $log->records_fetched, $log->api_calls, $log->snapshots_written, substr((string) $log->getRawOriginal('window_from'), 0, 10), substr((string) $log->getRawOriginal('window_to'), 0, 10)]);
        $this->assertNotNull($log->finished_at);
        $settings = app(AccountsAnalyticsSettingsService::class)->for('fake');
        $this->assertNotNull($settings->lastSuccessAt);
        $this->assertSame(['test', true], [$settings->state['mode'], $settings->state['seen']]);
        $this->assertTrue(FakeAnalyticsProvider::$alertsEvaluated);
        $this->assertSame(2, $compute());
    }

    public function test_not_configured_is_skipped_without_counting_as_a_failure(): void
    {
        FakeAnalyticsProvider::$issues = ['x'];
        $log = $this->queuedLog();

        $this->runJob($log->id);

        $this->assertSame(['skipped', 'not_configured'], [$log->refresh()->status, $log->error_code]);
        $this->assertSame(0, app(AccountsAnalyticsSettingsService::class)->for('fake')->consecutiveFailures);
    }

    public function test_a_definitive_failure_is_recorded_and_raises_the_sync_failed_alert_after_two(): void
    {
        FakeAnalyticsProvider::$onSync = static fn () => throw new ProviderSyncException('auth_failed', 'Provider rejected the credentials.');

        $first = $this->queuedLog();
        $this->runJob($first->id);
        $this->assertSame(['failed', 'auth_failed'], [$first->refresh()->status, $first->error_code]);
        $this->assertSame(0, AccountAnalyticsAlert::query()->count());

        $second = $this->queuedLog();
        $this->runJob($second->id);
        $alert = AccountAnalyticsAlert::query()->where('dedupe_key', 'fake:sync_failed')->firstOrFail();
        $this->assertSame(['warning', 'open'], [$alert->severity, $alert->status]);
        $settings = app(AccountsAnalyticsSettingsService::class)->for('fake');
        $this->assertSame([2, 'auth_failed'], [$settings->consecutiveFailures, $settings->lastErrorCode]);

        foreach ([3, 4, 5] as $unused) {
            $this->runJob($this->queuedLog()->id);
        }
        $this->assertSame('critical', $alert->refresh()->severity);

        // A later success resets the counter and resolves the alert.
        FakeAnalyticsProvider::$onSync = null;
        $this->runJob($this->queuedLog()->id);
        $this->assertSame('resolved', $alert->refresh()->status);
        $this->assertSame(0, app(AccountsAnalyticsSettingsService::class)->for('fake')->consecutiveFailures);
    }

    public function test_an_unexpected_exception_stores_a_fixed_message_not_the_exception_text(): void
    {
        FakeAnalyticsProvider::$onSync = static fn () => throw new RuntimeException('secret-key-123 leaked');
        $log = $this->queuedLog();

        $this->runJob($log->id);

        $log->refresh();
        $this->assertSame('unexpected_error', $log->error_code);
        $this->assertStringNotContainsString('secret-key', (string) $log->error_message);
        $this->assertStringNotContainsString('secret-key', (string) app(AccountsAnalyticsSettingsService::class)->for('fake')->lastErrorMessage);
    }

    public function test_a_transient_error_is_released_and_gives_up_on_the_last_attempt(): void
    {
        FakeAnalyticsProvider::$onSync = static fn () => throw new ProviderSyncException('rate_limited', 'Slow down.', true, 6);
        $log = $this->queuedLog();

        $job = new SyncAccountsAnalyticsProvider('fake', $log->id);
        $queueJob = \Mockery::mock(Job::class)->shouldIgnoreMissing();
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldReceive('release')->once()->with(6);
        $job->setJob($queueJob);
        app()->call([$job, 'handle']);

        $this->assertSame(['queued', 'rate_limited'], [$log->refresh()->status, $log->error_code]);
        $this->assertSame(0, app(AccountsAnalyticsSettingsService::class)->for('fake')->consecutiveFailures);

        $last = new SyncAccountsAnalyticsProvider('fake', $log->id);
        $lastJob = \Mockery::mock(Job::class)->shouldIgnoreMissing();
        $lastJob->shouldReceive('attempts')->andReturn(3);
        $lastJob->shouldReceive('release')->never();
        $last->setJob($lastJob);
        app()->call([$last, 'handle']);

        $this->assertSame('failed', $log->refresh()->status);
        $this->assertSame(1, app(AccountsAnalyticsSettingsService::class)->for('fake')->consecutiveFailures);
    }

    public function test_failed_hook_closes_a_run_that_timed_out(): void
    {
        $log = $this->queuedLog('running');

        (new SyncAccountsAnalyticsProvider('fake', $log->id))->failed(new RuntimeException('has timed out'));

        $this->assertSame(['failed', 'timeout'], [$log->refresh()->status, $log->error_code]);
        $this->assertSame(1, app(AccountsAnalyticsSettingsService::class)->for('fake')->consecutiveFailures);
    }

    public function test_a_closed_log_is_not_run_again(): void
    {
        $log = $this->queuedLog();
        $log->forceFill(['status' => 'failed'])->save();

        $this->runJob($log->id);

        $this->assertSame(0, FakeAnalyticsProvider::$syncCalls);
    }

    public function test_job_limits_fit_inside_the_queue_retry_window(): void
    {
        $job = new SyncAccountsAnalyticsProvider('fake', 1);

        $this->assertLessThan(90, $job->timeout);
        $this->assertSame('fake', $job->uniqueId());
        $this->assertSame([30, 120], $job->backoff());
        // A worker kill must reach failed(), and the overlap lock must expire before the queue retries at retry_after (90 s).
        $this->assertTrue($job->failOnTimeout);
        $lock = $job->middleware()[0];
        $this->assertLessThanOrEqual(85, (fn () => $this->expiresAfter)->call($lock));
        $this->assertLessThanOrEqual(10, (int) config('accounts_analytics.http_timeout'));
        $this->assertLessThan($job->timeout - 15, (int) config('accounts_analytics.sync_time_budget_seconds') + (int) config('accounts_analytics.http_timeout'));
        $this->assertLessThanOrEqual(45, (int) config('accounts_analytics.sync_time_budget_seconds'));
        $this->assertSame(5, (int) config('accounts_analytics.http_connect_timeout'));
    }

    public function test_every_analytics_http_client_uses_the_shared_short_timeouts(): void
    {
        foreach ([
            AgoraAnalyticsClient::class,
            RazorpayAnalyticsClient::class,
            ApiTxtAnalyticsClient::class,
        ] as $class) {
            $source = (string) file_get_contents((new \ReflectionClass($class))->getFileName());
            $this->assertStringContainsString("config('accounts_analytics.http_timeout'", $source, $class);
            $this->assertStringContainsString("config('accounts_analytics.http_connect_timeout'", $source, $class);
        }
    }

    public function test_status_endpoint_reports_the_active_sync_and_connection(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        $log = $this->queuedLog('running');

        $this->getJson('/admin/accounts-analytics/sync-status?provider=fake')->assertOk()
            ->assertJsonPath('providers.0.activeSync.id', $log->id)
            ->assertJsonPath('providers.0.mode', 'test')
            ->assertJsonPath('logs.0.status', 'running')
            ->assertJsonStructure(['serverTime']);
        $this->getJson('/admin/accounts-analytics/sync-status?provider=nope')->assertStatus(422);
        Cache::flush();
    }

    public function test_the_sync_command_queues_enabled_providers_and_skips_the_rest(): void
    {
        Bus::fake();
        $this->artisan('accounts-analytics:sync')->expectsOutputToContain('fake: sync queued')->assertExitCode(0);
        $this->artisan('accounts-analytics:sync fake')->expectsOutputToContain('already running')->assertExitCode(0);
        FakeAnalyticsProvider::$issues = ['x'];
        AccountAnalyticsSyncLog::query()->delete();
        $this->artisan('accounts-analytics:sync fake')->expectsOutputToContain('skipped (not_configured)')->assertExitCode(0);
        $this->artisan('accounts-analytics:sync nope')->assertExitCode(1);
        $this->artisan('accounts-analytics:sync fake --days=0')->assertExitCode(1);
        Bus::assertDispatchedTimes(SyncAccountsAnalyticsProvider::class, 1);
    }

    public function test_prune_removes_old_sync_logs_only(): void
    {
        $old = $this->queuedLog('succeeded');
        $old->forceFill(['created_at' => now()->subDays(100)])->save();
        $recent = $this->queuedLog('succeeded');

        $this->artisan('accounts-analytics:prune')->assertExitCode(0);

        $this->assertNull(AccountAnalyticsSyncLog::query()->find($old->id));
        $this->assertNotNull(AccountAnalyticsSyncLog::query()->find($recent->id));
        $this->artisan('accounts-analytics:prune --sync-log-days=0')->assertExitCode(1);
    }
}
