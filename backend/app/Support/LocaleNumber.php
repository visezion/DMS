<?php

namespace App\Support;

/**
 * Numbers for pages: the decimal comma and the dot for thousands in Turkish (68,50), the dot and the comma in English (68.50).
 * One helper so a score reads the same in every table and card of a page.
 */
final class LocaleNumber
{
    public static function format(float|int|string|null $value, int $decimals = 0, ?string $locale = null): string
    {
        $tr = LocaleManager::normalize($locale ?? app()->getLocale()) === 'tr';

        return number_format((float) $value, $decimals, $tr ? ',' : '.', $tr ? '.' : ',');
    }

    /** A ratio such as 0.667 as a percentage in the locale ("%66,7" in Turkish, "66.7%" in English). */
    public static function percent(float|int|string|null $ratio, int $decimals = 0, ?string $locale = null): string
    {
        $n = self::format(((float) $ratio) * 100, $decimals, $locale);

        return LocaleManager::normalize($locale ?? app()->getLocale()) === 'tr' ? '%'.$n : $n.'%';
    }
}
