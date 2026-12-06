<?php

declare(strict_types=1);

namespace App\Support;

final class DevHost
{
    /** True only when APP_URL points at a development host (localhost, loopback, *.test, *.localhost). */
    public static function appUrlIsDevHost(): bool
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return false;
        }
        $host = strtolower(trim($host, '[]'));

        return in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.localhost');
    }
}
