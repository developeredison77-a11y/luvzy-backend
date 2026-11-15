<?php

declare(strict_types=1);

namespace App\Support\Auth;

final class PhoneNumber
{
    public static function fingerprint(string $e164): string
    {
        return hash_hmac('sha256', $e164, (string) config('app.key'));
    }
}
