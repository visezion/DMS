<?php

namespace Tests\Feature\Web;

use App\Models\AgentRelease;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentBuildService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Agent Delivery, Build and Register (failed on a new Windows server with "error 8009001d" and on Linux with NETSDK1151).
 */
class AgentAutoBuildTest extends TestCase
{
    use RefreshDatabase;

    public function test_windows_build_environment_keeps_system_root_and_drops_dashboard_secrets(): void
    {
        $service = new class extends AgentBuildService
        {
            public function env(): array
            {
                return $this->windowsEnvironment();
            }
        };

        putenv('DMS_BUILD_TEST_SECRET=topsecret');
        putenv('SystemRoot=C:\\Windows');
        $_SERVER['DMS_BUILD_TEST_SECRET'] = 'topsecret';
        try {
            $env = $service->env();
        } finally {
            putenv('DMS_BUILD_TEST_SECRET');
            unset($_SERVER['DMS_BUILD_TEST_SECRET']);
        }

        // PowerShell cannot start without SystemRoot; the dashboard's own variables never reach the build.
        $this->assertSame('C:\\Windows', $env['SystemRoot']);
        $this->assertFalse($env['DMS_BUILD_TEST_SECRET']);
        foreach ($env as $value) {
            $this->assertNotSame('topsecret', $value);
        }
    }

    public function test_build_is_always_self_contained_and_an_unticked_activate_box_keeps_the_release_inactive(): void
    {
        $active = $this->release('1.0.0', true);
        $calls = [];
        $this->fakeBuilder($calls);

        $this->actingAs($this->admin())
            ->post(route('admin.agent.releases.autobuild'), ['version' => '1.15.10', 'runtime' => 'win-x64', 'self_contained' => '0'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');

        $this->assertSame([['1.15.10', 'win-x64']], $calls);
        $built = AgentRelease::query()->where('version', '1.15.10')->firstOrFail();
        $this->assertFalse((bool) $built->is_active);
        $this->assertTrue((bool) $active->fresh()->is_active);
    }

    public function test_a_ticked_activate_box_makes_the_build_the_only_active_release(): void
    {
        $old = $this->release('1.0.0', true);
        $calls = [];
        $this->fakeBuilder($calls);

        $this->actingAs($this->admin())
            ->post(route('admin.agent.releases.autobuild'), ['version' => '1.15.10', 'activate_after_build' => '1'])
            ->assertSessionHasNoErrors();

        $this->assertTrue((bool) AgentRelease::query()->where('version', '1.15.10')->value('is_active'));
        $this->assertFalse((bool) $old->fresh()->is_active);
    }

    public function test_activating_the_release_that_is_already_active_keeps_it_active(): void
    {
        $release = $this->release('1.0.0', true);
        $other = $this->release('0.9.0', false);
        $admin = $this->admin();

        // A double click, a stale page or two admins: it used to leave no release active.
        $this->actingAs($admin)->post(route('admin.agent.releases.activate', $release->id))->assertSessionHas('status');
        $this->actingAs($admin)->post(route('admin.agent.releases.activate', $release->id))->assertSessionHas('status');

        $this->assertTrue((bool) $release->fresh()->is_active);
        $this->assertFalse((bool) $other->fresh()->is_active);
    }

    public function test_build_form_has_no_framework_dependent_option(): void
    {
        $this->actingAs($this->admin())->get(route('admin.agent'))
            ->assertOk()
            ->assertDontSee('name="self_contained"', false)
            ->assertSee('always built self-contained');
    }

    private function fakeBuilder(array &$calls): void
    {
        $zip = storage_path('app/agent-releases/builds/dms-agent-test-'.Str::random(6).'.zip');
        @mkdir(dirname($zip), 0775, true);
        file_put_contents($zip, 'zipdata');
        $this->beforeApplicationDestroyed(fn () => @unlink($zip));

        $this->app->instance(AgentBuildService::class, new class($zip, $calls) extends AgentBuildService
        {
            public function __construct(private string $zip, private array &$calls)
            {
            }

            public function build(string $version, string $runtime = 'win-x64'): array
            {
                $this->calls[] = [$version, $runtime];

                return [
                    'zip_name' => basename($this->zip), 'zip_full_path' => $this->zip, 'size_bytes' => 7,
                    'sha256' => hash('sha256', 'zipdata'), 'log' => 'ok', 'source_commit' => null, 'source_dirty' => null,
                    'source_warning' => null, 'source_summary' => 'Agent source: test', 'backend_commit' => null,
                ];
            }
        });
    }

    private function release(string $version, bool $active): AgentRelease
    {
        return AgentRelease::query()->create([
            'id' => (string) Str::uuid(), 'version' => $version, 'platform' => 'windows-x64',
            'file_name' => 'dms-agent-'.$version.'.zip', 'storage_path' => 'agent-releases/dms-agent-'.$version.'.zip',
            'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'notes' => null, 'is_active' => $active, 'uploaded_by' => null,
        ]);
    }

    public function test_an_uploaded_release_needs_a_version_number_the_agent_can_report(): void
    {
        $this->actingAs($this->admin());
        $file = \Illuminate\Http\UploadedFile::fake()->create('dms-agent.zip', 5, 'application/zip');

        $this->post(route('admin.agent.releases.upload'), ['version' => 'latest', 'installer' => $file])
            ->assertSessionHasErrors('version');
        $this->assertSame(0, AgentRelease::query()->count());
    }

    private function admin(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'Agent Admin', 'slug' => 'agent-admin-'.Str::lower(Str::random(6))]);
        $ids = collect(['platform.admin', 'jobs.write', 'jobs.read'])->map(fn (string $slug) => Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['id' => (string) Str::uuid(), 'name' => $slug]
        )->id);
        $role->permissions()->sync($ids->all());
        $user->roles()->sync([$role->id]);

        return $user;
    }
}
