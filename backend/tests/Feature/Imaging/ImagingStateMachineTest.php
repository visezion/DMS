<?php

namespace Tests\Feature\Imaging;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\EnrollmentToken;
use App\Models\Imaging\BootEnvironment;
use App\Models\Imaging\GoldenImage;
use App\Models\Imaging\GoldenImageVersion;
use App\Models\Imaging\ImageDeployment;
use App\Models\Imaging\ImagingFile;
use App\Models\JobRun;
use App\Services\Imaging\ChunkedUploadService;
use App\Services\Imaging\ImageDeploymentService;
use App\Services\Imaging\ImageLibraryService;
use App\Services\Imaging\ImagingException;
use App\Services\Imaging\ImagingKitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Imaging\Concerns\BuildsWimFiles;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\GroupPolicyFixtures;
use Tests\TestCase;

/** Robustness of the deployment state machine: late and repeated results, library changes, stranded deployments, cancel, races. */
class ImagingStateMachineTest extends TestCase
{
    use BuildsWimFiles;
    use CreatesProtectionFixtures;
    use GroupPolicyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['imaging.chunk_bytes' => 1048576, 'imaging.wimlib_path' => '', 'queue.default' => 'sync']);
        $this->setUpGroupPolicy();
    }

    private function service(): ImageDeploymentService
    {
        return app(ImageDeploymentService::class);
    }

    private function readyFile(string $kind, string $name, string $bytes): ImagingFile
    {
        Storage::disk('local')->put('imaging/incoming/'.$name, $bytes);
        $file = app(ChunkedUploadService::class)->registerExisting($kind, $name, null);
        $this->artisan('dms:imaging:process', ['--limit' => 10]);

        return $file->refresh();
    }

    private function library(int $pilotRequired = 0): GoldenImageVersion
    {
        $image = GoldenImage::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2', 'architecture' => 'amd64']);
        $file = $this->readyFile('image', 'install.wim', $this->wimBytes(['Windows 11 Education']));
        $version = GoldenImageVersion::query()->create([
            'id' => (string) Str::uuid(), 'golden_image_id' => $image->id, 'version' => 1, 'file_id' => $file->id, 'wim_index' => 1,
            'generalized' => 'yes', 'generalized_source' => 'attested', 'contains_agent' => false, 'status' => 'approved', 'pilot_required' => $pilotRequired,
        ]);
        $wim = $this->readyFile('boot_wim', 'boot.wim', $this->wimBytes(['Microsoft Windows PE'], installationType: 'WindowsPE'));
        $sdi = $this->readyFile('boot_sdi', 'boot.sdi', '$SDI0001'.str_repeat("\0", 3000));
        BootEnvironment::query()->create(['id' => (string) Str::uuid(), 'label' => 'WinPE', 'architecture' => 'amd64', 'wim_file_id' => $wim->id, 'sdi_file_id' => $sdi->id, 'boot_signer' => 'uefi2023', 'status' => 'active']);

        return $version->fresh();
    }

    private function pc(string $name = 'LAB2-PC07', ?string $uuid = '4c4c4544-0042-3510-8048-b4c04f4b4b33'): Device
    {
        $device = Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => $name, 'os_name' => 'Windows 11', 'status' => 'online', 'last_seen_at' => now(), 'agent_version' => '1.8.1',
            'tags' => ['inventory' => ['device_identity' => array_filter(['domain_joined' => false, 'smbios_uuid' => $uuid])]],
        ]);
        DeviceProtectionState::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'engine_installed' => true, 'engine_version' => '0.7.1']);

        return $device;
    }

    private function deploy(GoldenImageVersion $version, Device $device, ?\Illuminate\Support\Carbon $at = null, bool $pilot = false): ImageDeployment
    {
        $result = $this->service()->create($version, collect([$device]), null, 'Term image for lab 2', $at, $pilot);
        $this->assertSame([], $result['skipped']);

        return $result['created'][0];
    }

    private function finish(string $jobId, string $status = 'success'): void
    {
        $job = DmsJob::query()->findOrFail($jobId);
        $this->service()->onJobResult($job, JobRun::query()->where('job_id', $jobId)->firstOrFail(), $status, ['message' => 'x']);
    }

    private function armed(GoldenImageVersion $version, Device $device): ImageDeployment
    {
        $deployment = $this->deploy($version, $device);
        $this->finish($deployment->stage_job_id);
        $deployment->refresh();
        $this->service()->personalize($deployment, $device, 'https://dms.example');
        $this->finish($deployment->deploy_job_id);

        return $deployment->refresh();
    }

    public function test_a_late_stage_result_after_cancel_never_arms_the_pc(): void
    {
        $version = $this->library();
        $deployment = $this->deploy($version, $this->pc());
        $this->service()->cancel($deployment, null);
        $this->assertSame(ImageDeployment::CANCELLED, $deployment->refresh()->status);

        $this->finish($deployment->stage_job_id);

        $this->assertSame(ImageDeployment::CANCELLED, $deployment->refresh()->status);
        $this->assertSame(0, DmsJob::query()->where('job_type', 'image_deploy')->count());
    }

    public function test_a_repeated_stage_result_arms_only_once_and_a_late_deploy_result_does_not_move_a_finished_deployment(): void
    {
        $version = $this->library();
        $device = $this->pc();
        $deployment = $this->deploy($version, $device, pilot: true);
        $this->finish($deployment->stage_job_id);
        $this->finish($deployment->stage_job_id);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'image_deploy')->count());

        $deployment->refresh();
        $this->service()->personalize($deployment, $device, 'https://dms.example');
        $this->finish($deployment->deploy_job_id);
        $this->service()->onRecoveryReport($device, ['op' => 'reimage', 'ok' => true, 'deployment_id' => $deployment->id]);
        $this->assertSame(ImageDeployment::DONE, $deployment->refresh()->status);
        $this->assertSame(1, $version->fresh()->pilot_succeeded);

        $this->finish($deployment->deploy_job_id);
        $this->service()->onRecoveryReport($device, ['op' => 'reimage', 'ok' => true, 'deployment_id' => $deployment->id]);
        $this->assertSame(ImageDeployment::DONE, $deployment->refresh()->status);
        $this->assertSame(1, $version->fresh()->pilot_succeeded, 'a repeated report does not count the pilot twice');
    }

    public function test_a_report_for_another_deployment_never_decides_the_armed_one(): void
    {
        $version = $this->library();
        $device = $this->pc();
        $deployment = $this->armed($version, $device);

        $this->assertNull($this->service()->onRecoveryReport($device, ['op' => 'reimage', 'ok' => false, 'deployment_id' => (string) Str::uuid()]));
        $this->assertSame(ImageDeployment::ARMED, $deployment->refresh()->status);
    }

    public function test_a_retired_version_is_never_armed_but_a_newer_winpe_does_not_stop_running_deployments(): void
    {
        $version = $this->library();
        $deployment = $this->deploy($version, $this->pc(), now()->addHour());
        $this->finish($deployment->stage_job_id);
        $this->assertSame(ImageDeployment::STAGED, $deployment->refresh()->status);

        // Activating another WinPE retires the old one: the staged PC still holds a verified copy.
        BootEnvironment::query()->update(['status' => 'retired']);
        $this->travel(2)->hours();
        $this->artisan('dms:imaging:tick')->assertSuccessful();
        $this->assertSame(ImageDeployment::ARMING, $deployment->refresh()->status);

        $other = $this->deploy($this->libraryVersion2($version), $this->pc('LAB2-PC08', 'aaaaaaaa-0000-0000-0000-000000000001'), now()->addHour());
        $this->finish($other->stage_job_id);
        app(ImageLibraryService::class)->retire(GoldenImageVersion::query()->findOrFail($other->golden_image_version_id), null);
        $this->travel(2)->hours();
        $this->artisan('dms:imaging:tick')->assertSuccessful();
        $this->assertSame(ImageDeployment::FAILED, $other->refresh()->status);
        $this->assertStringContainsString('Not started', (string) $other->error);
    }

    private function libraryVersion2(GoldenImageVersion $v1): GoldenImageVersion
    {
        BootEnvironment::query()->update(['status' => 'active']);
        $file = $this->readyFile('image', 'install2.wim', $this->wimBytes(['Windows 11 Pro']));

        return GoldenImageVersion::query()->create([
            'id' => (string) Str::uuid(), 'golden_image_id' => $v1->golden_image_id, 'version' => 2, 'file_id' => $file->id, 'wim_index' => 1,
            'generalized' => 'yes', 'generalized_source' => 'attested', 'contains_agent' => false, 'status' => 'approved', 'pilot_required' => 0,
        ]);
    }

    public function test_deployments_that_never_move_are_failed_or_stalled_by_the_scheduler(): void
    {
        $version = $this->library();
        $staging = $this->deploy($version, $this->pc('A1', 'aaaaaaaa-0000-0000-0000-0000000000a1'));
        $arming = $this->deploy($version, $this->pc('A2', 'aaaaaaaa-0000-0000-0000-0000000000a2'));
        $this->finish($arming->stage_job_id);
        $enrolled = $this->armed($version, $device = $this->pc('A3', 'aaaaaaaa-0000-0000-0000-0000000000a3'));
        ImageDeployment::query()->whereKey($enrolled->id)->update(['status' => ImageDeployment::ENROLLED, 'enrolled_at' => now()]);

        $this->travel(4)->days();
        $this->artisan('dms:imaging:tick')->assertSuccessful();

        $this->assertSame(ImageDeployment::FAILED, $staging->refresh()->status);
        $this->assertSame(ImageDeployment::FAILED, $arming->refresh()->status);
        $this->assertSame(ImageDeployment::STALLED, $enrolled->refresh()->status);

        // A stalled deployment blocks a new one until an admin closes it.
        $this->assertStringContainsString('stalled', (string) $this->service()->deviceBlocker($device));
        $this->service()->cancel($enrolled, null);
        $this->assertSame(ImageDeployment::CANCELLED, $enrolled->refresh()->status);
        $this->assertNull($this->service()->deviceBlocker($device));
    }

    public function test_cancelling_an_armed_deployment_keeps_the_token_until_the_pc_confirms_and_is_idempotent(): void
    {
        $version = $this->library();
        $device = $this->pc();
        $deployment = $this->armed($version, $device);
        $token = EnrollmentToken::query()->findOrFail($deployment->rebind_token_id);

        $this->service()->cancel($deployment, null);
        $this->service()->cancel($deployment->refresh(), null);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'image_cancel')->count());
        $this->assertNull($token->refresh()->revoked_at, 'the PC may still re-image: its token must keep working');

        $cancel = DmsJob::query()->where('job_type', 'image_cancel')->firstOrFail();
        $this->finish($cancel->id);
        $this->assertSame(ImageDeployment::CANCELLED, $deployment->refresh()->status);
        $this->assertNotNull($token->refresh()->revoked_at);
    }

    public function test_the_personalization_is_refused_once_a_cancel_was_requested(): void
    {
        $version = $this->library();
        $device = $this->pc();
        $deployment = $this->deploy($version, $device);
        $this->finish($deployment->stage_job_id);
        $deployment->refresh();
        $this->service()->cancel($deployment, null);

        $this->expectException(ImagingException::class);
        $this->service()->personalize($deployment->refresh(), $device, 'https://dms.example');
    }

    public function test_a_pc_without_a_hardware_id_is_not_reimaged(): void
    {
        $this->library();
        $this->assertStringContainsString('hardware ID', (string) $this->service()->deviceBlocker($this->pc('NOUUID', null)));
        $this->assertStringContainsString('hardware ID', (string) $this->service()->deviceBlocker($this->pc('ZERO', '00000000-0000-0000-0000-000000000000')));
        $this->assertNull($this->service()->deviceBlocker($this->pc('BRACES', '{4C4C4544-0042-3510-8048-B4C04F4B4B33}')));
    }

    public function test_a_version_in_use_cannot_be_deleted(): void
    {
        $version = $this->library();
        $deployment = $this->deploy($version, $this->pc());
        app(ImageLibraryService::class)->retire($version, null);

        try {
            app(ImageLibraryService::class)->deleteVersion($version->fresh(), null);
            $this->fail('a version with a running deployment must not be deleted');
        } catch (ImagingException $e) {
            $this->assertStringContainsString('not finished', $e->getMessage());
        }
        $this->service()->cancel($deployment->refresh(), null);
        app(ImageLibraryService::class)->deleteVersion($version->fresh(), null);
        $this->assertNull(GoldenImageVersion::query()->find($version->id));
    }

    public function test_a_kit_never_enrols_more_pcs_than_its_limit_across_configuration_downloads(): void
    {
        $version = $this->library();
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2']);
        $kits = app(ImagingKitService::class);
        $kit = $kits->create($version, $group->id, 'Lab 2 kit', 'LAB2-{serial}', 2, 7, false, false, null);

        $first = $kits->configuration($kit, null);
        $kits->onKitEnrolled(EnrollmentToken::query()->findOrFail($kit->refresh()->enrollment_token_id), $this->pc('K1', 'bbbbbbbb-0000-0000-0000-000000000001'));
        $second = $kits->configuration($kit->refresh(), null);
        $this->assertSame(1, EnrollmentToken::query()->findOrFail($kit->refresh()->enrollment_token_id)->max_uses);
        $kits->onKitEnrolled(EnrollmentToken::query()->findOrFail($kit->enrollment_token_id), $this->pc('K2', 'bbbbbbbb-0000-0000-0000-000000000002'));

        $this->expectExceptionMessageMatches('/enrolled all 2/');
        $kits->configuration($kit->refresh(), null);
        unset($first, $second);
    }
}
