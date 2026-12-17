<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics;

use App\Jobs\SyncAccountsAnalyticsProvider;
use App\Models\AccountAnalyticsSyncLog;
use App\Models\AdminUser;
use App\Services\Admin\AccountsAnalytics\Support\ProviderNotConfigured;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSyncException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/** Single entry point for starting a sync (admin button, scheduler and command), so they can never run side by side. */
final class AccountsAnalyticsSyncService
{
    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly AccountsAnalyticsSettingsService $settings,
    ) {}

    /**
     * Queues a sync unless one is already queued or running for the provider.
     *
     * @return array{log: AccountAnalyticsSyncLog, alreadyRunning: bool}
     *
     * @throws ProviderSyncException disabled or not_configured, before any log row is created
     */
    public function request(string $provider, string $trigger, ?AdminUser $admin, ?int $days = null): array
    {
        $analytics = $this->registry->get($provider);
        if (! $this->settings->for($provider)->enabled) {
            throw new ProviderSyncException('disabled', $analytics->label().' analytics is switched off.');
        }
        if ($analytics->configurationIssues() !== []) {
            throw new ProviderNotConfigured($analytics->label().' credentials are not configured.');
        }

        try {
            return Cache::lock('accounts-analytics:dispatch:'.$provider, 10)->block(3, fn (): array => $this->queue($provider, $trigger, $admin, $days));
        } catch (LockTimeoutException) {
            $active = $this->active($provider);
            if ($active !== null) {
                return ['log' => $active, 'alreadyRunning' => true];
            }

            throw new ProviderSyncException('busy', 'Another sync request is being processed. Try again in a moment.', true);
        }
    }

    /**
     * ProviderStatus arrays of the frontend contract.
     *
     * @return list<array<string, mixed>>
     */
    public function status(?string $provider = null): array
    {
        $providers = $provider === null ? $this->registry->all() : [$this->registry->get($provider)];
        $statuses = [];
        foreach ($providers as $analytics) {
            $settings = $this->settings->for($analytics->key());
            $issues = $analytics->configurationIssues();
            $active = $this->active($analytics->key(), ignoreStale: true);
            $mode = $settings->state['mode'] ?? $analytics->scope();

            $statuses[] = [
                'provider' => $analytics->key(),
                'label' => $analytics->label(),
                'enabled' => $settings->enabled,
                'configured' => $issues === [],
                'configurationIssues' => $issues,
                'connection' => match (true) {
                    ! $settings->enabled => 'disabled',
                    $issues !== [] => 'not_configured',
                    $settings->consecutiveFailures > 0 || $settings->lastErrorCode !== null => 'error',
                    $settings->lastSuccessAt === null => 'never_synced',
                    default => 'ok',
                },
                'lastAttemptAt' => $settings->lastAttemptAt?->toIso8601String(),
                'lastSuccessAt' => $settings->lastSuccessAt?->toIso8601String(),
                'lastError' => $settings->lastErrorCode === null ? null : ['code' => $settings->lastErrorCode, 'message' => (string) $settings->lastErrorMessage],
                'consecutiveFailures' => $settings->consecutiveFailures,
                'activeSync' => $active?->toStatusArray(),
                'mode' => in_array($mode, ['test', 'live'], true) ? $mode : null,
            ];
        }

        return $statuses;
    }

    /** @return list<array<string, mixed>> */
    public function recentLogs(?string $provider, int $limit = 10): array
    {
        return AccountAnalyticsSyncLog::query()
            ->with('requestedBy:id,name')
            ->when($provider !== null, static fn ($query) => $query->where('provider', $provider))
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get()
            ->map(static fn (AccountAnalyticsSyncLog $log): array => $log->toStatusArray())
            ->all();
    }

    /** @return array{log: AccountAnalyticsSyncLog, alreadyRunning: bool} */
    private function queue(string $provider, string $trigger, ?AdminUser $admin, ?int $days): array
    {
        $this->failStale($provider);

        $active = $this->active($provider);
        if ($active !== null) {
            return ['log' => $active, 'alreadyRunning' => true];
        }

        $log = AccountAnalyticsSyncLog::query()->create([
            'provider' => $provider,
            'trigger' => $trigger,
            'status' => 'queued',
            'requested_by_admin_id' => $admin?->getKey(),
            'queued_at' => now(),
            'meta' => $days === null ? null : ['days' => $days],
        ]);
        SyncAccountsAnalyticsProvider::dispatch($provider, (int) $log->id, $days);

        return ['log' => $log->refresh(), 'alreadyRunning' => false];
    }

    /** A run that never finished (killed worker, lost job) must not block the provider for ever. */
    private function failStale(string $provider): void
    {
        $cutoff = now()->subMinutes(max(1, (int) config('accounts_analytics.stale_minutes', 10)));
        AccountAnalyticsSyncLog::query()
            ->where('provider', $provider)
            ->where(static function ($query) use ($cutoff): void {
                $query->where(static fn ($q) => $q->where('status', 'queued')->where('queued_at', '<', $cutoff))
                    ->orWhere(static fn ($q) => $q->where('status', 'running')->where('started_at', '<', $cutoff));
            })
            ->update([
                'status' => 'failed',
                'error_code' => 'stale',
                'error_message' => 'The sync did not finish in time and was abandoned.',
                'finished_at' => now(),
            ]);
    }

    private function active(string $provider, bool $ignoreStale = false): ?AccountAnalyticsSyncLog
    {
        $cutoff = now()->subMinutes(max(1, (int) config('accounts_analytics.stale_minutes', 10)));

        return AccountAnalyticsSyncLog::query()
            ->with('requestedBy:id,name')
            ->where('provider', $provider)
            ->whereIn('status', AccountAnalyticsSyncLog::ACTIVE)
            ->when($ignoreStale, static fn ($query) => $query->where(static function ($q) use ($cutoff): void {
                $q->where(static fn ($w) => $w->where('status', 'queued')->where('queued_at', '>=', $cutoff))
                    ->orWhere(static fn ($w) => $w->where('status', 'running')->where('started_at', '>=', $cutoff));
            }))
            ->orderByDesc('id')
            ->first();
    }
}
