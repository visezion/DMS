<?php

namespace Tests\Feature\Agent;

use App\Models\AgentRelease;
use App\Services\AgentBuildService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgentBuildSourceCommitTest extends TestCase
{
    use RefreshDatabase;

    private function fake(?string $agent, ?string $backend, ?bool $dirty = false): AgentBuildService
    {
        return new class($agent, $backend, $dirty) extends AgentBuildService
        {
            public function __construct(private ?string $agent, private ?string $backend, private ?bool $dirty)
            {
            }

            protected function gitHead(string $path): ?string
            {
                return $path === base_path() ? $this->backend : $this->agent;
            }

            protected function gitDirty(string $path): ?bool
            {
                return $this->dirty;
            }
        };
    }

    public function test_describe_source_records_commit_dirty_flag_and_warns_on_mismatch(): void
    {
        $a = str_repeat('a', 40);
        $b = str_repeat('b', 40);

        $info = $this->fake($a, $b, true)->describeSource(sys_get_temp_dir());
        $this->assertSame($a, $info['commit']);
        $this->assertTrue($info['dirty']);
        $this->assertStringContainsString($a, $info['summary']);
        $this->assertStringContainsString('DIRTY', $info['summary']);
        $this->assertNotNull($info['warning']);

        $same = $this->fake($a, $a, false)->describeSource(sys_get_temp_dir());
        $this->assertNull($same['warning']);
        $this->assertStringNotContainsString('DIRTY', $same['summary']);

        $noGit = $this->fake(null, $b)->describeSource(sys_get_temp_dir());
        $this->assertNull($noGit['commit']);
        $this->assertNull($noGit['warning']);
    }

    public function test_release_note_carries_short_commit_and_dirty_marker(): void
    {
        $note = AgentBuildService::releaseNote('Built', ['source_commit' => str_repeat('c', 40), 'source_dirty' => true, 'source_warning' => 'x']);
        $this->assertStringContainsString(str_repeat('c', 12), $note);
        $this->assertStringContainsString('(dirty)', $note);
        $this->assertLessThan(255, strlen($note));
        $this->assertStringContainsString('unknown', AgentBuildService::releaseNote('Built', []));
    }

    public function test_cli_build_prints_source_commit_and_warning_and_stores_it_in_release_notes(): void
    {
        $zip = storage_path('app/agent-releases/builds/dms-agent-9.9.9-win-x64-test.zip');
        @mkdir(dirname($zip), 0775, true);
        file_put_contents($zip, 'zipdata');

        $a = str_repeat('a', 40);
        $fake = new class($zip, $a) extends AgentBuildService
        {
            public function __construct(private string $zip, private string $a)
            {
            }

            public function build(string $version, string $runtime = 'win-x64', bool $selfContained = true): array
            {
                return [
                    'zip_name' => basename($this->zip), 'zip_full_path' => $this->zip, 'size_bytes' => 7,
                    'sha256' => hash('sha256', 'zipdata'), 'log' => 'ok',
                    'source_commit' => $this->a, 'source_dirty' => true,
                    'source_warning' => 'agent source differs from backend HEAD', 'source_summary' => 'Agent source: x @ '.$this->a,
                    'backend_commit' => str_repeat('b', 40),
                ];
            }
        };
        $this->app->instance(AgentBuildService::class, $fake);

        try {
            $this->artisan('dms:agent:release', ['action' => 'build', 'version' => '9.9.9'])
                ->expectsOutputToContain($a)
                ->expectsOutputToContain('differs from backend HEAD')
                ->assertSuccessful();

            $release = AgentRelease::query()->where('version', '9.9.9')->firstOrFail();
            $this->assertStringContainsString(substr($a, 0, 12), (string) $release->notes);
            $this->assertStringContainsString('(dirty)', (string) $release->notes);
        } finally {
            @unlink($zip);
        }
    }
}
