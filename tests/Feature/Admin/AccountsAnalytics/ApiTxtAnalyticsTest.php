<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\AccountsAnalytics;

use App\Models\AccountAnalyticsAlert;
use App\Models\AccountAnalyticsSetting;
use App\Models\AccountAnalyticsSnapshot;
use App\Models\SmsSendLog;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsOverviewService;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsSettingsService;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsSyncService;
use App\Services\Admin\AccountsAnalytics\AlertService;
use App\Services\Admin\AccountsAnalytics\ApiTxt\ApiTxtAnalyticsClient;
use App\Services\Admin\AccountsAnalytics\ApiTxt\ApiTxtAnalyticsProvider;
use App\Services\Admin\AccountsAnalytics\Support\Period;
use App\Services\Admin\AccountsAnalytics\Support\ProviderNotConfigured;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSettings;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSyncException;
use App\Services\Admin\AccountsAnalytics\Support\SyncContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

final class ApiTxtAnalyticsTest extends AccountsAnalyticsTestCase
{
    private const KEY = 'fake-apitxt-key-k3y';

    private const BALANCE_URL = 'https://apitxt.com/api/balance';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'accounts_analytics.providers' => ['apitxt' => ApiTxtAnalyticsProvider::class],
            'services.apitxt.auth_key' => self::KEY,
            'services.apitxt.base_url' => 'https://apitxt.com',
            'services.apitxt.balance_endpoint' => '/api/balance',
            'services.apitxt.webhook_token' => null,
        ]);
        // 06:00 UTC is 11:30 IST on 2026-12-17.
        CarbonImmutable::setTestNow('2026-12-17 06:00:00');
        $this->travelTo(now());
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ---- Balance client ----

    public function test_the_balance_is_fetched_with_the_key_in_the_form_body_only(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::BALANCE_URL => Http::response(['status' => 'success', 'message' => 'OK', 'data' => ['balance' => 1284.5, 'currency' => 'INR']])]);

        $this->assertSame(['balance' => 1284.5, 'currency' => 'INR'], app(ApiTxtAnalyticsClient::class)->balance());

        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::BALANCE_URL
            && $request->isForm()
            && $request->data() === ['authkey' => self::KEY]
            && $request->header('authkey') === []
            && ! str_contains($request->url(), self::KEY));
    }

    public function test_an_http_200_error_body_is_an_error(): void
    {
        Http::fake([self::BALANCE_URL => Http::response(['status' => 'error', 'message' => 'Something with 9876543210 and '.self::KEY])]);

        $exception = $this->balanceFailure();

        $this->assertSame('provider_error', $exception->errorCode());
        $this->assertFalse($exception->transient());
        $this->assertStringNotContainsString(self::KEY, $exception->getMessage());
        $this->assertStringNotContainsString('9876543210', $exception->getMessage());
    }

    public function test_an_auth_failure_with_http_200_maps_to_auth_failed(): void
    {
        Http::fake([self::BALANCE_URL => Http::response(['status' => 'AUTH_FAILED', 'message' => 'Invalid key'])]);

        $this->assertSame('auth_failed', $this->balanceFailure()->errorCode());
    }

    public function test_http_401_and_403_map_to_distinct_definitive_codes(): void
    {
        Http::fake([self::BALANCE_URL => Http::sequence()->push(['status' => 'error'], 401)->push(['status' => 'error'], 403)]);

        $first = $this->balanceFailure();
        $second = $this->balanceFailure();

        $this->assertSame('auth_failed', $first->errorCode());
        $this->assertSame('forbidden_or_ip_not_whitelisted', $second->errorCode());
        $this->assertFalse($first->transient() || $second->transient());
    }

    public function test_a_server_error_is_transient_and_a_timeout_gives_a_safe_message(): void
    {
        Http::fake([self::BALANCE_URL => Http::response('boom '.self::KEY, 500)]);
        $server = $this->balanceFailure();
        $this->assertSame('provider_error', $server->errorCode());
        $this->assertTrue($server->transient());
        $this->assertStringNotContainsString(self::KEY, $server->getMessage());

        Http::fake(static fn () => throw new ConnectionException('cURL error 28: timed out for https://apitxt.com/api/balance?authkey='.self::KEY));
        $timeout = $this->balanceFailure();
        $this->assertSame('unreachable', $timeout->errorCode());
        $this->assertTrue($timeout->transient());
        $this->assertSame('APITxT could not be reached.', $timeout->getMessage());
    }

    public function test_a_redirect_is_not_followed_and_is_an_unexpected_response(): void
    {
        Http::fake([self::BALANCE_URL => Http::response('', 307, ['Location' => 'https://elsewhere.test/balance'])]);

        $this->assertSame('unexpected_response', $this->balanceFailure()->errorCode());
        Http::assertSentCount(1);
    }

    public function test_a_body_without_a_balance_is_unexpected(): void
    {
        Http::fake([self::BALANCE_URL => Http::response(['status' => 'success', 'data' => ['currency' => 'INR']])]);

        $this->assertSame('unexpected_response', $this->balanceFailure()->errorCode());
    }

    public function test_configuration_issues_never_contain_the_key(): void
    {
        $this->assertSame([], app(ApiTxtAnalyticsClient::class)->configurationIssues());

        config(['services.apitxt.auth_key' => '', 'services.apitxt.base_url' => 'http://apitxt.com']);
        $issues = app(ApiTxtAnalyticsClient::class)->configurationIssues();
        $this->assertCount(2, $issues);
    }

    // ---- Sync ----

    public function test_a_sync_stores_the_balance_snapshot_and_state(): void
    {
        Http::fake([self::BALANCE_URL => Http::response(['status' => 'success', 'data' => ['balance' => 150.25, 'currency' => 'INR']])]);

        $result = app(ApiTxtAnalyticsProvider::class)->sync(SyncContext::start('apitxt', app(AccountsAnalyticsSettingsService::class)->for('apitxt'), 1, 'manual'));

        $this->assertSame('succeeded', $result->status);
        $this->assertSame(1, $result->apiCalls);
        $this->assertSame(150.25, $result->statePatch['balance']['value']);
        $snapshot = AccountAnalyticsSnapshot::query()->where('provider', 'apitxt')->sole();
        $this->assertSame('2026-12-17', substr((string) $snapshot->date, 0, 10));
        $this->assertSame('balance', $snapshot->metric);
        $this->assertSame('provider', $snapshot->source);
        $this->assertSame('inr', $snapshot->unit);
        $this->assertEqualsWithDelta(150.25, (float) $snapshot->value, 0.0001);
    }

    public function test_a_sync_without_a_key_sends_nothing(): void
    {
        config(['services.apitxt.auth_key' => '']);
        Http::preventStrayRequests();
        Http::fake();

        try {
            app(ApiTxtAnalyticsProvider::class)->sync(SyncContext::start('apitxt', app(AccountsAnalyticsSettingsService::class)->for('apitxt'), 1, 'manual'));
            $this->fail('Expected ProviderNotConfigured.');
        } catch (ProviderNotConfigured) {
            Http::assertNothingSent();
        }
    }

    public function test_the_job_pipeline_records_state_and_raises_the_low_balance_alert(): void
    {
        Http::fake([self::BALANCE_URL => Http::response(['status' => 'success', 'data' => ['balance' => 120, 'currency' => 'INR']])]);

        $sync = app(AccountsAnalyticsSyncService::class)->request('apitxt', 'manual', null);

        $this->assertSame('succeeded', $sync['log']->fresh()->status);
        $this->assertSame(120.0, (float) app(AccountsAnalyticsSettingsService::class)->for('apitxt')->state['balance']['value']);
        $alert = AccountAnalyticsAlert::query()->where('dedupe_key', 'apitxt:low_balance')->sole();
        $this->assertSame('open', $alert->status);
        $this->assertSame('warning', $alert->severity);
    }

    // ---- Alerts ----

    public function test_low_balance_alert_fires_escalates_and_resolves(): void
    {
        $settings = fn (float $balance) => $this->settingsWithBalance($balance);

        $this->evaluate($settings(199.0));
        $alert = AccountAnalyticsAlert::query()->where('dedupe_key', 'apitxt:low_balance')->sole();
        $this->assertSame(['open', 'warning'], [$alert->status, $alert->severity]);

        $this->evaluate($settings(0.0));
        $this->assertSame('critical', $alert->fresh()->severity);
        $this->assertSame(1, AccountAnalyticsAlert::query()->where('dedupe_key', 'apitxt:low_balance')->count());

        $this->evaluate($settings(200.0));
        $this->assertSame('resolved', $alert->fresh()->status);
    }

    public function test_no_balance_means_no_low_balance_alert(): void
    {
        $this->evaluate(app(AccountsAnalyticsSettingsService::class)->for('apitxt'));

        $this->assertSame(0, AccountAnalyticsAlert::query()->where('rule', 'low_balance')->count());
    }

    public function test_high_usage_alert_fires_above_the_daily_threshold_and_resolves_on_later_days(): void
    {
        $this->saveConfig(['daily_sms_threshold' => 5, 'unusual_min_count' => 1000]);
        $this->logs('2026-12-17 03:00:00', 5);
        $this->evaluate();
        $this->assertSame(0, AccountAnalyticsAlert::query()->where('rule', 'high_usage')->count());

        $this->logs('2026-12-17 04:00:00', 1);
        $this->evaluate();
        $this->evaluate();
        $alert = AccountAnalyticsAlert::query()->where('dedupe_key', 'apitxt:high_usage:2026-12-17')->sole();
        $this->assertSame('open', $alert->status);
        $this->assertSame(2, $alert->occurrences);

        $this->travelTo(CarbonImmutable::parse('2026-12-18 06:00:00'));
        $this->evaluate();
        $this->assertSame('resolved', $alert->fresh()->status);
    }

    public function test_unusual_usage_alert_needs_history_and_a_minimum_count(): void
    {
        $this->saveConfig(['daily_sms_threshold' => 100000, 'unusual_min_count' => 50, 'unusual_multiplier' => 3]);
        $this->logs('2026-12-17 03:00:00', 60);

        // Only two days of history: skipped.
        $this->logs('2026-12-16 03:00:00', 10);
        $this->logs('2026-12-15 03:00:00', 10);
        $this->evaluate();
        $this->assertSame(0, AccountAnalyticsAlert::query()->where('rule', 'unusual_usage')->count());

        // A third day makes the mean 10: 60 is above 3 x 10 and above the minimum.
        $this->logs('2026-12-14 03:00:00', 10);
        $this->evaluate();
        $alert = AccountAnalyticsAlert::query()->where('dedupe_key', 'apitxt:unusual_usage:2026-12-17')->sole();
        $this->assertSame('open', $alert->status);
        $this->assertSame(60.0, (float) $alert->context['sent_today']);
    }

    public function test_unusual_usage_alert_stays_quiet_below_the_minimum_count(): void
    {
        $this->saveConfig(['daily_sms_threshold' => 100000, 'unusual_min_count' => 50]);
        $this->logs('2026-12-17 03:00:00', 40);
        foreach (['2026-12-16', '2026-12-15', '2026-12-14'] as $day) {
            $this->logs("{$day} 03:00:00", 2);
        }

        $this->evaluate();

        $this->assertSame(0, AccountAnalyticsAlert::query()->where('rule', 'unusual_usage')->count());
    }

    // ---- Tab, overview, masking ----

    public function test_the_tab_matches_the_contract_and_masks_phones(): void
    {
        $this->logs('2026-12-17 03:00:00', 3, ['phone_last4' => '1234', 'cost' => 0.25, 'delivery_status' => 'delivered', 'purpose' => 'website_login']);
        $this->logs('2026-12-17 03:30:00', 1, ['phone_last4' => '5678', 'cost' => 0.25, 'delivery_status' => 'failed', 'purpose' => 'app_login']);
        $this->logs('2026-12-17 04:00:00', 1, ['phone_last4' => '9999', 'status' => 'failed', 'delivery_status' => null, 'cost' => null]);
        $this->logs('2026-12-17 04:30:00', 1, ['phone_last4' => '4321', 'cost' => null, 'delivery_status' => 'pending']);
        $this->settingsWithBalance(500.0);

        $admin = $this->loginWithPermissions(['accounts_analytics.view']);
        $response = $this->get('/admin/accounts-analytics?tab=apitxt&preset=today&per_page=10&sms_page=1')->assertOk();
        $props = $response->inertiaProps();
        $apitxt = $props['apitxt'];

        $this->assertSame(['settings', 'balance', 'metrics', 'daily', 'balanceHistory', 'byPurpose', 'logs', 'logFilters', 'webhook'], array_keys($apitxt));
        $this->assertSame(500.0, (float) $apitxt['balance']['value']);
        $this->assertSame('INR', $apitxt['balance']['currency']);
        $this->assertSame(['configured' => false, 'lastReceivedAt' => null, 'silent' => false, 'silentMessage' => null], $apitxt['webhook']);
        $this->assertCount(1, $apitxt['daily']);
        $this->assertEquals(['date' => '2026-12-17', 'sent' => 5, 'sendFailed' => 1, 'delivered' => 3, 'deliveryFailed' => 1, 'pending' => 1, 'unknown' => 0, 'cost' => 1.0], $apitxt['daily'][0]);
        $metrics = array_column($apitxt['metrics'], null, 'key');
        $this->assertSame(5, $metrics['sms_sent']['value']);
        $this->assertEquals(75.0, $metrics['sms_delivery_rate']['value']);
        $this->assertEquals(1.0, $metrics['sms_cost']['value']);
        $this->assertEqualsWithDelta(0.75, $metrics['sms_net_cost']['value'], 0.0001);
        $this->assertSame('billed', $metrics['sms_cost']['source']);
        $this->assertSame('estimate', $metrics['sms_net_cost']['source']);
        $this->assertSame(10, $apitxt['logs']['per_page']);
        $this->assertSame(6, $apitxt['logs']['total']);

        $json = json_encode($apitxt, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['••••••1234', '••••••5678'] as $masked) {
            $this->assertStringContainsString($masked, $json);
        }
        $this->assertStringNotContainsString('phone_hash', $json);
        $this->assertStringNotContainsString(str_repeat('a', 64), $json);
        $this->assertStringNotContainsString('9876543210', $json);
        $this->assertNotNull($admin);
    }

    public function test_log_filters_and_paging_drive_the_logs(): void
    {
        $this->logs('2026-12-17 03:00:00', 12, ['phone_last4' => '1111']);
        $this->logs('2026-12-17 04:00:00', 2, ['phone_last4' => '2222', 'status' => 'failed', 'delivery_status' => null, 'request_id' => null]);
        $this->loginWithPermissions(['accounts_analytics.view']);

        $page2 = $this->get('/admin/accounts-analytics?tab=apitxt&preset=today&per_page=10&sms_page=2')->assertOk()->inertiaProps()['apitxt']['logs'];
        $this->assertSame([2, 10, 14, 2, 11, 14], [$page2['current_page'], $page2['per_page'], $page2['total'], $page2['last_page'], $page2['from'], $page2['to']]);

        $failed = $this->get('/admin/accounts-analytics?tab=apitxt&preset=today&sms_status=failed&sms_last4=2222')->assertOk()->inertiaProps()['apitxt'];
        $this->assertSame(2, $failed['logs']['total']);
        $this->assertSame(['sms_status' => 'failed', 'sms_last4' => '2222'], $failed['logFilters']);
        $this->assertSame('failed', $failed['logs']['data'][0]['status']);
        $this->assertSame('••••••2222', $failed['logs']['data'][0]['phone']);
    }

    public function test_the_tab_shows_a_note_and_nulls_when_nothing_is_known(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);

        $this->get('/admin/accounts-analytics?tab=apitxt')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('apitxt.balance', ['value' => null, 'currency' => null, 'fetchedAt' => null])
            ->where('apitxt.logs.total', 0)
            ->where('apitxt.webhook.configured', false)
            ->where('apitxt.metrics.6.value', null)
            ->where('apitxt.metrics.7.value', null)
            ->where('apitxt.metrics.2.value', null)
            ->where('apitxt.metrics.3.value', null)
            ->where('apitxt.metrics.4.value', null)
            ->where('apitxt.metrics.5.key', 'sms_unknown')
            ->where('apitxt.metrics.5.value', null)
            ->where('apitxt.metrics.5.unavailableReason', fn (string $reason): bool => str_contains($reason, 'webhook'))
            ->where('apitxt.metrics.2.unavailableReason', fn (string $reason): bool => str_contains($reason, 'webhook')));
    }

    public function test_delivery_counts_show_stored_reports_and_zeros_once_the_webhook_is_configured(): void
    {
        $this->logs('2026-12-17 03:00:00', 2, ['delivery_status' => 'delivered']);
        $this->loginWithPermissions(['accounts_analytics.view']);

        // Webhook off, but reports are stored: counts shown, with a note.
        $metrics = array_column($this->get('/admin/accounts-analytics?tab=apitxt&preset=today')->assertOk()->inertiaProps()['apitxt']['metrics'], null, 'key');
        $this->assertSame(2, $metrics['sms_delivered']['value']);
        $this->assertNull($metrics['sms_delivered']['unavailableReason']);
        $this->assertStringContainsString('webhook', (string) $metrics['sms_delivered']['note']);
        $this->assertSame(0, $metrics['sms_unknown']['value']);
        $this->assertNull($metrics['sms_unknown']['unavailableReason']);

        // Webhook on and no SMS: real zeros.
        config(['services.apitxt.webhook_token' => str_repeat('t', 32)]);
        $metrics = array_column($this->get('/admin/accounts-analytics?tab=apitxt&preset=yesterday')->assertOk()->inertiaProps()['apitxt']['metrics'], null, 'key');
        $this->assertSame(0, $metrics['sms_delivered']['value']);
        $this->assertSame(0, $metrics['sms_pending']['value']);
        $this->assertSame(0, $metrics['sms_unknown']['value']);
        $this->assertNull($metrics['sms_unknown']['unavailableReason']);
        $this->assertNull($metrics['sms_delivered']['unavailableReason']);
    }

    public function test_silence_warning_cases(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        $silent = fn (): bool => $this->get('/admin/accounts-analytics?tab=apitxt')->assertOk()->inertiaProps()['apitxt']['webhook']['silent'];
        $sms = fn (array $o = []) => tap(SmsSendLog::query()->create(array_diff_key($o, ['created_at' => true]) + ['provider' => 'apitxt', 'request_id' => 'SMS-'.uniqid(), 'phone_hash' => str_repeat('a', 64), 'status' => 'sent', 'delivery_status' => 'pending']), fn (SmsSendLog $row) => $row->forceFill(['created_at' => $o['created_at'] ?? now()->subHours(2)])->save());

        // Not configured: never silent, even with recent sends.
        config(['services.apitxt.webhook_token' => null]);
        $sms();
        $this->assertFalse($silent());

        config(['services.apitxt.webhook_token' => str_repeat('t', 32)]);
        $this->assertTrue($silent()); // recent send, no report ever

        $setting = AccountAnalyticsSetting::query()->updateOrCreate(['provider' => 'apitxt'], ['enabled' => true, 'state' => ['webhook_last_received_at' => now()->subHours(2)->toIso8601String()]]);
        $this->assertFalse($silent()); // report within 24 h

        $setting->update(['state' => ['webhook_last_received_at' => now()->subHours(30)->toIso8601String()]]);
        $this->assertTrue($silent()); // stale report, recent send

        SmsSendLog::query()->delete();
        $this->assertFalse($silent()); // no sends in 24 h

        $sms(['request_id' => null]);
        $this->assertFalse($silent()); // a send without request id cannot get a report

        SmsSendLog::query()->delete();
        $sms(['created_at' => now()->subMinutes(20)]);
        $this->assertFalse($silent()); // a send from the last hour may still get its report
    }

    public function test_the_webhook_state_shows_when_configured(): void
    {
        config(['services.apitxt.webhook_token' => str_repeat('t', 32)]);
        AccountAnalyticsSetting::query()->create(['provider' => 'apitxt', 'enabled' => true, 'state' => ['webhook_last_received_at' => '2026-12-17T05:00:00+00:00']]);
        $this->loginWithPermissions(['accounts_analytics.view']);

        $this->get('/admin/accounts-analytics?tab=apitxt')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('apitxt.webhook', ['configured' => true, 'lastReceivedAt' => '2026-12-17T05:00:00+00:00', 'silent' => false, 'silentMessage' => null]));
    }

    public function test_overview_metrics_and_series(): void
    {
        $this->logs('2026-12-16 20:00:00', 2, ['cost' => 0.5]);
        // 19:00 UTC on the 16th is 00:30 IST on the 17th.
        $this->logs('2026-12-16 19:00:00', 3, ['cost' => 0.5]);
        $period = Period::fromInput('last_7_days');
        $provider = app(ApiTxtAnalyticsProvider::class);

        $series = $provider->overviewSeries($period);
        $this->assertSame(['2026-12-17' => 5], $series['smsSent']);

        $metrics = array_column($provider->overview($period, $this->settingsWithBalance(90.0)), null, 'key');
        $this->assertSame(5, $metrics['sms_sent']['value']);
        $this->assertSame(2.5, $metrics['sms_cost']['value']);
        $this->assertSame('balance', $metrics['apitxt_balance']['kind']);
        $this->assertSame(90.0, $metrics['apitxt_balance']['value']);
    }

    public function test_overview_sms_days_without_rows_are_real_zeros_and_other_series_are_null(): void
    {
        $this->logs('2026-12-16 06:00:00', 4);
        $period = Period::fromInput('last_7_days');

        $rows = collect(app(AccountsAnalyticsOverviewService::class)->build($period)['dailyUsage'])->keyBy('date');

        $this->assertSame(4, $rows['2026-12-16']['smsSent']);
        $this->assertSame(0, $rows['2026-12-15']['smsSent']);
        $this->assertSame(0, $rows['2026-12-17']['smsSent']);
        // Agora is not registered in this test, so its minutes are unknown (null), not 0.
        $this->assertNull($rows['2026-12-15']['agoraStandardMinutes']);
    }

    public function test_twilio_rows_never_count_in_the_apitxt_tab_overview_or_alerts(): void
    {
        $this->logs('2026-12-17 05:00:00', 2);
        $this->logs('2026-12-17 05:00:00', 7, ['provider' => 'twilio']);
        $period = Period::fromInput('today');
        $provider = app(ApiTxtAnalyticsProvider::class);

        $this->assertSame(['2026-12-17' => 2], $provider->overviewSeries($period)['smsSent']);
        $metrics = array_column($provider->overview($period, $this->settingsWithBalance(90.0)), null, 'key');
        $this->assertSame(2, $metrics['sms_sent']['value']);

        $this->saveConfig(['daily_sms_threshold' => 5]);
        $this->evaluate();
        $this->assertSame(0, AccountAnalyticsAlert::query()->where('rule', 'high_usage')->count());
    }

    public function test_an_unsupported_balance_currency_is_unavailable_with_a_reason_and_writes_no_snapshot(): void
    {
        Http::fake([self::BALANCE_URL => Http::response(['status' => 'success', 'data' => ['balance' => 12, 'currency' => 'EUR']])]);
        $service = app(AccountsAnalyticsSettingsService::class);

        $result = app(ApiTxtAnalyticsProvider::class)->sync(SyncContext::start('apitxt', $service->for('apitxt'), 1, 'manual'));

        $this->assertSame(0, $result->snapshotsWritten);
        $this->assertSame(0, AccountAnalyticsSnapshot::query()->where('provider', 'apitxt')->count());
        $service->mergeState('apitxt', $result->statePatch);
        $this->logs('2026-12-17 05:00:00', 1, ['cost' => 0.5]);
        $metrics = array_column(app(ApiTxtAnalyticsProvider::class)->overview(Period::fromInput('today'), $service->for('apitxt')), null, 'key');
        foreach (['apitxt_balance', 'sms_cost', 'sms_net_cost'] as $key) {
            $this->assertNull($metrics[$key]['value']);
            $this->assertSame('Balance currency EUR is not supported.', $metrics[$key]['unavailableReason']);
            $this->assertContains($metrics[$key]['unit'], ['inr', 'usd']);
        }
        // No low-balance alert for a balance the threshold cannot be compared to.
        $this->evaluate();
        $this->assertSame(0, AccountAnalyticsAlert::query()->where('rule', 'low_balance')->count());
    }

    public function test_a_balance_without_a_currency_is_shown_as_inr_with_an_assumption_note(): void
    {
        Http::fake([self::BALANCE_URL => Http::response(['status' => 'success', 'data' => ['balance' => 50]])]);
        $service = app(AccountsAnalyticsSettingsService::class);

        $result = app(ApiTxtAnalyticsProvider::class)->sync(SyncContext::start('apitxt', $service->for('apitxt'), 1, 'manual'));

        $this->assertNull($result->statePatch['balance']['currency']);
        $this->assertSame('inr', AccountAnalyticsSnapshot::query()->where('provider', 'apitxt')->sole()->unit);
        $service->mergeState('apitxt', $result->statePatch);
        $metrics = array_column(app(ApiTxtAnalyticsProvider::class)->overview(Period::fromInput('today'), $service->for('apitxt')), null, 'key');
        $this->assertSame(50.0, $metrics['apitxt_balance']['value']);
        $this->assertSame('inr', $metrics['apitxt_balance']['unit']);
        $this->assertSame('Currency not reported by APITxT; assumed INR.', $metrics['apitxt_balance']['note']);
        $this->assertNull($metrics['apitxt_balance']['unavailableReason']);
    }

    public function test_exports_carry_masked_phones_only(): void
    {
        $this->logs('2026-12-17 03:00:00', 2, ['phone_last4' => '1234', 'cost' => 0.25]);
        $admin = $this->loginWithPermissions(['accounts_analytics.view']);
        $provider = app(ApiTxtAnalyticsProvider::class);

        $this->assertSame(['apitxt_daily', 'apitxt_sms_logs'], array_keys($provider->exportDatasets()));
        $logs = $provider->exportRows('apitxt_sms_logs', Period::fromInput('today'), $admin);
        $rows = iterator_to_array($logs['rows'], false);
        $this->assertCount(2, $rows);
        $this->assertSame('••••••1234', $rows[0][3]);
        $this->assertStringNotContainsString(str_repeat('a', 64), json_encode($rows, JSON_THROW_ON_ERROR));
        $this->assertCount(count($logs['headers']), $rows[0]);

        $daily = $provider->exportRows('apitxt_daily', Period::fromInput('today'), $admin);
        $this->assertSame([['2026-12-17', 2, 0, 0, 0, 2, 0, 0.5]], iterator_to_array($daily['rows'], false));
    }

    public function test_only_the_balance_endpoint_is_ever_called_for_apitxt(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::BALANCE_URL => Http::response(['status' => 'success', 'data' => ['balance' => 900, 'currency' => 'INR']])]);
        $this->loginWithPermissions(['accounts_analytics.view']);
        $this->get('/admin/accounts-analytics?tab=apitxt')->assertOk();
        $this->get('/admin/accounts-analytics')->assertOk();
        Http::assertNothingSent();

        app(AccountsAnalyticsSyncService::class)->request('apitxt', 'manual', null);
        // The Balance API is read-only; it takes the key in a POST form body (the header form is rejected live).
        Http::assertSent(static fn (Request $request): bool => $request->url() === self::BALANCE_URL);
        Http::assertNotSent(static fn (Request $request): bool => $request->url() !== self::BALANCE_URL);
    }

    // ---- helpers ----

    private function balanceFailure(): ProviderSyncException
    {
        try {
            app(ApiTxtAnalyticsClient::class)->balance();
        } catch (ProviderSyncException $exception) {
            return $exception;
        }

        $this->fail('Expected a ProviderSyncException.');
    }

    private function evaluate(?ProviderSettings $settings = null): void
    {
        app(ApiTxtAnalyticsProvider::class)->evaluateAlerts($settings ?? app(AccountsAnalyticsSettingsService::class)->for('apitxt'), app(AlertService::class));
    }

    private function settingsWithBalance(float $balance): ProviderSettings
    {
        $service = app(AccountsAnalyticsSettingsService::class);
        $service->mergeState('apitxt', ['balance' => ['value' => $balance, 'currency' => 'INR', 'fetched_at' => now()->toIso8601String()]]);

        return $service->for('apitxt');
    }

    /** @param  array<string, mixed>  $config */
    private function saveConfig(array $config): void
    {
        $service = app(AccountsAnalyticsSettingsService::class);
        $service->for('apitxt');
        AccountAnalyticsSetting::query()->where('provider', 'apitxt')->update(['config' => json_encode($config)]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function logs(string $createdAtUtc, int $count, array $overrides = []): void
    {
        static $seq = 0;
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $seq++;
            $rows[] = $overrides + [
                'created_at' => $createdAtUtc, 'updated_at' => $createdAtUtc,
                'provider' => 'apitxt', 'purpose' => 'website_login', 'request_id' => 'SMS-OTP-'.$seq, 'phone_hash' => str_repeat('a', 64),
                'phone_last4' => '3210', 'status' => 'sent', 'delivery_status' => 'pending', 'cost' => null,
            ];
        }
        foreach ($rows as &$row) {
            $row = $row + ['http_status' => null, 'provider_status' => null, 'provider_message' => null, 'currency' => null, 'purpose' => null];
        }
        unset($row);
        SmsSendLog::query()->insert($rows);
    }
}
