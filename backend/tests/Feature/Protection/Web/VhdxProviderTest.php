<?php

namespace Tests\Feature\Protection\Web;

use App\Domain\Assistant\AssistantService;
use App\Domain\Remediation\ProtectionJobGuard;
use App\Domain\Risk\RiskScoringService;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\ThreatFinding;
use App\Models\User;
use App\Services\Protection\ProtectionReportNormalizer;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\VhdxProviderFacts;
use App\Services\Protection\WorkstationProtectionRuleValidator;
use App\Support\Protection\ProtectionFormat;
use App\Support\Protection\ProtectionProviders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionAiFixtures;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

/**
 * The provider catalog (ProtectionProviders) and DMS Native Protection (`vhdx`, experimental): rule validation, report
 * normalisation and ingestion of the `boot` object, report-only error codes, risk signals, and the dashboard pages.
 */
class VhdxProviderTest extends TestCase
{
    use CreatesProtectionAiFixtures;
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->manager = $this->makeUser(['protection.view', 'protection.manage']);
        $this->actingAs($this->manager);
    }

    /** @return array<string,mixed> */
    private function boot(array $overrides = []): array
    {
        return array_replace_recursive([
            'provider' => 'vhdx', 'booted_from' => 'child_a', 'session' => 'frozen', 'next_boot' => 'child_b', 'next_child_ready' => true,
            'baseline' => ['version' => 3, 'created_at' => '2026-11-30T12:00:00Z', 'size_mb' => 15400, 'identifier' => 'guid-3'],
            'baselines' => [
                ['version' => 3, 'created_at' => '2026-11-30T12:00:00Z', 'size_mb' => 15400, 'current' => true],
                ['version' => 2, 'created_at' => '2026-11-20T12:00:00Z', 'size_mb' => 15100, 'current' => false],
            ],
            'host_free_mb' => 48000, 'child_used_mb' => 820,
            'boot_entries' => ['frozen' => '{aaa}', 'baseline' => '{bbb}', 'default' => 'frozen', 'consistent' => true],
            'rotation' => ['last_at' => '2026-11-30T13:00:00Z', 'duration_ms' => 180, 'error' => null],
            'integrity' => ['baseline_unchanged_since_freeze' => true, 'boot_configuration_expected' => true],
        ], $overrides);
    }

    /** @return array<string,mixed> */
    private function vhdxReport(array $boot = [], array $overrides = []): array
    {
        return $this->protectionReport(array_merge([
            'active_provider' => 'vhdx',
            'providers' => [
                ['id' => 'vhdx', 'available' => true, 'reason' => 'ok', 'details' => [
                    'display_name' => 'DMS Native Protection Provider', 'stability' => 'experimental', 'implemented' => true,
                    'native_boot' => true, 'host_volume' => 'c', 'bitlocker_compatible' => false,
                ]],
            ],
            'boot' => $this->boot($boot),
            'overlay' => ['type' => 'vhdx_child', 'max_size_mb' => 48820, 'used_mb' => 820, 'status' => 'normal'],
        ], $overrides));
    }

    private function vhdxDevice(string $hostname, array $boot = [], array $state = []): Device
    {
        return $this->deviceWithState($hostname, array_merge([
            'active_provider' => 'vhdx',
            'providers' => [['id' => 'vhdx', 'available' => true, 'reason' => 'ok', 'details' => ['implemented' => true, 'native_boot' => true, 'host_volume' => 'C:']]],
            'boot' => $this->boot($boot),
        ], $state));
    }

    // ---- provider catalog ------------------------------------------------------------------------

    public function test_the_catalog_names_stability_and_rule_fields_of_the_four_providers(): void
    {
        $this->assertSame(['uwf', 'native', 'vhdx', 'recovery'], ProtectionProviders::ids());
        $this->assertSame('Microsoft UWF (optional)', ProtectionProviders::label('uwf'));
        $this->assertSame('DMS Kernel Protection (research)', ProtectionProviders::label('native'));
        $this->assertSame('DMS Native Protection (experimental)', ProtectionProviders::label('vhdx'));
        $this->assertSame('DMS Recovery (experimental)', ProtectionProviders::label('recovery'));
        $this->assertSame('production', ProtectionProviders::stability('uwf'));
        $this->assertSame('research', ProtectionProviders::stability('native'));
        $this->assertSame('experimental', ProtectionProviders::stability('vhdx'));
        $this->assertSame(['auto', 'uwf', 'native', 'vhdx'], ProtectionProviders::ruleIds());
        $this->assertSame(WorkstationProtectionRuleValidator::PROVIDERS, ProtectionProviders::ruleIds());
        $this->assertTrue(ProtectionProviders::supportsField('vhdx', 'persistent_folders'));
        $this->assertFalse(ProtectionProviders::supportsField('vhdx', 'overlay'));
        $this->assertFalse(ProtectionProviders::supportsField('native', 'file_exclusions'));
        $this->assertTrue(ProtectionProviders::supportsField('uwf', 'file_exclusions'));
        $this->assertSame('No provider', ProtectionProviders::label(null));
        $this->assertSame('unknown_x', ProtectionProviders::label('unknown_x'));
        $this->assertContains('recovery', ProtectionProviders::filterIds());
        $this->assertContains('none', ProtectionProviders::filterIds());
    }

    // ---- rule validation -------------------------------------------------------------------------

    private function vhdx(array $overrides = []): array
    {
        return array_merge(['provider' => 'vhdx', 'volumes' => [['volume' => 'C:', 'protect' => true]], 'initial_mode' => 'frozen'], $overrides);
    }

    /** @return list<string> */
    private function codes(array $config): array
    {
        return array_column((new WorkstationProtectionRuleValidator())->validate($config)['errors'], 'code');
    }

    public function test_a_full_vhdx_rule_is_valid_and_normalised(): void
    {
        $result = (new WorkstationProtectionRuleValidator())->validate($this->vhdx([
            'volumes' => [['volume' => 'c:', 'protect' => true]],
            'baseline' => ['keep_versions' => 2],
            'host_space' => ['warning_free_mb' => 20480, 'critical_free_mb' => 10240],
            'persistent_folders' => [['path' => 'C:/Users/Public/Persistent/', 'label' => 'Persistent']],
            'disable_fast_startup' => true,
        ]));

        $this->assertTrue($result['valid'], json_encode($result['errors']));
        $this->assertSame('vhdx', $result['config']['provider']);
        $this->assertSame('C:', $result['config']['volumes'][0]['volume']);
        $this->assertSame('C:\\Users\\Public\\Persistent', $result['config']['persistent_folders'][0]['path']);
        $this->assertSame(['keep_versions' => 2], $result['config']['baseline']);
        $this->assertTrue((new WorkstationProtectionRuleValidator())->validate(['provider' => 'vhdx'])['valid']);
    }

    public function test_vhdx_protects_c_only_and_refuses_overlay_exclusions_and_persistent_spaces(): void
    {
        $this->assertSame(['not_supported_by_provider'], $this->codes($this->vhdx(['volumes' => [['volume' => 'D:', 'protect' => true]]])));
        $this->assertContains('too_many', $this->codes($this->vhdx(['volumes' => [['volume' => 'C:', 'protect' => true], ['volume' => 'D:', 'protect' => true]]])));
        $this->assertSame(['not_supported_by_provider'], $this->codes($this->vhdx(['overlay' => ['type' => 'disk', 'max_size_mb' => 4096]])));
        $this->assertSame(['not_supported_by_provider'], $this->codes($this->vhdx(['file_exclusions' => ['C:/Cache']])));
        $this->assertSame(['not_supported_by_provider'], $this->codes($this->vhdx(['registry_exclusions' => ['HKLM\\SOFTWARE\\X']])));
        $this->assertSame(['not_supported_by_provider'], $this->codes($this->vhdx(['exclusion_presets' => ['dms_agent_state']])));
        $this->assertSame(['not_supported_by_provider'], $this->codes($this->vhdx(['persistent_spaces' => [['label' => 'x', 'size_mb' => 128]]])));

        $messages = array_column((new WorkstationProtectionRuleValidator())->validate($this->vhdx(['overlay' => ['type' => 'ram'], 'persistent_spaces' => [['label' => 'x', 'size_mb' => 128]]]))['errors'], 'message');
        $this->assertStringContainsString('no overlay setting', $messages[0]);
        $this->assertStringContainsString('persistent_folders', $messages[1]);
    }

    public function test_baseline_and_host_space_limits(): void
    {
        foreach ([1, 5] as $ok) {
            $this->assertSame([], $this->codes($this->vhdx(['baseline' => ['keep_versions' => $ok]])));
        }
        foreach ([0, 6, '2', 2.5, null] as $bad) {
            $this->assertSame(['out_of_range'], $this->codes($this->vhdx(['baseline' => ['keep_versions' => $bad]])), json_encode($bad));
        }
        $this->assertSame(['unknown_key'], $this->codes($this->vhdx(['baseline' => ['keep' => 2]])));
        $this->assertSame(['invalid_type'], $this->codes($this->vhdx(['baseline' => [1, 2]])));

        $this->assertSame([], $this->codes($this->vhdx(['host_space' => ['warning_free_mb' => 20480, 'critical_free_mb' => 10240]])));
        $this->assertSame(['invalid_order'], $this->codes($this->vhdx(['host_space' => ['warning_free_mb' => 10240, 'critical_free_mb' => 20480]])));
        $this->assertSame(['invalid_order'], $this->codes($this->vhdx(['host_space' => ['warning_free_mb' => 10240, 'critical_free_mb' => 10240]])));
        $this->assertSame(['out_of_range'], $this->codes($this->vhdx(['host_space' => ['warning_free_mb' => 10]])));
        $this->assertSame(['out_of_range'], $this->codes($this->vhdx(['host_space' => ['critical_free_mb' => '5000']])));
        $this->assertSame(['unknown_key'], $this->codes($this->vhdx(['host_space' => ['warn' => 1]])));
        $this->assertSame([], $this->codes($this->vhdx(['host_space' => ['reserve_mb' => 4096]])));
        $this->assertSame([], $this->codes($this->vhdx(['host_space' => ['reserve_mb' => 0]])));
        $this->assertSame(['out_of_range'], $this->codes($this->vhdx(['host_space' => ['reserve_mb' => 100]])));
        $this->assertSame(['out_of_range'], $this->codes($this->vhdx(['host_space' => ['reserve_mb' => '4096']])));
    }

    public function test_persistent_folders_follow_the_safe_path_rules(): void
    {
        $folder = fn (string $path, ?string $label = null) => $this->vhdx(['persistent_folders' => [array_filter(['path' => $path, 'label' => $label])]]);

        foreach (['C:\\Users\\Public\\Persistent', 'C:\\Users\\alice\\Documents\\Keep', 'c:\\ProgramData\\Lab\\Data', 'C:/Users/Public/Docs'] as $ok) {
            $this->assertSame([], $this->codes($folder($ok)), $ok);
        }
        foreach ([
            'C:\\', 'C:', 'C:\\Windows', 'C:\\Windows\\System32\\Data', 'C:\\Program Files\\App', 'C:\\Program Files (x86)\\App',
            'C:\\Users', 'C:\\Users\\alice', 'C:\\Users\\Public\\..\\..\\Windows', 'C:\\Users\\Public\\.\\x', 'D:\\Users\\Public\\x',
            '\\\\server\\share\\x', 'Users\\Public\\x', 'C:\\Users\\Public\\*', 'C:\\Users\\Public\\x?', 'C:\\ProgramData\\DMS\\State',
            'C:\\DMSNative\\persist', 'C:\\Data\\Stuff', 'C:\\Users\\Public\\x:stream', 'C:\\Users\\Public\\x \\y', '\\\\?\\C:\\Users\\Public\\x',
        ] as $bad) {
            $this->assertSame(['unsafe_path'], $this->codes($folder($bad)), $bad);
        }
        $this->assertSame(['invalid_type'], $this->codes($this->vhdx(['persistent_folders' => [['path' => 5]]])));
        $this->assertSame(['invalid_value'], $this->codes($folder('C:\\Users\\Public\\x', 'bad label!')));
        $this->assertSame(['duplicate'], $this->codes($this->vhdx(['persistent_folders' => [['path' => 'C:\\Users\\Public\\x'], ['path' => 'c:\\users\\public\\X']]])));
        $this->assertSame(['duplicate'], $this->codes($this->vhdx(['persistent_folders' => [['path' => 'C:\\Users\\Public\\x', 'label' => 'A'], ['path' => 'C:\\Users\\Public\\y', 'label' => 'a']]])));
        $this->assertSame(['too_many'], $this->codes($this->vhdx(['persistent_folders' => array_map(fn ($i) => ['path' => 'C:\\Users\\Public\\f'.$i], range(1, 17))])));
        $this->assertSame(['invalid_type'], $this->codes($this->vhdx(['persistent_folders' => 'C:\\Users\\Public\\x'])));
    }

    public function test_vhdx_only_fields_are_refused_for_other_providers_and_recovery_is_not_selectable(): void
    {
        foreach (['uwf', 'native', 'auto'] as $provider) {
            $this->assertContains('not_supported_by_provider', $this->codes(['provider' => $provider, 'volumes' => [['volume' => 'D:', 'protect' => true]], 'baseline' => ['keep_versions' => 2]]), $provider);
        }
        $this->assertContains('not_supported_by_provider', $this->codes(['volumes' => [['volume' => 'C:', 'protect' => true]], 'host_space' => ['warning_free_mb' => 2048]]));
        $this->assertSame(['provider_not_available'], $this->codes(['provider' => 'recovery']));
        $this->assertSame(['invalid_value'], $this->codes(['provider' => 'bogus']));
        $this->assertStringContainsString('vhdx', (new WorkstationProtectionRuleValidator())->validate(['provider' => 'bogus'])['errors'][0]['message']);

        // Existing providers are unchanged.
        $this->assertSame([], $this->codes(['provider' => 'uwf', 'volumes' => [['volume' => 'C:', 'protect' => true]], 'overlay' => ['type' => 'disk', 'max_size_mb' => 4096], 'file_exclusions' => ['C:/Cache']]));
    }

    // ---- report normalisation and ingestion --------------------------------------------------------

    public function test_the_boot_object_is_normalised_bounded_and_unknown_values_degrade(): void
    {
        $report = $this->vhdxReport([
            'booted_from' => 'CHILD_B', 'session' => 'weird', 'next_boot' => 'nowhere', 'host_free_mb' => -5, 'child_used_mb' => 'x',
            'boot_entries' => ['default' => 'other', 'consistent' => 'yes', 'frozen' => str_repeat('g', 300)],
            'rotation' => ['duration_ms' => -1, 'last_at' => 'not a date'],
            'baselines' => array_map(fn ($v) => ['version' => $v, 'size_mb' => 1, 'current' => false], range(1, 30)),
            'future_field' => 1,
        ]);

        $result = (new ProtectionReportNormalizer())->normalize($report);
        $this->assertTrue($result['usable']);
        $boot = $result['fields']['boot'];
        $this->assertSame('child_b', $boot['booted_from']);
        $this->assertSame('unknown', $boot['session']);
        $this->assertSame('unknown', $boot['next_boot']);
        $this->assertNull($boot['host_free_mb']);
        $this->assertNull($boot['child_used_mb']);
        $this->assertSame('other', $boot['boot_entries']['default']);
        $this->assertNull($boot['boot_entries']['consistent']);
        $this->assertLessThanOrEqual(64, strlen($boot['boot_entries']['frozen']));
        $this->assertNull($boot['rotation']['duration_ms']);
        $this->assertNull($boot['rotation']['last_at']);
        $this->assertCount(16, $boot['baselines']);
        $this->assertArrayNotHasKey('future_field', $boot);

        $details = collect($result['fields']['providers'])->firstWhere('id', 'vhdx')['details'];
        $this->assertTrue($details['native_boot']);
        $this->assertFalse($details['bitlocker_compatible']);
        $this->assertSame('experimental', $details['stability']);
        $this->assertSame('C:', $details['host_volume']);
    }

    public function test_the_thaw_and_transition_slots_and_their_boot_entries_are_kept(): void
    {
        // Engine 0.4+ shape, as CIU reported it in a thaw session: they were folded into "unknown" and the entries dropped.
        $report = $this->vhdxReport([
            'booted_from' => 'thaw', 'session' => 'thawed', 'next_boot' => 'transition',
            'boot_entries' => ['frozen' => '{f}', 'thaw' => '{t}', 'transition' => '{r}', 'default' => 'thaw', 'consistent' => true],
        ]);

        $boot = (new ProtectionReportNormalizer())->normalize($report)['fields']['boot'];

        $this->assertSame('thaw', $boot['booted_from']);
        $this->assertSame('transition', $boot['next_boot']);
        $this->assertSame(['{f}', '{t}', '{r}', 'thaw'], [$boot['boot_entries']['frozen'], $boot['boot_entries']['thaw'], $boot['boot_entries']['transition'], $boot['boot_entries']['default']]);
    }

    public function test_a_boot_object_that_is_not_an_object_is_a_non_fatal_problem(): void
    {
        $result = (new ProtectionReportNormalizer())->normalize($this->vhdxReport([], ['boot' => 'nope']));
        $this->assertTrue($result['usable']);
        $this->assertArrayNotHasKey('boot', $result['fields']);
        $this->assertContains('boot', array_column($result['problems'], 'path'));
    }

    public function test_the_boot_object_is_stored_and_cleared_when_the_provider_changes(): void
    {
        $device = $this->makeDevice();
        $this->postCheckin($device, $this->vhdxReport())->assertOk();

        $state = DeviceProtectionState::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertSame('vhdx', $state->active_provider);
        $this->assertSame('child_a', $state->boot['booted_from']);
        $this->assertSame(3, $state->boot['baseline']['version']);
        $this->assertEquals(48000, $state->boot['host_free_mb']);
        $this->assertSame('protected', $state->display_status);

        // The device falls back to UWF and its report has no boot object: the stored one must not linger.
        $this->postCheckin($device, $this->protectionReport(['state_revision' => 99]))->assertOk();
        $this->assertNull($state->fresh()->boot);
    }

    public function test_display_status_is_not_decided_by_boot_facts(): void
    {
        $device = $this->makeDevice();
        // Everything looks fine in boot, but the engine itself says unprotected: the device is unprotected.
        $this->postCheckin($device, $this->vhdxReport([], ['effective_state' => 'unprotected']))->assertOk();
        $this->assertSame('unprotected', DeviceProtectionState::query()->where('device_id', $device->id)->firstOrFail()->display_status);

        // Bad boot facts do not rewrite an engine that says protected either (non-critical report).
        $other = $this->makeDevice();
        $this->postCheckin($other, $this->vhdxReport(['boot_entries' => ['consistent' => false]]))->assertOk();
        $this->assertSame('protected', DeviceProtectionState::query()->where('device_id', $other->id)->firstOrFail()->display_status);

        // A critical report-only error makes the device an error, like every other critical error.
        $third = $this->makeDevice();
        $this->postCheckin($third, $this->vhdxReport([], ['errors' => [['code' => 'boot_configuration_tampered', 'severity' => 'critical', 'message' => 'x']]]))->assertOk();
        $state = DeviceProtectionState::query()->where('device_id', $third->id)->firstOrFail();
        $this->assertSame('error', $state->display_status);
        $this->assertSame('boot_configuration_tampered', $state->errors[0]['code']);
    }

    // ---- errors, hints, risk ------------------------------------------------------------------------

    public function test_the_five_vhdx_error_codes_are_report_only_with_plain_language_hints(): void
    {
        foreach (['host_volume_low_space', 'boot_configuration_tampered', 'baseline_integrity_failed', 'child_rotation_failed', 'native_boot_not_active'] as $code) {
            $this->assertContains($code, ProtectionStatus::REPORT_ONLY_ERROR_CODES, $code);
            $this->assertNotContains($code, ProtectionStatus::ERROR_CODES, $code);
            $this->assertNotNull(ProtectionFormat::errorHint($code), $code);
        }
        $this->assertNotNull(ProtectionFormat::reasonHint('bitlocker_present'));
    }

    public function test_risk_signals_for_the_vhdx_codes(): void
    {
        $codes = ['host_volume_low_space', 'boot_configuration_tampered', 'baseline_integrity_failed', 'child_rotation_failed', 'native_boot_not_active'];
        $score = (new RiskScoringService())->score(['protection' => ['fresh' => true, 'error_codes' => $codes]]);
        foreach ($codes as $code) {
            $this->assertArrayHasKey('protection_'.$code, $score['factor_breakdown'], $code);
        }

        $stale = (new RiskScoringService())->score(['protection' => ['fresh' => false, 'error_codes' => $codes]]);
        foreach ($codes as $code) {
            $this->assertArrayNotHasKey('protection_'.$code, $stale['factor_breakdown'], $code);
        }
    }

    public function test_the_assistant_is_diagnostic_first_for_a_vhdx_finding_and_proposes_no_mutating_action(): void
    {
        config()->set('services.openai.api_key', '');
        $device = $this->makeDevice(['hostname' => 'LAB-VHDX-01']);
        $this->makeProtectionState($device, ['effective_state' => 'protected', 'display_status' => 'protected']);
        ThreatFinding::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $device->id, 'finding_type' => 'protection_boot_configuration_tampered', 'severity' => 'high',
            'confidence' => 0.9, 'status' => 'open', 'fingerprint' => 'protection_boot_configuration_tampered',
            'evidence' => ['summary' => 'Boot configuration changed.'], 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);

        $result = app(AssistantService::class)->ask(['question' => 'What is wrong with LAB-VHDX-01?', 'device_id' => $device->id]);

        $types = collect($result['answer']['recommended_actions'])->pluck('action_type')->all();
        $this->assertSame(['protection_collect_diagnostics', 'protection_refresh_status'], $types);
    }

    public function test_the_remediation_guard_reserves_boot_configuration_tooling(): void
    {
        $this->assertSame('bcdedit', ProtectionJobGuard::toolingIn('bcdedit /set {default} path \\x'));
        $this->assertNotNull(ProtectionJobGuard::toolingIn('dir C:\\DMSNative\\base'));
    }

    // ---- facts -----------------------------------------------------------------------------------

    public function test_facts_compute_host_space_status_from_policy_thresholds_and_flag_problems(): void
    {
        $facts = fn (array $boot, ?array $desired = null, array $errors = []) => VhdxProviderFacts::summarize('vhdx', [['id' => 'vhdx', 'details' => ['native_boot' => true]]], $this->boot($boot), $errors, $desired);

        $this->assertSame('normal', $facts(['host_free_mb' => 48000])['host_status']);
        $this->assertSame('warning', $facts(['host_free_mb' => 15000])['host_status']);
        $this->assertSame('critical', $facts(['host_free_mb' => 9000])['host_status']);
        // Policy thresholds win over the defaults.
        $this->assertSame('normal', $facts(['host_free_mb' => 15000], ['host_space' => ['warning_free_mb' => 8192, 'critical_free_mb' => 4096]])['host_status']);

        $bad = $facts(['next_child_ready' => false, 'rotation' => ['error' => 'create_failed'], 'boot_entries' => ['consistent' => false], 'integrity' => ['baseline_unchanged_since_freeze' => false], 'host_free_mb' => 5000]);
        $this->assertEqualsCanonicalizing(['next_child_not_ready', 'child_rotation_failed', 'boot_configuration_tampered', 'baseline_integrity_failed', 'host_volume_low_space'], array_column($bad['warnings'], 'code'));
        $this->assertTrue($bad['has_tamper_alert']);
        $this->assertTrue($bad['low_host_space']);

        $clean = $facts([]);
        $this->assertSame([], $clean['warnings']);
        $this->assertFalse($clean['has_tamper_alert']);

        // A tamper the engine already repaired is reported as a warning for 24 h; critical only while the entries still differ (lab, 0.4.3).
        $repaired = $facts(['boot_entries' => ['consistent' => true]], null, [['code' => 'boot_configuration_tampered', 'severity' => 'warning', 'message' => 'repaired at 18:20']]);
        $tamper = collect($repaired['warnings'])->firstWhere('code', 'boot_configuration_tampered');
        $this->assertSame('warning', $tamper['severity']);
        $this->assertStringContainsString('restored', $tamper['message']);
        $live = $facts(['boot_entries' => ['consistent' => true]], null, [['code' => 'boot_configuration_tampered', 'severity' => 'critical', 'message' => 'x']]);
        $this->assertSame('critical', collect($live['warnings'])->firstWhere('code', 'boot_configuration_tampered')['severity']);

        $notActive = VhdxProviderFacts::summarize('vhdx', [['id' => 'vhdx', 'details' => ['native_boot' => false]]], null, [['code' => 'native_boot_not_active', 'severity' => 'critical']], null);
        $this->assertSame(['native_boot_not_active'], array_column($notActive['warnings'], 'code'));
        $this->assertFalse(VhdxProviderFacts::summarize('uwf', [['id' => 'uwf', 'details' => []]], null)['present']);

        // A PC without a layout (never converted, or after an undo) is not "configured but not running from it" (E-lab-5, CIU).
        $noLayout = VhdxProviderFacts::summarize(null, [['id' => 'vhdx', 'available' => false, 'reason' => 'boot_environment_not_ready', 'details' => ['native_boot' => false, 'host_volume' => 'C:']]], null);
        $this->assertNotContains('native_boot_not_active', array_column($noLayout['warnings'], 'code'));
    }

    // ---- pages -----------------------------------------------------------------------------------

    public function test_device_detail_shows_the_native_protection_card(): void
    {
        $device = $this->vhdxDevice('LAB-VHDX-02', ['host_free_mb' => 9000, 'boot_entries' => ['consistent' => false]], [
            'errors' => [['code' => 'boot_configuration_tampered', 'severity' => 'critical', 'message' => 'x']],
            'effective_state' => 'protected', 'display_status' => 'error', 'has_critical_error' => true,
        ]);

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('data-vhdx-card', false)
            ->assertSee('DMS Native Protection')
            ->assertSee('DMS Native Protection (experimental)')
            ->assertSee('data-vhdx-bitlocker-notice', false)
            ->assertSee('BitLocker is not available with this provider')
            ->assertSee('not production-ready')
            ->assertSee('data-vhdx-booted-from', false)
            ->assertSee('child A')
            ->assertSee('data-vhdx-next-boot', false)
            ->assertSee('child B')
            ->assertSee('data-vhdx-baseline', false)
            ->assertSee('v3')
            ->assertSee('data-vhdx-baselines', false)
            ->assertSee('data-vhdx-host-status="critical"', false)
            ->assertSee('8.8 GB')
            ->assertSee('data-vhdx-child-used', false)
            ->assertSee('820 MB')
            ->assertSee('data-vhdx-entries-consistent', false)
            ->assertSee('data-vhdx-rotation', false)
            ->assertSee('data-vhdx-warning="boot_configuration_tampered"', false)
            ->assertSee('data-vhdx-warning="host_volume_low_space"', false)
            ->assertDontSee('data-native-driver-card', false);
    }

    public function test_device_detail_without_boot_facts_says_so_and_a_uwf_device_has_no_card(): void
    {
        $device = $this->deviceWithState('LAB-VHDX-03', ['active_provider' => 'vhdx', 'providers' => [['id' => 'vhdx', 'available' => false, 'reason' => 'native_boot_not_active', 'details' => ['native_boot' => false]]], 'effective_state' => 'unprotected', 'display_status' => 'unprotected']);
        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('data-vhdx-no-boot', false)
            ->assertSee('data-vhdx-warning="native_boot_not_active"', false);

        $uwf = $this->deviceWithState('LAB-UWF-03');
        $this->get(route('admin.protection.devices.show', $uwf->id))->assertOk()
            ->assertDontSee('data-vhdx-card', false)
            ->assertSee('Microsoft UWF (optional)');
    }

    public function test_protected_devices_table_shows_a_generic_provider_summary_and_filters_by_vhdx(): void
    {
        $this->vhdxDevice('LAB-VHDX-04', ['booted_from' => 'child_b', 'host_free_mb' => 30000]);
        $this->deviceWithState('LAB-UWF-04');

        $this->get(route('admin.protection.devices'))->assertOk()
            ->assertSee('data-provider-summary', false)
            ->assertSee('booted from child B')
            ->assertSee('29 GB free on host')
            ->assertSee('DMS Native Protection (experimental)')
            ->assertSee('Microsoft UWF (optional)');

        $this->get(route('admin.protection.devices', ['provider' => 'vhdx']))->assertOk()
            ->assertSee('LAB-VHDX-04')
            ->assertDontSee('LAB-UWF-04');
    }

    public function test_overview_and_reports_count_devices_per_provider_and_vhdx_problems(): void
    {
        $this->vhdxDevice('LAB-VHDX-05');
        $this->vhdxDevice('LAB-VHDX-06', ['host_free_mb' => 15000]);
        $this->vhdxDevice('LAB-VHDX-07', ['host_free_mb' => 5000, 'integrity' => ['baseline_unchanged_since_freeze' => false]]);
        $this->deviceWithState('LAB-UWF-05');

        $fleet = app(\App\Services\Protection\Queries\ProtectionOverviewQuery::class)->providerFleet();
        $byId = collect($fleet['providers'])->keyBy('id');
        $this->assertSame(3, $byId['vhdx']['devices']);
        $this->assertSame(3, $byId['vhdx']['protected']);
        $this->assertSame(1, $byId['uwf']['devices']);
        $this->assertSame(0, $byId['native']['devices']);
        $this->assertSame(3, $fleet['vhdx']['native_boot_devices']);
        $this->assertSame(2, $fleet['vhdx']['low_host_space_devices']);
        $this->assertSame(1, $fleet['vhdx']['critical_host_space_devices']);
        $this->assertSame(1, $fleet['vhdx']['tamper_alert_devices']);

        foreach (['admin.protection.overview', 'admin.protection.reports'] as $route) {
            $this->get(route($route))->assertOk()
                ->assertSee('data-provider-fleet', false)
                ->assertSee('data-vhdx-fleet', false)
                ->assertSee('data-vhdx-tamper', false)
                ->assertSee('DMS Native Protection (experimental)')
                ->assertSee('DMS Kernel Protection (research)');
        }
    }

    public function test_volume_management_and_policies_list_all_four_providers_with_the_experimental_notice(): void
    {
        $this->vhdxDevice('LAB-VHDX-08');

        $this->get(route('admin.protection.volumes'))->assertOk()
            ->assertSee('Microsoft UWF (optional)')
            ->assertSee('DMS Kernel Protection (research)')
            ->assertSee('DMS Native Protection (experimental)')
            ->assertSee('DMS Recovery (experimental)')
            ->assertSee('data-vhdx-notice', false)
            ->assertSee('BitLocker is not available with this provider')
            ->assertSee('not production-ready');

        $this->get(route('admin.protection.policies'))->assertOk()
            ->assertSee('data-provider-vhdx', false)
            ->assertDontSee('data-provider-recovery', false)
            ->assertSee('DMS Native Protection: freeze C:')
            ->assertSee('data-vhdx-policy-notice', false)
            ->assertSee('persistent_folders')
            ->assertSee('experimental, not production-ready and pending validation');
    }

    public function test_a_vhdx_policy_validates_on_the_policies_page(): void
    {
        $good = json_encode(['provider' => 'vhdx', 'volumes' => [['volume' => 'C:', 'protect' => true]], 'baseline' => ['keep_versions' => 2], 'host_space' => ['warning_free_mb' => 20480, 'critical_free_mb' => 10240]]);
        $this->followingRedirects()->post(route('admin.protection.policies.validate'), ['config' => $good])
            ->assertOk()->assertSee('data-validation-result="valid"', false);

        $bad = json_encode(['provider' => 'vhdx', 'overlay' => ['type' => 'disk', 'max_size_mb' => 4096]]);
        $this->followingRedirects()->post(route('admin.protection.policies.validate'), ['config' => $bad])
            ->assertOk()->assertSee('data-validation-result="invalid"', false)->assertSee('not_supported_by_provider');
    }

    public function test_a_vhdx_volume_change_is_accepted_and_recovery_is_refused(): void
    {
        $device = $this->vhdxDevice('LAB-VHDX-09');
        $start = fn (string $provider) => $this->post(route('admin.protection.actions.start'), ['op' => 'configure_volume', 'device_ids' => [$device->id], 'provider' => $provider, 'volume' => 'C:', 'protect' => '1']);
        $token = fn ($response) => substr((string) $response->headers->get('Location'), -40);
        $confirm = fn (string $token, string $provider) => $this->from(route('admin.protection.actions.review', $token))->post(route('admin.protection.actions.confirm', $token), ['provider' => $provider, 'volume' => 'C:', 'protect' => '1', 'restart_when' => 'none']);

        $confirm($token($start('vhdx')), 'vhdx')->assertSessionHasNoErrors();
        $params = \App\Models\ProtectionCommand::query()->where('action', 'configure')->firstOrFail()->params;
        $this->assertSame('vhdx', $params['provider']);
        $this->assertSame([['volume' => 'C:', 'protect' => true]], $params['volumes']);

        $confirm($token($start('recovery')), 'recovery')->assertSessionHasErrors('provider');
    }

    public function test_settings_and_docs_describe_the_multi_provider_model(): void
    {
        $this->get(route('admin.protection.settings'))->assertOk()
            ->assertSee('data-provider-model', false)
            ->assertSee('pending validation and not production-ready')
            ->assertSee('BitLocker is not available with it');

        $this->actingAs($this->makeSuperAdmin())->get(route('admin.docs'))->assertOk()
            ->assertSee('ui-update-multi-provider', false)
            ->assertSee('DMS Native Protection is the certificate-free provider')
            ->assertSee('pending validation');
    }
}
