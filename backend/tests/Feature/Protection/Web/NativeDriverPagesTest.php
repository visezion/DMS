<?php

namespace Tests\Feature\Protection\Web;

use App\Models\Device;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEngineRelease;
use App\Models\User;
use App\Services\Protection\EngineReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

/**
 * Phase 5: what each Workstation Protection page shows for a device that uses the native kernel driver, how the forms
 * refuse what the driver cannot do, and how an engine release zip with driver/driver.json is read.
 */
class NativeDriverPagesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = $this->makeUser(['protection.view', 'protection.manage', 'protection.releases']);
        $this->actingAs($this->manager);
    }

    /**
     * @param  array<string,mixed>  $state
     * @param  array<string,mixed>  $details
     */
    private function nativeDevice(string $hostname = 'LAB-NATIVE-01', array $state = [], array $details = []): Device
    {
        return $this->deviceWithState($hostname, array_merge([
            'active_provider' => 'native',
            'volumes' => [[
                'volume' => 'D:', 'protected_current' => true, 'protected_next' => true, 'filesystem' => 'NTFS', 'size_bytes' => 100000000000, 'free_bytes' => 60000000000,
                'instance_id' => '\\Device\\HarddiskVolume5', 'driver_state' => 'protected', 'overlay_max_mb' => 512, 'overlay_used_mb' => 128, 'overlay_status' => 'normal',
                'writes_redirected' => 1234, 'writes_failed' => 0, 'reads_served' => 98765, 'last_error' => null,
            ]],
            'overlay' => ['type' => 'ram', 'max_size_mb' => 512, 'used_mb' => 128, 'status' => 'normal'],
            'overlay_max_mb' => 512, 'overlay_used_mb' => 128,
            'providers' => [
                ['id' => 'uwf', 'available' => false, 'reason' => 'edition_unsupported', 'details' => []],
                ['id' => 'native', 'available' => true, 'reason' => 'ok', 'details' => array_merge([
                    'implemented' => true, 'driver_service_present' => true, 'driver_package_bundled' => true, 'driver_version' => '0.2.0-phase5',
                    'protocol_version' => 2, 'capabilities' => ['ram_overlay'], 'attached_volumes' => 1, 'attach_failures' => 0, 'control_device' => 'open',
                    'test_signing' => true, 'system_volume_supported' => false, 'overlay_types' => ['ram'],
                ], $details)],
            ],
        ], $state));
    }

    private function tokenOf(TestResponse $response): string
    {
        $response->assertRedirect();

        return substr((string) $response->headers->get('Location'), -40);
    }

    private function confirm(string $token, array $input = []): TestResponse
    {
        return $this->from(route('admin.protection.actions.review', $token))->post(route('admin.protection.actions.confirm', $token), $input);
    }

    // ------------------------------------------------------------------------------------------------
    // Device detail, device list, device page card
    // ------------------------------------------------------------------------------------------------

    public function test_device_detail_shows_the_driver_the_volume_table_and_no_warning_for_a_healthy_device(): void
    {
        $device = $this->nativeDevice();

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('data-native-driver-card', false)
            ->assertSee('0.2.0-phase5')
            ->assertSee('ram_overlay')
            ->assertSee('system volume: not supported')
            ->assertSee('test-signed: lab only')
            ->assertSee('data-native-volume="D:"', false)
            ->assertSee('1,234')
            ->assertSee('98,765')
            ->assertSee('role="progressbar"', false)
            ->getContent();

        $this->assertStringNotContainsString('data-native-warning', $html);
    }

    public function test_device_detail_warns_about_failed_volumes_exhausted_overlays_and_test_signing(): void
    {
        $device = $this->nativeDevice('LAB-NATIVE-02', [
            'effective_state' => 'unprotected', 'display_status' => 'unprotected',
            'volumes' => [
                ['volume' => 'D:', 'protected_current' => false, 'protected_next' => true, 'driver_state' => 'protection_failed', 'last_error' => '0xC000009A', 'writes_failed' => 7],
                ['volume' => 'E:', 'protected_current' => true, 'protected_next' => true, 'driver_state' => 'protected', 'overlay_status' => 'exhausted', 'overlay_used_mb' => 64, 'overlay_max_mb' => 64],
            ],
        ], ['test_signing' => false, 'control_device' => 'access_denied', 'attach_failures' => 2]);

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('data-native-warning="protection_failed"', false)
            ->assertSee('data-native-warning="overlay_exhausted"', false)
            ->assertSee('data-native-warning="test_signing_off"', false)
            ->assertSee('data-native-warning="control_device_access_denied"', false)
            ->assertSee('0xC000009A')
            ->assertSee('Unprotected');
    }

    public function test_a_uwf_device_has_no_native_driver_card(): void
    {
        $device = $this->deviceWithState('LAB-UWF-01');

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->assertDontSee('data-native-driver-card', false);
    }

    public function test_the_device_list_and_the_device_page_card_show_the_driver_summary_and_warnings(): void
    {
        $device = $this->nativeDevice('LAB-NATIVE-03', [
            'volumes' => [['volume' => 'D:', 'protected_current' => false, 'protected_next' => true, 'driver_state' => 'protection_failed']],
        ], ['test_signing' => false]);

        $this->get(route('admin.protection.devices'))->assertOk()
            ->assertSee('data-native-summary', false)
            ->assertSee('driver 0.2.0-phase5')
            ->assertSee('protocol 2')
            ->assertSee('test signing off')
            ->assertSee('data-native-warning="protection_failed"', false);

        $this->actingAs($this->makeSuperAdmin())->get(route('admin.devices.show', $device->id))->assertOk()
            ->assertSee('data-native-driver-summary', false)
            ->assertSee('Native driver')
            ->assertSee('data-native-warning="test_signing_off"', false);
    }

    // ------------------------------------------------------------------------------------------------
    // Volume Management
    // ------------------------------------------------------------------------------------------------

    public function test_volume_management_shows_driver_state_overlay_and_a_provider_selector_with_secondary_volumes(): void
    {
        $this->nativeDevice('LAB-NATIVE-04');

        $this->get(route('admin.protection.volumes'))->assertOk()
            ->assertSee('data-driver-state="protected"', false)
            ->assertSee('128 MB')
            ->assertSee('id="cv-provider"', false)
            ->assertSee('DMS Kernel Protection (research) - C: needs a capable driver')
            ->assertSee('data-native-notice', false)
            ->assertSee('can protect the system volume')
            ->assertSee('data-pick-volume="D:"', false)
            ->assertSee('data-disk-option', false);

        $failed = $this->nativeDevice('LAB-NATIVE-05', ['volumes' => [['volume' => 'E:', 'protected_current' => false, 'protected_next' => true, 'driver_state' => 'protection_failed', 'last_error' => '0xC0000001']]]);
        $this->get(route('admin.protection.volumes', ['driver_state' => 'protection_failed']))->assertOk()
            ->assertSee('0xC0000001')
            ->assertSee('Driver: protection failed')
            ->assertDontSee('LAB-NATIVE-04');
        $this->assertNotNull($failed);
    }

    public function test_a_native_volume_change_for_a_secondary_volume_is_sent_with_the_provider(): void
    {
        $device = $this->nativeDevice();

        $token = $this->tokenOf($this->post(route('admin.protection.actions.start'), [
            'op' => 'configure_volume', 'device_ids' => [$device->id], 'provider' => 'native', 'volume' => 'd:', 'protect' => '1', 'overlay_type' => 'ram', 'overlay_max_mb' => '1024',
        ]));
        $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('data-native-hint', false)->assertSee('DMS Kernel Protection (research) - secondary volumes, C: with a capable driver');
        $this->confirm($token, ['provider' => 'native', 'volume' => 'd:', 'protect' => '1', 'overlay_type' => 'ram', 'overlay_max_mb' => '1024', 'overlay_warning_mb' => '', 'overlay_critical_mb' => '', 'restart_when' => 'none'])
            ->assertSessionHasNoErrors();

        $params = ProtectionCommand::query()->where('action', 'configure')->firstOrFail()->params;
        $this->assertSame('native', $params['provider']);
        $this->assertSame([['volume' => 'D:', 'protect' => true]], $params['volumes']);
        $this->assertSame(['type' => 'ram', 'max_size_mb' => 1024], $params['overlay']);
    }

    public function test_the_system_volume_and_a_disk_overlay_are_accepted_for_the_native_provider_with_a_capability_warning(): void
    {
        $device = $this->nativeDevice();
        $token = $this->tokenOf($this->post(route('admin.protection.actions.start'), ['op' => 'configure_volume', 'device_ids' => [$device->id], 'provider' => 'native', 'volume' => 'C:', 'protect' => '1', 'overlay_type' => 'disk']));

        // The review step counts the targeted devices that cannot honour it (this lab device reports no system_volume capability).
        $this->get(route('admin.protection.actions.review', $token))->assertOk()
            ->assertSee('data-native-advice', false)
            ->assertSee('no driver that can protect the system volume')
            ->assertSee('readiness problems')
            ->assertSee('A disk overlay needs a driver that supports it');

        $this->confirm($token, ['provider' => 'native', 'volume' => 'C:', 'protect' => '1', 'overlay_type' => 'disk', 'overlay_max_mb' => '4096', 'restart_when' => 'none'])
            ->assertSessionHasNoErrors();
        $params = ProtectionCommand::query()->where('action', 'configure')->firstOrFail()->params;
        $this->assertSame('native', $params['provider']);
        $this->assertSame([['volume' => 'C:', 'protect' => true]], $params['volumes']);
        $this->assertSame(['type' => 'disk', 'max_size_mb' => 4096], $params['overlay']);
    }

    // ------------------------------------------------------------------------------------------------
    // Policies
    // ------------------------------------------------------------------------------------------------

    public function test_the_policies_page_explains_the_providers_and_validates_a_native_configuration(): void
    {
        $this->get(route('admin.protection.policies'))->assertOk()
            ->assertSee('data-provider-guide', false)
            ->assertSee('Which provider should a policy use?')
            ->assertSee('data-provider-product', false)
            // Only vhdx and UWF are offered; existing native configurations still validate (below).
            ->assertDontSee('DMS Kernel Protection (research): freeze D: (RAM overlay)')
            ->assertDontSee('freeze C: + D: with disk overlay and a persistent space')
            ->assertDontSee('<option value="auto">', false)
            ->assertDontSee('data-uwf-recommendation', false);

        $this->followingRedirects()->post(route('admin.protection.policies.validate'), ['config' => json_encode(['provider' => 'native', 'volumes' => [['volume' => 'C:', 'protect' => true]], 'overlay' => ['type' => 'disk', 'max_size_mb' => 4096], 'file_exclusions' => ['D:/Cache']])])
            ->assertOk()
            ->assertSee('data-validation-result="invalid"', false)
            ->assertSee('not_supported_by_provider');

        $this->followingRedirects()->post(route('admin.protection.policies.validate'), ['config' => json_encode(['provider' => 'native', 'volumes' => [['volume' => 'D:', 'protect' => true]], 'overlay' => ['type' => 'ram', 'max_size_mb' => 1024]])])
            ->assertOk()
            ->assertSee('data-validation-result="valid"', false);
    }

    // ------------------------------------------------------------------------------------------------
    // Overview and reports
    // ------------------------------------------------------------------------------------------------

    public function test_overview_and_reports_show_native_versus_uwf_counts_and_driver_versions(): void
    {
        $this->nativeDevice('LAB-NATIVE-06');
        $this->nativeDevice('LAB-NATIVE-07', ['volumes' => [['volume' => 'D:', 'driver_state' => 'protection_failed']]], ['driver_version' => '0.1.0-phase4']);
        $this->deviceWithState('LAB-UWF-02');

        foreach ([route('admin.protection.overview'), route('admin.protection.reports')] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('data-native-fleet', false)
                ->assertSee('Protected via native')
                ->assertSee('Protected via UWF')
                ->assertSee('Protection failed')
                ->assertSee('data-driver-versions', false)
                ->assertSee('0.2.0-phase5')
                ->assertSee('0.1.0-phase4');
        }
    }

    // ------------------------------------------------------------------------------------------------
    // Engine & Driver Releases
    // ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string,mixed>|string|null  $manifest  driver.json content (null: no driver folder)
     */
    private function zipWith(array|string|null $manifest, string $name = 'engine.zip', string $prefix = ''): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'dmsz');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString($prefix.'engine/DmsFreezeEngine.exe', 'binary');
        if ($manifest !== null) {
            $zip->addFromString($prefix.'driver/driver.json', is_string($manifest) ? $manifest : json_encode($manifest));
            $zip->addFromString($prefix.'driver/DmsFreezeFlt.sys', 'driver-binary');
        }
        $zip->close();

        return new UploadedFile($path, $name, 'application/zip', null, true);
    }

    public function test_an_uploaded_zip_with_driver_json_stores_and_shows_the_bundled_driver_as_test_signed(): void
    {
        Storage::fake('local');
        $sha = str_repeat('ab', 32);

        $this->post(route('admin.protection.releases.store'), [
            'version' => '0.2.0', 'channel' => 'stable', 'platform' => 'windows-x64',
            'artifact' => $this->zipWith(['version' => '0.2.0-phase5', 'protocol_version' => 2, 'signing' => 'test', 'sys_sha256' => strtoupper($sha)]),
        ])->assertSessionHasNoErrors();

        $release = ProtectionEngineRelease::query()->firstOrFail();
        $this->assertSame('0.2.0-phase5', $release->driver_version);
        $this->assertSame(2, $release->driver_protocol_version);
        $this->assertSame('test', $release->driver_signing);
        $this->assertSame($sha, $release->driver_sys_sha256);

        $this->get(route('admin.protection.releases'))->assertOk()
            ->assertSee('data-release-driver', false)
            ->assertSee('data-test-signed-badge', false)
            ->assertSee('test-signed: lab only')
            ->assertSee('0.2.0-phase5')
            ->assertSee('protocol 2')
            ->assertDontSee('data-release-no-driver', false);

        $api = $this->getJson('/api/v1/protection/releases', $this->bearer($this->manager))->assertOk();
        $this->assertSame(['version' => '0.2.0-phase5', 'protocol_version' => 2, 'signing' => 'test', 'sys_sha256' => $sha, 'capabilities' => [], 'test_signed' => true], $api->json('data.0.driver'));
    }

    public function test_the_manifest_is_found_below_the_release_top_folder_as_build_release_packs_it(): void
    {
        $service = app(EngineReleaseService::class);
        $manifest = ['version' => '0.2.0-phase5', 'protocol_version' => 2, 'signing' => 'test', 'sys_sha256' => str_repeat('cd', 32)];

        $nested = $service->readDriverManifest($this->zipWith($manifest, 'engine.zip', 'dms-freeze-0.2.0-win-x64/')->getPathname());
        $this->assertSame('0.2.0-phase5', $nested['version'] ?? null);

        $tooDeep = $service->readDriverManifest($this->zipWith($manifest, 'engine.zip', 'a/b/')->getPathname());
        $this->assertNull($tooDeep);
    }

    public function test_a_zip_without_a_driver_or_with_a_broken_manifest_has_no_bundled_driver(): void
    {
        Storage::fake('local');
        $service = app(EngineReleaseService::class);

        foreach ([null, 'not json', ['signing' => 'test'], '[1,2]'] as $index => $manifest) {
            $file = $this->zipWith($manifest);
            $this->assertNull($service->readDriverManifest($file->getPathname()), 'case '.$index);
        }
        $this->assertNull($service->readDriverManifest(__FILE__), 'not a zip at all');

        $release = $service->registerUpload($this->zipWith(null), ['version' => '0.3.0'], $this->manager->id);
        $this->assertNull($release->driver_version);
        $this->get(route('admin.protection.releases'))->assertOk()->assertSee('data-release-no-driver', false);
    }

    public function test_an_unknown_signing_value_is_shown_as_lab_only_and_only_production_is_not(): void
    {
        Storage::fake('local');
        $service = app(EngineReleaseService::class);

        $unknown = $service->readDriverManifest($this->zipWith(['version' => '0.2.0-phase5', 'protocol_version' => 2, 'signing' => 'mystery'])->getPathname());
        $this->assertSame('unknown', $unknown['signing']);
        $this->assertSame('production', $service->readDriverManifest($this->zipWith(['version' => '1.0.0', 'protocol_version' => 2, 'signing' => 'production'])->getPathname())['signing']);

        $release = $this->makeRelease(['driver_version' => '0.2.0-phase5', 'driver_signing' => 'mystery']);
        $this->assertTrue(\App\Services\Protection\ProtectionPresenter::releaseDriver($release)['test_signed']);
    }
}
