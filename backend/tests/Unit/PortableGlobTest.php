<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * GLOB_BRACE is not defined by PHP built against musl (the Alpine-based server image). Code using it passes every test on
 * Windows and glibc and then fails on the server with "Undefined constant GLOB_BRACE" (agent code signing, 2026-12-14).
 */
class PortableGlobTest extends TestCase
{
    public function test_no_application_code_uses_glob_brace(): void
    {
        $root = dirname(__DIR__, 2);
        $hits = [];
        foreach (['app', 'config', 'routes', 'database', 'bootstrap'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.DIRECTORY_SEPARATOR.$dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'GLOB_BRACE')) {
                    $hits[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
        $this->assertSame([], $hits, 'GLOB_BRACE does not exist on Alpine (musl); list the directory with scandir instead.');
    }
}
