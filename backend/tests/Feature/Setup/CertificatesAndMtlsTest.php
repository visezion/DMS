<?php

namespace Tests\Feature\Setup;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceIdentity;
use App\Models\PkiCertificate;
use App\Models\User;
use App\Services\Pki\PkiService;
use App\Services\Settings\SettingsService;
use App\Services\Trust\TrustRootService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\Support\SignsDeviceRequests;
use Tests\TestCase;

class CertificatesAndMtlsTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;
    use SignsDeviceRequests;

    private const PASSWORD = 'Correct-Horse-Battery-9';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-cert-test-'.bin2hex(random_bytes(4));
        config(['dms.pki.dir' => $this->dir.'/keys', 'dms.pki.deploy_dir' => $this->dir.'/deploy', 'dms.trust.ca_certificate_path' => null]);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->dir.'/*/*') ?: [], glob($this->dir.'/*') ?: []) as $path) {
            is_file($path) ? @unlink($path) : @rmdir($path);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function admin(): User
    {
        return app(\App\Services\Setup\InitialSetupService::class)->createAdmin('Ada', 'ada'.Str::lower(Str::random(5)).'@example.test', self::PASSWORD);
    }

    private function bootPki(): PkiService
    {
        $pki = app(PkiService::class);
        $pki->initialiseCa('Acme');
        $pki->issueServerCertificate(['dms.acme.test']);
        app(SettingsService::class)->set('pki.mode', 'internal');

        return $pki;
    }

    public function test_page_requires_platform_admin(): void
    {
        $this->get(route('admin.settings.certificates.index'))->assertRedirect();
        $plain = User::factory()->create();
        $this->actingAs($plain)->get(route('admin.settings.certificates.index'))->assertForbidden();
        $this->actingAs($plain)->post(route('admin.settings.certificates.renew'), ['confirm_password' => 'x'])->assertForbidden();
        $this->actingAs($plain)->post(route('admin.settings.certificates.mtls'), ['mtls' => 'optional', 'confirm_password' => 'x'])->assertForbidden();
        $this->actingAs($plain)->get(route('admin.settings.certificates.root'))->assertForbidden();
    }

    public function test_page_shows_status_expiry_warning_and_distribution_guidance(): void
    {
        $pki = $this->bootPki();
        $this->actingAs($this->admin());

        $this->get(route('admin.settings.certificates.index'))
            ->assertOk()
            ->assertSee('Certificates &amp; trust', false)
            ->assertSee('dms.acme.test')
            ->assertSee('certutil -addstore')
            ->assertSee('unmanaged PCs')
            ->assertDontSee('has not been renewed automatically');

        $pki->serverCertificate()->forceFill(['not_after' => now()->addDays(3)])->save();
        $this->get(route('admin.settings.certificates.index'))->assertOk()->assertSee('has not been renewed automatically');

        $this->get(route('admin.settings.certificates.root'))->assertOk()->assertHeader('Content-Type', 'application/x-pem-file');
    }

    public function test_without_a_certificate_authority_the_download_explains_instead_of_404(): void
    {
        $this->actingAs($this->admin());

        $this->get(route('admin.settings.certificates.index'))->assertOk()->assertSee('No certificate authority exists yet', false);
        $this->get(route('admin.settings.certificates.root'))
            ->assertRedirect(route('admin.settings.certificates.index'))
            ->assertSessionHasErrors('pki');
    }

    public function test_acme_mode_page_has_no_ca_warnings(): void
    {
        app(SettingsService::class)->set('pki.mode', 'acme');
        $this->actingAs($this->admin())->get(route('admin.settings.certificates.index'))->assertOk()->assertSee('managed by the reverse proxy');
    }

    public function test_renew_and_rotate_need_the_password_and_are_audited(): void
    {
        $pki = $this->bootPki();
        $first = $pki->serverCertificate();
        $this->actingAs($this->admin());

        $this->post(route('admin.settings.certificates.renew'), ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame($first->id, $pki->serverCertificate()->id);
        $this->assertTrue(AuditLog::query()->where('action', 'pki.server.renewed.denied')->exists());

        $this->post(route('admin.settings.certificates.renew'), ['confirm_password' => self::PASSWORD, 'hosts' => "dms.acme.test\n10.1.1.1"])->assertSessionHas('status');
        $second = $pki->serverCertificate();
        $this->assertNotSame($first->id, $second->id);
        $this->assertContains('10.1.1.1', $second->sans);
        $this->assertTrue(AuditLog::query()->where('action', 'pki.server.renewed')->exists());

        $oldIssuing = $pki->issuingCa();
        $this->post(route('admin.settings.certificates.rotate'), ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame($oldIssuing->id, $pki->issuingCa()->id);
        $this->post(route('admin.settings.certificates.rotate'), ['confirm_password' => self::PASSWORD])->assertSessionHas('status');
        $this->assertNotSame($oldIssuing->id, $pki->issuingCa()->id);
        $this->assertTrue(AuditLog::query()->where('action', 'pki.issuing.rotated')->exists());
    }

    public function test_trust_bundle_and_installer_config_carry_the_internal_root(): void
    {
        $this->assertArrayNotHasKey('CaCertificatePem', app(TrustRootService::class)->installerConfig());
        $pki = $this->bootPki();
        $config = app(TrustRootService::class)->installerConfig();
        $this->assertSame(trim($pki->rootPem()), trim($config['CaCertificatePem']));

        app(SettingsService::class)->set('pki.mode', 'acme');
        $this->assertArrayNotHasKey('CaCertificatePem', app(TrustRootService::class)->installerConfig());
    }

    public function test_renew_command_and_status_command(): void
    {
        $pki = $this->bootPki();
        $this->artisan('dms:pki', ['action' => 'renew'])->expectsOutputToContain('Nothing to renew')->assertExitCode(0);
        $pki->serverCertificate()->forceFill(['not_after' => now()->addDays(2)])->save();
        $this->artisan('dms:pki', ['action' => 'renew'])->expectsOutputToContain('renewed')->assertExitCode(0);
        $this->artisan('dms:pki', ['action' => 'status'])->expectsOutputToContain('Mode: internal')->assertExitCode(0);
    }

    // ------------------------------------------------------------------ device certificates / mTLS

    /** @return array{0:Device,1:string} */
    private function signedDevice(): array
    {
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'PC-'.Str::upper(Str::random(5)), 'os_name' => 'Windows 11', 'agent_version' => '2.0.0', 'status' => 'online']);
        [$public, $secret] = $this->newRequestSigningKeypair();
        DeviceIdentity::query()->create([
            'device_id' => $device->id, 'identity_type' => 'request_signing_ed25519', 'public_key_pem' => $public,
            'valid_from' => now()->subDay(), 'valid_to' => now()->addYear(), 'revoked' => false,
        ]);

        return [$device, $secret];
    }

    private function csrFor(string $deviceId): string
    {
        $cnf = $this->dir.DIRECTORY_SEPARATOR.'req.cnf';
        @mkdir($this->dir, 0700, true);
        file_put_contents($cnf, "[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nCN=x\n");
        $opts = ['config' => $cnf, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
        $key = openssl_pkey_new($opts);
        openssl_csr_export(openssl_csr_new(['commonName' => $deviceId], $key, $opts), $csr);

        return $csr;
    }

    public function test_device_enrols_a_csr_and_gets_a_client_certificate(): void
    {
        $this->bootPki();
        [$device, $secret] = $this->signedDevice();

        $this->signedDevicePost('/api/v1/device/pki/certificate', ['csr_pem' => $this->csrFor($device->id)], $device->id, $secret)
            ->assertCreated()
            ->assertJsonStructure(['certificate_pem', 'chain_pem', 'serial', 'not_after', 'fingerprint_sha256']);
        $this->assertSame(1, PkiCertificate::query()->where('kind', 'device')->where('device_id', $device->id)->count());
        $this->assertTrue(AuditLog::query()->where('action', 'device.pki.certificate.issued')->exists());

        // a CSR for another device id is refused
        $this->signedDevicePost('/api/v1/device/pki/certificate', ['csr_pem' => $this->csrFor('other-device')], $device->id, $secret)->assertStatus(422);
        // unauthenticated is refused
        $this->postJson('/api/v1/device/pki/certificate', ['csr_pem' => 'x'])->assertStatus(401);
    }

    public function test_mtls_modes_gate_device_requests(): void
    {
        $this->bootPki();
        $settings = app(SettingsService::class);
        [$device, $secret] = $this->signedDevice();
        [$other, $otherSecret] = $this->signedDevice();
        $issued = $this->signedDevicePost('/api/v1/device/pki/certificate', ['csr_pem' => $this->csrFor($device->id)], $device->id, $secret)->json();
        $fingerprint = $issued['fingerprint_sha256'];
        $serial = strtoupper($issued['serial']);
        $heartbeat = fn (Device $d, string $s, array $headers = []) => $this->withServerVariables(array_combine(array_map(fn ($h) => 'HTTP_'.strtoupper(str_replace('-', '_', $h)), array_keys($headers)), $headers))->signedDevicePost('/api/v1/device/heartbeat', ['device_id' => $d->id, 'agent_version' => '2.0.0'], $d->id, $s);

        // default: off, nothing changes (and forged headers are ignored)
        $this->assertSame('off', $settings->get('agent_transport.mtls'));
        $heartbeat($device, $secret)->assertOk();

        $settings->set('agent_transport.mtls', 'optional');
        $heartbeat($device, $secret)->assertOk(); // no certificate accepted
        $heartbeat($device, $secret, ['X-SSL-Client-Verify' => 'SUCCESS', 'X-SSL-Client-Serial' => $serial])->assertOk();
        $heartbeat($device, $secret, ['X-SSL-Client-Verify' => 'FAILED:certificate has expired', 'X-SSL-Client-Serial' => $serial])->assertStatus(401)->assertJsonPath('reason', 'client_certificate_invalid');
        $heartbeat($other, $otherSecret, ['X-SSL-Client-Verify' => 'SUCCESS', 'X-SSL-Client-Serial' => $serial])->assertStatus(401)->assertJsonPath('reason', 'client_certificate_rejected');

        $settings->set('agent_transport.mtls', 'required');
        $heartbeat($device, $secret)->assertStatus(401)->assertJsonPath('reason', 'client_certificate_required');
        $heartbeat($device, $secret, ['X-SSL-Client-Verify' => 'NONE'])->assertStatus(401);
        $heartbeat($device, $secret, ['X-SSL-Client-Verify' => 'SUCCESS', 'X-SSL-Client-Serial' => $serial])->assertOk();
        // a device can still bootstrap its certificate while "required"
        $this->signedDevicePost('/api/v1/device/pki/certificate', ['csr_pem' => $this->csrFor($other->id)], $other->id, $otherSecret)->assertCreated();

        // revocation takes effect immediately
        app(PkiService::class)->revokeDevice($device->id, 'lost');
        $heartbeat($device, $secret, ['X-SSL-Client-Verify' => 'SUCCESS', 'X-SSL-Client-Serial' => $serial])->assertStatus(401)->assertJsonPath('reason', 'client_certificate_rejected');
    }

    public function test_a_forged_fingerprint_header_cannot_stand_in_for_the_presented_serial(): void
    {
        $this->bootPki();
        [$device, $secret] = $this->signedDevice();
        [$other, $otherSecret] = $this->signedDevice();
        $mine = $this->signedDevicePost('/api/v1/device/pki/certificate', ['csr_pem' => $this->csrFor($device->id)], $device->id, $secret)->json();
        $theirs = $this->signedDevicePost('/api/v1/device/pki/certificate', ['csr_pem' => $this->csrFor($other->id)], $other->id, $otherSecret)->json();
        app(SettingsService::class)->set('agent_transport.mtls', 'required');

        // The proxy verified the OTHER device's certificate (its serial); the client also sent my certificate's fingerprint header.
        $this->withServerVariables([
            'HTTP_X_SSL_CLIENT_VERIFY' => 'SUCCESS',
            'HTTP_X_SSL_CLIENT_SERIAL' => strtoupper($theirs['serial']),
            'HTTP_X_SSL_CLIENT_FINGERPRINT' => strtoupper($mine['fingerprint_sha256']),
        ])->signedDevicePost('/api/v1/device/heartbeat', ['device_id' => $device->id, 'agent_version' => '2.0.0'], $device->id, $secret)
            ->assertStatus(401)->assertJsonPath('reason', 'client_certificate_rejected');
    }

    public function test_page_cannot_switch_to_required_without_device_certificates(): void
    {
        $this->bootPki();
        $this->actingAs($this->admin());
        $this->post(route('admin.settings.certificates.mtls'), ['mtls' => 'required', 'confirm_password' => self::PASSWORD])->assertSessionHasErrors('pki');
        $this->assertSame('off', app(SettingsService::class)->get('agent_transport.mtls'));
        $this->post(route('admin.settings.certificates.mtls'), ['mtls' => 'optional', 'confirm_password' => self::PASSWORD])->assertSessionHas('status');
        $this->assertSame('optional', app(SettingsService::class)->get('agent_transport.mtls'));
        $this->post(route('admin.settings.certificates.mtls'), ['mtls' => 'optional', 'confirm_password' => 'nope'])->assertSessionHasErrors('confirm_password');
    }
}
