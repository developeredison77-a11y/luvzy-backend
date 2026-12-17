<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Support;

use Carbon\CarbonImmutable;

final readonly class ProviderSettings
{
    /**
     * @param  array<string, mixed>  $config  Defaults merged with the stored overrides.
     * @param  array<string, mixed>  $state
     */
    public function __construct(
        public string $provider,
        public bool $enabled,
        public array $config,
        public array $state,
        public ?CarbonImmutable $lastAttemptAt,
        public ?CarbonImmutable $lastSuccessAt,
        public ?string $lastErrorCode,
        public ?string $lastErrorMessage,
        public int $consecutiveFailures,
        public ?CarbonImmutable $updatedAt,
        public ?string $updatedBy,
    ) {}

    /** The ProviderSettingsProps shape. Only non-secret config is ever stored, so nothing is filtered out here. */
    /** @return array{enabled: bool, config: array<string, mixed>, updatedAt: string|null, updatedBy: string|null} */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'config' => $this->config,
            'updatedAt' => $this->updatedAt?->toIso8601String(),
            'updatedBy' => $this->updatedBy,
        ];
    }
}
