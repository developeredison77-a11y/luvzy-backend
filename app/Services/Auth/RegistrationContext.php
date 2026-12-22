<?php

declare(strict_types=1);

namespace App\Services\Auth;

/** Request facts the sign-up needs besides the form data: the caller's IP and the phone-verification challenge. */
final readonly class RegistrationContext
{
    public function __construct(public ?string $ip, public string $challengeId) {}
}
