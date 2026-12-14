<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** @var array<string,array{0:mixed,1:mixed,2:string|false}> */
    private array $originalEnv = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Pages must render without built frontend assets (CI never runs `npm run build`).
        $this->withoutVite();

        // Key files made by a test (the code-signing key that `dms:trust-root ensure` creates, PKI keys) never go to the real storage folder.
        config(['dms.pki.dir' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-test-pki-'.getmypid()]);
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $name => [$env, $server, $put]) {
            $this->writeEnv($name, $env, $server, $put);
        }
        $this->originalEnv = [];

        parent::tearDown();
    }

    /**
     * Sets (or with null removes) an environment variable for this test. env() reads $_ENV and $_SERVER before getenv(),
     * so putenv() alone loses against values loaded from .env (CI copies .env.example). Restored after the test.
     */
    protected function setEnv(string $name, ?string $value): void
    {
        $this->originalEnv[$name] ??= [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
        $this->writeEnv($name, $value, $value, $value ?? false);
    }

    private function writeEnv(string $name, mixed $env, mixed $server, string|false $put): void
    {
        if ($env === null) {
            unset($_ENV[$name]);
        } else {
            $_ENV[$name] = $env;
        }
        if ($server === null) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $server;
        }
        putenv($put === false ? $name : $name.'='.$put);
    }
}
