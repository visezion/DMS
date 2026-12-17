<?php

namespace Tests\Feature\Identity;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceIdentity;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\User;
use App\Services\Identity\Logon\RemoteDomainJoin;
use App\Support\OpenSslKeys;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakeSambaToolRunner;
use Tests\Support\GrantsAdminRole;
use Tests\Support\GroupPolicyFixtures;
use Tests\Support\SignsDeviceRequests;
use Tests\TestCase;

/** "Join to the domain" from DMS: refusals, the queued job, the sealed one-time join data and the page (English and Turkish). */
class RemoteDomainJoinTest extends TestCase
{
    use GrantsAdminRole;
    use GroupPolicyFixtures;
    use RefreshDatabase;
    use SignsDeviceRequests;

    private const BLOB = 'ARAIAMzMzMygAQAAAAAAAAAAAgABAAAAAQAAAAQAAgABAAAAAQAAAGgBAAABAAAAAAAAAAAAAgABAAAAAQAAAIgBAAAA'.self::PAD;

    private const PAD = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->setUpGroupPolicy();
        FakeSambaToolRunner::$stdout['provision'] = self::BLOB;
    }

    private function pc(string $name = 'LAB-PC07', bool $joined = false, string $agent = '1.15.11'): Device
    {
        return Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => $name, 'os_name' => 'Windows 11', 'status' => 'online', 'last_seen_at' => now(), 'agent_version' => $agent,
            'tags' => ['inventory' => ['device_identity' => ['domain_joined' => $joined]]],
        ]);
    }

    private function join(): RemoteDomainJoin
    {
        return app(RemoteDomainJoin::class);
    }

    /** Registers a request-signing key for the PC and returns its secret. */
    private function signing(Device $device): string
    {
        [$public, $secret] = $this->newRequestSigningKeypair();
        DeviceIdentity::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'identity_type' => 'request_signing_ed25519', 'public_key_pem' => $public, 'cert_thumbprint_sha256' => hash('sha256', base64_decode($public)), 'valid_from' => now(), 'valid_to' => now()->addYear(), 'revoked' => false]);

        return $secret;
    }

    /** Opens a dms-odj-v1 sealed blob the way the agent does (ECDH P-256, HKDF-SHA256, AES-256-GCM). */
    private function open(string $sealed, \OpenSSLAsymmetricKey $private, string $deviceId): string
    {
        $parts = explode('.', $sealed);
        $this->assertCount(6, $parts);
        $this->assertSame('v1', $parts[0]);
        $d = fn (string $s): string => (string) base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        $z = openssl_pkey_derive(OpenSslKeys::derToPem($d($parts[2])), $private, 32);
        $this->assertNotFalse($z);
        $info = 'dms-odj-v1|'.$parts[1].'|'.strtolower($deviceId).'|domain-join';
        $plain = openssl_decrypt($d($parts[4]), 'aes-256-gcm', hash_hkdf('sha256', $z, 32, $info, ''), OPENSSL_RAW_DATA, $d($parts[3]), $d($parts[5]), $info);
        $this->assertNotFalse($plain);

        return $plain;
    }

    public function test_pcs_that_cannot_be_joined_say_why(): void
    {
        $this->assertSame('No Samba AD connection is enabled.', $this->join()->refusal($this->pc('NOCONN')));
        $this->sambaConnection();

        $this->assertNull($this->join()->refusal($this->pc('LAB-OK')));
        $this->assertStringContainsString('1 to 15 letters', (string) $this->join()->refusal($this->pc('A-NAME-LONGER-THAN-15')));
        $this->assertStringContainsString('not only digits', (string) $this->join()->refusal($this->pc('12345')));
        $this->assertSame('Already joined to a domain.', $this->join()->refusal($this->pc('LAB-J', joined: true)));
        $this->assertStringContainsString('1.15.11 or newer', (string) $this->join()->refusal($this->pc('LAB-OLD', agent: '1.15.10')));
        $this->assertStringContainsString('1.15.11 or newer', (string) $this->join()->refusal($this->pc('LAB-NOVER', agent: '')));
        $this->assertNull($this->join()->refusal($this->pc('LAB-NEW', agent: '1.16.0-rc1')));

        $frozen = $this->pc('LAB-FROZEN');
        DeviceProtectionState::query()->create(['id' => (string) Str::uuid(), 'device_id' => $frozen->id, 'engine_installed' => true, 'engine_version' => '0.7.0', 'effective_state' => 'protected']);
        $this->assertStringContainsString('Thaw it first', (string) $this->join()->refusal($frozen));

        $waiting = $this->pc('LAB-WAIT');
        $this->join()->queue($waiting, null, null);
        $this->assertSame('A domain join is already waiting for it.', $this->join()->refusal($waiting));
        $this->expectException(\RuntimeException::class);
        $this->join()->queue($waiting, null, null);
    }

    public function test_the_page_queues_a_join_into_a_listed_ou_and_audits_it(): void
    {
        $this->sambaConnection();
        $pc = $this->pc();
        $this->pc('LAB-J', joined: true);
        $this->pc('LAB-OLD', agent: '1.15.9');
        $admin = $this->grantSuperAdmin(User::factory()->create());

        $page = $this->actingAs($admin)->get(route('admin.identity.logon.service'))->assertOk()->getContent();
        $page = substr($page, (int) strpos($page, 'data-remote-join'), 20000);
        $page = substr($page, 0, (int) strpos($page, 'data-manual-join'));
        $this->assertStringContainsString('data-remote-join-form', $page);
        $this->assertStringContainsString('<option value="OU=Lab,'.self::BASE.'" translate="no"', $page);
        $this->assertStringContainsString('>LAB-PC07</option>', $page);
        $this->assertStringNotContainsString('>LAB-J</option>', $page);
        $this->assertMatchesRegularExpression('/<option value="[^"]+" translate="no" disabled\s*>LAB-OLD<\/option>/', $page);
        $this->assertStringContainsString('data-remote-join-blocked', $page);

        $from = route('admin.identity.logon.service');
        $this->from($from)->post(route('admin.identity.logon.service.join'), ['device_id' => $pc->id, 'ou' => 'OU=Elsewhere,'.self::BASE])
            ->assertRedirect($from)->assertSessionHasErrors('directory');
        $this->assertSame(0, DmsJob::query()->where('job_type', 'domain_join_odj')->count());

        $this->from($from)->post(route('admin.identity.logon.service.join'), ['device_id' => $pc->id, 'ou' => 'OU=Lab,'.self::BASE])
            ->assertRedirect($from)->assertSessionHas('status');
        $job = DmsJob::query()->where('job_type', 'domain_join_odj')->sole();
        $this->assertSame(['restart_delay_seconds' => 60, 'source' => 'admin', 'ou' => 'OU=Lab,'.self::BASE], $job->payload);
        $this->assertSame($pc->id, $job->target_id);
        $this->assertSame($admin->id, $job->created_by);
        $this->assertTrue(JobRun::query()->where('job_id', $job->id)->where('device_id', $pc->id)->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'identity.domain_join.queued')->exists());

        // A second click is refused while the first one waits.
        $this->from($from)->post(route('admin.identity.logon.service.join'), ['device_id' => $pc->id])->assertSessionHasErrors('directory');
        $this->assertSame(1, DmsJob::query()->where('job_type', 'domain_join_odj')->count());
    }

    public function test_joining_needs_the_manage_permission(): void
    {
        $this->sambaConnection();
        $pc = $this->pc();
        $view = $this->grantTenantPermissions(User::factory()->create(), ['identity.logon.view']);
        $page = $this->actingAs($view)->get(route('admin.identity.logon.service'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-remote-join-form', $page);
        $this->actingAs($view)->post(route('admin.identity.logon.service.join'), ['device_id' => $pc->id])->assertForbidden();
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_the_join_data_is_sealed_to_the_one_time_key_and_handed_out_once(): void
    {
        $this->sambaConnection();
        $pc = $this->pc();
        $secret = $this->signing($pc);
        $this->join()->queue($pc, 'OU=Lab,'.self::BASE, null);
        $uri = '/api/v1/device/imaging/domain-join';

        // A bad key is refused before the job is used up.
        $this->signedDevicePost($uri, ['device_id' => $pc->id, 'seal_key' => base64_encode('not a key'), 'seal_kid' => 'odj'], $pc->id, $secret)->assertStatus(422);
        // An older agent (no key) on plain HTTP gets nothing for a join started from DMS.
        $this->signedDevicePost($uri, ['device_id' => $pc->id], $pc->id, $secret)->assertStatus(426);
        $this->assertArrayNotHasKey('blob_issued_at', DmsJob::query()->where('target_id', $pc->id)->sole()->payload);

        $private = OpenSslKeys::generateEc();
        $spki = OpenSslKeys::pemToDer(OpenSslKeys::publicPem($private));
        $answer = $this->signedDevicePost($uri, ['device_id' => $pc->id, 'seal_key' => base64_encode($spki), 'seal_kid' => 'odj'], $pc->id, $secret)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
        $this->assertArrayNotHasKey('blob', $answer);
        $this->assertStringNotContainsString(self::BLOB, $answer['sealed_blob']);
        $this->assertSame(self::BLOB, $this->open($answer['sealed_blob'], $private, $pc->id));

        // The new account goes into the chosen OU, the data is never stored or logged, and only once.
        $this->assertContains('provision', FakeSambaToolRunner::subs());
        $this->assertStringContainsString('OU=Lab,'.self::BASE, json_encode(FakeSambaToolRunner::$calls));
        $this->assertTrue(AuditLog::query()->where('action', 'identity.domain_join.issued')->exists());
        $this->assertStringNotContainsString(self::BLOB, json_encode(DB::table('audit_logs')->get()));
        $this->assertStringNotContainsString(self::BLOB, json_encode(DmsJob::query()->where('target_id', $pc->id)->sole()->payload));
        $this->signedDevicePost($uri, ['device_id' => $pc->id, 'seal_key' => base64_encode($spki)], $pc->id, $secret)->assertStatus(409);
    }

    public function test_the_join_result_never_looks_up_a_deployment_without_an_id(): void
    {
        // PostgreSQL refuses "" as a uuid, which aborted the result transaction and answered the PC's result with 500 forever.
        $this->sambaConnection();
        $pc = $this->pc();
        $job = $this->join()->queue($pc, null, null);
        $run = JobRun::query()->where('job_id', $job->id)->sole();
        $queries = [];
        DB::listen(function ($q) use (&$queries): void {
            $queries[] = $q->sql;
        });
        app(\App\Services\Imaging\ImageDeploymentService::class)->onJobResult($job, $run, 'success', ['message' => 'Joined to the domain; the PC restarts.']);
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'image_deployments'))));
    }

    public function test_a_usb_kit_join_still_works_for_an_older_agent(): void
    {
        $this->sambaConnection();
        $pc = $this->pc('LAB2-KIT', agent: '1.8.0');
        DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'domain_join_odj', 'status' => 'queued', 'priority' => 70, 'payload' => ['restart_delay_seconds' => 60], 'target_type' => 'device', 'target_id' => $pc->id]);
        $secret = $this->signing($pc);

        $this->assertSame(self::BLOB, $this->signedDevicePost('/api/v1/device/imaging/domain-join', ['device_id' => $pc->id], $pc->id, $secret)->assertOk()->json('blob'));
        $this->assertTrue(AuditLog::query()->where('action', 'imaging.kit.domain_join')->exists());
    }

    public function test_the_join_card_is_turkish(): void
    {
        $this->sambaConnection();
        $this->pc();
        $this->pc('LAB-OLD', agent: '1.15.9');
        $this->pc('12345');
        $admin = $this->grantSuperAdmin(User::factory()->create());
        $card = function (string $html): string {
            $start = strpos($html, 'data-domain-join-card');
            $this->assertNotFalse($start);
            $from = (int) strrpos(substr($html, 0, $start), '<');
            $end = strpos($html, 'data-manual-join', $from);
            $this->assertNotFalse($end);

            return substr($html, $from, (int) strrpos(substr($html, 0, $end), '<') - $from);
        };
        $en = $card($this->actingAs($admin)->get(route('admin.identity.logon.service'))->assertOk()->getContent());
        $this->assertSame([], app(UiTextLocalizer::class)->untranslated($en, 'tr', ['DMS', 'PC', 'LAB', 'OU', 'Lab', 'DMS Freeze']));

        $tr = $card($this->actingAs($admin)->withSession(['locale' => 'tr'])->get(route('admin.identity.logon.service'))->assertOk()->getContent());
        $this->assertStringContainsString('Etki alanına kat', $tr);
        $this->assertStringContainsString('DMS\'ten katılım için ajan 1.15.11 veya daha yenisi gerekir', html_entity_decode($tr, ENT_QUOTES));
        $this->assertStringContainsString('yalnızca rakam olamaz', $tr);
        $this->assertStringContainsString('katılamayan bilgisayarlar (2)', $tr);
        $this->assertStringContainsString("confirm('Bu bilgisayar etki alanına katılsın mı?", html_entity_decode($tr, ENT_QUOTES));

        // The Docs guide and the page help explain it, in Turkish too.
        $docs = $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route('admin.docs'))->assertOk()->getContent();
        $from = (int) strpos($docs, '<h3>Join a computer to the domain</h3>');
        $section = substr($docs, $from, (int) strpos($docs, '<h3 id="signin-availability">', $from) - $from);
        $this->assertStringContainsString('Join to the domain', $section);
        $this->assertSame([], app(UiTextLocalizer::class)->untranslated($section, 'tr', ['DMS', 'PC', 'OU', 'DNS', 'DMS Freeze', 'Samba AD', 'Add-Computer', 'PowerShell']));
        $help = $this->actingAs($admin)->get(route('admin.identity.logon.service'))->getContent();
        $this->assertStringContainsString('Join a computer to the domain from DMS', $help);
        $this->assertSame([], app(UiTextLocalizer::class)->untranslated(substr($help, (int) strrpos(substr($help, 0, (int) strpos($help, 'data-page-help')), '<')), 'tr', ['DMS', 'PC', 'OU', 'DNS', 'OpenLDAP', 'Samba', 'SHA-256', 'HTTP', 'localhost', 'DMS Freeze', '.zip', '.msi']));
    }
}
