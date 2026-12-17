<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Support;

use Carbon\CarbonImmutable;

final readonly class SyncContext
{
    public function __construct(
        public string $provider,
        public ProviderSettings $settings,
        public int $syncLogId,
        public string $trigger,
        public CarbonImmutable $deadline,
        public ?int $days = null,
    ) {}

    /** Context whose deadline is now plus the configured time budget. */
    public static function start(string $provider, ProviderSettings $settings, int $syncLogId, string $trigger, ?int $days = null): self
    {
        $budget = max(5, (int) config('accounts_analytics.sync_time_budget_seconds', 45));

        return new self($provider, $settings, $syncLogId, $trigger, CarbonImmutable::now()->addSeconds($budget), $days);
    }

    public function hasTimeLeft(): bool
    {
        return CarbonImmutable::now()->lessThan($this->deadline);
    }
}
