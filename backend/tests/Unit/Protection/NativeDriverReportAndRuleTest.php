<?php

namespace Tests\Unit\Protection;

use App\Services\Protection\NativeDriverFacts;
use App\Services\Protection\ProtectionReportNormalizer;
use App\Services\Protection\WorkstationProtectionRuleValidator;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Phase 5 native kernel driver: report normalisation, the native rule validation and the derived driver facts.
 */
class NativeDriverReportAndRuleTest extends TestCase
{
    use CreatesProtectionFixtures;

    /**
     * @param  array<string,mixed>  $details
     * @param  list<array<string,mixed>>  $volumes
     * @return array<string,mixed>
     */
    private function nativeReport(array $details = [], array $volumes = []): array
    {
        return $this->protectionReport([
            'active_provider' => 'native',
            'providers' => [
                ['id' => 'uwf', 'available' => false, 'reason' => 'edition_unsupported', 'details' => []],
                ['id' => 'native', 'available' => true, 'reason' => 'ok', 'details' => array_merge([
                    'implemented' => true, 'driver_service_present' => true, 'driver_package_bundled' => true,
                    'driver_version' => '0.2.0-phase5', 'protocol_version' => 2, 'capabilities' => ['ram_overlay'],
                    'attached_volumes' => 1, 'attach_failures' => 0, 'control_device' => 'open', 'test_signing' => true,
                    'system_volume_supported' => false, 'overlay_types' => ['ram'],
                ], $details)],
            ],
            'volumes' => $volumes ?: [[
                'volume' => 'D:', 'protected_current' => true, 'protected_next' => true, 'filesystem' => 'NTFS', 'size_bytes' => 1000, 'free_bytes' => 500,
                'instance_id' => '\\Device\\HarddiskVolume5', 'driver_state' => 'protected', 'overlay_max_mb' => 512, 'overlay_used_mb' => 12.5,
                'overlay_status' => 'normal', 'writes_redirected' => 120, 'writes_failed' => 0, 'reads_served' => 4500, 'last_error' => null,
            ]],
            'overlay' => ['type' => 'ram', 'max_size_mb' => 512, 'used_mb' => 12.5, 'status' => 'normal'],
        ]);
    }

    public function test_per_volume_driver_fields_and_native_provider_details_are_kept_with_their_types(): void
    {
        $result = (new ProtectionReportNormalizer())->normalize($this->nativeReport());

        $this->assertTrue($result['usable']);
        $this->assertSame([], $result['problems']);
        $volume = $result['fields']['volumes'][0];
        $this->assertSame('protected', $volume['driver_state']);
        $this->assertSame('\\Device\\HarddiskVolume5', $volume['instance_id']);
        $this->assertSame(512.0, $volume['overlay_max_mb']);
        $this->assertSame(12.5, $volume['overlay_used_mb']);
        $this->assertSame('normal', $volume['overlay_status']);
        $this->assertSame(120, $volume['writes_redirected']);
        $this->assertSame(0, $volume['writes_failed']);
        $this->assertSame(4500, $volume['reads_served']);
        $this->assertNull($volume['last_error']);

        $native = collect($result['fields']['providers'])->firstWhere('id', 'native')['details'];
        $this->assertTrue($native['implemented']);
        $this->assertSame('0.2.0-phase5', $native['driver_version']);
        $this->assertSame(2, $native['protocol_version']);
        $this->assertSame(['ram_overlay'], $native['capabilities']);
        $this->assertSame('open', $native['control_device']);
        $this->assertTrue($native['test_signing']);
        $this->assertFalse($native['system_volume_supported']);
        $this->assertSame(['ram'], $native['overlay_types']);
    }

    public function test_a_uwf_volume_is_stored_without_driver_keys_so_older_reports_are_unchanged(): void
    {
        $result = (new ProtectionReportNormalizer())->normalize($this->protectionReport());

        $this->assertSame(['volume', 'protected_current', 'protected_next', 'filesystem', 'size_bytes', 'free_bytes'], array_keys($result['fields']['volumes'][0]));
    }

    public function test_unknown_driver_values_degrade_safely_and_unknown_keys_are_tolerated(): void
    {
        $report = $this->nativeReport(['control_device' => 'weird', 'protocol_version' => 'x', 'brand_new' => 'kept-as-is', 'test_signing' => 'yes'], [[
            'volume' => 'E:', 'driver_state' => 'quantum', 'overlay_status' => 'on_fire', 'overlay_used_mb' => -3, 'writes_failed' => 'many',
            'last_error' => '0xC000009A', 'future_key' => 1,
        ]]);

        $result = (new ProtectionReportNormalizer())->normalize($report);

        $this->assertTrue($result['usable']);
        $volume = $result['fields']['volumes'][0];
        $this->assertNull($volume['driver_state'], 'an unknown driver state is never kept as a state');
        $this->assertSame('unknown', $volume['overlay_status']);
        $this->assertNull($volume['overlay_used_mb']);
        $this->assertNull($volume['writes_failed']);
        $this->assertSame('0xC000009A', $volume['last_error']);
        $this->assertArrayNotHasKey('future_key', $volume);

        $native = collect($result['fields']['providers'])->firstWhere('id', 'native')['details'];
        $this->assertSame('error', $native['control_device']);
        $this->assertNull($native['protocol_version']);
        $this->assertNull($native['test_signing']);
        $this->assertSame('kept-as-is', $native['brand_new']);
    }

    // ------------------------------------------------------------------------------------------------
    // Derived facts
    // ------------------------------------------------------------------------------------------------

    public function test_facts_flag_failed_volumes_exhausted_overlays_and_missing_test_signing(): void
    {
        $report = (new ProtectionReportNormalizer())->normalize($this->nativeReport(['test_signing' => false, 'control_device' => 'absent', 'attach_failures' => 2], [
            ['volume' => 'D:', 'driver_state' => 'protection_failed', 'overlay_status' => 'normal', 'last_error' => '0xC000009A'],
            ['volume' => 'E:', 'driver_state' => 'protected', 'overlay_status' => 'exhausted', 'overlay_used_mb' => 64, 'overlay_max_mb' => 64],
        ]))['fields'];

        $facts = NativeDriverFacts::summarize('native', $report['providers'], $report['volumes'], $report['overlay']);

        $this->assertTrue($facts['active']);
        $this->assertSame(['D:'], $facts['failed_volumes']);
        $this->assertSame('exhausted', $facts['worst_overlay_status']);
        $codes = array_column($facts['warnings'], 'code');
        $this->assertContains('protection_failed', $codes);
        $this->assertContains('overlay_exhausted', $codes);
        $this->assertContains('test_signing_off', $codes);
        $this->assertContains('control_device_absent', $codes);
        $this->assertContains('attach_failures', $codes);
        $this->assertSame('protection_failed', $facts['warnings'][0]['code'], 'the most severe problem comes first');
    }

    public function test_test_signing_off_is_not_a_warning_when_nobody_asked_for_the_driver(): void
    {
        $report = (new ProtectionReportNormalizer())->normalize($this->nativeReport(['test_signing' => false, 'control_device' => 'absent']))['fields'];

        $facts = NativeDriverFacts::summarize('uwf', $report['providers'], $report['volumes'], $report['overlay'], null);
        $this->assertSame([], $facts['warnings']);
        $this->assertFalse($facts['required']);

        $requested = NativeDriverFacts::summarize('uwf', $report['providers'], $report['volumes'], $report['overlay'], ['provider' => 'native']);
        $this->assertContains('test_signing_off', array_column($requested['warnings'], 'code'));
    }

    // ------------------------------------------------------------------------------------------------
    // Rule validation
    // ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function nativeRule(array $overrides = []): array
    {
        return array_merge([
            'provider' => 'native',
            'volumes' => [['volume' => 'd:', 'protect' => true]],
            'overlay' => ['type' => 'ram', 'max_size_mb' => 1024],
            'initial_mode' => 'frozen',
        ], $overrides);
    }

    /**
     * @param  array<string,mixed>  $config
     * @return list<string>
     */
    private function codes(array $config): array
    {
        return array_column((new WorkstationProtectionRuleValidator())->validate($config)['errors'], 'code');
    }

    public function test_a_native_rule_for_a_secondary_volume_with_a_ram_overlay_is_valid_and_upper_cased(): void
    {
        $result = (new WorkstationProtectionRuleValidator())->validate($this->nativeRule());

        $this->assertTrue($result['valid'], json_encode($result['errors']));
        $this->assertSame([['volume' => 'D:', 'protect' => true]], $result['config']['volumes']);
    }

    public function test_native_refuses_the_system_volume_with_a_clear_message(): void
    {
        $result = (new WorkstationProtectionRuleValidator())->validate($this->nativeRule(['volumes' => [['volume' => 'C:', 'protect' => true]]]));

        $this->assertFalse($result['valid']);
        $this->assertSame('system_volume_not_supported', $result['errors'][0]['code']);
        $this->assertSame('volumes.0.volume', $result['errors'][0]['path']);
        $this->assertStringContainsString('system volume C:', $result['errors'][0]['message']);
    }

    public function test_native_allows_listing_c_only_to_leave_it_unprotected(): void
    {
        $result = (new WorkstationProtectionRuleValidator())->validate($this->nativeRule(['volumes' => [['volume' => 'C:', 'protect' => false], ['volume' => 'D:', 'protect' => true]]]));

        $this->assertTrue($result['valid']);
    }

    public function test_native_refuses_a_disk_overlay_exclusions_presets_and_persistent_spaces(): void
    {
        $this->assertSame(['overlay_type_not_supported'], $this->codes($this->nativeRule(['overlay' => ['type' => 'disk', 'max_size_mb' => 1024]])));
        $this->assertSame(['not_supported_by_provider'], $this->codes($this->nativeRule(['file_exclusions' => ['D:\\Cache']])));
        $this->assertSame(['not_supported_by_provider'], $this->codes($this->nativeRule(['registry_exclusions' => ['HKLM\\SOFTWARE\\Acme']])));
        $this->assertSame(['not_supported_by_provider'], $this->codes($this->nativeRule(['exclusion_presets' => ['dms_agent_state']])));
        $this->assertSame(['not_supported_by_provider'], $this->codes($this->nativeRule(['persistent_spaces' => [['label' => 'Data', 'size_mb' => 1024]]])));
        // Empty lists say "none" and stay valid.
        $this->assertSame([], $this->codes($this->nativeRule(['file_exclusions' => [], 'persistent_spaces' => []])));
    }

    public function test_native_needs_an_explicit_volume_list_and_at_most_sixteen_volumes(): void
    {
        $this->assertSame(['volumes_required'], $this->codes(['provider' => 'native', 'overlay' => ['type' => 'ram']]));

        $many = array_map(fn (string $letter) => ['volume' => $letter.':', 'protect' => false], range('D', 'T'));
        $this->assertCount(17, $many);
        $this->assertContains('too_many', $this->codes($this->nativeRule(['volumes' => $many])));
        $this->assertNotContains('too_many', $this->codes($this->nativeRule(['volumes' => array_slice($many, 0, 16)])));
    }

    public function test_native_checks_the_per_volume_share_of_the_overlay_budget_and_the_drive_letter_format(): void
    {
        $volumes = array_map(fn (string $letter) => ['volume' => $letter.':', 'protect' => true], range('D', 'S')); // 16 volumes
        $this->assertSame(['out_of_range'], $this->codes($this->nativeRule(['volumes' => $volumes, 'overlay' => ['type' => 'ram', 'max_size_mb' => 128]])), '128 MiB over 16 volumes is 8 MiB each');
        $this->assertSame([], $this->codes($this->nativeRule(['volumes' => $volumes, 'overlay' => ['type' => 'ram', 'max_size_mb' => 256]])));
        $this->assertSame(['out_of_range'], $this->codes($this->nativeRule(['overlay' => ['type' => 'ram', 'max_size_mb' => 20000]])), '20000 MiB on one volume exceeds 16 GiB');

        $this->assertSame(['invalid_value'], $this->codes($this->nativeRule(['volumes' => [['volume' => 'DD:', 'protect' => true]]])));
        $this->assertSame(['invalid_value'], $this->codes($this->nativeRule(['volumes' => [['volume' => '1:', 'protect' => true]]])));
    }

    public function test_uwf_and_auto_rules_are_not_affected_by_the_native_rules(): void
    {
        foreach (['auto', 'uwf'] as $provider) {
            $result = (new WorkstationProtectionRuleValidator())->validate([
                'provider' => $provider,
                'volumes' => [['volume' => 'C:', 'protect' => true]],
                'overlay' => ['type' => 'disk', 'max_size_mb' => 4096],
                'file_exclusions' => ['C:\\Cache'],
                'persistent_spaces' => [['label' => 'Data', 'size_mb' => 1024]],
            ]);
            $this->assertTrue($result['valid'], $provider.' '.json_encode($result['errors']));
        }
    }
}
