<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AccountAnalyticsSyncLog;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsCache;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsSettingsService;
use App\Services\Admin\AccountsAnalytics\AlertService;
use App\Services\Admin\AccountsAnalytics\ProviderRegistry;
use App\Services\Admin\AccountsAnalytics\Support\ProviderNotConfigured;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSyncException;
use App\Services\Admin\AccountsAnalytics\Support\SyncContext;
use App\Services\Admin\AccountsAnalytics\Support\SyncFailureAlerts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs one provider sync. The worker kills a job at 80 s and `retry_after` is 90 s, so the job timeout stays at 75 s and
 * the provider gets a 45 s time budget plus one analytics HTTP call (10 s) at worst (see SyncContext). A definitive failure is recorded and NOT rethrown, so the queue
 * never retries it; only a transient provider error is released for another attempt.
 */
final class SyncAccountsAnalyticsProvider implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 75;

    /** A worker kill at the timeout must reach failed(): without it the log stays running and no failure is recorded. */
    public bool $failOnTimeout = true;

    public int $uniqueFor = 600;

    public function __construct(
        public readonly string $provider,
        public readonly int $syncLogId,
        public readonly ?int $days = null,
    ) {}

    public function uniqueId(): string
    {
        return $this->provider;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('accounts-analytics:'.$this->provider))->dontRelease()->expireAfter(85)];
    }

    public function handle(
        ProviderRegistry $registry,
        AccountsAnalyticsSettingsService $settings,
        AccountsAnalyticsCache $cache,
        AlertService $alerts,
        SyncFailureAlerts $failureAlerts,
    ): void {
        $log = AccountAnalyticsSyncLog::query()->find($this->syncLogId);
        if ($log === null || ! in_array($log->status, AccountAnalyticsSyncLog::ACTIVE, true)) {
            // Gone, or already closed (for example swept as stale): nothing to do.
            return;
        }

        if (! $registry->has($this->provider)) {
            $this->finish($log, 'failed', ['error_code' => 'unknown_provider', 'error_message' => 'The provider is not registered.']);

            return;
        }
        $provider = $registry->get($this->provider);

        $log->forceFill(['status' => 'running', 'started_at' => $log->started_at ?? now()])->save();
        $settings->recordAttempt($this->provider);
        $startedAt = hrtime(true);

        try {
            $result = $provider->sync(SyncContext::start($this->provider, $settings->for($this->provider), (int) $log->id, (string) $log->trigger, $this->days));
        } catch (ProviderNotConfigured $e) {
            $this->finish($log, 'skipped', ['error_code' => $e->errorCode(), 'error_message' => $e->getMessage()], $startedAt);

            return;
        } catch (ProviderSyncException $e) {
            if ($e->transient() && $this->attempts() < $this->tries) {
                $log->forceFill([
                    'status' => 'queued', 'error_code' => $e->errorCode(), 'error_message' => mb_substr($e->getMessage(), 0, 300),
                ])->save();
                $this->release($e->retryAfter() ?? $this->backoff()[min($this->attempts(), 2) - 1]);

                return;
            }
            $this->failDefinitively($log, $settings, $failureAlerts, $provider->label(), $e->errorCode(), $e->getMessage(), $startedAt);

            return;
        } catch (Throwable $e) {
            // The message of an unexpected error may carry anything: store a fixed text and log only where it came from.
            Log::error('Accounts analytics sync failed unexpectedly.', [
                'provider' => $this->provider, 'exception' => $e::class, 'where' => basename($e->getFile()).':'.$e->getLine(),
            ]);
            $this->failDefinitively($log, $settings, $failureAlerts, $provider->label(), 'unexpected_error', 'The sync failed unexpectedly. Check the application log.', $startedAt);

            return;
        }

        $this->finish($log, $result->status, [
            'window_from' => $result->windowFrom,
            'window_to' => $result->windowTo,
            'records_fetched' => $result->recordsFetched,
            'api_calls' => $result->apiCalls,
            'snapshots_written' => $result->snapshotsWritten,
            'meta' => $result->meta === [] ? null : $result->meta,
            'error_code' => null,
            'error_message' => null,
        ], $startedAt);
        $settings->mergeState($this->provider, $result->statePatch);
        $settings->recordSuccess($this->provider);
        $cache->bump($this->provider);

        $fresh = $settings->for($this->provider);
        try {
            $provider->evaluateAlerts($fresh, $alerts);
        } catch (Throwable $e) {
            Log::warning('Accounts analytics alert evaluation failed.', ['provider' => $this->provider, 'exception' => $e::class]);
        }
        $failureAlerts->evaluate($this->provider, $provider->label(), $fresh);
    }

    /** Called by the queue when the job times out or runs out of attempts. */
    public function failed(Throwable $exception): void
    {
        $log = AccountAnalyticsSyncLog::query()->find($this->syncLogId);
        if ($log === null || ! in_array($log->status, AccountAnalyticsSyncLog::ACTIVE, true)) {
            return;
        }

        $code = str_contains($exception::class, 'Timeout') || str_contains(strtolower($exception->getMessage()), 'timed out') ? 'timeout' : 'job_failed';
        $message = $code === 'timeout' ? 'The sync took too long and was stopped.' : 'The sync job failed.';
        $this->finish($log, 'failed', ['error_code' => $code, 'error_message' => $message]);

        try {
            $settings = app(AccountsAnalyticsSettingsService::class);
            $settings->recordFailure($this->provider, $code, $message);
            $registry = app(ProviderRegistry::class);
            if ($registry->has($this->provider)) {
                app(SyncFailureAlerts::class)->evaluate($this->provider, $registry->get($this->provider)->label(), $settings->for($this->provider));
            }
        } catch (Throwable $e) {
            Log::warning('Accounts analytics failure bookkeeping failed.', ['provider' => $this->provider, 'exception' => $e::class]);
        }
    }

    private function failDefinitively(AccountAnalyticsSyncLog $log, AccountsAnalyticsSettingsService $settings, SyncFailureAlerts $failureAlerts, string $label, string $code, string $message, int $startedAt): void
    {
        $this->finish($log, 'failed', ['error_code' => $code, 'error_message' => $message], $startedAt);
        $settings->recordFailure($this->provider, $code, $message);
        $failureAlerts->evaluate($this->provider, $label, $settings->for($this->provider));
    }

    /** @param  array<string, mixed>  $fields */
    private function finish(AccountAnalyticsSyncLog $log, string $status, array $fields, ?int $startedAt = null): void
    {
        if (isset($fields['error_message'])) {
            $fields['error_message'] = mb_substr((string) $fields['error_message'], 0, 300);
        }
        $log->forceFill($fields + [
            'status' => $status,
            'finished_at' => now(),
            'duration_ms' => $startedAt === null ? null : (int) ((hrtime(true) - $startedAt) / 1_000_000),
        ])->save();
    }
}
