<?php

namespace Tests\Feature\Imaging;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DeviceIdentity;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\EnrollmentToken;
use App\Models\Imaging\BootEnvironment;
use App\Models\Imaging\GoldenImage;
use App\Models\Imaging\GoldenImageVersion;
use App\Models\Imaging\ImageAssignment;
use App\Models\Imaging\ImageDeployment;
use App\Models\Imaging\ImagingFile;
use App\Models\JobRun;
use App\Services\Imaging\ChunkedUploadService;
use App\Services\Imaging\ImageAssignmentService;
use App\Services\Imaging\ImageCaptureService;
use App\Services\Imaging\ImageDeploymentService;
use App\Services\Imaging\ImagingKitService;
use App\Services\Imaging\ImagingReadiness;
use App\Services\Imaging\UnattendBuilder;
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

/** Golden image deployment on the server: checks, jobs, personalization, rebind, report, cancel, scheduler, kits, group images, capture. */
class ImagingDeploymentTest extends TestCase
{
    use BuildsWimFiles;
    use CreatesProtectionFixtures;
    use GroupPolicyFixtures;
    use RefreshDatabase;
    use SignsDeviceRequests;

    private const BLOB = 'ARAIAMzMzMygAQAAAAAAAAAAAgABAAAAAQAAAAQAAgABAAAAAQAAAGgBAAABAAAAAAAAAAAAAgABAAAAAQAAAIgBAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['imaging.chunk_bytes' => 1048576, 'imaging.wimlib_path' => '', 'queue.default' => 'sync']);
        $this->setUpGroupPolicy();
    }

    private function readyFile(string $kind, string $name, string $bytes): ImagingFile
    {
        Storage::disk('local')->put('imaging/incoming/'.$name, $bytes);
        $file = app(ChunkedUploadService::class)->registerExisting($kind, $name, null);
        $this->artisan('dms:imaging:process', ['--limit' => 10]);

        return $file->refresh();
    }

    /** @return array{0:GoldenImageVersion,1:GoldenImage} an approved, generalized version and an active boot environment */
    private function library(int $pilotRequired = 1): array
    {
        $image = GoldenImage::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2', 'architecture' => 'amd64']);
        $file = $this->readyFile('image', 'install.wim', $this->wimBytes(['Windows 11 Education']));
        $version = GoldenImageVersion::query()->create([
            'id' => (string) Str::uuid(), 'golden_image_id' => $image->id, 'version' => 1, 'file_id' => $file->id, 'wim_index' => 1,
            'wim_image_name' => 'Windows 11 Education', 'generalized' => 'yes', 'generalized_source' => 'attested', 'contains_agent' => false,
            'status' => 'approved', 'pilot_required' => $pilotRequired,
        ]);
        $wim = $this->readyFile('boot_wim', 'boot.wim', $this->wimBytes(['Microsoft Windows PE'], installationType: 'WindowsPE'));
        $sdi = $this->readyFile('boot_sdi', 'boot.sdi', '$SDI0001'.str_repeat("\0", 3000));
        BootEnvironment::query()->create(['id' => (string) Str::uuid(), 'label' => 'WinPE', 'architecture' => 'amd64', 'wim_file_id' => $wim->id, 'sdi_file_id' => $sdi->id, 'boot_signer' => 'uefi2023', 'status' => 'active']);

        return [$version->fresh(), $image];
    }

    private function pc(string $name = 'LAB2-PC07', bool $joined = true, string $agent = '1.8.0', ?string $engine = '0.7.0', string $uuid = '4c4c4544-0042-3510-8048-b4c04f4b4b33'): Device
    {
        $device = Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => $name, 'os_name' => 'Windows 11', 'status' => 'online', 'last_seen_at' => now(), 'agent_version' => $agent,
            'tags' => ['inventory' => ['device_identity' => ['domain_joined' => $joined, 'manufacturer' => 'VMware, Inc.', 'model' => 'VMware20,1', 'smbios_uuid' => $uuid]]],
        ]);
        if ($engine !== null) {
            DeviceProtectionState::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'engine_installed' => true, 'engine_version' => $engine]);
        }

        return $device;
    }

    private function deploy(GoldenImageVersion $version, Device $device, bool $pilot = true): ImageDeployment
    {
        $result = app(ImageDeploymentService::class)->create($version, collect([$device]), null, 'Term image for lab 2', null, $pilot);
        $this->assertSame([], $result['skipped']);

        return $result['created'][0];
    }

    private function finishJob(string $jobId, string $status = 'success', array $result = []): void
    {
        $job = DmsJob::query()->findOrFail($jobId);
        $run = JobRun::query()->where('job_id', $jobId)->firstOrFail();
        app(ImageDeploymentService::class)->onJobResult($job, $run, $status, $result);
    }

    public function test_a_golden_image_deployment_end_to_end_on_the_server(): void
    {
        $this->sambaConnection();
        FakeSambaToolRunner::$stdout['provision'] = "Provisioning computer 'LAB2-PC07' in domain 'DMSLAB' successful.\n".self::BLOB."\n";
        [$version] = $this->library();
        $device = $this->pc();

        $deployment = $this->deploy($version, $device);
        $this->assertSame(ImageDeployment::STAGING, $deployment->status);
        $stage = DmsJob::query()->findOrFail($deployment->stage_job_id);
        $this->assertSame('image_stage', $stage->job_type);
        $this->assertSame($version->file->sha256, $stage->payload['image']['sha256']);
        $this->assertNotEmpty($stage->payload['image']['chunk_hashes']);
        $this->assertStringContainsString('signature=', $stage->payload['winpe']['wim']['url']);
        $this->assertSame(ImageDeployment::baselineId($version->id), $stage->payload['baseline_id']);

        // The signed link only serves the files of this deployment.
        $path = parse_url($stage->payload['image']['url'], PHP_URL_PATH).'?'.parse_url($stage->payload['image']['url'], PHP_URL_QUERY);
        $this->get($path, ['Range' => 'bytes=0-4'])->assertStatus(206);
        $other = $this->readyFile('image', 'other.wim', $this->wimBytes(['Other']));
        $forged = \Illuminate\Support\Facades\URL::temporarySignedRoute('imaging.file.download', now()->addHour(), ['file' => $other->id, 'deployment' => $deployment->id], absolute: false);
        $this->get($forged)->assertForbidden();

        $this->finishJob($stage->id);
        $deployment->refresh();
        $this->assertSame(ImageDeployment::ARMING, $deployment->status);
        $deploy = DmsJob::query()->findOrFail($deployment->deploy_job_id);
        $this->assertTrue($deploy->payload['bootex']);
        $this->assertSame('1', $deploy->payload['marker']['version']);

        // The PC fetches its one-time personalization (device-signed request).
        [$public, $secret] = $this->newRequestSigningKeypair();
        DeviceIdentity::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'identity_type' => 'request_signing_ed25519', 'public_key_pem' => $public, 'cert_thumbprint_sha256' => hash('sha256', base64_decode($public)), 'valid_from' => now(), 'valid_to' => now()->addYear(), 'revoked' => false]);
        $uri = '/api/v1/device/imaging/deployments/'.$deployment->id.'/personalize';
        $answer = $this->signedDevicePost($uri, [], $device->id, $secret, 'GET')->assertOk()->json();
        $this->assertStringContainsString('<ComputerName>LAB2-PC07</ComputerName>', $answer['unattend_xml']);
        $this->assertStringContainsString('<AccountData>'.self::BLOB.'</AccountData>', $answer['unattend_xml']);
        $this->assertStringContainsString('PreventDeviceEncryption', $answer['unattend_xml']);
        $this->assertStringContainsString('DMS IMAGING BOOTSTRAP', $answer['bootstrap_script']);
        $this->assertSame(64, strlen($answer['bootstrap_config']['enrollment_token']));
        $this->assertContains('provision', FakeSambaToolRunner::subs());
        $this->assertStringNotContainsString(self::BLOB, json_encode(DB::table('audit_logs')->get()));
        // Only once.
        $this->signedDevicePost($uri, [], $device->id, $secret, 'GET')->assertStatus(409);

        $this->finishJob($deploy->id);
        $this->assertSame(ImageDeployment::ARMED, $deployment->refresh()->status);

        // The re-imaged PC enrols with the rebind token: same device, new key, old key revoked.
        [$newPublic] = $this->newRequestSigningKeypair();
        $enrol = $this->postJson('/api/v1/device/enroll', [
            'enrollment_token' => $answer['bootstrap_config']['enrollment_token'],
            'request_signing_public_key' => $newPublic,
            'device_facts' => ['hostname' => 'LAB2-PC07', 'os_name' => 'Windows 11', 'agent_version' => '1.8.0', 'inventory' => ['device_identity' => ['smbios_uuid' => '4C4C4544-0042-3510-8048-B4C04F4B4B33']]],
        ])->assertCreated();
        $this->assertSame($device->id, $enrol->json('device_id'));
        $this->assertSame(1, Device::query()->count());
        $this->assertTrue((bool) DeviceIdentity::query()->where('public_key_pem', $public)->value('revoked'));
        $this->assertFalse((bool) DeviceIdentity::query()->where('public_key_pem', $newPublic)->value('revoked'));
        $this->assertSame(ImageDeployment::ENROLLED, $deployment->refresh()->status);

        // The agent reports the runner's result: done, pilot counted.
        $done = app(ImageDeploymentService::class)->onRecoveryReport($device->fresh(), ['op' => 'reimage', 'ok' => true, 'message' => 'image applied and personalized', 'attempt' => 1, 'deployment_id' => $deployment->id, 'steps' => [['name' => 'apply_image', 'ok' => true, 'detail' => 'try 1']]]);
        $this->assertSame(ImageDeployment::DONE, $done->status);
        $this->assertSame(1, $version->fresh()->pilot_succeeded);
        $this->assertTrue($version->fresh()->pilotPassed());
    }

    public function test_a_rebind_token_refuses_another_machine_and_is_not_consumed(): void
    {
        [$version] = $this->library();
        $device = $this->pc(joined: false);
        $deployment = $this->deploy($version, $device);
        $this->finishJob($deployment->stage_job_id);
        $answer = app(ImageDeploymentService::class)->personalize($deployment->refresh(), $device, 'https://dms.example');
        $this->assertStringNotContainsString('UnattendedJoin', $answer['unattend_xml']);

        [$key] = $this->newRequestSigningKeypair();
        $this->postJson('/api/v1/device/enroll', [
            'enrollment_token' => $answer['bootstrap_config']['enrollment_token'], 'request_signing_public_key' => $key,
            'device_facts' => ['hostname' => 'THIEF', 'os_name' => 'Windows 11', 'agent_version' => '1.8.0', 'inventory' => ['device_identity' => ['smbios_uuid' => '00000000-0000-0000-0000-000000000000']]],
        ])->assertStatus(422);
        $this->assertSame(0, (int) EnrollmentToken::query()->where('purpose', 'rebind')->value('use_count'));
        $this->assertSame(1, Device::query()->count());
    }

    public function test_pcs_that_cannot_be_reimaged_are_skipped_with_the_reason(): void
    {
        [$version] = $this->library();
        $result = app(ImageDeploymentService::class)->create($version, collect([
            $this->pc('OLD-AGENT', agent: '1.7.10'), $this->pc('NO-ENGINE', engine: null), $this->pc('OLD-ENGINE', engine: '0.6.7-preview'), $this->pc('JOINED', joined: true),
        ]), null, 'Term image', null, true);

        $this->assertSame([], $result['created']);
        $this->assertStringContainsString('agent 1.8.0', $result['skipped']['OLD-AGENT']);
        $this->assertStringContainsString('protection engine', $result['skipped']['NO-ENGINE']);
        $this->assertStringContainsString('protection engine', $result['skipped']['OLD-ENGINE']);
        $this->assertStringContainsString('domain join cannot be prepared', $result['skipped']['JOINED']);
    }

    public function test_the_pilot_gate_and_one_deployment_per_pc(): void
    {
        [$version] = $this->library(pilotRequired: 1);
        $a = $this->pc('A', joined: false);
        $b = $this->pc('B', joined: false);

        $this->expectExceptionMessageMatches('/not passed its pilot/');
        try {
            app(ImageDeploymentService::class)->create($version, collect([$a]), null, 'Term image', null, false);
        } finally {
            $this->deploy($version, $a, pilot: true);
            $again = app(ImageDeploymentService::class)->create($version, collect([$a]), null, 'Term image', null, true);
            $this->assertStringContainsString('already in progress', $again['skipped']['A'] ?? '');
            try {
                app(ImageDeploymentService::class)->create($version, collect([$b]), null, 'Term image', null, true);
                $this->fail('a second pilot PC beyond pilot_required must be refused');
            } catch (\App\Services\Imaging\ImagingException $e) {
                $this->assertStringContainsString('may cover 1', $e->getMessage());
            }
        }
    }

    public function test_cancel_before_and_after_arming_and_the_scheduler(): void
    {
        [$version] = $this->library(pilotRequired: 0);
        $service = app(ImageDeploymentService::class);

        $early = $this->deploy($version, $this->pc('EARLY', joined: false), pilot: false);
        $service->cancel($early, null);
        $this->assertSame(ImageDeployment::CANCELLED, $early->refresh()->status);
        $this->assertSame('cancelled', DmsJob::query()->find($early->stage_job_id)->status);

        $armed = $this->deploy($version, $this->pc('ARMED', joined: false), pilot: false);
        $this->finishJob($armed->stage_job_id);
        $this->finishJob($armed->refresh()->deploy_job_id);
        $service->cancel($armed->refresh(), null);
        $cancelJob = DmsJob::query()->where('job_type', 'image_cancel')->where('target_id', $armed->device_id)->firstOrFail();
        $this->finishJob($cancelJob->id);
        $this->assertSame(ImageDeployment::CANCELLED, $armed->refresh()->status);

        $later = app(ImageDeploymentService::class)->create($version, collect([$this->pc('LATER', joined: false)]), null, 'Night re-image', now()->addHour(), false)['created'][0];
        $this->finishJob($later->stage_job_id);
        $this->assertSame(ImageDeployment::STAGED, $later->refresh()->status);
        $this->travel(2)->hours();
        $this->artisan('dms:imaging:tick')->assertSuccessful();
        $this->assertSame(ImageDeployment::ARMING, $later->refresh()->status);
        $this->finishJob($later->deploy_job_id);
        $this->travel(7)->hours();
        $this->artisan('dms:imaging:tick')->expectsOutputToContain('1 stalled')->assertSuccessful();
        $this->assertSame(ImageDeployment::STALLED, $later->refresh()->status);
    }

    public function test_the_answer_file_is_valid_and_never_holds_a_plain_password(): void
    {
        $xml = (new UnattendBuilder())->build(['computer_name' => 'lab2-pc07', 'odj_blob' => null, 'local_admin_password' => 'S3cret-Pass!word', 'bootstrap_path' => 'C:\\DMSRecovery\\stage\\bootstrap\\imaging-bootstrap.ps1']);
        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadXML($xml));
        $this->assertStringNotContainsString('S3cret-Pass!word', $xml);
        $this->assertStringContainsString(UnattendBuilder::encodePassword('S3cret-Pass!word'), $xml);
        $this->assertStringContainsString('<ComputerName>LAB2-PC07</ComputerName>', $xml);
        $this->assertSame(2, substr_count($xml, 'pass="'));
        $this->expectException(\App\Services\Imaging\ImagingException::class);
        (new UnattendBuilder())->build(['computer_name' => '12345', 'odj_blob' => null, 'local_admin_password' => 'x', 'bootstrap_path' => 'C:\\a.ps1']);
    }

    public function test_usb_kits_enrol_into_the_group_and_join_the_domain_once(): void
    {
        $this->sambaConnection();
        FakeSambaToolRunner::$stdout['provision'] = self::BLOB;
        [$version] = $this->library(pilotRequired: 0);
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2']);
        $kits = app(ImagingKitService::class);
        $kit = $kits->create($version, $group->id, 'Lab 2 kit', 'LAB2-{serial}', 2, 7, false, true, null);

        $first = $kits->configuration($kit, null);
        $second = $kits->configuration($kit->refresh(), null);
        $this->assertNotSame($first['enrollment_token'], $second['enrollment_token']);
        $this->assertStringContainsString(ImagingKitService::NAME_PLACEHOLDER, $second['unattend_template']);
        $this->assertStringContainsString('kit=', $second['image']['url']);

        [$key] = $this->newRequestSigningKeypair();
        $this->postJson('/api/v1/device/enroll', ['enrollment_token' => $first['enrollment_token'], 'request_signing_public_key' => $key, 'device_facts' => ['hostname' => 'LAB2-X', 'os_name' => 'Windows 11', 'agent_version' => '1.8.0']])->assertStatus(422);
        $id = $this->postJson('/api/v1/device/enroll', ['enrollment_token' => $second['enrollment_token'], 'request_signing_public_key' => $key, 'device_facts' => ['hostname' => 'LAB2-CZC1', 'os_name' => 'Windows 11', 'agent_version' => '1.8.0']])->assertCreated()->json('device_id');
        $this->assertTrue(DB::table('device_group_memberships')->where('device_group_id', $group->id)->where('device_id', $id)->exists());
        $this->assertTrue(DmsJob::query()->where('job_type', 'domain_join_odj')->where('target_id', $id)->exists());

        $device = Device::query()->findOrFail($id);
        $this->assertSame(self::BLOB, $kits->domainJoinBlob($device));
        $this->expectExceptionMessageMatches('/already handed out/');
        $kits->domainJoinBlob($device);
    }

    public function test_group_images_report_compliance_and_replace_in_their_window(): void
    {
        [$version, $image] = $this->library(pilotRequired: 0);
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2']);
        $current = $this->pc('CURRENT', joined: false);
        $tags = $current->tags;
        $tags['inventory']['imaging'] = ['version_id' => $version->id];
        $current->forceFill(['tags' => $tags])->save();
        $old = $this->pc('OLD', joined: false, uuid: 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee');
        DB::table('device_group_memberships')->insert([['device_group_id' => $group->id, 'device_id' => $current->id, 'created_at' => now()], ['device_group_id' => $group->id, 'device_id' => $old->id, 'created_at' => now()]]);

        $service = app(ImageAssignmentService::class);
        $assignment = $service->assign($group->id, $image, null, true, null, now()->format('H:i'), 5, null);
        $rows = collect($service->compliance($assignment))->keyBy(fn ($r) => $r['device']->hostname);
        $this->assertTrue($rows['CURRENT']['compliant']);
        $this->assertFalse($rows['OLD']['compliant']);

        $this->assertSame(1, $service->runDue());
        $this->assertSame(1, ImageDeployment::query()->where('device_id', $old->id)->count());
        $this->assertSame(0, $service->runDue(), 'one run per window');
    }

    public function test_a_capture_round_trip_becomes_a_draft_version(): void
    {
        [, $image] = $this->library();
        $device = $this->pc('REF-PC', joined: false);
        $captures = app(ImageCaptureService::class);
        $deployment = $captures->create($image, $device, null, 'Spring term software');
        $job = DmsJob::query()->findOrFail($deployment->deploy_job_id);
        $this->assertSame('image_capture', $job->job_type);
        $this->finishJob($job->id);
        $this->assertSame(ImageDeployment::ARMED, $deployment->refresh()->status);
        $deployment->forceFill(['status' => ImageDeployment::ENROLLED])->save();

        $bytes = $this->wimBytes(['DMS capture']);
        $sha = hash('sha256', $bytes);
        app(ImageDeploymentService::class)->onRecoveryReport($device, ['op' => 'capture', 'ok' => true, 'message' => 'captured', 'deployment_id' => $deployment->id, 'capture_file' => 'capture-x.wim', 'capture_sha256' => $sha, 'capture_size_bytes' => strlen($bytes)]);
        $this->assertSame(ImageDeployment::UPLOADING, $deployment->refresh()->status);

        $file = $captures->startUpload($deployment, strlen($bytes), $sha);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $bytes);
        rewind($stream);
        $captures->appendChunk($deployment->refresh(), 0, strlen($bytes), strlen($bytes), $stream);
        $this->artisan('dms:imaging:process')->assertSuccessful();

        $deployment->refresh();
        $this->assertSame(ImageDeployment::DONE, $deployment->status);
        $version = GoldenImageVersion::query()->findOrFail($deployment->captured_version_id);
        $this->assertSame('yes', $version->generalized);
        $this->assertSame('capture', $version->generalized_source);
        $this->assertSame('draft', $version->status);
        $this->assertSame('capture', $file->refresh()->origin);
    }

    public function test_imaging_pages_render(): void
    {
        [$version] = $this->library();
        $this->actingAs($this->makeSuperAdmin());
        $deployment = $this->deploy($version, $this->pc(joined: false));
        $this->get(route('admin.imaging.deploy', $version))->assertOk()->assertSee('data-imaging-choose', false);
        $this->post(route('admin.imaging.deploy.review', $version), ['device_ids' => [$deployment->device_id]])->assertOk()->assertSee('data-imaging-review', false);
        $this->get(route('admin.imaging.deployments'))->assertOk()->assertSee('data-imaging-deployment-list', false);
        $this->get(route('admin.imaging.deployments.show', $deployment))->assertOk()->assertSee('data-imaging-deployment-detail', false);
        $this->get(route('admin.imaging.assignments'))->assertOk()->assertSee('data-imaging-assignments', false);
        $this->get(route('admin.imaging.kits'))->assertOk()->assertSee('data-imaging-kits', false);
        $this->get(route('admin.imaging.readiness'))->assertOk()->assertSee('data-readiness-summary', false);
        $this->get(route('admin.imaging.kits.tool'))->assertOk()->assertSee('New-DmsImagingKit');
        $this->assertCount(10, app(ImagingReadiness::class)->criteria());
    }
}
