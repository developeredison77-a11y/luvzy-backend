<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A Google Play app page: https, host exactly play.google.com, path /store/apps/details, and an `id` that is a valid package id. */
final class PlayStoreUrl implements ValidationRule
{
    public const PACKAGE_ID_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/';

    /** The package id of a valid Play Store URL, or null when the URL is not one. */
    public static function packageId(mixed $url): ?string
    {
        if (! is_string($url) || $url === '' || preg_match('/[\s\x00-\x1f\\\\<>"\'`]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false
            || ($parts['scheme'] ?? null) !== 'https'
            || ($parts['host'] ?? null) !== 'play.google.com'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || ($parts['path'] ?? null) !== '/store/apps/details') {
            return null;
        }
        parse_str($parts['query'] ?? '', $query);
        $id = $query['id'] ?? null;

        return is_string($id) && preg_match(self::PACKAGE_ID_PATTERN, $id) === 1 ? $id : null;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (self::packageId($value) === null) {
            $fail('The :attribute must be a Google Play app link: https://play.google.com/store/apps/details?id=your.package.id');
        }
    }
}
