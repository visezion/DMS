<?php

namespace Tests\Feature\Imaging;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DeviceIdentity;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\EnrollmentToken;
use App\Models\Imaging\AgentSealProfile;
use App\Models\Imaging\BootEnvironment;
use App\Models\Imaging\GoldenImage;
use App\Models\Imaging\GoldenImageVersion;
use App\Models\Imaging\ImageDeployment;
use App\Models\Imaging\ImagingFile;
use App\Models\JobRun;
use App\Services\Imaging\AgentSealService;
use App\Services\Imaging\ChunkedUploadService;
use App\Services\Imaging\ImageCaptureService;
use App\Services\Imaging\ImageDeploymentService;
use App\Services\Imaging\ImageLibraryService;
use App\Services\Imaging\ImagingException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Imaging\Concerns\BuildsWimFiles;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\FakeSambaToolRunner;
use Tests\Support\GroupPolicyFixtures;
use Tests\Support\SignsDeviceRequests;
use Tests\TestCase;

/** Sealed agent for golden images: profiles and image tokens, enrolment of PCs made from a sealed image, sealing a reference PC, image approval, capture. */
class SealedAgentTest extends TestCase
{
    use BuildsWimFiles;
    use CreatesProtectionFixtures;
    use GroupPolicyFixtures;
    use RefreshDatabase;
    use SignsDeviceRequests;

    private const UUID = '4c4c4544-0042-3510-8048-b4c04f4b4b33';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['imaging.chunk_bytes' => 1048576, 'imaging.wimlib_path' => '', 'queue.default' => 'sync']);
        $this->setUpGroupPolicy();
    }

    private function group(string $name = 'Lab 2'): DeviceGroup
    {
        return DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => $name]);
    }

    /** @return array{0:AgentSealProfile,1:string} */
    private function profile(DeviceGroup $group, int $maxUses = 5, bool $domainJoin = false, bool $reuse = true): array
    {
        return app(AgentSealService::class)->create('Lab image', $group->id, $maxUses, 365, $domainJoin, $reuse, null);
    }

    private function enrol(string $token, string $hostname, string $serial = 'VMW-1234', string $uuid = self::UUID, bool $joined = false)
    {
        [$key] = $this->newRequestSigningKeypair();

        return $this->postJson('/api/v1/device/enroll', [
            'enrollment_token' => $token,
            'request_signing_public_key' => $key,
            'device_facts' => [
                'hostname' => $hostname, 'os_name' => 'Windows 11', 'agent_version' => '1.8.1', 'serial_number' => $serial,
                'inventory' => ['device_identity' => ['smbios_uuid' => strtoupper($uuid), 'domain_joined' => $joined]],
            ],
        ]);
    }

    private function pc(string $name, string $agent = '1.8.1', ?string $serial = 'VMW-1234', string $uuid = self::UUID, ?\DateTimeInterface $seen = null): Device
    {
        $device = Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => $name, 'os_name' => 'Windows 11', 'status' => 'online', 'last_seen_at' => $seen ?? now(),
            'agent_version' => $agent, 'serial_number' => $serial,
            'tags' => ['inventory' => ['device_identity' => ['domain_joined' => false, 'smbios_uuid' => $uuid]]],
        ]);
        DeviceProtectionState::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'engine_installed' => true, 'engine_version' => '0.7.1']);

        return $device;
    }

    public function test_a_profile_token_enrols_pcs_from_the_image_into_the_group_up_to_its_limit(): void
    {
        $group = $this->group();
        [$profile, $token] = $this->profile($group, maxUses: 2);
        $this->assertStringStartsWith('dmsimg_', $token);
        $this->assertSame('seal', EnrollmentToken::query()->findOrFail($profile->enrollment_token_id)->purpose);
        $this->assertNotSame($token, DB::table('agent_seal_profiles')->value('token_encrypted'), 'stored encrypted');
        $this->assertStringNotContainsString($token, json_encode(DB::table('audit_logs')->get()));

        $a = $this->enrol($token, 'LAB2-A', serial: 'S-A', uuid: '11111111-2222-3333-4444-555555555555')->assertCreated()->json('device_id');
        $b = $this->enrol($token, 'LAB2-B', serial: 'S-B', uuid: '22222222-2222-3333-4444-555555555555')->assertCreated()->json('device_id');
        $this->assertNotSame($a, $b);
        $this->enrol($token, 'LAB2-C', serial: 'S-C', uuid: '33333333-2222-3333-4444-555555555555')->assertStatus(422);

        foreach ([$a, $b] as $id) {
            $this->assertTrue(DB::table('device_group_memberships')->where('device_group_id', $group->id)->where('device_id', $id)->exists());
            $this->assertSame($profile->id, Device::query()->findOrFail($id)->tags['imaging']['seal_profile_id']);
        }
        $this->assertSame('used up', $profile->refresh()->state());
    }

    public function test_a_revoked_profile_stops_its_images(): void
    {
        [$profile, $token] = $this->profile($this->group());
        app(AgentSealService::class)->revoke($profile, null);

        $this->enrol($token, 'LAB2-A')->assertStatus(422);
        $this->expectException(ImagingException::class);
        app(AgentSealService::class)->revealToken($profile->refresh(), null);
    }

    public function test_a_known_pc_takes_its_record_back_only_when_it_matches_and_was_silent(): void
    {
        $group = $this->group();
        [, $token] = $this->profile($group);
        $old = $this->pc('LAB2-PC07', seen: now()->subHour());
        DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $old->id, 'created_at' => now()]);
        DeviceIdentity::query()->create(['id' => (string) Str::uuid(), 'device_id' => $old->id, 'identity_type' => 'request_signing_ed25519', 'public_key_pem' => 'old-key', 'valid_from' => now(), 'valid_to' => now()->addYear(), 'revoked' => false]);

        $id = $this->enrol($token, 'LAB2-PC07')->assertCreated()->json('device_id');

        $this->assertSame($old->id, $id);
        $this->assertSame(1, Device::query()->count());
        $this->assertTrue((bool) DeviceIdentity::query()->where('public_key_pem', 'old-key')->value('revoked'));
        $this->assertTrue((bool) DB::table('audit_logs')->where('action', 'imaging.seal.enrolled')->where('after', 'like', '%"kept_record":true%')->exists());
    }

    public function test_a_pc_that_is_still_reporting_or_outside_the_group_or_with_a_junk_serial_gets_a_new_record(): void
    {
        $group = $this->group();
        [, $token] = $this->profile($group);
        $online = $this->pc('ONLINE', serial: 'S-ON', uuid: 'aaaaaaaa-0000-0000-0000-000000000001');
        DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $online->id, 'created_at' => now()]);
        $this->pc('OUTSIDE', serial: 'S-OUT', uuid: 'aaaaaaaa-0000-0000-0000-000000000002', seen: now()->subDay());
        $junk = $this->pc('JUNK', serial: 'To be filled by O.E.M.', uuid: 'aaaaaaaa-0000-0000-0000-000000000003', seen: now()->subDay());
        DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $junk->id, 'created_at' => now()]);

        $this->assertNotSame($online->id, $this->enrol($token, 'X1', 'S-ON', 'aaaaaaaa-0000-0000-0000-000000000001')->assertCreated()->json('device_id'));
        $this->enrol($token, 'X2', 'S-OUT', 'aaaaaaaa-0000-0000-0000-000000000002')->assertCreated();
        $this->assertNotSame($junk->id, $this->enrol($token, 'X3', 'To be filled by O.E.M.', 'aaaaaaaa-0000-0000-0000-000000000003')->assertCreated()->json('device_id'));
        $this->assertSame(6, Device::query()->count());
    }

    public function test_a_profile_with_domain_join_joins_pcs_that_are_not_in_the_domain(): void
    {
        $this->sambaConnection();
        [, $token] = $this->profile($this->group(), domainJoin: true);

        $workgroup = $this->enrol($token, 'LAB2-W', serial: 'S-W', uuid: 'bbbbbbbb-0000-0000-0000-000000000001')->assertCreated()->json('device_id');
        $joined = $this->enrol($token, 'LAB2-J', serial: 'S-J', uuid: 'bbbbbbbb-0000-0000-0000-000000000002', joined: true)->assertCreated()->json('device_id');

        $this->assertTrue(DmsJob::query()->where('job_type', 'domain_join_odj')->where('target_id', $workgroup)->exists());
        $this->assertFalse(DmsJob::query()->where('job_type', 'domain_join_odj')->where('target_id', $joined)->exists());
    }

    public function test_sealing_a_reference_pc_hands_out_the_token_once_and_retires_its_identity(): void
    {
        $group = $this->group();
        [$profile, $token] = $this->profile($group);
        $seals = app(AgentSealService::class);
        $this->assertStringContainsString('1.8.1', (string) $seals->sealBlocker($this->pc('OLD', agent: '1.8.0', serial: 'S-O', uuid: 'cccccccc-0000-0000-0000-000000000001'), $profile));

        $ref = $this->pc('REF-PC');
        [$public, $secret] = $this->newRequestSigningKeypair();
        DeviceIdentity::query()->create(['id' => (string) Str::uuid(), 'device_id' => $ref->id, 'identity_type' => 'request_signing_ed25519', 'public_key_pem' => $public, 'cert_thumbprint_sha256' => hash('sha256', base64_decode($public)), 'valid_from' => now(), 'valid_to' => now()->addYear(), 'revoked' => false]);

        $this->signedDevicePost('/api/v1/device/imaging/seal', ['device_id' => $ref->id], $ref->id, $secret)->assertNotFound();
        $job = $seals->dispatchSeal($ref, $profile, 'Lab image 2027 reference', null);
        $this->assertSame('agent_seal', $job->job_type);
        $this->assertArrayNotHasKey('token', $job->payload);
        $this->assertStringContainsString('already waiting', (string) $seals->sealBlocker($ref, $profile));

        $this->assertSame($token, $this->signedDevicePost('/api/v1/device/imaging/seal', ['device_id' => $ref->id], $ref->id, $secret)->assertOk()->json('token'));
        $this->signedDevicePost('/api/v1/device/imaging/seal', ['device_id' => $ref->id], $ref->id, $secret)->assertStatus(409);
        $this->assertStringNotContainsString($token, json_encode(DmsJob::query()->findOrFail($job->id)->payload));

        $run = JobRun::query()->where('job_id', $job->id)->firstOrFail();
        app(ImageDeploymentService::class)->onJobResult($job->refresh(), $run, 'success', ['message' => 'sealed']);
        $ref->refresh();
        $this->assertNotEmpty($ref->tags['imaging']['sealed_at']);
        $this->assertTrue((bool) DeviceIdentity::query()->where('device_id', $ref->id)->value('revoked'));
        $this->assertStringContainsString('already sealed', (string) $seals->sealBlocker($ref, $profile));
        $this->assertTrue(ImageDeploymentService::isImagingJobType('agent_seal'));
    }

    public function test_an_image_with_a_sealed_agent_can_be_approved_and_one_with_an_enrolled_agent_cannot(): void
    {
        $image = GoldenImage::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2', 'architecture' => 'amd64']);
        $make = fn (int $n, bool $sealed) => GoldenImageVersion::query()->create([
            'id' => (string) Str::uuid(), 'golden_image_id' => $image->id, 'version' => $n, 'file_id' => (string) Str::uuid(), 'wim_index' => 1,
            'generalized' => 'yes', 'generalized_source' => 'inspected', 'contains_agent' => true, 'agent_sealed' => $sealed, 'status' => 'draft', 'pilot_required' => 1,
        ]);

        $this->assertNull($make(1, true)->fleetBlocker());
        $this->assertStringContainsString('enrolled DMS agent', (string) $make(2, false)->fleetBlocker());

        $attested = GoldenImageVersion::query()->create([
            'id' => (string) Str::uuid(), 'golden_image_id' => $image->id, 'version' => 3, 'file_id' => (string) Str::uuid(), 'wim_index' => 1,
            'generalized' => 'unknown', 'status' => 'draft', 'pilot_required' => 1,
        ]);
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.imaging.versions.attest', $attested), ['generalized' => 'yes', 'contains_agent' => 'sealed', 'confirm' => '1'])->assertRedirect();
        $attested->refresh();
        $this->assertTrue($attested->contains_agent);
        $this->assertTrue($attested->agent_sealed);
        $this->assertNull($attested->fleetBlocker());
    }

    public function test_a_capture_that_keeps_a_sealed_agent_gets_the_token_only_with_its_personalization(): void
    {
        $image = GoldenImage::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2', 'architecture' => 'amd64']);
        $put = function (string $kind, string $name, string $bytes): ImagingFile {
            Storage::disk('local')->put('imaging/incoming/'.$name, $bytes);
            $file = app(ChunkedUploadService::class)->registerExisting($kind, $name, null);
            $this->artisan('dms:imaging:process', ['--limit' => 10]);

            return $file->refresh();
        };
        $wim = $put('boot_wim', 'boot.wim', $this->wimBytes(['Microsoft Windows PE'], installationType: 'WindowsPE'));
        $sdi = $put('boot_sdi', 'boot.sdi', '$SDI0001'.str_repeat("\0", 3000));
        BootEnvironment::query()->create(['id' => (string) Str::uuid(), 'label' => 'WinPE', 'architecture' => 'amd64', 'wim_file_id' => $wim->id, 'sdi_file_id' => $sdi->id, 'boot_signer' => 'uefi2023', 'status' => 'active']);
        [$profile, $token] = $this->profile($this->group());
        $captures = app(ImageCaptureService::class);

        try {
            $captures->create($image, $this->pc('OLD-REF', agent: '1.8.0', serial: 'S-O', uuid: 'dddddddd-0000-0000-0000-000000000001'), null, 'Spring term software', $profile);
            $this->fail('agent 1.8.0 cannot keep a sealed agent');
        } catch (ImagingException $e) {
            $this->assertStringContainsString('1.8.1', $e->getMessage());
        }

        $ref = $this->pc('REF-PC');
        $deployment = $captures->create($image, $ref, null, 'Spring term software', $profile);
        $job = DmsJob::query()->findOrFail($deployment->deploy_job_id);
        $this->assertTrue($job->payload['keep_sealed_agent']);
        $this->assertStringNotContainsString($token, json_encode($job->payload));
        $this->assertSame($profile->id, $deployment->options['seal_profile_id']);

        $answer = app(ImageDeploymentService::class)->personalize($deployment->refresh(), $ref, 'https://dms.example');
        $this->assertSame($token, $answer['seal_token']);

        // Re-imaging with a sealed image needs the engine whose WinPE runner removes the seal.
        $sealed = new GoldenImageVersion(['agent_sealed' => true]);
        $older = $this->pc('OLD-ENGINE', serial: 'S-E', uuid: 'dddddddd-0000-0000-0000-000000000003');
        DeviceProtectionState::query()->where('device_id', $older->id)->update(['engine_version' => '0.7.0-preview']);
        $this->assertStringContainsString('0.7.1', (string) app(ImageDeploymentService::class)->deviceBlocker($older, $sealed));
        $this->assertNull(app(ImageDeploymentService::class)->deviceBlocker($older, new GoldenImageVersion(['agent_sealed' => false])));
        $this->assertNotSame($token, $answer['bootstrap_config']['enrollment_token'], 'the reference PC comes back with its own rebind token');

        $plain = app(ImageCaptureService::class)->create($image, $this->pc('REF-2', serial: 'S-2', uuid: 'dddddddd-0000-0000-0000-000000000002'), null, 'No seal');
        $this->assertArrayNotHasKey('seal_token', app(ImageDeploymentService::class)->personalize($plain->refresh(), Device::query()->findOrFail($plain->device_id), 'https://dms.example'));
    }

    public function test_the_sealed_agent_page_shows_the_token_in_the_response_only_and_seals_with_a_typed_confirmation(): void
    {
        $group = $this->group();
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.imaging.sealed'))->assertOk()->assertSee('data-imaging-sealed', false)->assertSee('data-imaging-seal-create', false);

        $page = $this->post(route('admin.imaging.sealed.store'), ['name' => 'Lab image', 'group_id' => $group->id, 'max_uses' => 50, 'days' => 365, 'reuse_records' => '1'])->assertOk();
        $profile = AgentSealProfile::query()->firstOrFail();
        $token = (string) $profile->token_encrypted;
        $page->assertSee($token)->assertSee('-Sealed -SealTokenFile', false)->assertSessionMissing('seal_token');

        $this->post(route('admin.imaging.sealed.token', $profile))->assertOk()->assertSee($token);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'imaging.seal.token_viewed')->exists());

        $ref = $this->pc('REF-PC');
        $this->post(route('admin.imaging.sealed.seal', $profile), ['device_id' => $ref->id, 'reason' => 'Reference PC for 2027', 'confirm' => 'yes'])->assertSessionHasErrors('imaging');
        $this->assertFalse(DmsJob::query()->where('job_type', 'agent_seal')->exists());
        $this->post(route('admin.imaging.sealed.seal', $profile), ['device_id' => $ref->id, 'reason' => 'Reference PC for 2027', 'confirm' => 'SEAL'])->assertRedirect(route('admin.imaging.sealed'));
        $this->assertTrue(DmsJob::query()->where('job_type', 'agent_seal')->where('target_id', $ref->id)->exists());

        $this->post(route('admin.imaging.sealed.revoke', $profile))->assertRedirect();
        $this->assertSame('revoked', $profile->refresh()->state());
    }

    public function test_the_token_panel_keeps_the_profile_name_apart_from_the_translatable_sentences(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.imaging.sealed.store'), ['name' => 'Profil i', 'group_id' => $this->group()->id, 'max_uses' => 5, 'days' => 7])
            ->assertOk()
            ->assertSee('<span>Image token of</span> <span translate="no">Profil i</span>', false)
            ->assertSee('<span>Token</span>', false);
    }

    public function test_saving_a_group_image_without_an_image_shows_an_error(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.imaging.assignments.store'), ['group_id' => $this->group()->id, 'wave_size' => 5])
            ->assertSessionHasErrors(['golden_image_id' => 'Choose an image first. If there is none, create one in the image library.']);
    }

    public function test_the_missing_image_message_reads_in_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->withSession(['locale' => 'tr'])->from(route('admin.imaging.assignments'))
            ->post(route('admin.imaging.assignments.store'), ['group_id' => $this->group()->id, 'wave_size' => 5]);
        $html = $this->withSession(['locale' => 'tr'])->get(route('admin.imaging.assignments'))->assertOk()->getContent();
        $this->assertStringContainsString('Önce bir imaj seçin.', $html);
        $this->assertStringNotContainsString('Choose an image first.', $html);
    }
}
