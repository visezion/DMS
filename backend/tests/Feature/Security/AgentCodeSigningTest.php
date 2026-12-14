<?php

namespace Tests\Feature\Security;

use App\Models\AgentRelease;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\KeyMaterial;
use App\Services\Agent\AgentCodeSigner;
use App\Services\Agent\SignerUnavailableException;
use App\Services\AgentBuildService;
use App\Services\AgentSecurity\AgentSecurityService;
use App\Services\Settings\SettingsService;
use App\Services\Trust\CodeSigningService;
use App\Services\Trust\CodeSigningTrustDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * "DMS makes its own": the certificate the server signs agents with (properties, secrecy at rest, ensure/rotate, audit), signing
 * a build (the hash is taken after signing), and how the PCs are told to trust it (public certificate only, once, by report).
 */
class AgentCodeSigningTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Horse-Battery-9';

    private string $pkiDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pkiDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-cs-'.Str::random(8);
        config(['dms.pki.dir' => $this->pkiDir]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->pkiDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->pkiDir);
        parent::tearDown();
    }

    private function service(): CodeSigningService
    {
        return app(CodeSigningService::class);
    }

    private function admin(): \App\Models\User
    {
        return app(\App\Services\Setup\InitialSetupService::class)->createAdmin('Ada', 'ada'.Str::lower(Str::random(5)).'@example.test', self::PASSWORD);
    }

    private function device(string $version = '1.14.0'): Device
    {
        return Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB-PC'.random_int(10, 99), 'os_name' => 'Windows 11', 'status' => 'online', 'last_seen_at' => now(), 'agent_version' => $version, 'tags' => []]);
    }

    // ---------------------------------------------------------------- the certificate

    public function test_the_certificate_has_exactly_the_agreed_properties(): void
    {
        app(SettingsService::class)->set('org.name', 'Hope Academy');
        $this->service()->ensure();
        $parsed = openssl_x509_parse((string) $this->service()->certificatePem());

        $this->assertSame('DMS Agent Code Signing (Hope Academy)', $parsed['subject']['CN']);
        $this->assertSame($parsed['subject'], $parsed['issuer'], 'self-signed');
        $this->assertSame('RSA-SHA256', $parsed['signatureTypeSN']);
        $ext = $parsed['extensions'];
        $this->assertSame('CA:FALSE', trim($ext['basicConstraints']));
        $this->assertSame('Digital Signature', trim($ext['keyUsage']));
        $this->assertSame('Code Signing', trim($ext['extendedKeyUsage']), 'code signing and nothing else');
        $details = openssl_pkey_get_details(openssl_pkey_get_public((string) $this->service()->certificatePem()));
        $this->assertSame(OPENSSL_KEYTYPE_RSA, $details['type']);
        $this->assertSame(3072, $details['bits']);
        $years = ($parsed['validTo_time_t'] - $parsed['validFrom_time_t']) / 86400 / 365;
        $this->assertEqualsWithDelta(10, $years, 0.1);
        $this->assertSame(strtoupper(sha1((string) $this->service()->certificateDer())), $this->service()->thumbprint());
        $this->assertMatchesRegularExpression('/^[0-9A-F]{40}$/', (string) $this->service()->thumbprint());
    }

    public function test_the_organisation_comes_from_settings_not_from_the_code(): void
    {
        $this->service()->ensure();
        $this->assertStringContainsString('(DMS)', (string) $this->service()->active()->metadata['subject'], 'no organisation set: neutral name');
    }

    public function test_the_private_key_is_never_plaintext_at_rest(): void
    {
        $this->service()->ensure();
        $key = $this->service()->active();
        $files = glob($this->pkiDir.DIRECTORY_SEPARATOR.'codesign-*.key.enc');
        $this->assertCount(1, $files);
        $contents = (string) file_get_contents($files[0]);
        $this->assertStringStartsWith('enc1:', $contents);
        $this->assertStringNotContainsString('PRIVATE KEY', $contents);
        $this->assertNotNull($this->service()->privateKeyPem());
        // The database row has the public certificate only.
        $this->assertStringNotContainsString('PRIVATE KEY', json_encode($key->getAttributes()));
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame('0600', substr(sprintf('%o', fileperms($files[0])), -4));
        }
    }

    public function test_ensure_is_idempotent(): void
    {
        $first = $this->service()->ensure();
        $second = $this->service()->ensure();
        $this->assertSame('created', $first['result']);
        $this->assertSame('exists', $second['result']);
        $this->assertSame(1, KeyMaterial::query()->withoutGlobalScope('tenant')->where('purpose', 'agent_code_signing')->count());
        $this->assertSame($first['key']->kid, $second['key']->kid);
    }

    public function test_an_unreadable_key_is_reported_and_never_silently_replaced(): void
    {
        $this->service()->ensure();
        foreach (glob($this->pkiDir.DIRECTORY_SEPARATOR.'codesign-*') as $file) {
            unlink($file);
        }
        $this->assertSame('unreadable', $this->service()->ensure()['result']);
        $this->assertSame(1, KeyMaterial::query()->withoutGlobalScope('tenant')->where('purpose', 'agent_code_signing')->count());
        $this->artisan('dms:code-signing', ['action' => 'ensure'])->assertExitCode(1);
    }

    public function test_the_command_creates_audits_and_prints_nothing_secret(): void
    {
        $this->artisan('dms:code-signing', ['action' => 'ensure'])->expectsOutputToContain('created')->assertExitCode(0);
        $this->assertSame(1, AuditLog::query()->where('action', 'code_signing.init.auto')->count());
        $private = (string) $this->service()->privateKeyPem();
        $this->artisan('dms:code-signing', ['action' => 'status'])->assertExitCode(0);
        \Illuminate\Support\Facades\Artisan::call('dms:code-signing', ['action' => 'export-public']);
        $this->assertStringNotContainsString('PRIVATE KEY', \Illuminate\Support\Facades\Artisan::output());
        $this->assertStringNotContainsString($private, json_encode(AuditLog::query()->get()->toArray()));
    }

    public function test_trust_root_ensure_also_ensures_the_signing_certificate_and_never_fails_because_of_it(): void
    {
        config(['dms.trust.key_dir' => $this->pkiDir.'/trust']);
        $this->artisan('dms:trust-root', ['action' => 'ensure'])->assertExitCode(0);
        $this->assertNotNull($this->service()->active());
    }

    // ---------------------------------------------------------------- rotation

    public function test_rotation_retires_the_old_certificate_deletes_its_key_and_remembers_its_thumbprint(): void
    {
        $this->service()->ensure();
        $old = $this->service()->thumbprint();
        $oldFile = glob($this->pkiDir.DIRECTORY_SEPARATOR.'codesign-*')[0];

        $new = $this->service()->rotate();
        $this->assertNotSame($old, $this->service()->thumbprint($new));
        $this->assertSame($this->service()->thumbprint($new), $this->service()->thumbprint());
        $this->assertSame([$old], $this->service()->retiredThumbprints());
        $this->assertFileDoesNotExist($oldFile);
        $this->assertTrue($this->service()->isReady());
    }

    public function test_rotating_in_the_dashboard_needs_the_password_and_is_audited_without_secrets(): void
    {
        $this->service()->ensure();
        $old = $this->service()->thumbprint();
        $this->actingAs($this->admin());

        $this->post(route('admin.settings.certificates.code-signing.rotate'), ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame($old, $this->service()->thumbprint());
        $this->assertSame(1, AuditLog::query()->where('action', 'code_signing.rotate.web.denied')->count());

        $this->post(route('admin.settings.certificates.code-signing.rotate'), ['confirm_password' => self::PASSWORD])->assertRedirect()->assertSessionHas('status');
        $this->assertNotSame($old, $this->service()->thumbprint());
        $audit = AuditLog::query()->where('action', 'code_signing.rotate.web')->firstOrFail();
        $this->assertSame($old, $audit->before['thumbprint']);
        $this->assertSame($this->service()->thumbprint(), $audit->after['thumbprint']);
        $this->assertStringNotContainsString('PRIVATE KEY', json_encode(AuditLog::query()->get()->toArray()));
    }

    public function test_the_card_shows_the_certificate_and_how_many_pcs_trust_it(): void
    {
        $this->service()->ensure();
        $thumb = (string) $this->service()->thumbprint();
        $trusting = $this->device();
        $trusting->forceFill(['tags' => ['code_signing' => ['trusted' => [$thumb], 'signed_by' => $thumb]]])->save();
        $this->device();

        $this->actingAs($this->admin())->get(route('admin.settings.certificates.index'))
            ->assertOk()->assertSee('data-code-signing-card', false)->assertSee($thumb)
            ->assertSee('1 / 2', false)->assertSee('does not improve SmartScreen');
    }

    public function test_only_platform_admins_reach_the_rotation(): void
    {
        $this->service()->ensure();
        $user = \App\Models\User::factory()->create(['is_active' => true]);
        $this->actingAs($user)->post(route('admin.settings.certificates.code-signing.rotate'), ['confirm_password' => 'x'])->assertForbidden();
    }

    public function test_the_timestamp_server_is_empty_by_default_and_saved_audited(): void
    {
        $this->assertNull($this->service()->timestampUrl());
        $this->actingAs($this->admin())->post(route('admin.settings.certificates.code-signing.timestamp'), ['timestamp_url' => 'http://timestamp.example.test/ts'])->assertSessionHasNoErrors();
        $this->assertSame('http://timestamp.example.test/ts', $this->service()->timestampUrl());
        $this->assertSame(1, AuditLog::query()->where('action', 'code_signing.timestamp.web')->count());
    }

    // ---------------------------------------------------------------- signing a build

    private function zipWithAgent(): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-agent-test-'.Str::random(8).'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('agent/Dms.Agent.Service.exe', 'MZ-service');
        $zip->addFromString('agent/Dms.Agent.Core.dll', 'MZ-core');
        $zip->addFromString('agent/coreclr.dll', 'MZ-microsoft');
        $zip->addFromString('agent/Newtonsoft.Json.dll', 'MZ-thirdparty');
        $zip->addFromString('installer/install-dms-agent.ps1', 'Write-Host hi');
        $zip->close();
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }

    /** A signer that "signs" by appending a marker, so the tests see what was and was not touched. */
    private function fakeSigner(?string $method = 'osslsigncode', bool $failVerify = false): AgentCodeSigner
    {
        return new class($this->service(), $method, $failVerify) extends AgentCodeSigner
        {
            public array $signed = [];

            public function __construct(CodeSigningService $certificate, private ?string $fakeMethod, private bool $failVerify)
            {
                parent::__construct($certificate);
            }

            protected function method(): ?string
            {
                return $this->fakeMethod;
            }

            protected function signWithOsslsigncode(array $files, string $work): string
            {
                if ($this->failVerify) {
                    throw new \RuntimeException('The signature of x does not verify');
                }
                foreach ($files as $name => $path) {
                    file_put_contents($path, '|SIGNED', FILE_APPEND);
                    $this->signed[] = $name;
                }

                return "ok\n";
            }
        };
    }

    public function test_only_dms_programs_are_signed_and_the_rest_of_the_zip_is_untouched(): void
    {
        $signer = $this->fakeSigner();
        $zipPath = $this->zipWithAgent();
        $result = $signer->signZip($zipPath);

        $this->assertSame($this->service()->thumbprint(), $result['thumbprint']);
        $this->assertEqualsCanonicalizing(['agent/Dms.Agent.Service.exe', 'agent/Dms.Agent.Core.dll'], $result['files']);
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $this->assertSame('MZ-service|SIGNED', $zip->getFromName('agent/Dms.Agent.Service.exe'));
        $this->assertSame('MZ-core|SIGNED', $zip->getFromName('agent/Dms.Agent.Core.dll'));
        $this->assertSame('MZ-microsoft', $zip->getFromName('agent/coreclr.dll'));
        $this->assertSame('MZ-thirdparty', $zip->getFromName('agent/Newtonsoft.Json.dll'));
        $this->assertSame('Write-Host hi', $zip->getFromName('installer/install-dms-agent.ps1'), 'scripts keep their bytes: the agent hash-checks them');
        $this->assertSame(5, $zip->numFiles);
        $zip->close();
    }

    public function test_entries_with_backslashes_from_a_windows_built_zip_are_found_and_keep_their_names(): void
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-bs-'.Str::random(6).'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('agent\Dms.Agent.Service.exe', 'MZ-service');
        $zip->addFromString('agent\hostfxr.dll', 'MZ-ms');
        $zip->close();
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        $result = $this->fakeSigner()->signZip($path);

        $this->assertSame(['agent\Dms.Agent.Service.exe'], $result['files']);
        $zip->open($path);
        $this->assertSame('MZ-service|SIGNED', $zip->getFromName('agent\Dms.Agent.Service.exe'));
        $this->assertSame('MZ-ms', $zip->getFromName('agent\hostfxr.dll'));
        $zip->close();
    }

    public function test_the_build_hash_is_taken_after_signing_and_the_release_records_the_signer(): void
    {
        $zipPath = $this->zipWithAgent();
        $before = hash_file('sha256', $zipPath);
        $signer = $this->fakeSigner();
        $this->app->instance(AgentCodeSigner::class, $signer);

        $builder = new class extends AgentBuildService
        {
            public function signedHashOf(string $zip): array
            {
                $signing = $this->signBuild($zip);

                return ['sha256' => hash_file('sha256', $zip), 'thumbprint' => $signing['thumbprint'], 'log' => $signing['log']];
            }
        };
        $out = $builder->signedHashOf($zipPath);

        $this->assertNotSame($before, $out['sha256']);
        $this->assertSame($this->service()->thumbprint(), $out['thumbprint']);
        $this->assertStringContainsString('signed and verified', $out['log']);
    }

    public function test_a_failing_signer_fails_the_build_loudly_and_leaves_the_zip_as_it_was(): void
    {
        $zipPath = $this->zipWithAgent();
        $before = hash_file('sha256', $zipPath);
        $this->app->instance(AgentCodeSigner::class, $this->fakeSigner(failVerify: true));

        $builder = new class extends AgentBuildService
        {
            public function sign(string $zip): array
            {
                return $this->signBuild($zip);
            }
        };
        try {
            $builder->sign($zipPath);
            $this->fail('the build must fail');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('does not verify', $e->getMessage());
        }
        $this->assertSame($before, hash_file('sha256', $zipPath));
    }

    public function test_a_host_without_a_signer_builds_unsigned_unless_signed_builds_are_required(): void
    {
        $this->app->instance(AgentCodeSigner::class, $this->fakeSigner(method: null));
        $builder = new class extends AgentBuildService
        {
            public function sign(string $zip): array
            {
                return $this->signBuild($zip);
            }
        };
        $result = $builder->sign($this->zipWithAgent());
        $this->assertNull($result['thumbprint']);
        $this->assertStringContainsString('NOT signed', $result['log']);

        config(['dms.code_signing.require_signed_builds' => true]);
        $this->expectException(\RuntimeException::class);
        $builder->sign($this->zipWithAgent());
    }

    public function test_a_zip_without_dms_programs_is_not_called_signed(): void
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-empty-'.Str::random(6).'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('readme.txt', 'x');
        $zip->close();
        $this->beforeApplicationDestroyed(fn () => @unlink($path));
        $this->expectException(\RuntimeException::class);
        $this->fakeSigner()->signZip($path);
    }

    public function test_the_agent_release_list_says_signed_or_unsigned(): void
    {
        $thumb = str_repeat('AB', 20);
        foreach ([['2.0.0', $thumb], ['1.0.0', null]] as [$version, $signed]) {
            AgentRelease::query()->create([
                'id' => (string) Str::uuid(), 'version' => $version, 'platform' => 'windows-x64', 'file_name' => 'dms-agent-'.$version.'.zip',
                'storage_path' => 'agent-releases/x.zip', 'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'is_active' => false, 'signed_thumbprint' => $signed,
            ]);
        }
        $this->actingAs($this->admin())->get(route('admin.agent'))->assertOk()->assertSee('Signed by', false)->assertSee($thumb)->assertSee('Unsigned');
    }

    public function test_real_powershell_signs_and_verifies_on_windows(): void
    {
        // An unsigned managed DLL from the agent build output is the test file (a Windows system file already carries a Microsoft signature).
        $dll = dirname(base_path()).'/agent/src/Dms.Agent.Tests/bin/Release/net8.0-windows/Dms.Agent.Core.dll';
        if (DIRECTORY_SEPARATOR !== '\\' || ! is_file($dll)) {
            $this->markTestSkipped('This test needs Windows PowerShell and a built agent (dotnet test agent/Dms.Agent.sln -c Release).');
        }
        $path = sys_get_temp_dir().'\\dms-real-'.Str::random(6).'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFile($dll, 'agent/Dms.Agent.Core.dll');
        $zip->close();
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        $before = hash_file('sha256', $path);
        $result = app(AgentCodeSigner::class)->signZip($path);
        $this->assertSame('powershell', $result['method']);
        $this->assertNotSame($before, hash_file('sha256', $path));

        // Verify cryptographically with PowerShell: the signer certificate is ours and the file hash is intact.
        $extract = sys_get_temp_dir().'\\dms-real-'.Str::random(6);
        mkdir($extract);
        $zip->open($path);
        $zip->extractTo($extract);
        $zip->close();
        $out = (string) shell_exec('powershell -NoProfile -Command "$s = Get-AuthenticodeSignature -LiteralPath \''.$extract.'\\agent\\Dms.Agent.Core.dll\'; $s.SignerCertificate.Thumbprint + \' \' + $s.Status"');
        @unlink($extract.'\\agent\\Dms.Agent.Core.dll');
        @rmdir($extract.'\\agent');
        @rmdir($extract);
        $this->assertStringContainsString((string) $this->service()->thumbprint(), $out);
        $this->assertStringNotContainsString('HashMismatch', $out);
    }

    // ---------------------------------------------------------------- telling the PCs

    private function report(array $trusted, ?string $signedBy = null): array
    {
        return ['trusted' => $trusted, 'signed_by' => $signedBy];
    }

    public function test_a_pc_that_does_not_trust_the_certificate_gets_one_install_job_with_the_public_part_only(): void
    {
        $this->service()->ensure();
        $device = $this->device();
        $dispatcher = app(CodeSigningTrustDispatcher::class);

        $snapshot = $dispatcher->ingest($device, $this->report([]));
        $this->assertSame([], $snapshot['trusted']);
        $job = DmsJob::query()->where('job_type', 'codesign_trust')->firstOrFail();
        $payload = (array) $job->payload;
        $this->assertSame('install', $payload['action']);
        $this->assertSame($this->service()->thumbprint(), $payload['thumbprint']);
        $this->assertSame($this->service()->certificateDer(), base64_decode($payload['certificate_der_base64']));
        $this->assertStringNotContainsString('PRIVATE', json_encode($payload));
        $this->assertStringNotContainsString((string) $this->service()->privateKeyPem(), json_encode($payload));
        $this->assertSame($device->id, $job->target_id);

        // The next check-in does not queue it again.
        $dispatcher->ingest($device, $this->report([]));
        $this->assertSame(1, DmsJob::query()->where('job_type', 'codesign_trust')->count());
    }

    public function test_a_pc_that_trusts_it_and_an_old_agent_get_nothing(): void
    {
        $this->service()->ensure();
        $thumb = (string) $this->service()->thumbprint();
        $device = $this->device();
        $dispatcher = app(CodeSigningTrustDispatcher::class);

        $dispatcher->ingest($device, $this->report([$thumb], $thumb));
        $this->assertNull($dispatcher->ingest($device, null), 'an agent before 1.14.0 sends no report: nothing breaks, nothing is queued');
        $this->assertSame(0, DmsJob::query()->where('job_type', 'codesign_trust')->count());
    }

    public function test_the_old_certificate_is_removed_only_after_the_pc_runs_a_build_signed_with_the_new_one(): void
    {
        $this->service()->ensure();
        $old = (string) $this->service()->thumbprint();
        $this->service()->rotate();
        $new = (string) $this->service()->thumbprint();
        $dispatcher = app(CodeSigningTrustDispatcher::class);
        $device = $this->device();

        // Trusts both, still runs the old build: keep the old trust.
        $dispatcher->ingest($device, $this->report([$old, $new], $old));
        $this->assertSame(0, DmsJob::query()->where('job_type', 'codesign_trust')->count());

        // Runs the new build: now the old trust goes.
        $dispatcher->ingest($device, $this->report([$old, $new], $new));
        $job = DmsJob::query()->where('job_type', 'codesign_trust')->firstOrFail();
        $this->assertSame(['action' => 'remove', 'thumbprint' => $old], (array) $job->payload);
    }

    public function test_the_check_in_report_reaches_the_dispatcher_and_the_device_tags(): void
    {
        $this->service()->ensure();
        $device = $this->device();
        $tags = app(AgentSecurityService::class)->ingest($device, [], ['trust_status' => 'pinned', 'code_signing' => $this->report([])]);

        $this->assertSame([], $tags['code_signing']['trusted']);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'codesign_trust')->count());
    }

    public function test_garbage_in_the_report_is_dropped(): void
    {
        $this->service()->ensure();
        $device = $this->device();
        $snapshot = app(CodeSigningTrustDispatcher::class)->ingest($device, ['trusted' => ['not-a-thumbprint', str_repeat('a', 40), ['x']], 'signed_by' => '<script>']);
        $this->assertSame([str_repeat('A', 40)], $snapshot['trusted']);
        $this->assertNull($snapshot['signed_by']);
    }

    public function test_the_signer_unavailable_exception_is_a_runtime_exception(): void
    {
        $this->assertInstanceOf(\RuntimeException::class, new SignerUnavailableException('x'));
    }
}
