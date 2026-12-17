<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Support;

use App\Services\Admin\AccountsAnalytics\AlertService;

/** The `{provider}:sync_failed` alert, shared by every provider: opens after repeated failures, closes on success. */
final class SyncFailureAlerts
{
    public const RULE = 'sync_failed';

    public const WARNING_AT = 2;

    public const CRITICAL_AT = 5;

    public function __construct(private readonly AlertService $alerts) {}

    public function evaluate(string $provider, string $label, ProviderSettings $settings): void
    {
        $key = $provider.':'.self::RULE;
        $failures = $settings->consecutiveFailures;

        if ($failures >= self::WARNING_AT) {
            $this->alerts->raise(
                $provider,
                self::RULE,
                $key,
                $failures >= self::CRITICAL_AT ? 'critical' : 'warning',
                $label.' sync is failing',
                sprintf('The last %d %s syncs failed%s.', $failures, $label, $settings->lastErrorCode === null ? '' : ' ('.$settings->lastErrorCode.')'),
                ['consecutive_failures' => $failures],
            );

            return;
        }

        if ($failures === 0) {
            $this->alerts->resolve($key);
        }
    }
}
