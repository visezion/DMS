<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Imaging\BootEnvironment;
use App\Models\Imaging\DriverPack;
use App\Models\Imaging\GoldenImage;
use App\Models\Imaging\GoldenImageVersion;
use App\Models\Imaging\ImagingFile;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Imaging: the departure gate (deploy), the cartridge bay (boot environments) and the driver shelf. */
class ModernDeskImagingDeployTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function file(string $kind, string $name, array $meta = []): ImagingFile
    {
        return ImagingFile::query()->create(['id' => (string) Str::uuid(), 'kind' => $kind, 'origin' => 'upload', 'file_name' => $name, 'expected_bytes' => 1048576, 'received_bytes' => 1048576, 'status' => 'ready', 'sha256' => str_repeat('ab', 32), 'metadata' => $meta]);
    }

    private function version(string $status = 'approved'): GoldenImageVersion
    {
        $image = GoldenImage::query()->create(['id' => (string) Str::uuid(), 'name' => 'win11.lab', 'architecture' => 'amd64']);
        $file = $this->file('image', 'install.wim');

        return GoldenImageVersion::query()->create(['id' => (string) Str::uuid(), 'golden_image_id' => $image->id, 'version' => 1, 'file_id' => $file->id, 'wim_image_name' => 'win11.pro', 'edition_id' => 'Professional', 'os_build' => '26100', 'status' => $status, 'generalized' => 'yes', 'generalized_source' => 'attested', 'boot_signer' => 'uefi2023'])->fresh();
    }

    private function device(string $host = 'LAB2-PC07'): Device
    {
        return Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => $host, 'os_name' => 'Windows 11', 'status' => 'online', 'last_seen_at' => now(), 'agent_version' => '1.8.0']);
    }

    private function assertTurkish(string $html, string $label): void
    {
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($html, 'tr')), $label);
    }

    public function test_the_departure_gate_keeps_the_forms_and_the_confirmation_word(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $version = $this->version();
        $device = $this->device();
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'lab2.group']);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.imaging.deploy', $version))->assertOk()->getContent();
        $this->assertStringContainsString('data-img-modern="deploy"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.deploy.review', $version).'"', $html);
        $this->assertStringContainsString('name="group_id"', $html);
        $this->assertStringContainsString('name="device_ids[]"', $html);
        $this->assertStringContainsString('everything on its drive C: is replaced', $html);
        $this->assertStringNotContainsString('name="confirm"', $html);
        $this->assertStringContainsString('translate="no">LAB2-PC07', $html);
        $this->assertTurkish($html, 'deploy choose');

        // The review step with one ready and one skipped PC (the real checks need a domain and a boot environment, so the rows are given).
        $skipped = $this->device('LAB2-PC08');
        $rows = collect([['device' => $device, 'blocker' => null, 'pack' => null], ['device' => $skipped, 'blocker' => 'The agent is too old.', 'pack' => null]]);
        $review = view('admin.imaging.deploy', ['version' => $version->load('image'), 'blocker' => null, 'groups' => collect(), 'devices' => collect([$device]), 'review' => $rows, 'errors' => new \Illuminate\Support\ViewErrorBag])->render();
        $this->assertStringContainsString('data-imaging-review-modern', $review);
        $this->assertStringContainsString('data-review-device="'.$device->id.'"', $review);
        $this->assertStringContainsString('data-ok="0"', $review);
        $this->assertStringContainsString('action="'.route('admin.imaging.deploy.store', $version).'"', $review);
        $this->assertStringContainsString('name="device_ids[]" value="'.$device->id.'"', $review);
        foreach (['name="reason"', 'name="scheduled_at"', 'name="pilot"', 'name="reinstall_engine"', 'name="confirm"', 'placeholder="REIMAGE"'] as $needle) {
            $this->assertStringContainsString($needle, $review, $needle);
        }
        $this->assertTurkish($review, 'deploy review');
    }

    public function test_the_cartridge_bay_lists_environments_with_their_forms(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $wim = $this->file('boot_wim', 'boot.wim');
        $sdi = $this->file('boot_sdi', 'boot.sdi');
        $env = BootEnvironment::query()->create(['id' => (string) Str::uuid(), 'label' => 'winpe.new', 'architecture' => 'amd64', 'wim_file_id' => $wim->id, 'sdi_file_id' => $sdi->id, 'boot_signer' => 'uefi2023', 'status' => 'active', 'drivers' => ['iastor.vd']]);
        $this->file('boot_wim', 'spare-boot.wim');
        $this->file('boot_sdi', 'spare-boot.sdi');
        $draft = BootEnvironment::query()->create(['id' => (string) Str::uuid(), 'label' => 'winpe.old', 'architecture' => 'amd64', 'wim_file_id' => $wim->id, 'sdi_file_id' => $sdi->id, 'boot_signer' => 'pca2011', 'status' => 'draft']);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.imaging.boot'))->assertOk()->getContent();
        $this->assertStringContainsString('data-img-modern="boot"', $html);
        $this->assertStringContainsString('data-imaging-boot-env-card="'.$env->id.'"', $html);
        $this->assertStringContainsString('data-lit="1"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.boot.retire', $env).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.boot.activate', $draft).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.boot.destroy', $draft).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.boot.store').'"', $html);
        foreach (['label', 'adk_version', 'wim_file_id', 'sdi_file_id', 'boot_signer', 'drivers', 'notes'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html, $field);
        }
        $this->assertTurkish($html, 'boot');
    }

    public function test_the_driver_shelf_shows_packs_and_fleet_models(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $zip = $this->file('driver_pack', 'optiplex.zip', ['inf_files' => 12]);
        $pack = DriverPack::query()->create(['id' => (string) Str::uuid(), 'label' => 'dell.pack', 'manufacturer' => 'dell.inc', 'model' => 'opti.7010', 'architecture' => 'amd64', 'file_id' => $zip->id, 'status' => 'active']);
        $this->file('driver_pack', 'spare.zip', ['inf_files' => 3]);
        Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB2-PC08', 'os_name' => 'Windows 11', 'status' => 'online', 'last_seen_at' => now(), 'agent_version' => '1.8.0', 'tags' => ['inventory' => ['device_identity' => ['manufacturer' => 'dell.inc', 'model' => 'opti.7010']]]]);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.imaging.drivers'))->assertOk()->getContent();
        $this->assertStringContainsString('data-img-modern="drivers"', $html);
        $this->assertStringContainsString('data-imaging-pack-card="'.$pack->id.'"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.drivers.toggle', $pack).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.drivers.destroy', $pack).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.drivers.store').'"', $html);
        foreach (['label', 'manufacturer', 'model', 'sku', 'architecture', 'file_id', 'notes'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html, $field);
        }
        $this->assertTurkish($html, 'drivers');
    }
}
