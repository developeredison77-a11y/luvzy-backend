<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Support;

use RuntimeException;

/** A provider sync failed. The message is safe to store and show: it never holds a key, token or response body. */
class ProviderSyncException extends RuntimeException
{
    public function __construct(
        private readonly string $errorCode,
        string $safeMessage,
        private readonly bool $transient = false,
        private readonly ?int $retryAfter = null,
    ) {
        parent::__construct($safeMessage);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function transient(): bool
    {
        return $this->transient;
    }

    public function retryAfter(): ?int
    {
        return $this->retryAfter;
    }
}
