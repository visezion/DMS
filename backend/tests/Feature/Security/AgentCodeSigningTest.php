<?php

namespace Tests\Feature\Security;

use App\Integrations\Support\SafeUrl;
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
        SafeUrl::useResolver(fn (string $host) => ['93.184.216.34']);
        $this->beforeApplicationDestroyed(fn () => SafeUrl::useResolver(null));
        $this->actingAs($this->admin())->post(route('admin.settings.certificates.code-signing.timestamp'), ['timestamp_url' => 'https://timestamp.example.test/ts'])->assertSessionHasNoErrors();
        $this->assertSame('https://timestamp.example.test/ts', $this->service()->timestampUrl());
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
    private function fakeSigner(?string $method = 'osslsigncode', bool $failVerify = false, ?string $memoryBase = 'auto', ?string $diskBase = null): AgentCodeSigner
    {
        if ($memoryBase === 'auto') {
            $memoryBase = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-shm-'.Str::random(6);
            mkdir($memoryBase, 0700);
            $this->beforeApplicationDestroyed(function () use ($memoryBase): void {
                foreach (glob($memoryBase.DIRECTORY_SEPARATOR.'*') ?: [] as $leftover) {
                    @rmdir($leftover);
                }
                @rmdir($memoryBase);
            });
        }
        $diskBase ??= sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-disk-'.Str::random(6);

        return new class($this->service(), $method, $failVerify, $memoryBase, $diskBase) extends AgentCodeSigner
        {
            public array $signed = [];

            public array $seen = [];

            public function __construct(CodeSigningService $certificate, private ?string $fakeMethod, private bool $failVerify, private ?string $fakeMemory, private string $fakeDisk)
            {
                parent::__construct($certificate);
            }

            protected function memoryBase(): ?string
            {
                return $this->fakeMemory;
            }

            protected function diskBase(): string
            {
                return $this->fakeDisk;
            }

            public function sweep(): int
            {
                return $this->sweepStaleWorkDirs();
            }

            public function peBlock(string $path): ?string
            {
                return $this->authenticodeBlock($path);
            }

            public function carries(string $path, string $der): bool
            {
                return $this->signatureContainsCertificate($path, $der);
            }

            protected function method(): ?string
            {
                return $this->fakeMethod;
            }

            protected function signWithOsslsigncode(array $files, string $work, \App\Models\KeyMaterial $material, ?string $timestamp): string
            {
                $this->seen = ['thumbprint' => $material->metadata['thumbprint'], 'timestamp' => $timestamp, 'work' => $work, 'perms' => substr(sprintf('%o', fileperms($work)), -4)];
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

    // ---------------------------------------------------------------- hardening (security review)

    public function test_the_private_key_file_is_refused_without_memory_backed_storage(): void
    {
        $zipPath = $this->zipWithAgent();
        $before = hash_file('sha256', $zipPath);
        $disk = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-disk-'.Str::random(6);
        $signer = $this->fakeSigner(memoryBase: null, diskBase: $disk);
        try {
            $signer->signZip($zipPath);
            $this->fail('signing must fail closed');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('memory-backed', $e->getMessage());
            $this->assertStringContainsString('never written to disk', $e->getMessage());
        }
        $this->assertSame($before, hash_file('sha256', $zipPath));
        $this->assertDirectoryDoesNotExist($disk, 'nothing was created on disk');
    }

    public function test_the_work_folder_is_private_and_removed_and_stale_leftovers_are_swept(): void
    {
        $memory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-shm-'.Str::random(6);
        mkdir($memory, 0700);
        $stale = $memory.DIRECTORY_SEPARATOR.'dms-sign-deadbeef0000';
        mkdir($stale, 0700);
        file_put_contents($stale.DIRECTORY_SEPARATOR.'signing.key', 'LEFTOVER-KEY');
        touch($stale, time() - 3600);
        $fresh = $memory.DIRECTORY_SEPARATOR.'dms-sign-fresh0000000';
        mkdir($fresh, 0700);
        $unrelated = $memory.DIRECTORY_SEPARATOR.'other-folder';
        mkdir($unrelated, 0700);
        touch($unrelated, time() - 3600);

        $signer = $this->fakeSigner(memoryBase: $memory);
        $signer->signZip($this->zipWithAgent());

        $this->assertDirectoryDoesNotExist($stale, 'a folder older than ten minutes is a leftover of a killed process');
        $this->assertDirectoryExists($fresh, 'a young folder may belong to a running process');
        $this->assertDirectoryExists($unrelated, 'only dms-sign-* is touched');
        $this->assertSame([$fresh], glob($memory.DIRECTORY_SEPARATOR.'dms-sign-*'), 'this run left nothing behind');
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame('0700', $signer->seen['perms']);
        }
        @rmdir($fresh);
        @rmdir($unrelated);
        @rmdir($memory);
    }

    public function test_a_zip_entry_that_cannot_be_extracted_completely_fails_the_build_and_leaves_the_zip(): void
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-lie-'.Str::random(6).'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('agent/Dms.Agent.Service.exe', str_repeat('MZ', 600));
        $zip->setCompressionName('agent/Dms.Agent.Service.exe', ZipArchive::CM_STORE);
        $zip->close();
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        // Lie about the uncompressed size in the central directory (offset 24 of the "PK\1\2" record).
        $bytes = (string) file_get_contents($path);
        $central = strpos($bytes, "PK\x01\x02");
        $this->assertNotFalse($central);
        $bytes = substr_replace($bytes, pack('V', 5000), $central + 24, 4);
        file_put_contents($path, $bytes);
        $before = hash_file('sha256', $path);

        $signer = $this->fakeSigner();
        try {
            $signer->signZip($path);
            $this->fail('a short or lying entry must fail');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Dms.Agent.Service.exe', $e->getMessage());
        }
        $this->assertSame([], $signer->signed, 'nothing was signed');
        $this->assertSame($before, hash_file('sha256', $path));
    }

    public function test_not_enough_free_space_stops_before_anything_is_written(): void
    {
        $signer = new class($this->service()) extends AgentCodeSigner
        {
            protected function method(): ?string
            {
                return 'powershell';
            }

            protected function diskBase(): string
            {
                return sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-disk-'.bin2hex(random_bytes(4));
            }

            protected function freeSpace(string $dir): float|false
            {
                return 1024.0;
            }

            protected function signWithPowerShell(array $files, string $work, \App\Models\KeyMaterial $material, ?string $timestamp): string
            {
                throw new \LogicException('must not be reached');
            }
        };
        $zipPath = $this->zipWithAgent();
        $before = hash_file('sha256', $zipPath);
        try {
            $signer->signZip($zipPath);
            $this->fail('low disk space must stop the build');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Not enough free space', $e->getMessage());
        }
        $this->assertSame($before, hash_file('sha256', $zipPath));
    }

    public function test_the_certificate_is_read_once_and_a_rotation_during_signing_is_refused(): void
    {
        config(['dms.code_signing.lock_wait_seconds' => 1]);
        $service = $this->service();
        $service->ensure();
        $original = (string) $service->thumbprint();

        $signer = new class($service) extends AgentCodeSigner
        {
            public ?string $rotationRefused = null;

            public ?string $signedWith = null;

            public function __construct(private readonly CodeSigningService $svc)
            {
                parent::__construct($svc);
            }

            protected function method(): ?string
            {
                return 'osslsigncode';
            }

            protected function memoryBase(): ?string
            {
                return sys_get_temp_dir();
            }

            protected function signWithOsslsigncode(array $files, string $work, \App\Models\KeyMaterial $material, ?string $timestamp): string
            {
                $this->signedWith = $material->metadata['thumbprint'];
                try {
                    $this->svc->rotate(); // another request replaces the certificate while this build signs
                } catch (\RuntimeException $e) {
                    $this->rotationRefused = $e->getMessage();
                }

                return "ok\n";
            }
        };
        $result = $signer->signZip($this->zipWithAgent());

        $this->assertSame($original, $result['thumbprint']);
        $this->assertSame($original, $signer->signedWith, 'the signer got the very certificate the release is recorded with');
        $this->assertStringContainsString('Another code-signing operation', (string) $signer->rotationRefused);
        $this->assertSame($original, $service->thumbprint(), 'the rotation did not happen under the build');

        // After the build the rotation works again.
        $service->rotate();
        $this->assertNotSame($original, $service->thumbprint());
    }

    public function test_the_signature_block_check_reads_the_certificate_out_of_a_pe_file(): void
    {
        $service = $this->service();
        $service->ensure();
        $der = (string) $service->certificateDer();
        $signer = $this->fakeSigner();

        $build = function (string $blobContent): string {
            $peOffset = 0x80;
            $dos = str_pad('MZ', 60, "\0").pack('V', $peOffset);
            $coff = "PE\0\0".str_repeat("\0", 20);
            $optional = pack('v', 0x20b).str_repeat("\0", 110); // PE32+: 112 bytes before the data directories
            $directories = str_repeat("\0", 8 * 16);
            $table = pack('Vvv', 8 + strlen($blobContent), 0x200, 2).$blobContent; // WIN_CERTIFICATE header + PKCS#7 bytes
            $offset = $peOffset + strlen($coff) + strlen($optional) + strlen($directories);
            $directories = substr_replace($directories, pack('VV', $offset, strlen($table)), 4 * 8, 8);

            return str_pad($dos, $peOffset, "\0").$coff.$optional.$directories.$table;
        };

        $signed = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-pe-'.Str::random(6).'.exe';
        file_put_contents($signed, $build("junk\x30\x82".$der.'more'));
        $unsigned = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-pe-'.Str::random(6).'.exe';
        file_put_contents($unsigned, str_pad('MZ', 60, "\0").pack('V', 0x80).str_repeat("\0", 400));
        $other = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-pe-'.Str::random(6).'.exe';
        file_put_contents($other, $build('another certificate entirely'));
        $this->beforeApplicationDestroyed(function () use ($signed, $unsigned, $other): void {
            @unlink($signed);
            @unlink($unsigned);
            @unlink($other);
        });

        $this->assertStringContainsString($der, (string) $signer->peBlock($signed));
        $this->assertNull($signer->peBlock($unsigned));
        $this->assertTrue($signer->carries($signed, $der));
        $this->assertFalse($signer->carries($other, $der), 'a file signed by someone else is not ours');
        $this->assertFalse($signer->carries($unsigned, $der));
    }

    public function test_the_signable_pattern_has_no_trailing_newline_loophole(): void
    {
        $this->assertSame(1, preg_match(AgentCodeSigner::SIGNABLE, 'agent/Dms.Agent.Service.exe'));
        $this->assertSame(1, preg_match(AgentCodeSigner::SIGNABLE, 'Dms.Agent.Core.DLL'));
        $this->assertSame(0, preg_match(AgentCodeSigner::SIGNABLE, "agent/Dms.Agent.Service.exe\n"));
        $this->assertSame(0, preg_match(AgentCodeSigner::SIGNABLE, "agent/Dms.Agent.Core.dll\n"));
        $this->assertSame(0, preg_match(AgentCodeSigner::SIGNABLE, 'agent/sub/Dms.Agent.Core.dll'));
    }

    public function test_the_timestamp_address_must_be_https_and_public_before_a_build_contacts_it(): void
    {
        $settings = app(SettingsService::class);
        $zipPath = $this->zipWithAgent();
        $before = hash_file('sha256', $zipPath);
        SafeUrl::useResolver(fn (string $host) => $host === 'inside.example.test' ? ['10.0.0.5'] : ($host === 'meta.example.test' ? ['169.254.169.254'] : ['93.184.216.34']));
        $this->beforeApplicationDestroyed(fn () => SafeUrl::useResolver(null));

        foreach ([
            'http://timestamp.example.test/ts',
            'https://127.0.0.1/ts',
            'https://10.1.2.3/ts',
            'https://192.168.1.1/ts',
            'https://169.254.169.254/latest',
            'https://[::1]/ts',
            'https://inside.example.test/ts',
            'https://meta.example.test/ts',
            'https://user:pw@timestamp.example.test/ts',
            'ftp://timestamp.example.test/ts',
        ] as $url) {
            $settings->set('code_signing.timestamp_url', $url);
            $signer = $this->fakeSigner();
            try {
                $signer->signZip($zipPath);
                $this->fail('refused expected: '.$url);
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('timestamp server address is not allowed', $e->getMessage(), $url);
            }
            $this->assertSame([], $signer->seen, 'the signer was never started: '.$url);
        }
        $this->assertSame($before, hash_file('sha256', $zipPath));

        $settings->set('code_signing.timestamp_url', 'https://timestamp.example.test/ts');
        $signer = $this->fakeSigner();
        $signer->signZip($zipPath);
        $this->assertSame('https://timestamp.example.test/ts', $signer->seen['timestamp']);
    }

    public function test_saving_a_timestamp_address_refuses_private_targets_and_plain_http(): void
    {
        SafeUrl::useResolver(fn (string $host) => $host === 'inside.example.test' ? ['10.0.0.5'] : ['93.184.216.34']);
        $this->beforeApplicationDestroyed(fn () => SafeUrl::useResolver(null));
        $this->actingAs($this->admin());
        foreach (['http://timestamp.example.test/ts', 'https://127.0.0.1/ts', 'https://192.168.0.9/x', 'https://inside.example.test/ts'] as $url) {
            $this->post(route('admin.settings.certificates.code-signing.timestamp'), ['timestamp_url' => $url])->assertSessionHasErrors('timestamp_url');
            $this->assertNull($this->service()->timestampUrl(), $url);
        }
    }

    public function test_an_organisation_name_with_odd_characters_cannot_add_relative_distinguished_names(): void
    {
        $nasty = [
            'Acme, O=Evil' => 'Acme OEvil',
            'Acme+CN=Other' => 'AcmeCNOther',
            'Say "hi"' => 'Say hi',
            "Line\nBreak\r\nHere" => 'LineBreakHere',
            '=' => 'DMS',
            '/O=Evil/CN=x' => 'OEvilCNx',
            "Back\\slash;semi<>#" => 'Backslashsemi',
            '  spaced    out  ' => 'spaced out',
            'Okul ğüş & Lise-1.0 _' => 'Okul ğüş & Lise-1.0 _',
        ];
        foreach ($nasty as $input => $expected) {
            $clean = CodeSigningService::sanitiseOrganisation((string) $input);
            $this->assertSame($expected, $clean, var_export($input, true));
            $this->assertMatchesRegularExpression('/\A[\p{L}\p{N} ._&-]{1,36}\z/u', $clean);
        }
        $this->assertSame(36, mb_strlen(CodeSigningService::sanitiseOrganisation(str_repeat('a', 80))));

        // End to end: a real certificate from the nastiest name has exactly one RDN, a CN of the agreed form, and never more than 10 years.
        config(['dms.code_signing.valid_years' => 30]);
        app(SettingsService::class)->set('org.name', "Evil, O=Hacker+OU=x \"q\"\n=CN=Root/CN=y");
        $this->service()->ensure();
        $parsed = openssl_x509_parse((string) $this->service()->certificatePem());
        $this->assertSame(['CN'], array_keys($parsed['subject']));
        $this->assertSame($parsed['subject'], $parsed['issuer']);
        $this->assertMatchesRegularExpression('/\ADMS Agent Code Signing \([\p{L}\p{N} ._&-]{1,36}\)\z/u', $parsed['subject']['CN']);
        $this->assertSame('CN='.$parsed['subject']['CN'], $this->service()->active()->metadata['subject']);
        $years = ($parsed['validTo_time_t'] - $parsed['validFrom_time_t']) / 86400 / 365;
        $this->assertLessThanOrEqual(10.1, $years, 'the agent refuses certificates valid for more than 11 years');
    }

    public function test_the_signer_unavailable_exception_is_a_runtime_exception(): void
    {
        $this->assertInstanceOf(\RuntimeException::class, new SignerUnavailableException('x'));
    }
}
