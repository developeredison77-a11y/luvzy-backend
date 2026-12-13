<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * Hook for a human / device check (Play Integrity, Turnstile, reCAPTCHA) once the owner adds one. While a phone is under
 * the soft brake (many wrong codes across requesters) a request that passes this check skips the verification interval.
 * Bind a subclass in a service provider and set `auth.otp_human_check_provider`; with no provider it never passes.
 */
class OtpHumanCheck
{
    public function passes(): bool
    {
        return false;
    }
}
