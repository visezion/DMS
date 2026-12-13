<?php

namespace Tests\Feature\Web;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * The Turkish runtime translator rewrites visible text, including the text of an <option>. An option without a
 * value attribute submits its text, so in Turkish it would submit the translated word instead of the real value
 * (found in the GUI test: a dynamic directory group rule could not be saved in Turkish). Every option must carry
 * an explicit value.
 */
class SelectOptionValueTest extends TestCase
{
    public function test_every_option_in_the_views_has_a_value_attribute(): void
    {
        $missing = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views')));
        foreach ($files as $file) {
            if (! str_ends_with((string) $file, '.php')) {
                continue;
            }
            $source = (string) file_get_contents((string) $file);
            if (! preg_match_all('/<option\b([^>]*)>/s', $source, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($matches[1] as [$attributes, $offset]) {
                if (preg_match('/\bvalue\s*=/', $attributes) || str_contains($attributes, '$attributes')) {
                    continue;
                }
                $line = substr_count(substr($source, 0, $offset), "\n") + 1;
                $missing[] = str_replace(resource_path('views').DIRECTORY_SEPARATOR, '', (string) $file).':'.$line;
            }
        }

        $this->assertSame([], $missing, 'Give these <option> tags a value attribute.');
    }
}
