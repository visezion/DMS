<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * env() returns only its default once a production server caches its configuration (php artisan config:cache, which
 * dmsctl runs). Settings must be read in config/*.php and used through config(). This found the agent backend address
 * that every Docker install showed as "not running".
 */
class NoEnvOutsideConfigTest extends TestCase
{
    public function test_application_code_reads_settings_through_config_not_env(): void
    {
        $root = dirname(__DIR__, 2);
        $offenders = [];
        foreach (['app', 'resources/views', 'routes'] as $dir) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (! str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }
                foreach (file($file->getPathname()) ?: [] as $n => $line) {
                    // env('NAME' as a function call; getenv(), ->env() and ::env() are something else.
                    if (preg_match('/(?<![A-Za-z_>:$])env\(\s*[\'"][A-Z0-9_]+[\'"]/', $line) === 1) {
                        $offenders[] = substr($file->getPathname(), strlen($root) + 1).':'.($n + 1);
                    }
                }
            }
        }

        $this->assertSame([], $offenders, 'Read these settings in config/*.php and use config() instead of env().');
    }
}
