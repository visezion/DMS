<?php

namespace App\Support\Icons;

/**
 * The dashboard icon set: Lucide (ISC licence), copied into resources/icons/lucide so nothing is fetched at runtime and no
 * npm build is needed. Used by <x-icon name="..."/>. See resources/icons/LICENSE-lucide.txt and THIRD-PARTY-NOTICES.md.
 *
 * Only the markup between <svg> and </svg> is kept; the component supplies the svg wrapper (size, stroke, aria-hidden).
 */
final class Icons
{
    public const FALLBACK = 'circle-dashed';

    /** @var array<string,string> */
    private static array $cache = [];

    public static function path(): string
    {
        return resource_path('icons'.DIRECTORY_SEPARATOR.'lucide');
    }

    public static function exists(string $name): bool
    {
        return preg_match('/^[a-z0-9-]+$/', $name) === 1 && is_file(self::path().DIRECTORY_SEPARATOR.$name.'.svg');
    }

    /** @return list<string> */
    public static function names(): array
    {
        $names = [];
        foreach (glob(self::path().DIRECTORY_SEPARATOR.'*.svg') ?: [] as $file) {
            $names[] = basename($file, '.svg');
        }
        sort($names);

        return $names;
    }

    /** The inner SVG markup of an icon; the fallback icon when the name is unknown. */
    public static function inner(string $name): string
    {
        if (! self::exists($name)) {
            $name = self::FALLBACK;
        }

        return self::$cache[$name] ??= self::load($name);
    }

    private static function load(string $name): string
    {
        $svg = (string) @file_get_contents(self::path().DIRECTORY_SEPARATOR.$name.'.svg');
        $svg = preg_replace('/<!--.*?-->/s', '', $svg) ?? $svg;
        if (preg_match('/<svg\b[^>]*>(.*)<\/svg>/s', $svg, $m) !== 1) {
            return '';
        }

        return trim(preg_replace('/\s+/', ' ', $m[1]) ?? $m[1]);
    }
}
