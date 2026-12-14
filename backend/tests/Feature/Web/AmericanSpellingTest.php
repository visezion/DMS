<?php

namespace Tests\Feature\Web;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * The dashboard is written in US English. This scans the text a person can read (Blade views, page help, lang/en and the string
 * literals of app/) for British spellings so the mix cannot come back. Identifiers (variables, routes, array keys, columns,
 * status codes) are never text: a word glued to _ - . $ or written alone in quotes in lower case is data and is skipped.
 */
class AmericanSpellingTest extends TestCase
{
    /** Pattern => the American form. The pattern is matched on whole words only. */
    private const BRITISH = [
        'organis(?:e|ed|es|ing|ation|ations|ational)' => 'organiz...',
        'licenc(?:e|es|ed|ing)' => 'licens...',
        'colour(?:s|ed|ing|ful|less)?' => 'color...',
        'behaviour(?:s|al)?' => 'behavior...',
        'favourite(?:s)?' => 'favorite',
        'centre(?:s|d)?' => 'center...',
        'catalogue(?:s|d)?' => 'catalog...',
        'analys(?:e|ed|es|ing)' => 'analyz...',
        'enrolment(?:s)?' => 'enrollment',
        'gre(?:y|ys|yed|yer|yish)' => 'gray...',
        'cancell(?:ed|ing)' => 'cancel(ed|ing) with one l',
        '(?:summar|normal|initial|serial|capital|recogn|synchron|author|sanit|parenthes|neutral|final|minim|custom|priorit|optim|memo|util|visual|standard|personal|emphas|maxim|special|central|virtual|real|legal|formal|general|moder|harmon|item|mobil|digit|stabil|local|categor)is(?:e|ed|es|ing|ation|ations|er|ers)' => '...ize',
        'unrecognised' => 'unrecognized',
    ];

    /** Files that keep the words on purpose (release history is written once and not rewritten). */
    private const SKIP_FILES = [
        'resources/views/admin/docs/changelog-entries.blade.php',
    ];

    /**
     * Exact strings that are data or identifiers although they look like text. Keep this list short and give a reason.
     *
     * @var array<string,string>
     */
    private const ALLOWED_STRINGS = [
        // 'the exact string' => 'why it stays',
    ];

    public function test_user_visible_text_uses_american_spelling(): void
    {
        $found = [];
        foreach ($this->files() as $path => $kind) {
            $rel = str_replace('\\', '/', substr($path, strlen(base_path()) + 1));
            if (in_array($rel, self::SKIP_FILES, true)) {
                continue;
            }
            $source = (string) file_get_contents($path);
            if ($kind === 'blade') {
                $this->scan($rel, $source, $found, false);

                continue;
            }
            foreach (token_get_all($source) as $token) {
                if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) {
                    $literal = $token[1];
                    $inner = trim($literal, '\'"');
                    // 'licence', 'cancelled: why', 'organisation_name' ...: codes and stored values, not sentences
                    if (preg_match('/^[a-z0-9_.:\-]+$/', $inner) || str_starts_with($inner, 'cancelled')) {
                        continue;
                    }
                    $this->scan($rel, $literal, $found, true);
                }
            }
        }

        $this->assertSame([], $found, "British spelling in user-visible text:\n".implode("\n", array_slice($found, 0, 60)));
    }

    public function test_the_guard_itself_catches_british_words_and_ignores_identifiers(): void
    {
        $found = [];
        $this->scan('x', '<p>Your organisation licence expires. Colours and behaviour; cancelled.</p>', $found, false);
        $this->assertGreaterThanOrEqual(5, count($found));

        $found = [];
        $this->scan('x', "<a href=\"{{ route('admin.assets.licences') }}\" data-licence class=\"grey\">{{ \$licenceStatus['licence'] }} organisation-styles</a>", $found, false);
        $this->assertSame([], $found, 'routes, data attributes, variables, array keys and class names are identifiers');
    }

    /** @return iterable<string,string> absolute path => 'blade' or 'php' */
    private function files(): iterable
    {
        foreach (['resources/views' => 'blade', 'resources/page-help' => 'php', 'lang/en' => 'php', 'app' => 'php'] as $dir => $kind) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($dir), FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $name = $file->getFilename();
                if ($kind === 'blade' ? str_ends_with($name, '.blade.php') : str_ends_with($name, '.php')) {
                    yield $file->getPathname() => $kind;
                }
            }
        }
    }

    /** @param list<string> $found */
    private function scan(string $file, string $text, array &$found, bool $phpLiteral): void
    {
        foreach (self::BRITISH as $pattern => $american) {
            $re = '/([\'"]?)(?<![\w$\-.\/@#])(?<!->)(?<!::)(?:'.$pattern.')(?![\w\-(@])(?!::)([\'"]?)/i';
            if (! preg_match_all($re, $text, $matches, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($matches as $m) {
                $word = trim($m[0], '\'"');
                if ($m[1] !== '' && $m[1] === $m[2] && $word === strtolower($word)) {
                    continue; // 'licence' on its own in quotes: an array key, status code or class name
                }
                if (isset(self::ALLOWED_STRINGS[$word])) {
                    continue;
                }
                $found[] = $file.': '.$word.' (use '.$american.')';
            }
        }
    }
}
