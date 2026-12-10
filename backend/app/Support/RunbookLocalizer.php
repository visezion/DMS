<?php

namespace App\Support;

/**
 * The embedded runbooks on the docs page are Markdown files in docs/. For a non-English page this puts the Turkish text
 * (lang/{locale}/runbooks.php) in place of the English line before the Markdown is rendered: headings, short steps and a
 * summary paragraph under each title are translated; a line without an entry (long technical explanations) stays English
 * and the page says so. Code blocks, commands, file names and `inline code` are never changed.
 */
final class RunbookLocalizer
{
    /** @var array<string, array<string,string>> */
    private static array $dictionaries = [];

    public static function localize(string $markdown, string $locale): string
    {
        $dictionary = self::dictionary($locale);
        if ($dictionary === []) {
            return $markdown;
        }

        $out = [];
        $fence = false;
        $summaryDone = false;
        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            if (str_starts_with(ltrim($line), '```')) {
                $fence = ! $fence;
                $out[] = $line;

                continue;
            }
            if ($fence || trim($line) === '' || ! preg_match('/^(\s*(?:#{1,6}\s+|[-*]\s+(?:\[[ xX]\]\s+)?|\d+[.)]\s+)?)(.*?)\s*$/u', $line, $m)) {
                $out[] = $line;

                continue;
            }
            [, $prefix, $text] = $m;
            $translated = $dictionary[$text] ?? null;
            $out[] = $translated === null ? $line : $prefix.$translated;

            // The first "# Title" gets its Turkish summary paragraph.
            if (! $summaryDone && preg_match('/^#\s/', $prefix) === 1) {
                $summaryDone = true;
                $summary = $dictionary['summary:'.$text] ?? null;
                if ($summary !== null) {
                    $out[] = '';
                    $out[] = $summary;
                }
            }
        }

        return implode("\n", $out);
    }

    /** @return array<string,string> */
    private static function dictionary(string $locale): array
    {
        $locale = LocaleManager::normalize($locale);
        if ($locale === 'en') {
            return [];
        }
        if (! isset(self::$dictionaries[$locale])) {
            $file = lang_path($locale.DIRECTORY_SEPARATOR.'runbooks.php');
            $data = is_file($file) ? require $file : [];
            self::$dictionaries[$locale] = is_array($data) ? $data : [];
        }

        return self::$dictionaries[$locale];
    }
}
