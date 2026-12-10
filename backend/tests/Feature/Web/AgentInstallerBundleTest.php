<?php

namespace Tests\Feature\Web;

use App\Models\AgentRelease;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class AgentInstallerBundleTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\CreatesTrustRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTrustRoot();
    }

    public function test_generated_installer_bundle_routes_are_accessible(): void
    {
        $user = $this->createUserWithPermission('jobs.write');
        $release = $this->createAgentRelease();
        $publicBaseUrl = 'http://dms.test';
        $apiBaseUrl = $publicBaseUrl.'/api/v1';

        $bundle = $this->actingAs($user)
            ->postJson('/admin/agent/releases/generate-json', [
                'release_id' => $release->id,
                'expires_hours' => 24,
                'api_base_url' => $apiBaseUrl,
                'public_base_url' => $publicBaseUrl,
                'lab_allow_http' => true, // plain-HTTP test host: these tests cover signed links, not transport
            ])
            ->assertOk()
            ->json('bundle');

        $this->assertIsArray($bundle);
        $this->assertArrayHasKey('script_url', $bundle);
        $this->assertArrayHasKey('launcher_url', $bundle);
        $this->assertArrayHasKey('download_url', $bundle);
        $this->assertArrayHasKey('cmd_script', $bundle);

        $scriptResponse = $this->get($bundle['script_url']);
        $scriptResponse->assertOk();
        $script = $scriptResponse->getContent();
        $this->assertStringContainsString('DMS_ENROLLMENT_TOKEN', $script);
        $this->assertMatchesRegularExpression('/\$DownloadUrl = "([^"]+)"/', $script);

        preg_match('/\$DownloadUrl = "([^"]+)"/', $script, $downloadMatches);
        $embeddedDownloadUrl = $downloadMatches[1] ?? '';
        $this->assertNotSame('', $embeddedDownloadUrl);

        $this->get($embeddedDownloadUrl)->assertOk();

        $launcherResponse = $this->get($bundle['launcher_url']);
        $launcherResponse->assertOk();
        $launcher = $launcherResponse->getContent();
        $this->assertStringContainsString('set "SCRIPT_URL=', $launcher);
        $this->assertStringContainsString('Invoke-WebRequest -UseBasicParsing', $launcher);
        $this->assertStringContainsString('%%2F', $launcher);
    }

    public function test_generated_installer_bundle_signatures_are_valid_for_subdirectory_public_base_url(): void
    {
        $user = $this->createUserWithPermission('jobs.write');
        $release = $this->createAgentRelease();
        $publicBaseUrl = 'http://example.test/DMS/backend/public';
        $apiBaseUrl = $publicBaseUrl.'/api/v1';

        $bundle = $this->actingAs($user)
            ->postJson('/admin/agent/releases/generate-json', [
                'release_id' => $release->id,
                'expires_hours' => 24,
                'api_base_url' => $apiBaseUrl,
                'public_base_url' => $publicBaseUrl,
                'lab_allow_http' => true, // plain-HTTP test host: these tests cover signed links, not transport
            ])
            ->assertOk()
            ->json('bundle');

        $this->assertTrue(URL::hasValidSignature(Request::create($bundle['script_url'], 'GET')));
        $this->assertTrue(URL::hasValidSignature(Request::create($bundle['launcher_url'], 'GET')));
        $this->assertTrue(URL::hasValidSignature(Request::create($bundle['download_url'], 'GET')));
        $this->assertStringContainsString('/DMS/backend/public/agent/releases/', $bundle['script_url']);
    }

    public function test_a_plain_http_server_address_is_refused_unless_the_lab_override_is_chosen(): void
    {
        $user = $this->createUserWithPermission('jobs.write');
        $release = $this->createAgentRelease();

        $refused = $this->actingAs($user)->postJson('/admin/agent/releases/generate-json', [
            'release_id' => $release->id,
            'api_base_url' => 'http://192.0.2.10:9276/api/v1',
            'public_base_url' => 'http://192.0.2.10:9276',
        ])->assertStatus(422);
        $this->assertStringContainsString('plain HTTP', (string) $refused->json('message'));
        $this->assertStringContainsString('Lab only: allow plain HTTP', (string) $refused->json('message'));

        $bundle = $this->actingAs($user)->postJson('/admin/agent/releases/generate-json', [
            'release_id' => $release->id,
            'api_base_url' => 'http://192.0.2.10:9276/api/v1',
            'public_base_url' => 'http://192.0.2.10:9276',
            'lab_allow_http' => true,
        ])->assertOk()->json('bundle');
        $this->assertTrue($bundle['lab_allow_http']);
        $this->assertStringContainsString('lab_allow_http=1', $bundle['script_url']);
        $this->assertStringContainsString('lab_allow_http=1', $bundle['cmd_script']);

        $script = $this->get($bundle['script_url'])->assertOk()->getContent();
        $this->assertStringContainsString('$LabAllowHttp = "1" -eq "1"', $script);
        $this->assertStringContainsString('SetEnvironmentVariable("DMS_ALLOW_INSECURE_HTTP", "true", "Machine")', $script);
        $this->assertStringContainsString('LAB ONLY: plain HTTP', $script);

        $this->assertDatabaseHas('audit_logs', ['action' => 'agent.release.generate_installer.web']);
    }

    public function test_an_https_server_address_needs_no_override_and_the_script_refuses_unsigned_http_changes(): void
    {
        $user = $this->createUserWithPermission('jobs.write');
        $release = $this->createAgentRelease();

        $bundle = $this->actingAs($user)->postJson('/admin/agent/releases/generate-json', [
            'release_id' => $release->id,
            'api_base_url' => 'https://dms.example.test/api/v1',
            'public_base_url' => 'https://dms.example.test',
        ])->assertOk()->json('bundle');
        $this->assertFalse($bundle['lab_allow_http']);
        $this->assertStringContainsString('lab_allow_http=0', $bundle['script_url']);

        // The flag is part of the signature: flipping it in the link breaks the signature.
        $tampered = str_replace('lab_allow_http=0', 'lab_allow_http=1', $bundle['script_url']);
        $this->assertFalse(URL::hasValidSignature(Request::create($tampered, 'GET')));
    }

    public function test_agent_installer_generation_requires_jobs_write_permission(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $release = $this->createAgentRelease();

        $this->actingAs($user)
            ->postJson('/admin/agent/releases/generate-json', [
                'release_id' => $release->id,
            ])
            ->assertForbidden();
    }

    public function test_agent_connectivity_rejects_localhost_targets(): void
    {
        $user = $this->createUserWithPermission('jobs.write');

        $this->from('/admin/agent')
            ->actingAs($user)
            ->post('/admin/agent/test-connectivity', [
                'api_base_url' => 'http://127.0.0.1/api/v1',
            ])
            ->assertRedirect('/admin/agent')
            ->assertSessionHasErrors('agent_connectivity');
    }

    public function test_agent_connectivity_accepts_this_servers_own_lan_address(): void
    {
        $user = $this->createUserWithPermission('jobs.write');
        config(['app.url' => 'http://10.20.0.5']);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['ok' => true], 200)]);

        $this->from('/admin/agent')
            ->actingAs($user)
            ->post('/admin/agent/test-connectivity', ['api_base_url' => 'http://10.20.0.5/api/v1'])
            ->assertRedirect('/admin/agent')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Connectivity test passed.');
    }

    private function createAgentRelease(): AgentRelease
    {
        $fileName = 'dms-agent-1.0.0-win-x64-abcd1234.zip';
        $storagePath = 'agent-releases/test-agent.zip';
        $contents = 'fake-agent-bundle';

        Storage::disk('local')->put($storagePath, $contents);

        return AgentRelease::query()->create([
            'id' => (string) Str::uuid(),
            'version' => '1.0.0',
            'platform' => 'win-x64',
            'file_name' => $fileName,
            'storage_path' => $storagePath,
            'size_bytes' => strlen($contents),
            'sha256' => hash('sha256', $contents),
            'notes' => null,
            'is_active' => true,
            'uploaded_by' => null,
        ]);
    }

    private function createUserWithPermission(string $permissionSlug): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Agent Operator',
            'slug' => 'agent-operator-'.Str::lower(Str::random(6)),
        ]);
        $permission = Permission::query()->firstOrCreate([
            'slug' => $permissionSlug,
        ], [
            'id' => (string) Str::uuid(),
            'name' => $permissionSlug,
        ]);

        $role->permissions()->sync([$permission->id]);
        $user->roles()->sync([$role->id]);

        return $user;
    }
}
