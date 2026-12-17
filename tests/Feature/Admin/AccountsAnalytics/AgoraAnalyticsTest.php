<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\AccountsAnalytics;

use App\Models\AccountAnalyticsAlert;
use App\Models\AccountAnalyticsSetting;
use App\Models\AccountAnalyticsSnapshot;
use App\Models\AdminUser;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsSettingsService;
use App\Services\Admin\AccountsAnalytics\Agora\AgoraAnalyticsClient;
use App\Services\Admin\AccountsAnalytics\Agora\AgoraAnalyticsProvider;
use App\Services\Admin\AccountsAnalytics\AlertService;
use App\Services\Admin\AccountsAnalytics\Contracts\AnalyticsProvider;
use App\Services\Admin\AccountsAnalytics\Contracts\ProvidesOverviewSeries;
use App\Services\Admin\AccountsAnalytics\ProviderRegistry;
use App\Services\Admin\AccountsAnalytics\SnapshotService;
use App\Services\Admin\AccountsAnalytics\Support\Period;
use App\Services\Admin\AccountsAnalytics\Support\ProviderNotConfigured;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSettings;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSyncException;
use App\Services\Admin\AccountsAnalytics\Support\SyncContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class AgoraAnalyticsTest extends AccountsAnalyticsTestCase
{
    private const APP_ID = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private const CERT = 'SIGNKEY-CERTIFICATE-VALUE-0001';

    private const SECRET = 'rest-secret-value-9876';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00:00', 'UTC'));
        app()->forgetInstance(ProviderRegistry::class);
        config([
            'accounts_analytics.providers' => ['agora' => AgoraAnalyticsProvider::class],
            'agora.app_id' => self::APP_ID,
            'agora.rest.customer_id' => 'customer-1',
            'agora.rest.customer_secret' => self::SECRET,
            'agora.rest.base_url' => 'https://api.agora.io',
        ]);
    }

    private function provider(): AgoraAnalyticsProvider
    {
        return app(AgoraAnalyticsProvider::class);
    }

    private function settings(): ProviderSettings
    {
        return app(AccountsAnalyticsSettingsService::class)->for('agora');
    }

    private function ctx(?CarbonImmutable $deadline = null, ?int $days = null): SyncContext
    {
        $settings = $this->settings();

        return $deadline === null
            ? SyncContext::start('agora', $settings, 0, 'manual', $days)
            : new SyncContext('agora', $settings, 0, 'manual', $deadline, $days);
    }

    /** @return array<string, mixed> */
    private function projectsBody(string $vendorKey = self::APP_ID): array
    {
        return ['projects' => [
            ['id' => 'other', 'name' => 'Other', 'vendor_key' => 'zzz', 'sign_key' => 'OTHERCERT', 'status' => 1],
            ['id' => 'proj1', 'name' => 'LUVZY', 'vendor_key' => $vendorKey, 'sign_key' => self::CERT, 'recording_server' => 'x', 'status' => 1],
        ]];
    }

    /** @param  array<string, array<string, int|float>>  $days date => field => seconds */
    private function usageBody(array $days, array $meta = []): array
    {
        $usages = [];
        foreach ($days as $date => $usage) {
            $usages[] = ['date' => $date, 'usage' => $usage];
        }

        return ['meta' => $meta, 'usages' => $usages];
    }

    private function fakeAgora(array $usage, array $meta = []): void
    {
        Http::fake([
            'api.agora.io/dev/v1/projects*' => Http::response($this->projectsBody(), 200),
            'api.agora.io/dev/v3/usage*' => Http::response($this->usageBody($usage, $meta), 200),
        ]);
    }

    /** Stores a resolved project so tab/alert code can find the snapshots. */
    private function withProject(): void
    {
        app(AccountsAnalyticsSettingsService::class)->mergeState('agora', ['project' => ['id' => 'proj1', 'name' => 'LUVZY', 'app_id_last4' => '8f90']]);
    }

    /** @param  array<string, int|float>  $fieldsSeconds */
    private function seedDay(string $date, array $fieldsSeconds, string $unit = 'seconds'): void
    {
        $metrics = [];
        foreach ($fieldsSeconds as $field => $value) {
            $metrics['usage.'.$field] = ['value' => $value, 'unit' => $unit];
        }
        app(SnapshotService::class)->replaceDay('agora', 'proj1', $date, 'provider', $metrics);
    }

    private function seedStandardMinutes(string $date, int $minutes): void
    {
        $this->seedDay($date, ['durationAudioAll' => $minutes * 60]);
    }

    public function test_the_provider_is_registered_from_the_config_map(): void
    {
        $this->assertSame(AgoraAnalyticsProvider::class, config('accounts_analytics.providers.agora'));
        $this->assertInstanceOf(AgoraAnalyticsProvider::class, app(ProviderRegistry::class)->get('agora'));
        $this->assertInstanceOf(AnalyticsProvider::class, $this->provider());
        $this->assertInstanceOf(ProvidesOverviewSeries::class, $this->provider());
        $this->assertSame(['agora_daily', 'agora_calls_daily'], array_keys($this->provider()->exportDatasets()));
    }

    public function test_sync_without_credentials_is_not_configured_and_sends_nothing(): void
    {
        Http::fake();
        config(['agora.rest.customer_secret' => null, 'agora.app_id' => '']);

        $issues = $this->provider()->configurationIssues();
        $this->assertNotEmpty($issues);
        $this->assertStringNotContainsString(self::SECRET, implode(' ', $issues));

        try {
            $this->provider()->sync($this->ctx());
            $this->fail('Expected ProviderNotConfigured.');
        } catch (ProviderNotConfigured $e) {
            $this->assertSame('not_configured', $e->errorCode());
            $this->assertFalse($e->transient());
        }
        Http::assertNothingSent();
    }

    public function test_a_non_https_base_url_is_a_configuration_issue(): void
    {
        config(['agora.rest.base_url' => 'http://api.agora.io']);

        $this->assertNotEmpty($this->provider()->configurationIssues());
    }

    public function test_the_project_is_matched_by_app_id_cached_and_the_sign_key_is_never_stored(): void
    {
        $this->fakeAgora(['2026-12-10' => ['durationAudioAll' => 120]]);
        Log::spy();

        $result = $this->provider()->sync($this->ctx());
        app(AccountsAnalyticsSettingsService::class)->mergeState('agora', $result->statePatch);

        $project = $this->settings()->state['project'];
        $this->assertSame(['id' => 'proj1', 'name' => 'LUVZY', 'app_id_last4' => '8f90'], $project);
        $this->assertSame('proj1', $this->provider()->scope());
        $this->assertSame('proj1', AccountAnalyticsSnapshot::query()->value('scope'));

        // Nothing stored anywhere contains the certificate.
        $dump = json_encode([AccountAnalyticsSetting::query()->get()->toArray(), AccountAnalyticsSnapshot::query()->get()->toArray(), $result]);
        $this->assertStringNotContainsString(self::CERT, (string) $dump);
        $this->assertStringNotContainsString('OTHERCERT', (string) $dump);
        $this->assertStringNotContainsString(self::SECRET, (string) $dump);
        Log::shouldNotHaveReceived('warning');

        // Basic auth, GET only.
        Http::assertSent(fn (Request $r): bool => $r->method() === 'GET' && $r->hasHeader('Authorization', 'Basic '.base64_encode('customer-1:'.self::SECRET)));
        Http::assertNotSent(fn (Request $r): bool => $r->method() !== 'GET');

        // A second sync reuses the cached project (no project call).
        Http::fake(['api.agora.io/dev/v3/usage*' => Http::response($this->usageBody([]), 200)]);
        $this->provider()->sync($this->ctx());
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), '/dev/v1/projects'));
    }

    public function test_an_unknown_app_id_is_a_definitive_project_not_found_error(): void
    {
        Http::fake(['api.agora.io/dev/v1/projects*' => Http::response($this->projectsBody('another-app-id'), 200)]);

        try {
            $this->provider()->sync($this->ctx());
            $this->fail('Expected an exception.');
        } catch (ProviderSyncException $e) {
            $this->assertSame('project_not_found', $e->errorCode());
            $this->assertFalse($e->transient());
            $this->assertStringNotContainsString(self::CERT, $e->getMessage());
        }
    }

    public function test_usage_is_normalised_into_second_snapshots_and_a_resync_is_idempotent(): void
    {
        $this->fakeAgora([
            '2026-12-10T00:00:00.000Z' => ['durationAudioAll' => 3600, 'durationVideoHd' => 120, 'durationVideo4K' => 2],
            '2026-12-11' => ['durationAudioAll' => 60, 'durationLegacy' => 3, 'durationOdd' => 7, 'ignored' => 'text'],
        ], [
            'durationAudioAll' => ['en' => 'Audio duration', 'unit' => 'second'],
            'durationLegacy' => ['label' => 'Legacy', 'unit' => 'minute'],
            'durationOdd' => ['en' => 'Odd', 'unit' => 'hour'],
        ]);

        $first = $this->provider()->sync($this->ctx(days: 20));
        $count = AccountAnalyticsSnapshot::query()->count();
        $this->provider()->sync($this->ctx(days: 20));

        $this->assertSame('succeeded', $first->status);
        $this->assertSame($count, AccountAnalyticsSnapshot::query()->count());
        $this->assertSame(4, $first->recordsFetched);   // two month chunks (Dec 1-17, Nov 28-30), each answered by the same fake body
        $this->assertSame(1 + 2, $first->apiCalls);
        $this->assertSame('2026-12-17', $first->windowTo);

        $row = fn (string $date, string $metric) => AccountAnalyticsSnapshot::query()->where('date', $date)->where('metric', $metric)->firstOrFail();
        $audio = $row('2026-12-10', 'usage.durationAudioAll');
        $this->assertEqualsWithDelta(3600.0, $audio->value, 0.0001);
        $this->assertSame(['seconds', 'provider', 'proj1'], [$audio->unit, $audio->source, $audio->scope]);
        $this->assertSame('Audio duration', $audio->meta['label']);
        $this->assertEqualsWithDelta(180.0, $row('2026-12-11', 'usage.durationLegacy')->value, 0.0001);   // minutes to seconds
        $this->assertSame('raw', $row('2026-12-11', 'usage.durationOdd')->unit);                           // unknown unit kept raw
        $this->assertSame(0, AccountAnalyticsSnapshot::query()->where('metric', 'usage.ignored')->count());
    }

    public function test_the_first_run_backfills_90_days_by_month_and_later_runs_resync_35(): void
    {
        $this->fakeAgora(['2026-12-10' => ['durationAudioAll' => 60]]);

        $first = $this->provider()->sync($this->ctx());
        $this->assertSame('succeeded', $first->status);
        $this->assertSame('2026-09-19', $first->statePatch['backfilled_from']);
        $this->assertSame(1 + 4, $first->apiCalls);   // projects + Dec, Nov, Oct, Sep chunks
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), '/dev/v3/usage') && str_contains($r->url(), 'from_date=2026-09-19&to_date=2026-09-30') && str_contains($r->url(), 'business=default') && str_contains($r->url(), 'project_id=proj1'));

        app(AccountsAnalyticsSettingsService::class)->mergeState('agora', $first->statePatch);
        $second = $this->provider()->sync($this->ctx());
        $this->assertSame(2, $second->apiCalls);   // Nov 13..Nov 30 and Dec chunks, project cached
        $this->assertSame('2026-11-13', $second->windowFrom);
    }

    public function test_the_connect_and_request_timeouts_are_set(): void
    {
        $this->fakeAgora([]);

        $this->provider()->sync($this->ctx(days: 3));

        // All analytics clients share one short timeout pair (a worst-case call must fit inside the 75 s job timeout).
        $this->assertSame(5, (int) config('accounts_analytics.http_connect_timeout'));
        $this->assertGreaterThanOrEqual(5, (int) config('accounts_analytics.http_timeout'));
        $this->assertLessThanOrEqual(10, (int) config('accounts_analytics.http_timeout'));
        $this->assertStringContainsString("config('accounts_analytics.http_timeout'", (string) file_get_contents((new \ReflectionClass(AgoraAnalyticsClient::class))->getFileName()));
    }

    public function test_a_sync_out_of_time_returns_a_partial_result_without_a_backfill_marker(): void
    {
        $slow = fn () => $this->travelTo(CarbonImmutable::now()->addMinutes(2));
        Http::fake([
            'api.agora.io/dev/v1/projects*' => Http::response($this->projectsBody(), 200),
            'api.agora.io/dev/v3/usage*' => function () use ($slow) {
                $slow();

                return Http::response($this->usageBody(['2026-12-10' => ['durationAudioAll' => 60]]), 200);
            },
        ]);

        $result = $this->provider()->sync($this->ctx());

        $this->assertSame('partial', $result->status);
        $this->assertSame(1, $result->meta['chunks_done']);
        $this->assertSame(4, $result->meta['chunks_total']);
        $this->assertArrayNotHasKey('backfilled_from', $result->statePatch);
        $this->assertSame('proj1', $result->statePatch['project']['id']);
        $this->assertSame(1 + 1, $result->apiCalls);
        $this->assertSame('2026-12-01', $result->windowFrom);
    }

    public function test_a_sync_with_no_time_left_makes_no_usage_call(): void
    {
        Http::fake(['api.agora.io/dev/v1/projects*' => Http::response($this->projectsBody(), 200)]);

        $result = $this->provider()->sync($this->ctx(CarbonImmutable::now()->subSecond()));

        $this->assertSame('partial', $result->status);
        $this->assertSame(0, $result->snapshotsWritten);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), '/dev/v3/usage'));
    }

    public function test_provider_errors_become_safe_messages_with_the_right_transience(): void
    {
        $cases = [
            [401, 'auth_failed', false], [403, 'auth_failed', false], [429, 'rate_limited', true], [503, 'provider_error', true], [400, 'provider_error', false],
        ];
        foreach ($cases as [$status, $code, $transient]) {
            Http::swap(new Factory);
            Http::fake(['api.agora.io/*' => Http::response('{"message":"secret-body '.self::CERT.'"}', $status, ['Retry-After' => '1'])]);
            try {
                $this->provider()->sync($this->ctx());
                $this->fail("Expected failure for {$status}.");
            } catch (ProviderSyncException $e) {
                $this->assertSame([$code, $transient], [$e->errorCode(), $e->transient()], "status {$status}");
                $this->assertStringNotContainsString(self::CERT, $e->getMessage());
                $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
                $this->assertStringNotContainsString('https://', $e->getMessage());
                $this->assertStringNotContainsString('secret-body', $e->getMessage());
                if ($status === 429) {
                    $this->assertSame(6, $e->retryAfter());
                }
            }
        }
    }

    public function test_a_connection_failure_and_a_bad_body_are_mapped(): void
    {
        Http::swap(new Factory);
        Http::fake(['api.agora.io/*' => fn () => throw new ConnectionException('cURL error 28: timeout for https://api.agora.io/dev/v1/projects with customer-1:'.self::SECRET)]);
        try {
            $this->provider()->sync($this->ctx());
            $this->fail('Expected failure.');
        } catch (ProviderSyncException $e) {
            $this->assertSame(['unreachable', true], [$e->errorCode(), $e->transient()]);
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
            $this->assertStringNotContainsString('customer-1', $e->getMessage());
        }

        Http::swap(new Factory);
        Http::fake(['api.agora.io/*' => Http::response(['unexpected' => true], 200)]);
        try {
            $this->provider()->sync($this->ctx());
            $this->fail('Expected failure.');
        } catch (ProviderSyncException $e) {
            $this->assertSame('unexpected_response', $e->errorCode());
        }
    }

    public function test_quota_alerts_fire_once_per_threshold_and_month_and_deduplicate(): void
    {
        $this->withProject();
        $alerts = app(AlertService::class);
        $evaluate = fn () => $this->provider()->evaluateAlerts($this->settings(), $alerts);
        $open = fn (): array => AccountAnalyticsAlert::query()->where('status', 'open')->orderBy('dedupe_key')->pluck('severity', 'dedupe_key')->all();

        $this->seedStandardMinutes('2026-12-03', 4900);
        $evaluate();
        $this->assertSame([], $open());   // 49%

        $this->seedStandardMinutes('2026-12-03', 5000);
        $evaluate();
        $this->assertSame(['agora:quota:50:2026-12' => 'info'], $open());

        $this->seedStandardMinutes('2026-12-03', 7500);
        $evaluate();
        $this->assertSame(['agora:quota:50:2026-12' => 'info', 'agora:quota:75:2026-12' => 'warning'], $open());

        $this->seedStandardMinutes('2026-12-03', 9000);
        $evaluate();
        $this->assertSame(['agora:quota:50:2026-12' => 'info', 'agora:quota:75:2026-12' => 'warning', 'agora:quota:90:2026-12' => 'warning'], $open());

        $this->seedStandardMinutes('2026-12-03', 10000);
        $evaluate();
        $evaluate();
        $this->assertSame(
            ['agora:quota:100:2026-12' => 'critical', 'agora:quota:50:2026-12' => 'info', 'agora:quota:75:2026-12' => 'warning', 'agora:quota:90:2026-12' => 'warning'],
            $open(),
        );
        $this->assertSame(4, AccountAnalyticsAlert::query()->count());
        $this->assertSame(2, (int) AccountAnalyticsAlert::query()->where('dedupe_key', 'agora:quota:100:2026-12')->value('occurrences'));
        $this->assertSame(['rule' => 'quota', 'provider' => 'agora'], AccountAnalyticsAlert::query()->where('dedupe_key', 'agora:quota:50:2026-12')->first()->only(['rule', 'provider']));
    }

    public function test_quota_alerts_resolve_in_a_new_month_and_for_a_paid_package(): void
    {
        $this->withProject();
        $alerts = app(AlertService::class);
        $this->seedStandardMinutes('2026-12-03', 10000);
        $this->provider()->evaluateAlerts($this->settings(), $alerts);
        $this->assertSame(4, AccountAnalyticsAlert::query()->where('status', 'open')->count());

        // January: no usage yet, so the December alerts resolve and nothing new opens.
        $this->travelTo(CarbonImmutable::parse('2027-01-02 08:00:00', 'UTC'));
        $this->provider()->evaluateAlerts($this->settings(), $alerts);
        $this->assertSame(0, AccountAnalyticsAlert::query()->where('status', 'open')->count());
        $this->assertSame(4, AccountAnalyticsAlert::query()->where('status', 'resolved')->count());

        // January usage over 50% opens a January key, and December stays resolved.
        $this->seedStandardMinutes('2027-01-01', 6000);
        $this->provider()->evaluateAlerts($this->settings(), $alerts);
        $this->assertSame(['agora:quota:50:2027-01'], AccountAnalyticsAlert::query()->where('status', 'open')->pluck('dedupe_key')->all());

        // A paid package has no quota: the open alert resolves.
        app(AccountsAnalyticsSettingsService::class)->update('agora', true, ['package' => 'paid'], $this->admin());
        $this->provider()->evaluateAlerts($this->settings(), $alerts);
        $this->assertSame(0, AccountAnalyticsAlert::query()->where('status', 'open')->count());
    }

    public function test_the_tab_props_match_the_frontend_contract(): void
    {
        $this->withProject();
        $this->seedDay('2026-12-10', ['durationAudioAll' => 600 * 60, 'durationVideoHd' => 100 * 60, 'durationVideo2K' => 10 * 60, 'durationVideoXyz' => 60]);
        $period = Period::fromInput('custom', '2026-12-01', '2026-12-17');

        $tab = $this->provider()->tab($period, $this->settings(), $this->admin(), []);

        $this->assertSame(['settings', 'project', 'dataThrough', 'quota', 'usage', 'estimates', 'estimateComplete', 'notes', 'daily', 'calls', 'comparison'], array_keys($tab));
        $this->assertSame(['enabled', 'config', 'updatedAt', 'updatedBy'], array_keys($tab['settings']));
        $this->assertSame(['id' => 'proj1', 'name' => 'LUVZY'], $tab['project']);
        $this->assertSame('2026-12-10', $tab['dataThrough']);
        $this->assertSame(['month', 'applicable', 'freeMinutes', 'usedStandardMinutes', 'percent', 'remainingMinutes', 'projectedStandardMinutes'], array_keys($tab['quota']));
        $this->assertSame(['metrics', 'daily'], array_keys($tab['calls']));
        $this->assertSame(['agoraMinutes', 'appParticipantMinutes', 'ratio', 'note'], array_keys($tab['comparison']));
        $this->assertSame(['date', 'audio', 'hd', 'fhd', 'k2', 'k2Plus', 'unmapped', 'standard'], array_keys($tab['daily'][0]));
        $this->assertCount(17, $tab['daily']);
        $this->assertSame(['date' => '2026-12-01', 'audio' => null, 'hd' => null, 'fhd' => null, 'k2' => null, 'k2Plus' => null, 'unmapped' => null, 'standard' => null], $tab['daily'][0]);
        $this->assertSame(['2026-12-10', 600.0, 100.0, 0.0, 10.0, 0.0, 1.0, 1160.0], array_values($tab['daily'][9]));
        $this->assertCount(17, $tab['calls']['daily']);
        $this->assertSame(['date', 'total', 'completed', 'audio', 'video', 'durationMinutes', 'billedMinutes'], array_keys($tab['calls']['daily'][0]));

        foreach (array_merge($tab['usage'], $tab['estimates'], $tab['calls']['metrics']) as $metric) {
            $this->assertSame(['key', 'label', 'value', 'unit', 'source', 'kind', 'note', 'unavailableReason'], array_keys($metric));
            $this->assertContains($metric['source'], ['provider', 'app', 'config', 'estimate', 'billed']);
            $this->assertContains($metric['unit'], ['count', 'seconds', 'minutes', 'standard_minutes', 'paise', 'inr', 'usd', 'percent']);
            $this->assertTrue($metric['value'] !== null || $metric['unavailableReason'] !== null, $metric['key']);
        }
    }

    public function test_tab_standard_minutes_quota_and_estimates_use_the_config(): void
    {
        $this->withProject();
        // Audio 600 + HD 100*4 + 2K 10*16 = 1160 standard minutes on 2026-12-10, in the current UTC month.
        $this->seedDay('2026-12-10', ['durationAudioAll' => 600 * 60, 'durationVideoHd' => 100 * 60, 'durationVideo2K' => 10 * 60]);
        $period = Period::fromInput('custom', '2026-12-01', '2026-12-17');

        $tab = $this->provider()->tab($period, $this->settings(), $this->admin(), []);
        $metrics = array_column(array_merge($tab['usage'], $tab['estimates']), null, 'key');

        $this->assertSame(1160.0, $metrics['agora.standard_minutes']['value']);
        $this->assertSame('standard_minutes', $metrics['agora.standard_minutes']['unit']);
        $this->assertSame('estimate', $metrics['agora.standard_minutes']['source']);
        $this->assertSame([600.0, 100.0, 10.0, 710.0], [$metrics['agora.minutes.audio']['value'], $metrics['agora.minutes.hd']['value'], $metrics['agora.minutes.2k']['value'], $metrics['agora.minutes.total']['value']]);
        $this->assertSame(11.6, $tab['quota']['percent']);
        $this->assertSame(1160.0, $tab['quota']['usedStandardMinutes']);
        $this->assertSame(8840.0, $tab['quota']['remainingMinutes']);
        $this->assertTrue($tab['quota']['applicable']);
        $this->assertSame(10000.0, $tab['quota']['freeMinutes']);
        // 1160 over 17 elapsed days, projected to 31 days.
        $this->assertSame(round(1160 / 17 * 31, 2), $tab['quota']['projectedStandardMinutes']);
        // List: 600/1000*0.99 + 100/1000*3.99 + 10/1000*15.99
        $this->assertSame(round(0.594 + 0.399 + 0.1599, 2), $metrics['agora.list_value_usd']['value']);
        // Under the free allowance, so nothing is billable.
        $this->assertSame([0.0, 0.0], [$metrics['agora.billable_minutes']['value'], $metrics['agora.billable_usd']['value']]);
        // No USD to INR rate: null with a reason, never 0.
        $this->assertNull($metrics['agora.list_value_inr']['value']);
        $this->assertNotNull($metrics['agora.list_value_inr']['unavailableReason']);
        // Agora has no billing API.
        $billed = $metrics['agora.billed'];
        $this->assertSame([null, 'billed'], [$billed['value'], $billed['source']]);
        $this->assertNotNull($billed['unavailableReason']);
        $this->assertTrue($tab['estimateComplete'] === false);   // no backfill marker and data starts mid-month: month start not covered
    }

    public function test_overage_after_the_free_minutes_and_inr_conversion(): void
    {
        $this->withProject();
        app(AccountsAnalyticsSettingsService::class)->mergeState('agora', ['backfilled_from' => '2026-12-01']);
        app(AccountsAnalyticsSettingsService::class)->update('agora', true, ['usd_to_inr' => 90, 'free_minutes_per_month' => 10000], $this->admin());
        $this->seedStandardMinutes('2026-12-02', 9000);
        $this->seedStandardMinutes('2026-12-05', 3000);
        $period = Period::fromInput('custom', '2026-12-01', '2026-12-17');

        $tab = $this->provider()->tab($period, $this->settings(), $this->admin(), []);
        $metrics = array_column($tab['estimates'], null, 'key');

        $this->assertSame(2000.0, $metrics['agora.billable_minutes']['value']);
        $this->assertSame(1.98, $metrics['agora.billable_usd']['value']);
        $this->assertSame(178.2, $metrics['agora.billable_inr']['value']);
        $this->assertTrue($tab['estimateComplete']);
        $this->assertSame(120.0, $tab['quota']['percent']);
        $this->assertSame(0.0, $tab['quota']['remainingMinutes']);
    }

    public function test_a_period_that_starts_mid_month_still_counts_earlier_days_against_the_allowance(): void
    {
        $this->withProject();
        app(AccountsAnalyticsSettingsService::class)->mergeState('agora', ['backfilled_from' => '2026-12-01']);
        $this->seedStandardMinutes('2026-12-02', 9500);
        $this->seedStandardMinutes('2026-12-12', 1000);

        $tab = $this->provider()->tab(Period::fromInput('custom', '2026-12-10', '2026-12-17'), $this->settings(), $this->admin(), []);

        $this->assertSame(500.0, array_column($tab['estimates'], null, 'key')['agora.billable_minutes']['value']);
    }

    public function test_a_paid_package_shows_no_quota(): void
    {
        $this->withProject();
        app(AccountsAnalyticsSettingsService::class)->update('agora', true, ['package' => 'paid'], $this->admin());
        $this->seedStandardMinutes('2026-12-10', 500);

        $tab = $this->provider()->tab(Period::fromInput('custom', '2026-12-01', '2026-12-17'), $this->settings(), $this->admin(), []);

        $this->assertFalse($tab['quota']['applicable']);
        $this->assertNull($tab['quota']['percent']);
        $this->assertNull($tab['quota']['remainingMinutes']);
        $metrics = array_column($tab['estimates'], null, 'key');
        $this->assertNull($metrics['agora.quota_percent']['value']);
        $this->assertStringContainsString('paid', (string) $metrics['agora.quota_percent']['unavailableReason']);
    }

    public function test_the_tab_without_any_sync_reports_unavailable_values(): void
    {
        $tab = $this->provider()->tab(Period::fromInput('last_7_days'), $this->settings(), $this->admin(), []);

        $this->assertNull($tab['project']);
        $this->assertNull($tab['dataThrough']);
        $this->assertNull($tab['quota']['usedStandardMinutes']);
        $this->assertNull($tab['comparison']['agoraMinutes']);
        $this->assertNull(array_column($tab['usage'], null, 'key')['agora.minutes.total']['value']);
        $this->assertCount(7, $tab['daily']);
    }

    public function test_call_metrics_count_answered_and_ended_calls_only_and_stay_a_separate_source(): void
    {
        $caller = $this->member('Caller One', '+919876500001');
        $callee = $this->member('Host One', '+919876500002');
        $at = CarbonImmutable::parse('2026-12-10 06:00:00', 'UTC');
        // Completed 190 s video call, 3 billed minutes.
        $this->callSession($caller, $callee, ['created_at' => $at, 'type' => 'video']);
        // Completed audio call.
        $this->callSession($caller, $callee, ['created_at' => $at, 'type' => 'audio']);
        // Missed call: never answered.
        $this->callSession($caller, $callee, ['created_at' => $at, 'status' => 'missed', 'answered_at' => null, 'ended_at' => null, 'billed_minutes' => 0, 'coins_charged' => 0]);
        // Outside the period.
        $this->callSession($caller, $callee, ['created_at' => CarbonImmutable::parse('2026-11-01 06:00:00', 'UTC')]);
        $period = Period::fromInput('custom', '2026-12-01', '2026-12-17');

        $tab = $this->provider()->tab($period, $this->settings(), $this->admin(), []);
        $metrics = array_column($tab['calls']['metrics'], null, 'key');

        $this->assertSame([3, 2, 1, 2], [$metrics['app.calls.total']['value'], $metrics['app.calls.completed']['value'], $metrics['app.calls.audio']['value'], $metrics['app.calls.video']['value']]);
        $this->assertSame(round(190 * 2 / 60, 2), $metrics['app.calls.duration']['value']);
        $this->assertSame(6, $metrics['app.calls.billed_minutes']['value']);
        $this->assertSame(240, $metrics['app.calls.coins']['value']);
        foreach ($tab['calls']['metrics'] as $metric) {
            $this->assertSame('app', $metric['source']);
        }
        $day = array_column($tab['calls']['daily'], null, 'date')['2026-12-10'];
        $this->assertSame([3, 2, 1, 2, 6], [$day['total'], $day['completed'], $day['audio'], $day['video'], $day['billedMinutes']]);
        // The provider-side usage list carries no app source.
        foreach (array_merge($tab['usage'], $tab['estimates']) as $metric) {
            $this->assertNotSame('app', $metric['source']);
        }
        $this->assertNull($tab['comparison']['ratio']);   // no Agora data
    }

    public function test_the_agora_to_app_ratio_uses_two_participants(): void
    {
        $this->withProject();
        $caller = $this->member('Caller Two', '+919876500003');
        $callee = $this->member('Host Two', '+919876500004');
        $this->callSession($caller, $callee, ['created_at' => CarbonImmutable::parse('2026-12-10 06:00:00', 'UTC')]);   // 190 s
        $this->seedDay('2026-12-10', ['durationAudioAll' => 380]);   // 6.333 Agora minutes
        $period = Period::fromInput('custom', '2026-12-01', '2026-12-17');

        $comparison = $this->provider()->tab($period, $this->settings(), $this->admin(), [])['comparison'];

        $this->assertSame(6.33, $comparison['agoraMinutes']);
        $this->assertSame(6.33, $comparison['appParticipantMinutes']);
        $this->assertSame(1.0, $comparison['ratio']);
    }

    public function test_overview_metrics_and_series(): void
    {
        $this->withProject();
        $this->seedStandardMinutes('2026-12-10', 100);
        $period = Period::fromInput('custom', '2026-12-01', '2026-12-17');

        $overview = $this->provider()->overview($period, $this->settings());
        $byKey = array_column($overview, null, 'key');

        $this->assertSame(100.0, $byKey['agora.standard_minutes']['value']);
        $this->assertSame('billed', $byKey['agora.billed']['source']);
        $this->assertNull($byKey['agora.billed']['value']);
        $this->assertSame(['agoraStandardMinutes' => ['2026-12-10' => 100.0]], $this->provider()->overviewSeries($period));
    }

    public function test_export_datasets_have_headers_and_rows(): void
    {
        $this->withProject();
        $this->seedDay('2026-12-10', ['durationAudioAll' => 600, 'durationVideoHd' => 120]);
        $caller = $this->member('Caller Three', '+919876500005');
        $callee = $this->member('Host Three', '+919876500006');
        $this->callSession($caller, $callee, ['created_at' => CarbonImmutable::parse('2026-12-10 06:00:00', 'UTC')]);
        $period = Period::fromInput('custom', '2026-12-01', '2026-12-17');

        $usage = $this->provider()->exportRows('agora_daily', $period, $this->admin());
        $this->assertSame(['date_utc', 'audio_minutes', 'hd_minutes', 'fhd_minutes', '2k_minutes', '2k_plus_minutes', 'unmapped_minutes', 'standard_minutes_estimate'], $usage['headers']);
        $this->assertSame([['2026-12-10', 10.0, 2.0, 0.0, 0.0, 0.0, 0.0, 18.0]], $usage['rows']);

        $calls = $this->provider()->exportRows('agora_calls_daily', $period, $this->admin());
        $this->assertSame(['date_ist', 'calls', 'completed', 'audio', 'video', 'duration_minutes', 'billed_minutes'], $calls['headers']);
        $this->assertSame([['2026-12-10', 1, 1, 0, 1, 3.17, 3]], $calls['rows']);

        $this->expectException(\InvalidArgumentException::class);
        $this->provider()->exportRows('nope', $period, $this->admin());
    }

    public function test_agora_export_streams_through_the_module_controller_with_an_audit_row(): void
    {
        $this->withProject();
        $this->seedStandardMinutes('2026-12-10', 100);
        $this->loginWithPermissions(['accounts_analytics.view', 'exports.create']);

        $response = $this->post('/admin/accounts-analytics/export', ['dataset' => 'agora_daily', 'preset' => 'custom', 'from' => '2026-12-01', 'to' => '2026-12-17', 'reason' => 'Usage review']);

        $response->assertOk();
        $lines = explode("\r\n", trim($response->streamedContent()));
        $this->assertSame('date_utc,audio_minutes,hd_minutes,fhd_minutes,2k_minutes,2k_plus_minutes,unmapped_minutes,standard_minutes_estimate', $lines[0]);
        $this->assertSame('2026-12-10,100,0,0,0,0,0,100', $lines[1]);
    }

    public function test_config_rules_accept_valid_and_reject_bad_values(): void
    {
        $rules = $this->provider()->configRules();
        $check = fn (array $config): bool => ! validator(['config' => $config], collect($rules)->mapWithKeys(fn ($rule, $key) => ['config.'.$key => $rule])->all())->fails();

        $this->assertTrue($check(['package' => 'paid', 'usd_to_inr' => null, 'field_tier_map' => ['durationAudioAll' => 'audio'], 'quota_alert_thresholds' => [50, 100], 'standard_ratios' => ['hd' => 4]]));
        $this->assertFalse($check(['package' => 'enterprise']));
        $this->assertFalse($check(['field_tier_map' => ['durationAudioAll' => 'platinum']]));
        $this->assertFalse($check(['quota_alert_thresholds' => [0]]));
        $this->assertFalse($check(['standard_ratios' => ['hd' => -1]]));
    }

    public function test_field_tier_map_is_replaced_whole_so_added_and_removed_fields_persist(): void
    {
        $service = app(AccountsAnalyticsSettingsService::class);
        $map = ['durationAudioAll' => 'audio', 'durationVideoHd' => 'hd', 'durationCustomField' => 'fhd'];

        $service->update('agora', true, ['field_tier_map' => $map], $this->admin());

        $saved = $service->for('agora')->config['field_tier_map'];
        ksort($saved);
        $expected = $map;
        ksort($expected);
        $this->assertSame($expected, $saved);
        $this->assertSame([], array_diff_key($map, $service->for('agora')->config['field_tier_map']));
        // A removed default field stays removed after a reload, and the other nested defaults still merge by key.
        $service->update('agora', true, ['field_tier_map' => ['durationAudioAll' => 'audio'], 'standard_ratios' => ['hd' => 5]], $this->admin());
        $reloaded = $service->for('agora')->config;
        $this->assertSame(['durationAudioAll' => 'audio'], $reloaded['field_tier_map']);
        $this->assertEquals(['audio' => 1, 'hd' => 5, 'fhd' => 9, '2k' => 16, '2k_plus' => 36], $reloaded['standard_ratios']);
    }

    public function test_field_tier_map_rejects_odd_field_names(): void
    {
        $rules = $this->provider()->configRules();
        $check = fn (array $config): bool => ! validator(['config' => $config], collect($rules)->mapWithKeys(fn ($rule, $key) => ['config.'.$key => $rule])->all())->fails();

        $this->assertTrue($check(['field_tier_map' => ['durationNewField' => 'hd']]));
        $this->assertFalse($check(['field_tier_map' => ['bad field!' => 'hd']]));
        $this->assertFalse($check(['field_tier_map' => ['1abc' => 'hd']]));
    }

    private function admin(): AdminUser
    {
        return AdminUser::query()->first() ?? AdminUser::query()->create(['name' => 'Tester', 'email' => 'agora-tester@example.test', 'password' => 'x-not-used-for-login']);
    }
}
