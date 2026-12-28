<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\UgcTextGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Member-written text must pass UgcTextGuard. Non-strings are left to the `string` rule. */
final class SafeMemberText implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $violation = is_string($value) ? UgcTextGuard::violation($value) : null;
        if ($violation !== null) {
            $fail($violation)->translate();
        }
    }
}
