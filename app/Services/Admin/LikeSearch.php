<?php

declare(strict_types=1);

namespace App\Services\Admin;

use Illuminate\Database\Eloquent\Builder;

/**
 * Wildcard-safe substring search that behaves the same on MySQL and SQLite: `%`, `_` and the escape character
 * itself in the term are matched literally. `!` is the escape character because a backslash is itself an escape
 * inside MySQL string literals but not in SQLite. Column names are code constants, never request input.
 */
final class LikeSearch
{
    public static function pattern(string $term): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
    }

    /**
     * @param  Builder<*>  $query
     * @return Builder<*>
     */
    public static function where(Builder $query, string $column, string $term, bool $or = false): Builder
    {
        return $query->{$or ? 'orWhereRaw' : 'whereRaw'}("{$column} LIKE ? ESCAPE '!'", [self::pattern($term)]);
    }
}
