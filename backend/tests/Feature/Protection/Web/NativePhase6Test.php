<?php

namespace Tests\Feature\Protection\Web;

use App\Domain\Risk\RiskScoringService;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEngineRelease;
use App\Models\User;
use App\Services\Protection\NativeDriverFacts;
use App\Services\Protection\ProtectionReportNormalizer;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\WorkstationProtectionRuleValidator;
use App\Support\Protection\ProtectionFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

/**
 * Phase 6 (driver protocol 3): validation, ingestion, pages, releases, risk and restart notices for the native driver on the system volume.
 */
class NativePhase6Test extends TestCase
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

    private function readiness(array $overrides = []): array
    {
        return array_merge([
            'paging_file_on_volume' => false, 'hibernation_enabled' => false, 'fast_startup_enabled' => false,
            'system_restore_enabled' => false, 'dedicated_dump_on_volume' => false, 'defrag_task_enabled' => false,
        ], $overrides);
    }

    private function systemDevice(string $hostname = 'LAB-SYS-01', array $readiness = [], array $errors = []): Device
    {
        return $this->deviceWithState($hostname, [
            'active_provider' => 'native',
            'volumes' => [[
                'volume' => 'C:', 'protected_current' => true, 'protected_next' => true, 'filesystem' => 'NTFS', 'size_bytes' => 100000000000, 'free_bytes' => 60000000000,
                'instance_id' => 'HarddiskVolume3', 'driver_state' => 'protected', 'overlay_max_mb' => 4096, 'overlay_used_mb' => 100, 'overlay_status' => 'normal',
                'is_system' => true, 'overlay_type' => 'disk', 'session_mode' => 'frozen', 'next_mode' => 'thawed_restarts', 'thaw_restarts_remaining' => 3,
                'control_status' => 'fail_safe_default', 'overlay_encrypted' => true, 'pass_through_mb' => 512, 'layout_valid' => true,
            ]],
            'persistent_spaces' => [
                ['id' => 'state', 'label' => 'DMS state', 'drive_letter' => null, 'size_mb' => 256, 'hidden' => true, 'status' => 'attached', 'host_volume' => 'C:', 'kind' => 'state'],
                ['id' => 'data', 'label' => 'Student data', 'drive_letter' => 'P:', 'size_mb' => 10240, 'hidden' => false, 'status' => 'attached', 'host_volume' => 'D:', 'kind' => 'user'],
            ],
            'errors' => $errors,
            'providers' => [
                ['id' => 'native', 'available' => true, 'reason' => 'ok', 'details' => [
                    'implemented' => true, 'driver_service_present' => true, 'driver_version' => '0.3.0', 'protocol_version' => 3, 'control_device' => 'open', 'test_signing' => true,
                    'capabilities' => ['ram_overlay', 'disk_overlay', 'system_volume', 'pass_through_ranges', 'control_block', 'overlay_encryption'],
                    'boot_start' => true, 'system_volume_supported' => true, 'overlay_types' => ['ram', 'disk'],
                    'system_volume_readiness' => $this->readiness($readiness),
                    'state_space' => ['status' => 'attached', 'size_mb' => 256],
                ]],
            ],
        ]);
    }

    // ---- validation ------------------------------------------------------------------------------

    private function native(array $overrides = []): array
    {
        return array_merge(['provider' => 'native', 'volumes' => [['volume' => 'C:', 'protect' => true]], 'overlay' => ['type' => 'disk', 'max_size_mb' => 4096], 'initial_mode' => 'frozen'], $overrides);
    }

    public function test_native_allows_c_disk_overlay_and_persistent_spaces(): void
    {
        $result = (new WorkstationProtectionRuleValidator())->validate($this->native(['persistent_spaces' => [
            ['id' => 'data', 'label' => 'Data', 'size_mb' => 64, 'drive_letter' => 'p', 'hidden' => false],
            ['label' => 'Hidden', 'size_mb' => 1048576, 'drive_letter' => null, 'hidden' => true],
        ]]));

        $this->assertTrue($result['valid'], json_encode($result['errors']));
        $this->assertSame('P:', $result['config']['persistent_spaces'][0]['drive_letter']);
        $this->assertNull($result['config']['persistent_spaces'][1]['drive_letter']);
    }

    public function test_native_space_limits_and_exclusions(): void
    {
        $validator = new WorkstationProtectionRuleValidator();
        $codes = fn (array $c) => array_column($validator->validate($c)['errors'], 'code');

        $this->assertSame(['out_of_range'], $codes($this->native(['persistent_spaces' => [['label' => 'x', 'size_mb' => 63]]])));
        $this->assertSame(['out_of_range'], $codes($this->native(['persistent_spaces' => [['label' => 'x', 'size_mb' => 1048577]]])));
        $nine = array_map(fn ($i) => ['label' => 'S'.$i, 'size_mb' => 64], range(1, 9));
        $this->assertSame(['too_many'], $codes($this->native(['persistent_spaces' => $nine])));
        $this->assertSame(['not_supported_by_provider'], $codes($this->native(['file_exclusions' => ['D:/Cache']])));

        // A null drive letter is a native-only shape: UWF keeps its strict rule.
        $this->assertNotSame([], $codes(['provider' => 'uwf', 'persistent_spaces' => [['label' => 'x', 'size_mb' => 128, 'drive_letter' => null]]]));
    }

    // ---- ingestion -------------------------------------------------------------------------------

    public function test_phase_6_report_fields_are_normalised_and_unknown_values_degrade(): void
    {
        $report = $this->protectionReport([
            'active_provider' => 'native',
            'volumes' => [[
                'volume' => 'C:', 'driver_state' => 'protected', 'is_system' => true, 'overlay_type' => 'DISK', 'session_mode' => 'frozen', 'next_mode' => 'bogus',
                'thaw_restarts_remaining' => 2, 'control_status' => 'read_error', 'overlay_encrypted' => true, 'pass_through_mb' => 12.5, 'layout_valid' => false, 'future_field' => 1,
            ]],
            'providers' => [['id' => 'native', 'available' => true, 'reason' => 'ok', 'details' => [
                'capabilities' => ['disk_overlay', 'system_volume'], 'boot_start' => true,
                'system_volume_readiness' => ['hibernation_enabled' => true, 'paging_file_on_volume' => 'x', 'unknown_flag' => true],
                'state_space' => ['status' => 'attached', 'size_mb' => 256],
            ]]],
            'persistent_spaces' => [['id' => 'p1', 'label' => 'D', 'size_mb' => 100, 'status' => 'attached', 'host_volume' => 'd', 'kind' => 'user']],
        ]);

        $fields = (new ProtectionReportNormalizer())->normalize($report)['fields'];
        $v = $fields['volumes'][0];
        $this->assertTrue($v['is_system']);
        $this->assertSame('disk', $v['overlay_type']);
        $this->assertSame('frozen', $v['session_mode']);
        $this->assertNull($v['next_mode']);
        $this->assertSame(2, $v['thaw_restarts_remaining']);
        $this->assertSame('read_error', $v['control_status']);
        $this->assertTrue($v['overlay_encrypted']);
        $this->assertSame(12.5, $v['pass_through_mb']);
        $this->assertFalse($v['layout_valid']);

        $details = collect($fields['providers'])->firstWhere('id', 'native')['details'];
        $this->assertTrue($details['boot_start']);
        $this->assertTrue($details['system_volume_readiness']['hibernation_enabled']);
        $this->assertNull($details['system_volume_readiness']['paging_file_on_volume']);
        $this->assertArrayNotHasKey('unknown_flag', $details['system_volume_readiness']);
        $this->assertSame(['status' => 'attached', 'size_mb' => 256.0], $details['state_space']);
        $this->assertSame('D:', $fields['persistent_spaces'][0]['host_volume']);
        $this->assertSame('user', $fields['persistent_spaces'][0]['kind']);
    }

    public function test_the_two_new_error_codes_and_the_refusal_reasons_have_plain_language(): void
    {
        $this->assertContains('layout_moved', ProtectionStatus::REPORT_ONLY_ERROR_CODES);
        $this->assertContains('state_space_unavailable', ProtectionStatus::REPORT_ONLY_ERROR_CODES);
        $this->assertNotNull(ProtectionFormat::errorHint('layout_moved'));
        $this->assertNotNull(ProtectionFormat::errorHint('state_space_unavailable'));
        foreach (['system_volume_not_ready', 'layout_moved', 'persistent_space_requires_thawed', 'driver_lacks_capability'] as $reason) {
            $this->assertNotNull(ProtectionFormat::reasonHint($reason), $reason);
        }
    }

    public function test_facts_flag_not_ready_and_control_problems(): void
    {
        $device = $this->systemDevice('LAB-SYS-02', ['hibernation_enabled' => true]);
        $state = DeviceProtectionState::query()->where('device_id', $device->id)->firstOrFail();
        $facts = NativeDriverFacts::summarize($state->active_provider, $state->providers, $state->volumes, $state->overlay, $state->desired_config, $state->persistent_spaces);

        $this->assertTrue($facts['has_system_volume_capability']);
        $this->assertTrue($facts['system_volume_not_ready']);
        $this->assertSame(['hibernation_enabled'], $facts['readiness_problems']);
        $codes = array_column($facts['warnings'], 'code');
        $this->assertContains('system_volume_not_ready', $codes);
        $this->assertContains('control_block_fail_safe', $codes);
    }

    // ---- pages -----------------------------------------------------------------------------------

    public function test_device_detail_for_a_system_protected_native_device(): void
    {
        $device = $this->systemDevice('LAB-SYS-03', ['hibernation_enabled' => true], [['code' => 'layout_moved', 'severity' => 'critical', 'message' => 'moved']]);

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('data-system-badge', false)
            ->assertSee('data-native-modes', false)
            ->assertSee('Thaw restarts remaining: 3')
            ->assertSee('fail-safe default')
            ->assertSee('data-overlay-encrypted', false)
            ->assertSee('Pass-through')
            ->assertSee('data-system-readiness', false)
            ->assertSee('Turns hibernation off')
            ->assertSee('data-restart-required', false)
            ->assertSee('data-state-space', false)
            ->assertSee('Student data')
            ->assertSee('system volume: supported');
    }

    public function test_overview_counts_not_ready_and_critical_devices(): void
    {
        $this->systemDevice('LAB-SYS-04');
        $this->systemDevice('LAB-SYS-05', ['paging_file_on_volume' => true], [['code' => 'state_space_unavailable', 'severity' => 'critical', 'message' => 'x']]);

        $html = $this->get(route('admin.protection.overview'))->assertOk()->assertSee('data-native-system-fleet', false)->getContent();
        $this->assertMatchesRegularExpression('/data-system-not-ready>\s*1\s*</', $html);
        $this->assertMatchesRegularExpression('/data-state-space-unavailable>\s*1\s*</', $html);
    }

    public function test_persistent_storage_page_lists_native_spaces_with_the_thawed_notice(): void
    {
        $this->systemDevice('LAB-SYS-06');

        $this->get(route('admin.protection.storage'))->assertOk()
            ->assertSee('persistent_space_requires_thawed')
            ->assertSee('Student data')
            ->assertSee('Host volume');
    }

    public function test_review_for_persistent_spaces_counts_devices_with_a_frozen_volume(): void
    {
        $device = $this->systemDevice('LAB-SYS-07');
        $response = $this->post(route('admin.protection.actions.start'), ['op' => 'configure_persistent', 'device_ids' => [$device->id], 'ps_mode' => 'set', 'ps_label' => 'Data', 'ps_size_mb' => '1024']);
        $token = substr((string) $response->headers->get('Location'), -40);

        $html = $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('data-native-advice', false)->getContent();
        $this->assertMatchesRegularExpression('/data-advice-frozen>\s*1\s*</', $html);
    }

    public function test_volume_management_enables_disk_and_c_for_native(): void
    {
        $this->systemDevice('LAB-SYS-08');

        $this->get(route('admin.protection.volumes'))->assertOk()
            ->assertSee('data-native-advice', false)
            ->assertSee('data-system-default="4096"', false)
            ->assertDontSee('not available with the native driver');
    }

    public function test_provider_guide_offers_only_native_protection_and_uwf(): void
    {
        $this->get(route('admin.protection.policies'))->assertOk()
            ->assertSee('data-provider-product', false)
            ->assertSee('data-provider-vhdx', false)
            ->assertSee('data-provider-uwf', false)
            ->assertDontSee('attestation-signed')
            ->assertDontSee('"provider": "native"')
            ->assertDontSee('"provider": "auto"')
            ->assertDontSee('data-uwf-recommendation', false);
    }

    public function test_a_command_whose_restart_was_not_scheduled_shows_an_amber_notice(): void
    {
        $device = $this->systemDevice('LAB-SYS-09');
        $now = now();
        ProtectionCommand::query()->create([
            'id' => (string) \Illuminate\Support\Str::orderedUuid(), 'batch_id' => (string) \Illuminate\Support\Str::uuid(), 'device_id' => $device->id, 'action' => 'set_mode', 'job_type' => 'protection_set_mode',
            'params' => ['mode' => 'thawed'], 'status' => 'succeeded', 'origin' => 'human', 'requested_by' => $this->manager->id, 'request_hash' => hash('sha256', 'x'),
            'created_at' => $now, 'updated_at' => $now, 'finished_at' => $now,
            'result_summary' => [
                'status' => 'success', 'message' => 'Mode thawed requested and verified for the next session.',
                'restart' => ['requested' => 'now', 'scheduled' => false, 'deferred_reason' => 'restart_loop_guard'],
                'warnings' => ['A restart was requested but not scheduled (restart_loop_guard). The change applies at the next restart.'],
            ],
        ]);

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('data-restart-not-scheduled', false)
            ->assertSee('Waiting for restart')
            ->assertSee('restart loop guard')
            ->assertSee('data-status-waiting="restart_loop_guard"', false);
    }

    // ---- releases --------------------------------------------------------------------------------

    public function test_release_manifest_capabilities_are_stored_and_shown(): void
    {
        Storage::fake('local');
        $path = tempnam(sys_get_temp_dir(), 'dmsz');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('engine/DmsFreezeEngine.exe', 'binary');
        $zip->addFromString('driver/driver.json', json_encode(['version' => '0.3.0', 'protocol_version' => 3, 'signing' => 'test', 'capabilities' => ['disk_overlay', 'system_volume', 'Bad Name!', 'disk_overlay']]));
        $zip->close();

        $this->post(route('admin.protection.releases.store'), [
            'version' => '0.3.0', 'channel' => 'stable', 'platform' => 'windows-x64',
            'artifact' => new UploadedFile($path, 'dms-freeze-0.3.0.zip', 'application/zip', null, true),
        ])->assertSessionHasNoErrors();

        $release = ProtectionEngineRelease::query()->firstOrFail();
        $this->assertSame(['disk_overlay', 'system_volume'], $release->driver_capabilities);
        $this->get(route('admin.protection.releases'))->assertOk()
            ->assertSee('data-release-capabilities', false)
            ->assertSee('can protect C:');
    }

    // ---- risk ------------------------------------------------------------------------------------

    public function test_risk_signals_for_layout_moved_state_space_and_not_ready(): void
    {
        $score = (new RiskScoringService())->score(['protection' => [
            'fresh' => true, 'error_codes' => ['layout_moved', 'state_space_unavailable'],
            'system_volume_not_ready' => true, 'system_volume_not_ready_reasons' => ['hibernation_enabled'],
        ]]);

        $keys = array_keys($score['factor_breakdown']);
        $this->assertContains('protection_layout_moved', $keys);
        $this->assertContains('protection_state_space_unavailable', $keys);
        $this->assertContains('protection_system_volume_not_ready', $keys);
    }
}
