<?php

namespace Tests\Feature\GroupPolicy;

use App\Services\GroupPolicy\SambaTool\ProcessSambaToolRunner;
use App\Services\GroupPolicy\SambaTool\SambaToolCommands;
use App\Services\GroupPolicy\SambaTool\SambaToolException;
use App\Services\GroupPolicy\SambaTool\SambaToolTarget;
use Tests\TestCase;

/**
 * The real runner against a stub "samba-tool" shell script that records what it was given. Linux / macOS only (the runner is
 * not used on Windows servers); skipped elsewhere.
 */
class ProcessSambaToolRunnerTest extends TestCase
{
    private string $dir;
    private string $stub;
    private const PASSWORD = 'gpo-secret-5521-zz';

    protected function setUp(): void
    {
        parent::setUp();
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('samba-tool runs only on Linux DMS servers.');
        }
        $this->dir = sys_get_temp_dir().'/dms-samba-stub-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        $this->stub = $this->dir.'/samba-tool';
        file_put_contents($this->stub, <<<'SH'
#!/bin/sh
out="$STUB_OUT"
[ -z "$out" ] && out="$(dirname "$0")/record"
: > "$out"
for a in "$@"; do printf '%s\n' "$a" >> "$out"; done
auth=""
prev=""
for a in "$@"; do [ "$prev" = "-A" ] && auth="$a"; prev="$a"; done
stat -c '%a' "$auth" > "$out.authmode" 2>/dev/null || stat -f '%Lp' "$auth" > "$out.authmode"
env > "$out.env"
case "$2" in
  fail) echo "bind failed for $(grep password "$auth")" >&2; exit 1 ;;
  create) echo "GPO 'x' created as {AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE}" ;;
esac
exit 0
SH);
        chmod($this->stub, 0700);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            array_map('unlink', glob($this->dir.'/*') ?: []);
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    private function target(): SambaToolTarget
    {
        return new SambaToolTarget('dc1.dmslab.example', 'DMSLAB', 'dmslab.example', 'dms-gpo', self::PASSWORD, $this->stub, 30);
    }

    public function test_arguments_auth_file_and_clean_up(): void
    {
        $result = (new ProcessSambaToolRunner)->run($this->target(), SambaToolCommands::create('Exam mode'));
        $this->assertStringContainsString('{AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE}', $result->stdout);

        $argv = file($this->dir.'/record', FILE_IGNORE_NEW_LINES);
        $this->assertSame(['gpo', 'create', '-H', 'ldap://dc1.dmslab.example', '-A'], array_slice($argv, 0, 5));
        $this->assertSame(['--', 'Exam mode'], array_slice($argv, -2));
        $this->assertContains('--use-kerberos=off', $argv);
        $this->assertStringNotContainsString(self::PASSWORD, implode(' ', $argv));
        $this->assertSame('600', trim((string) file_get_contents($this->dir.'/record.authmode')));
        $this->assertStringNotContainsString('APP_KEY', (string) file_get_contents($this->dir.'/record.env'));
        $workdir = dirname($argv[5]);
        $this->assertDirectoryDoesNotExist($workdir);
    }

    public function test_a_failure_is_scrubbed_and_still_cleans_up(): void
    {
        try {
            (new ProcessSambaToolRunner)->run($this->target(), new \App\Services\GroupPolicy\SambaTool\SambaToolInvocation('fail'));
            $this->fail('no exception');
        } catch (SambaToolException $e) {
            $this->assertStringNotContainsString(self::PASSWORD, $e->getMessage());
            $this->assertStringContainsString('********', $e->getMessage());
        }
        $argv = file($this->dir.'/record', FILE_IGNORE_NEW_LINES);
        $this->assertDirectoryDoesNotExist(dirname($argv[5]));
    }

    public function test_line_breaks_in_connection_values_are_refused(): void
    {
        $this->expectException(SambaToolException::class);
        (new ProcessSambaToolRunner)->run(new SambaToolTarget('dc1', "DMSLAB\nrealm = evil", 'dmslab.example', 'dms-gpo', self::PASSWORD, $this->stub, 30), SambaToolCommands::create('X'));
    }
}
