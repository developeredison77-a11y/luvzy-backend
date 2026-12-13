<?php

declare(strict_types=1);

namespace App\Rules;

use App\Services\Notifications\NotificationPushPayload;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A notification deep link must be on the allowlist the app opens (NotificationPushPayload::LINK_PATTERN). */
final class NotificationDeepLink implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || NotificationPushPayload::safeLink($value) === null) {
            $fail('The :attribute must be one of the app screens a notification may open.');
        }
    }
}
