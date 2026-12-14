<?php

namespace Tests\Feature\Security;

use App\Domain\Remediation\ProtectionJobGuard;
use App\Models\DmsJob;
use App\Models\Device;
use App\Models\JobRun;
use App\Services\Settings\SettingsService;
use App\Services\Trust\CodeSigningJobGuard;
use App\Services\Trust\CodeSigningService;
use App\Services\Trust\CodeSigningTrustDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * `codesign_trust` makes PCs trust a certificate in LocalMachine\Root and TrustedPublisher. Only the server's own sync may create it,
 * and only with the payload the server builds from its own certificate.
 */
class CodeSigningJobGuardTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private string $pkiDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pkiDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-csg-'.Str::random(8);
        config(['dms.pki.dir' => $this->pkiDir]);
        app(CodeSigningService::class)->ensure();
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

    /** An attacker's own self-signed certificate that looks like ours. */
    private function attackerCertificate(): array
    {
        $cnf = (string) tempnam(sys_get_temp_dir(), 'dmsat');
        file_put_contents($cnf, "[req]
distinguished_name = dn
prompt = no
[dn]
CN = x
");
        $opts = ['config' => $cnf, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'digest_alg' => 'sha256'];
        $key = openssl_pkey_new($opts);
        $csr = openssl_csr_new(['commonName' => 'DMS Agent Code Signing (x)'], $key, $opts);
        $x509 = openssl_csr_sign($csr, null, $key, 365, $opts);
        openssl_x509_export($x509, $pem);
        @unlink($cnf);
        $der = base64_decode(preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem));

        return ['der' => $der, 'thumbprint' => strtoupper(sha1($der))];
    }

    private function create(array $payload, ?int $createdBy = null): DmsJob
    {
        $device = $this->makeDevice();

        return DmsJob::query()->create([
            'id' => (string) Str::uuid(), 'job_type' => 'codesign_trust', 'status' => 'queued', 'priority' => 100, 'payload' => $payload,
            'target_type' => 'device', 'target_id' => $device->id, 'created_by' => $createdBy,
        ]);
    }

    // ---------------------------------------------------------------- every door except the dispatcher is closed

    public function test_the_admin_job_api_refuses_codesign_trust_for_a_jobs_write_user(): void
    {
        $user = $this->makeUser(['jobs.write']);
        $device = $this->makeDevice();
        $attacker = $this->attackerCertificate();

        foreach (['codesign_trust', 'CODESIGN_TRUST', ' codesign_trust '] as $type) {
            $this->postJson('/api/v1/admin/jobs', [
                'job_type' => $type,
                'payload' => ['action' => 'install', 'thumbprint' => $attacker['thumbprint'], 'certificate_der_base64' => base64_encode($attacker['der'])],
                'target_type' => 'device', 'target_id' => $device->id,
            ], $this->bearer($user))->assertStatus(403)->assertJsonPath('code', 'codesign_job_type_reserved');
        }
        $this->assertSame(0, DmsJob::query()->where('job_type', 'codesign_trust')->count());
    }

    public function test_remediation_and_autonomous_response_never_create_it(): void
    {
        $violation = ProtectionJobGuard::violation('codesign_trust', ['action' => 'remove', 'thumbprint' => str_repeat('A', 40)]);
        $this->assertSame('codesign_job_type_reserved', $violation['code'] ?? null);
        $this->assertSame('codesign_job_type_reserved', ProtectionJobGuard::violation(' CodeSign_Trust ')['code'] ?? null);
        $this->expectException(\App\Exceptions\ProtectionException::class);
        ProtectionJobGuard::assertAllowed('codesign_trust', [], 'test');
    }

    public function test_the_job_model_refuses_it_from_any_other_code_path(): void
    {
        $attacker = $this->attackerCertificate();
        $payload = ['action' => 'install', 'thumbprint' => $attacker['thumbprint'], 'certificate_der_base64' => base64_encode($attacker['der'])];

        // A workflow, an automation action, a re-run or future code that creates jobs by type: no server authority, no job.
        foreach ([null, 1] as $by) {
            try {
                $this->create($payload, $by);
                $this->fail('the job must be refused');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('only by the DMS code-signing trust sync', $e->getMessage());
            }
        }
        // Even the genuine payload is refused without the server's authority.
        try {
            $this->create((array) $this->service()->installPayload());
            $this->fail('the job must be refused');
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, DmsJob::query()->where('job_type', 'codesign_trust')->count());
    }

    public function test_a_rerun_of_a_codesign_job_is_refused(): void
    {
        $device = $this->makeDevice();
        app(CodeSigningTrustDispatcher::class)->ingest($device, ['trusted' => [], 'signed_by' => null]);
        $job = DmsJob::query()->where('job_type', 'codesign_trust')->firstOrFail();

        $this->actingAs($this->makeUser(['jobs.write']))->post(route('admin.jobs.rerun', $job->id))->assertSessionHasErrors('job');
        $this->assertSame(1, DmsJob::query()->where('job_type', 'codesign_trust')->count());
    }

    // ---------------------------------------------------------------- defense in depth: even the server path checks the payload

    private function asServer(array $payload): DmsJob
    {
        return CodeSigningJobGuard::asServer(fn () => $this->create($payload));
    }

    public function test_the_server_path_accepts_exactly_the_install_payload_of_the_active_certificate_and_a_retired_remove(): void
    {
        $this->assertSame('install', $this->asServer((array) $this->service()->installPayload())->payload['action']);

        $old = (string) $this->service()->thumbprint();
        $this->service()->rotate();
        $this->assertSame('remove', $this->asServer(['action' => 'remove', 'thumbprint' => $old])->payload['action']);
        $this->assertSame('install', $this->asServer((array) $this->service()->installPayload())->payload['action']);
    }

    public function test_the_server_path_refuses_a_thumbprint_that_is_not_ours(): void
    {
        $attacker = $this->attackerCertificate();
        $ours = (array) $this->service()->installPayload();

        $cases = [
            'attacker certificate and thumbprint' => ['action' => 'install', 'thumbprint' => $attacker['thumbprint'], 'certificate_der_base64' => base64_encode($attacker['der']), 'subject' => 'CN=DMS Agent Code Signing (x)'],
            'our thumbprint with the attacker certificate' => ['certificate_der_base64' => base64_encode($attacker['der'])] + $ours,
            'an extra field' => $ours + ['extra' => 'x'],
            'a changed subject' => ['subject' => 'CN=Other'] + $ours,
            'a lower-case thumbprint' => ['thumbprint' => strtolower($ours['thumbprint'])] + $ours,
            'no thumbprint' => ['action' => 'install'],
            'an unknown action' => ['action' => 'wipe'] + $ours,
            'remove of the ACTIVE certificate' => ['action' => 'remove', 'thumbprint' => $ours['thumbprint']],
            'remove of a thumbprint that was never ours' => ['action' => 'remove', 'thumbprint' => $attacker['thumbprint']],
        ];
        foreach ($cases as $label => $payload) {
            try {
                $this->asServer($payload);
                $this->fail('refused expected: '.$label);
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('refused', $e->getMessage(), $label);
            }
        }
        $this->assertSame(0, DmsJob::query()->where('job_type', 'codesign_trust')->count());
    }

    public function test_a_remove_with_extra_payload_is_refused_even_for_a_retired_thumbprint(): void
    {
        $old = (string) $this->service()->thumbprint();
        $this->service()->rotate();
        $this->expectException(\RuntimeException::class);
        $this->asServer(['action' => 'remove', 'thumbprint' => $old, 'certificate_der_base64' => 'AAAA']);
    }

    public function test_the_authority_does_not_leak_past_the_server_callback_and_creating_other_jobs_is_untouched(): void
    {
        CodeSigningJobGuard::asServer(fn () => 1);
        try {
            $this->create((array) $this->service()->installPayload());
            $this->fail('no authority outside the callback');
        } catch (\RuntimeException) {
        }
        $device = $this->makeDevice();
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'run_command', 'status' => 'queued', 'payload' => ['command' => 'x'], 'target_type' => 'device', 'target_id' => $device->id]);
        $this->assertNotNull($job->id);
    }
}
