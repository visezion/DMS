<?php

namespace App\Support\Admin;

/**
 * A package version for display: "v1.2.3" for a number, the bare word for "latest" ("vlatest" read like a typo).
 */
final class PackageVersionLabel
{
    public static function format(?string $version): string
    {
        $version = trim((string) $version);
        if ($version === '') {
            return '-';
        }

        return ctype_digit($version[0]) ? 'v'.$version : $version;
    }

    /** True when the label is a plain word ("latest") that the page translator may translate. */
    public static function isWord(?string $version): bool
    {
        $version = trim((string) $version);

        return $version === '' || ! ctype_digit($version[0]);
    }
}
