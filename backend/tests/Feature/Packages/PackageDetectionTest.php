<?php

namespace Tests\Feature\Packages;

use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Services\Packages\PackageDeliveryService;
use App\Services\Packages\PackagePayloadBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * The detection rule of a package version reaches the agent in the shape it checks. Versions saved by the form used to keep
 * {type, value}, which the payload dropped, so the PC never checked whether an install really worked.
 */
class PackageDetectionTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_each_form_value_becomes_the_rule_the_agent_checks(): void
    {
        $this->assertSame(['type' => 'file', 'path' => 'C:\\Program Files\\7-Zip\\7z.exe'], PackagePayloadBuilder::detectionFromForm('file', ' C:\\Program Files\\7-Zip\\7z.exe '));
        $this->assertSame(['type' => 'product_code', 'product_code' => '{23170F69-40C1-2702-2409-000001000000}'], PackagePayloadBuilder::detectionFromForm('product_code', '{23170f69-40c1-2702-2409-000001000000}'));
        $this->assertSame(['type' => 'registry', 'path' => 'HKLM\\SOFTWARE\\Vendor\\App', 'name' => 'Version', 'expected' => '2.1'], PackagePayloadBuilder::detectionFromForm('registry', 'HKLM\\SOFTWARE\\Vendor\\App | Version | 2.1'));
        $this->assertSame(['type' => 'version', 'path' => 'C:\\App\\app.exe', 'min_version' => '2.1.0'], PackagePayloadBuilder::detectionFromForm('version', 'C:\\App\\app.exe|2.1.0'));

        $this->assertNull(PackagePayloadBuilder::detectionFromForm('registry', 'HKLM\\SOFTWARE\\Vendor\\App'));
        $this->assertNull(PackagePayloadBuilder::detectionFromForm('version', 'C:\\App\\app.exe|latest'));
        $this->assertNull(PackagePayloadBuilder::detectionFromForm('product_code', 'not-a-guid'));
        $this->assertNull(PackagePayloadBuilder::detectionFromForm('file', ''));
    }

    public function test_versions_saved_in_the_old_shape_are_sent_with_their_detection_now(): void
    {
        $old = ['type' => 'file', 'value' => 'C:\\Program Files\\VideoLAN\\VLC\\vlc.exe'];

        $this->assertSame(['type' => 'file', 'path' => 'C:\\Program Files\\VideoLAN\\VLC\\vlc.exe'], PackagePayloadBuilder::normalizeDetectionRule($old));
        $this->assertSame(PackagePayloadBuilder::normalizeDetectionRule($old), app(PackageDeliveryService::class)->normalizeDetectionRule($old));
        $this->assertNull(PackagePayloadBuilder::normalizeDetectionRule(['type' => 'registry', 'value' => 'HKLM\\SOFTWARE\\Only\\A\\Key']));
    }

    public function test_the_form_saves_the_agent_shape_and_refuses_a_value_that_does_not_fit(): void
    {
        $this->actingAs($this->makeUser(['packages.read', 'packages.write']));
        $package = PackageModel::query()->create(['id' => (string) Str::uuid(), 'name' => '7-Zip', 'slug' => '7zip', 'package_type' => 'winget', 'is_active' => true]);

        $this->post(route('admin.packages.versions.create', $package->id), [
            'version' => '24.09', 'install_args_json' => '{"winget_id":"7zip.7zip"}',
            'detection_type' => 'registry', 'detection_value' => 'HKLM\\SOFTWARE\\7-Zip',
        ])->assertSessionHasErrors('detection_value');
        $this->assertSame(0, PackageVersion::query()->count());

        $this->post(route('admin.packages.versions.create', $package->id), [
            'version' => '24.09', 'install_args_json' => '{"winget_id":"7zip.7zip"}',
            'detection_type' => 'file', 'detection_value' => 'C:\\Program Files\\7-Zip\\7z.exe',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['type' => 'file', 'path' => 'C:\\Program Files\\7-Zip\\7z.exe'], PackageVersion::query()->firstOrFail()->detection_rules);
    }
}
