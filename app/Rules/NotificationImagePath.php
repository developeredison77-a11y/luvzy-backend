<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Storage;

/** A notification image is a file this API stored: `notification-images/<name>.(jpg|png|webp)` on the public disk. */
final class NotificationImagePath implements ValidationRule
{
    public const DIRECTORY = 'notification-images';

    public const PATTERN = '#^notification-images/[A-Za-z0-9_-]+\.(jpg|png|webp)$#';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match(self::PATTERN, $value) !== 1 || ! Storage::disk('public')->exists($value)) {
            $fail('The :attribute must be an image uploaded for notifications.');
        }
    }
}
