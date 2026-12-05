<?php

namespace App\Services\Protection\Queries;

/**
 * Builds the pattern for a portable, case-insensitive "contains" search:
 *
 *     ->whereRaw("LOWER(devices.hostname) LIKE ? ESCAPE '!'", [Like::contains($term)])
 *
 * LIKE is case-insensitive on SQLite and MySQL but case-sensitive on PostgreSQL (the production database), so the
 * column is lower-cased and the pattern is lower-cased here. "!" is the escape character because, unlike a
 * backslash, it needs no special handling on any of the three databases; %, _ and ! in the term are matched
 * literally.
 */
final class Like
{
    public static function contains(string $term): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($term))).'%';
    }
}
