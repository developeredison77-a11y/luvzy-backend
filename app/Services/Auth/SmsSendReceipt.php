<?php

declare(strict_types=1);

namespace App\Services\Auth;

/** What a provider told us about one send. Every field is optional: a bare success body yields only the provider. */
final readonly class SmsSendReceipt
{
    public function __construct(
        public string $provider,
        public ?string $requestId = null,
        public ?float $cost = null,
        public ?string $currency = null,
        public ?int $httpStatus = null,
        public ?string $providerStatus = null,
        public ?string $providerMessage = null,
    ) {}

    public static function none(string $provider): self
    {
        return new self($provider);
    }
}
