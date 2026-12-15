<?php

namespace Tests\Feature\Agent;

use App\Models\AgentRelease;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Agent\InstallerTls;
use App\Services\Packages\PackageDeliveryService;
use App\Services\Pki\PkiService;
use App\Services\Settings\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Agent install commands over HTTPS with the DMS internal CA: a new PC does not trust the DMS CA, so the commands check the
 * server against the pinned DMS root themselves (the PowerShell itself was run against real TLS handshakes on Windows).
 */
class InstallerTlsTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\CreatesTrustRoot;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-installer-tls-'.bin2hex(random_bytes(4));
        config(['dms.pki.dir' => $this->dir.'/keys', 'dms.pki.deploy_dir' => $this->dir.'/deploy', 'dms.trust.ca_certificate_path' => null]);
        $this->createTrustRoot();
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->dir.'/*/*') ?: [], glob($this->dir.'/*') ?: []) as $path) {
            is_file($path) ? @unlink($path) : @rmdir($path);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function test_without_an_internal_ca_only_tls12_is_switched_on(): void
    {
        $preamble = InstallerTls::preambleFor(null);

        $this->assertStringContainsString('SecurityProtocol -bor 3072', $preamble);
        $this->assertStringNotContainsString('Add-Type', $preamble);
        $this->assertStringNotContainsString('ServerCertificateValidationCallback', $preamble);
    }

    public function test_the_preamble_pins_the_root_and_carries_the_issuing_ca_and_is_safe_in_cmd_and_powershell_quoting(): void
    {
        $pki = $this->bootPki();
        $root = (string) $pki->rootPem();
        $issuing = (string) $pki->issuingCa()?->certificate_pem;

        $preamble = InstallerTls::preambleFor($root, [$issuing]);

        $this->assertStringContainsString('Add-Type -TypeDefinition', $preamble);
        $this->assertStringContainsString($this->der($root), $preamble);
        $this->assertStringContainsString($this->der($issuing), $preamble);
        // Inside -Command "..." (config push), cmd files and PowerShell 5.1 native arguments these characters break the command.
        foreach (['"', '%', '!', "\n"] as $bad) {
            $this->assertStringNotContainsString($bad, $preamble, 'the preamble must not contain '.json_encode($bad));
        }
        // A name mismatch is refused and the chain must end in the pinned root (the rule of the agent's PinnedCaValidator).
        $this->assertStringContainsString('RemoteCertificateNameMismatch', $preamble);
        $this->assertStringContainsString('Thumbprint == Root.Thumbprint', $preamble);
        // Where Add-Type is blocked the command carries on with the Windows trust store instead of failing outright.
        $this->assertStringStartsWith('[Net.ServicePointManager]::SecurityProtocol', $preamble);
        $this->assertStringEndsWith('}catch{};', $preamble);
    }

    public function test_address_coverage_matches_ips_names_and_single_label_wildcards(): void
    {
        $this->assertTrue(InstallerTls::covers(['172.16.43.128'], '172.16.43.128'));
        $this->assertTrue(InstallerTls::covers(['DMS.Example.org'], 'dms.example.org'));
        $this->assertTrue(InstallerTls::covers(['*.example.org'], 'dms.example.org'));
        $this->assertFalse(InstallerTls::covers(['*.example.org'], 'a.b.example.org'));
        $this->assertFalse(InstallerTls::covers(['*.0.0.1'], '127.0.0.1'), 'a wildcard never covers an IP address');
        $this->assertFalse(InstallerTls::covers(['dms.example.org'], '172.16.43.128'));
    }

    public function test_generated_commands_check_the_dms_root_and_warn_when_the_address_is_not_in_the_certificate(): void
    {
        $pki = $this->bootPki(); // server certificate for dms.acme.test only
        $user = $this->operator();
        $release = $this->release();

        $bundle = $this->actingAs($user)->postJson('/admin/agent/releases/generate-json', [
            'release_id' => $release->id,
            'api_base_url' => 'https://172.16.43.128/api/v1',
            'public_base_url' => 'https://172.16.43.128',
        ])->assertOk()->json('bundle');

        $root = $this->der((string) $pki->rootPem());
        $this->assertStringContainsString($root, $bundle['copy_command']);
        $this->assertStringContainsString($root, $bundle['cmd_script']);
        $this->assertSame(['host' => '172.16.43.128', 'covered' => ['dms.acme.test']], $bundle['certificate_warning']);

        // The install script the command downloads checks the server the same way before it downloads the agent.
        $script = $this->get($bundle['script_url'])->assertOk()->getContent();
        $this->assertStringContainsString($root, $script);
        $this->assertLessThan(strpos($script, 'Invoke-WebRequest -Uri $DownloadUrl'), strpos($script, $root));

        // The address in the certificate: no warning.
        $covered = $this->actingAs($user)->postJson('/admin/agent/releases/generate-json', [
            'release_id' => $release->id,
            'api_base_url' => 'https://dms.acme.test/api/v1',
            'public_base_url' => 'https://dms.acme.test',
        ])->assertOk()->json('bundle');
        $this->assertNull($covered['certificate_warning']);
    }

    public function test_the_install_script_logs_each_run_reports_antivirus_blocks_read_only_and_fails_loudly(): void
    {
        $this->bootPki();
        $user = $this->operator();
        $release = $this->release();
        $bundle = $this->actingAs($user)->postJson('/admin/agent/releases/generate-json', [
            'release_id' => $release->id,
            'api_base_url' => 'https://dms.acme.test/api/v1',
            'public_base_url' => 'https://dms.acme.test',
        ])->assertOk()->json('bundle');

        $script = $this->get($bundle['script_url'])->assertOk()->getContent();

        // Every elevated run writes a log, started only after elevation (the first, unelevated run just relaunches).
        $this->assertGreaterThan(strpos($script, '-Verb RunAs'), strpos($script, 'Start-Transcript -Path $LogFile'));
        $this->assertStringContainsString('agent-install-', $script);
        // Files removed by an antivirus right after unpacking are noticed before the install starts.
        $this->assertLessThan(strpos($script, 'windows-service-install.ps1"'), strpos($script, 'Dms.Agent.Service.exe is missing'));
        // A failed service install is a failure, not "completed".
        $this->assertStringContainsString('$innerExit = $LASTEXITCODE', $script);
        $this->assertStringContainsString('if ($innerExit -ne 0)', $script);
        // An App Control block names the policy from the Code Integrity log; removing a policy is only printed as advice, never run.
        $this->assertStringContainsString('Show-DmsAppControlBlock', $script);
        // Smart App Control On: refused before any setting is written, the agent is downloaded or a running agent is stopped.
        $sacStop = strpos($script, 'Smart App Control is on, and it blocks the DMS agent');
        $this->assertNotFalse($sacStop);
        $this->assertLessThan(strpos($script, '[Environment]::SetEnvironmentVariable("DMS_API_BASE_URL"'), $sacStop);
        $this->assertLessThan(strpos($script, 'Invoke-WebRequest -Uri $DownloadUrl'), $sacStop);
        $this->assertStringContainsString('Smart App Control is in evaluation on this PC.', $script);
        $this->assertStringContainsString('Microsoft-Windows-CodeIntegrity/Operational', $script);
        foreach (preg_split('/\R/', $script) as $line) {
            if (str_contains($line, 'CiTool') || str_contains($line, 'Remove-CIPolicy')) {
                $this->assertStringStartsWith('Write-Host', ltrim($line));
            }
        }
        $this->assertStringContainsString('DMS AGENT NOT INSTALLED', $script);
        $this->assertStringContainsString('exit 1', $script);
        // Defender's detections are only read: the script never weakens Defender.
        $this->assertStringContainsString('Get-MpThreatDetection', $script);
        foreach (['Add-MpPreference', 'Set-MpPreference', 'ExclusionPath', 'DisableRealtimeMonitoring'] as $weakening) {
            $this->assertStringNotContainsString($weakening, $script);
        }
        // The window waits only when someone can press Enter; unattended runs never hang.
        $this->assertMatchesRegularExpression('/if \(\[Environment\]::UserInteractive -and -not .*NonInteractive.*\)\s*\{\s*Read-Host/s', $script);
        // The enrollment token is written to its file, never printed to the log.
        $this->assertDoesNotMatchRegularExpression('/Write-Host[^\n]*\$EnrollmentToken/', $script);
    }

    public function test_the_enroll_page_shows_the_certificate_warning(): void
    {
        $this->bootPki();
        $user = $this->operator();
        $release = $this->release();

        $this->actingAs($user)->post('/admin/agent/releases/generate', [
            'release_id' => $release->id,
            'api_base_url' => 'https://172.16.43.128/api/v1',
            'public_base_url' => 'https://172.16.43.128',
        ])->assertRedirect();

        $this->actingAs($user)->get(route('admin.agent'))
            ->assertOk()
            ->assertSee('The server certificate does not cover this address:')
            ->assertSee('172.16.43.128')
            ->assertSee('dms.acme.test');
    }

    public function test_config_file_push_downloads_check_the_dms_root_too(): void
    {
        $pki = $this->bootPki();

        $args = app(PackageDeliveryService::class)->buildConfigFilePushPowerShellArgs('https://dms.acme.test/f', str_repeat('a', 64), 'C:\\x.txt', false, null);

        $this->assertStringContainsString($this->der((string) $pki->rootPem()), $args);
        $this->assertSame(2, substr_count($args, '"'), 'only the quotes around -Command');
    }

    private function bootPki(): PkiService
    {
        $pki = app(PkiService::class);
        $pki->initialiseCa('Acme');
        $pki->issueServerCertificate(['dms.acme.test']);
        app(SettingsService::class)->set('pki.mode', 'internal');

        return $pki;
    }

    private function der(string $pem): string
    {
        preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $pem, $m);

        return base64_encode((string) base64_decode((string) preg_replace('/\s+/', '', $m[1] ?? ''), true));
    }

    private function release(): AgentRelease
    {
        Storage::disk('local')->put('agent-releases/tls-test.zip', 'fake-agent');

        return AgentRelease::query()->create([
            'id' => (string) Str::uuid(), 'version' => '1.0.0', 'platform' => 'win-x64', 'file_name' => 'dms-agent-1.0.0-win-x64-abcd1234.zip',
            'storage_path' => 'agent-releases/tls-test.zip', 'size_bytes' => 10, 'sha256' => hash('sha256', 'fake-agent'), 'is_active' => true,
        ]);
    }

    private function operator(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'Agent Operator', 'slug' => 'agent-operator-'.Str::lower(Str::random(6))]);
        $permission = Permission::query()->firstOrCreate(['slug' => 'jobs.write'], ['id' => (string) Str::uuid(), 'name' => 'jobs.write']);
        $role->permissions()->sync([$permission->id]);
        $user->roles()->sync([$role->id]);

        return $user;
    }
}
