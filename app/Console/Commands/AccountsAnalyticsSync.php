<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsSettingsService;
use App\Services\Admin\AccountsAnalytics\AccountsAnalyticsSyncService;
use App\Services\Admin\AccountsAnalytics\ProviderRegistry;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSyncException;
use Illuminate\Console\Command;

final class AccountsAnalyticsSync extends Command
{
    protected $signature = 'accounts-analytics:sync {provider? : agora, razorpay or apitxt (default: every enabled provider)} {--days= : Re-sync this many recent days}';

    protected $description = 'Queue a read-only sync of provider usage and payment analytics.';

    public function handle(ProviderRegistry $registry, AccountsAnalyticsSyncService $sync, AccountsAnalyticsSettingsService $settings): int
    {
        $days = $this->option('days');
        if ($days !== null && (! ctype_digit((string) $days) || (int) $days < 1 || (int) $days > 120)) {
            $this->error('--days must be a whole number from 1 to 120.');

            return self::FAILURE;
        }

        $name = $this->argument('provider');
        if ($name !== null && ! $registry->has((string) $name)) {
            $this->error('Unknown provider "'.$name.'". Known: '.implode(', ', $registry->keys()).'.');

            return self::FAILURE;
        }
        $keys = $name !== null ? [(string) $name] : array_values(array_filter($registry->keys(), static fn (string $key): bool => $settings->for($key)->enabled));

        foreach ($keys as $key) {
            try {
                $result = $sync->request($key, 'scheduled', null, $days === null ? null : (int) $days);
                $this->line($result['alreadyRunning']
                    ? "{$key}: a sync is already running (log #{$result['log']->id})."
                    : "{$key}: sync queued (log #{$result['log']->id}).");
            } catch (ProviderSyncException $e) {
                $this->line("{$key}: skipped ({$e->errorCode()}) {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
