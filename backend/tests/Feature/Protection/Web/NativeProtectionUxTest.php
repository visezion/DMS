<?php

namespace Tests\Feature\Protection\Web;

use App\Models\Device;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEvent;
use App\Support\Protection\NativeEngineHealth;
use App\Support\Protection\PlainStatus;
use App\Support\Protection\VpnAdapterDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

/**
 * What the first real DMS Native Protection test showed was missing: honest wording for a PC that can install it, install progress with
 * timing, a warning when the engine of a "protected" PC is not running, a VPN warning before installing, and a plain Re-enroll warning.
 */
class NativeProtectionUxTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->makeUser(['protection.view', 'protection.operate', 'protection.manage', 'devices.read']));
    }

    /** @return array<string,mixed> state of a Windows Pro PC: UWF not available, DMS Native Protection available to install */
    private function readyState(array $extra = []): array
    {
        return array_merge([
            'active_provider' => null, 'effective_state' => 'unsupported', 'display_status' => 'unsupported', 'protection_capable' => false,
            'engine_version' => '0.6.5-preview',
            'providers' => [
                ['id' => 'uwf', 'available' => false, 'reason' => 'edition_unsupported', 'details' => []],
                ['id' => 'vhdx', 'available' => false, 'reason' => 'boot_environment_not_ready', 'details' => ['implemented' => true]],
            ],
        ], $extra);
    }

    /** @return array<string,mixed> state of a PC that booted into DMS Native Protection */
    private function nativeProtected(array $extra = [], array $boot = []): array
    {
        return array_merge([
            'active_provider' => 'vhdx', 'engine_version' => '0.6.5-preview',
            'providers' => [['id' => 'vhdx', 'available' => true, 'reason' => 'ok', 'details' => ['native_boot' => true, 'implemented' => true]]],
            'boot' => array_merge(['provider' => 'vhdx', 'booted_from' => 'child_a', 'session' => 'frozen', 'next_boot' => 'child_b', 'next_child_ready' => true, 'host_free_mb' => 48000], $boot),
        ], $extra);
    }

    // ---- 1. wording --------------------------------------------------------------------------------

    public function test_an_unsupported_pc_that_can_install_native_protection_is_ready_not_unable(): void
    {
        $device = $this->deviceWithState('PRO-PC-01', $this->readyState());

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->getContent();

        $this->assertStringContainsString('Ready for DMS Native Protection', $html);
        $this->assertStringContainsString('Check this PC, then install DMS Native Protection (experimental)', $html);
        $this->assertStringNotContainsString('This PC cannot be protected yet', $html);
        // It is still not protected, so it stays in the "Needs attention" group (the count and the filter are unchanged).
        $this->assertStringContainsString('data-status-group="attention"', $html);
        $this->assertSame('attention', PlainStatus::group('unsupported'));
    }

    public function test_an_unsupported_pc_without_the_native_provider_or_engine_still_cannot_be_protected(): void
    {
        $noProvider = $this->deviceWithState('OLD-PC-01', $this->readyState(['providers' => [['id' => 'uwf', 'available' => false, 'reason' => 'edition_unsupported', 'details' => []]]]));
        $notImplemented = $this->deviceWithState('OLD-PC-02', $this->readyState(['providers' => [['id' => 'vhdx', 'available' => false, 'reason' => 'x', 'details' => ['implemented' => false]]]]));
        $noEngine = $this->deviceWithState('OLD-PC-03', $this->readyState(['engine_installed' => false, 'engine_version' => null]));

        foreach ([$noProvider, $notImplemented, $noEngine] as $device) {
            $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
                ->assertSee('This PC cannot be protected yet')->getContent();
            $this->assertDoesNotMatchRegularExpression('/data-status-headline>\s*Ready for/', $html);
        }
    }

    public function test_the_overview_words_a_ready_pc_the_same_way_and_counts_it_under_needs_attention(): void
    {
        $this->deviceWithState('PRO-PC-02', $this->readyState());
        $this->deviceWithState('OK-PC-02');

        $html = $this->get(route('admin.protection.overview'))->assertOk()->getContent();

        $this->assertStringContainsString('Ready for DMS Native Protection', $html);
        $this->assertMatchesRegularExpression('/data-count-group="attention".*?text-3xl[^>]*>1</s', $html);
        $this->assertMatchesRegularExpression('/data-count-group="protected".*?text-3xl[^>]*>1</s', $html);
    }

    public function test_native_ready_is_false_once_a_layout_exists_or_the_provider_is_active(): void
    {
        $providers = $this->readyState()['providers'];
        $this->assertTrue(PlainStatus::nativeReady(true, $providers, null, null));
        $this->assertFalse(PlainStatus::nativeReady(null, $providers, null, null));
        $this->assertFalse(PlainStatus::nativeReady(true, $providers, 'vhdx', null));
        $this->assertFalse(PlainStatus::nativeReady(true, $providers, null, ['provider' => 'vhdx']));
        $this->assertSame('This PC cannot be protected yet', PlainStatus::headline('unsupported'));
        $this->assertSame('Ready for DMS Native Protection', PlainStatus::headline('unsupported', null, true));
    }

    // ---- 2. install progress -----------------------------------------------------------------------

    private function runningInstall(Device $device, array $times = []): ProtectionCommand
    {
        $created = $times['created'] ?? now()->subMinutes(90);

        return ProtectionCommand::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => $device->tenant_id, 'batch_id' => (string) Str::uuid(), 'device_id' => $device->id,
            'action' => 'native_install', 'job_type' => 'protection_native_install', 'params' => ['mode' => 'convert'], 'origin' => 'human',
            'request_hash' => hash('sha256', Str::random()), 'status' => 'running', 'target_scope' => [],
            'created_at' => $created, 'updated_at' => $created, 'acked_at' => $times['acked'] ?? $created,
        ]);
    }

    private function progress(Device $device, string $phase, int $percent, \DateTimeInterface $at): void
    {
        ProtectionEvent::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => $device->tenant_id, 'device_id' => $device->id, 'engine_event_id' => (string) Str::uuid(),
            'type' => 'native_install_progress', 'severity' => 'info', 'source' => 'engine', 'details' => ['phase' => $phase, 'percent' => $percent],
            'occurred_at' => $at, 'received_at' => $at,
        ]);
    }

    public function test_a_running_install_shows_percent_phase_report_time_and_running_time(): void
    {
        $device = $this->deviceWithState('INSTALL-PC-01', $this->readyState(['effective_state' => 'unprotected', 'display_status' => 'unprotected']));
        $this->runningInstall($device);
        $this->progress($device, 'create_vhdx', 61, now()->subMinutes(3));

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->getContent();

        $this->assertStringContainsString('Creating the protected disk', $html);
        $this->assertStringContainsString('61%', $html);
        $this->assertStringContainsString('aria-valuenow="61"', $html);
        $this->assertStringContainsString('Last progress report:', $html);
        $this->assertMatchesRegularExpression('/data-native-running-for>1 h 30 min</', $html);
        $this->assertStringNotContainsString('data-native-stale', $html);

        $json = $this->getJson(route('admin.protection.devices.native', $device->id))->assertOk()->json('install');
        $this->assertFalse($json['progress_stale']);
        $this->assertSame('1 h 30 min', $json['running_for']);
    }

    public function test_a_quiet_install_gets_a_note_after_fifteen_minutes(): void
    {
        $device = $this->deviceWithState('INSTALL-PC-02', $this->readyState(['effective_state' => 'unprotected', 'display_status' => 'unprotected']));
        $this->runningInstall($device);
        $this->progress($device, 'apply', 55, now()->subMinutes(40));

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('data-native-stale', false)
            ->assertSee('No progress has arrived for more than 15 minutes.');
    }

    public function test_an_install_that_never_reported_progress_is_quiet_after_fifteen_minutes_too(): void
    {
        $device = $this->deviceWithState('INSTALL-PC-03', $this->readyState(['effective_state' => 'unprotected', 'display_status' => 'unprotected']));
        $this->runningInstall($device, ['created' => now()->subMinutes(30)]);

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('No progress report has arrived yet')
            ->assertSee('data-native-stale', false);

        // Only just started: not quiet yet.
        $fresh = $this->deviceWithState('INSTALL-PC-04', $this->readyState(['effective_state' => 'unprotected', 'display_status' => 'unprotected']));
        $this->runningInstall($fresh, ['created' => now()->subMinutes(5)]);
        $this->get(route('admin.protection.devices.show', $fresh->id))->assertOk()->assertDontSee('data-native-stale', false);
    }

    public function test_a_finished_install_shows_no_running_time_or_quiet_note(): void
    {
        $device = $this->deviceWithState('INSTALL-PC-05', $this->readyState(['effective_state' => 'unprotected', 'display_status' => 'unprotected']));
        $this->runningInstall($device)->forceFill(['status' => 'succeeded', 'finished_at' => now()])->save();

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertDontSee('data-native-running-for', false)
            ->assertDontSee('data-native-stale', false);
    }

    // ---- 3. engine health --------------------------------------------------------------------------

    public function test_a_protected_native_pc_whose_engine_is_not_running_is_not_shown_as_healthy(): void
    {
        $device = $this->deviceWithState('NATIVE-PC-01', $this->nativeProtected(['engine_problem_since' => now()->subMinutes(15), 'engine_reachable' => false, 'errors' => [['code' => 'engine_unavailable', 'severity' => 'warning', 'message' => 'The engine did not answer.']]]));

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->getContent();

        $this->assertStringContainsString('data-engine-health="engine_not_running"', $html);
        $this->assertStringContainsString('The protection engine is not running: the next restart may not start clean.', $html);
        $this->assertStringContainsString('Restart the PC; if it persists, collect diagnostics with Diagnose this PC.', $html);
        $this->assertStringContainsString('data-status-group="attention"', $html);
        $this->assertDoesNotMatchRegularExpression('/data-status-headline>\s*Protected:/', $html);
        $this->assertMatchesRegularExpression('/data-status-headline>\s*Needs attention: the protection engine is not running/', $html);
    }

    public function test_a_frozen_session_with_the_next_clean_disk_not_ready_gets_the_same_warning(): void
    {
        $device = $this->deviceWithState('NATIVE-PC-02', $this->nativeProtected(['engine_problem_since' => now()->subMinutes(15)], ['next_child_ready' => false]));

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('data-engine-health="next_child_not_ready"', false)
            ->assertSee('The protection engine is not running: the next restart may not start clean.')
            ->assertSee('Needs attention: the protection engine is not running');
    }

    public function test_a_healthy_native_pc_and_a_thawed_session_show_no_engine_warning(): void
    {
        $healthy = $this->deviceWithState('NATIVE-PC-03', $this->nativeProtected());
        $thawed = $this->deviceWithState('NATIVE-PC-04', $this->nativeProtected(['effective_state' => 'maintenance', 'display_status' => 'maintenance'], ['session' => 'thawed', 'next_child_ready' => false]));

        $this->get(route('admin.protection.devices.show', $healthy->id))->assertOk()
            ->assertDontSee('data-engine-health', false)
            ->assertSee('data-status-headline', false);
        $this->assertMatchesRegularExpression('/data-status-headline>\s*Protected: changes are erased at restart/', $this->get(route('admin.protection.devices.show', $healthy->id))->getContent());
        $this->get(route('admin.protection.devices.show', $thawed->id))->assertOk()->assertDontSee('data-engine-health', false);
    }

    public function test_a_unreachable_engine_on_another_provider_is_not_this_warning(): void
    {
        $old = now()->subMinutes(15);
        $this->assertNull(NativeEngineHealth::problem(true, false, 'uwf', null, $old));
        $this->assertNull(NativeEngineHealth::problem(false, false, 'vhdx', null, $old));
        $this->assertNull(NativeEngineHealth::problem(true, null, 'vhdx', ['provider' => 'vhdx', 'session' => 'frozen', 'next_child_ready' => true], $old));
        $this->assertSame('engine_not_running', NativeEngineHealth::problem(true, false, 'vhdx', null, $old)['code']);
    }

    public function test_an_unhealthy_engine_only_turns_protected_into_error(): void
    {
        $derive = fn (bool $offline, string $state, bool $restart = false) => \App\Services\Protection\ProtectionStatus::deriveDisplayStatus($offline, true, $state, $restart, false, true);

        $this->assertSame('error', $derive(false, 'protected'));
        $this->assertSame('offline', $derive(true, 'protected'));
        $this->assertSame('maintenance', $derive(false, 'maintenance'));
        $this->assertSame('unprotected', $derive(false, 'unprotected'));
        $this->assertSame('pending_restart', $derive(false, 'protected', true));
        $this->assertSame('protected', \App\Services\Protection\ProtectionStatus::deriveDisplayStatus(false, true, 'protected', false, false));
    }

    public function test_the_report_of_such_a_pc_is_stored_as_error_and_counted_under_needs_attention(): void
    {
        $device = $this->makeDevice(['hostname' => 'NATIVE-PC-05']);
        $report = $this->protectionReport([
            'active_provider' => 'vhdx', 'effective_state' => 'protected',
            'engine' => ['installed' => true, 'reachable' => false, 'version' => '0.6.5', 'api_version' => 1, 'install_id' => '11111111-1111-4111-8111-111111111111', 'operating_mode' => 'managed'],
            'providers' => [['id' => 'vhdx', 'available' => true, 'reason' => 'ok', 'details' => ['native_boot' => true]]],
            'boot' => ['provider' => 'vhdx', 'booted_from' => 'child_a', 'session' => 'frozen', 'next_child_ready' => false],
            'errors' => [['code' => 'engine_unavailable', 'severity' => 'warning', 'message' => 'The engine did not answer.']],
        ]);
        // Right after a restart this is normal: the first report is not an error yet.
        $this->postCheckin($device, $report)->assertOk();
        $this->assertSame('protected', \App\Models\DeviceProtectionState::query()->where('device_id', $device->id)->firstOrFail()->display_status);
        // Still so after the grace period: now it is.
        $this->travel(NativeEngineHealth::GRACE_MINUTES + 1)->minutes();
        $report['collected_at'] = now()->toIso8601String();
        $report['state_revision'] = ($report['state_revision'] ?? 1) + 1;
        $this->postCheckin($device, $report)->assertOk();

        $this->assertSame('error', \App\Models\DeviceProtectionState::query()->where('device_id', $device->id)->firstOrFail()->display_status);

        $html = $this->get(route('admin.protection.overview'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-count-group="attention".*?text-3xl[^>]*>1</s', $html);
        $this->assertMatchesRegularExpression('/data-count-group="protected".*?text-3xl[^>]*>0</s', $html);
        $this->assertStringContainsString('data-attention-engine="engine_not_running"', $html);
        $this->assertStringContainsString('The protection engine is not running: the next restart may not start clean.', $html);
    }

    public function test_a_reused_child_is_stored_shown_and_counted_under_needs_attention(): void
    {
        $device = $this->makeDevice(['hostname' => 'NATIVE-PC-06']);
        $report = $this->protectionReport([
            'active_provider' => 'vhdx', 'effective_state' => 'protected',
            'providers' => [['id' => 'vhdx', 'available' => true, 'reason' => 'ok', 'details' => ['native_boot' => true]]],
            'boot' => ['provider' => 'vhdx', 'booted_from' => 'child_a', 'session' => 'frozen', 'next_child_ready' => true, 'child_reused' => true, 'some_future_key' => 1],
        ]);
        $this->postCheckin($device, $report)->assertOk();

        $state = \App\Models\DeviceProtectionState::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertTrue($state->boot['child_reused']);
        $this->assertSame('error', $state->display_status);

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->getContent();
        $this->assertStringContainsString('data-engine-health="child_reused"', $html);
        $this->assertStringContainsString('Last restart did not reset this PC (the protection engine missed a session). The next restart will.', $html);
        $this->assertMatchesRegularExpression('/data-status-headline>\s*Needs attention: the last restart did not reset this PC/', $html);

        $overview = $this->get(route('admin.protection.overview'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-count-group="attention".*?text-3xl[^>]*>1</s', $overview);
        $this->assertStringContainsString('data-attention-engine="child_reused"', $overview);
    }

    public function test_child_reused_false_or_absent_or_thawed_is_not_a_warning(): void
    {
        $this->assertNull(NativeEngineHealth::problem(true, true, 'vhdx', ['provider' => 'vhdx', 'session' => 'frozen', 'child_reused' => false]));
        $this->assertNull(NativeEngineHealth::problem(true, true, 'vhdx', ['provider' => 'vhdx', 'session' => 'frozen']));
        $this->assertNull(NativeEngineHealth::problem(true, true, 'vhdx', ['provider' => 'vhdx', 'session' => 'thawed', 'child_reused' => true]));
        $this->assertSame('child_reused', NativeEngineHealth::problem(true, true, 'vhdx', ['provider' => 'vhdx', 'session' => 'frozen', 'child_reused' => true])['code']);
    }

    public function test_a_normal_restart_never_shows_as_error_and_a_healthy_report_clears_the_start(): void
    {
        $now = now();
        $frozen = ['provider' => 'vhdx', 'session' => 'frozen', 'next_child_ready' => false];
        // Within the grace period the transient problems do not count; a reused disk counts at once.
        $this->assertNull(NativeEngineHealth::problem(true, false, 'vhdx', $frozen, $now->copy()->subMinutes(2), $now));
        $this->assertNull(NativeEngineHealth::problem(true, false, 'vhdx', $frozen, null, $now));
        $this->assertSame('next_child_not_ready', NativeEngineHealth::problem(true, true, 'vhdx', $frozen, $now->copy()->subMinutes(10), $now)['code']);
        $this->assertSame('child_reused', NativeEngineHealth::problem(true, true, 'vhdx', ['provider' => 'vhdx', 'session' => 'frozen', 'child_reused' => true], null, $now)['code']);

        // The start is kept while the problem lasts, set when it starts and cleared when it is gone.
        $earlier = $now->copy()->subMinutes(4);
        $this->assertEquals($earlier, NativeEngineHealth::problemSince(true, false, 'vhdx', $frozen, $earlier, $now));
        $this->assertEquals($now, NativeEngineHealth::problemSince(true, false, 'vhdx', $frozen, null, $now));
        $this->assertNull(NativeEngineHealth::problemSince(true, true, 'vhdx', ['provider' => 'vhdx', 'session' => 'frozen', 'next_child_ready' => true], $earlier, $now));
        $this->assertNull(NativeEngineHealth::problemSince(true, true, 'vhdx', ['provider' => 'vhdx', 'session' => 'frozen', 'child_reused' => true], $earlier, $now));
    }

    public function test_an_engine_service_start_entry_is_stored_and_shown_plainly(): void
    {
        $started = $this->makeDevice(['hostname' => 'SVC-PC-01']);
        // The agent's real message format: "<detail> (<time>, result <code>, attempt <n>)".
        $this->postCheckin($started, $this->protectionReport(['errors' => [['code' => 'engine_service_start', 'severity' => 'info', 'message' => 'the DmsFreeze service was stopped; the agent started it and its pipe is up (2026-12-16 09:30:00Z, result started, attempt 1)']]]))->assertOk();
        $failed = $this->makeDevice(['hostname' => 'SVC-PC-02']);
        $this->postCheckin($failed, $this->protectionReport(['errors' => [['code' => 'engine_service_start', 'severity' => 'warning', 'message' => 'Could not start DmsFreeze: access denied. (2026-12-16 09:30:00Z, result start_failed, attempt 2)']]]))->assertOk();
        $noPipe = $this->makeDevice(['hostname' => 'SVC-PC-03']);
        $this->postCheckin($noPipe, $this->protectionReport(['errors' => [['code' => 'engine_service_start', 'severity' => 'warning', 'message' => 'the DmsFreeze service runs but its pipe is missing (2026-12-16 09:30:00Z, result running_without_pipe, attempt 0)']]]))->assertOk();

        $stored = \App\Models\DeviceProtectionState::query()->where('device_id', $started->id)->firstOrFail()->errors;
        $this->assertSame('engine_service_start', $stored[0]['code']);

        $this->get(route('admin.protection.devices.show', $started->id))->assertOk()
            ->assertSee('data-engine-service-start="started"', false)
            ->assertSee('The agent restarted the stopped protection engine.');
        $this->get(route('admin.protection.devices.show', $failed->id))->assertOk()
            ->assertSee('data-engine-service-start="failed"', false)
            ->assertSee('The agent found the protection engine stopped and could not start it.')
            ->assertSee('Could not start DmsFreeze: access denied.');
        $this->get(route('admin.protection.devices.show', $noPipe->id))->assertOk()
            ->assertSee('data-engine-service-start="failed"', false)
            ->assertSee('The protection engine service is running but not answering.');
    }

    public function test_engine_not_ready_at_agent_start_has_a_plain_hint(): void
    {
        $this->assertStringContainsString('did not report ready', \App\Support\Protection\ProtectionFormat::errorHint('engine_not_ready_at_agent_start'));
    }

    // ---- 4. Re-enroll ------------------------------------------------------------------------------

    public function test_every_re_enroll_button_warns_that_the_agent_install_command_must_be_run_again(): void
    {
        $device = $this->makeDevice(['hostname' => 'REENROLL-PC-01']);

        $html = $this->get(route('admin.devices'))->assertOk()->getContent();

        $this->assertStringContainsString(route('admin.devices.reenroll', $device->id), $html);
        $text = 'DMS stops managing this PC. It does not come back by itself: you must run the agent install command on the PC again, as administrator, before it reappears in DMS.';
        // The card, the list row and the tile menu of the Modern view device wall each carry the confirmation.
        $this->assertSame(3, substr_count($html, $text));
        $this->assertStringNotContainsString('Existing identity will be revoked', $html);
    }

    // ---- 5. VPN ------------------------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function tags(array $adapters, ?string $requestIp = null): array
    {
        $tags = ['inventory' => ['network' => ['adapters' => $adapters]]];
        if ($requestIp !== null) {
            $tags['runtime_diagnostics'] = ['request_ip_address' => $requestIp, 'network' => ['request_ip' => $requestIp]];
        }

        return $tags;
    }

    private function ethernet(string $ip = '10.1.2.30', string $status = 'Up'): array
    {
        return ['name' => 'Ethernet', 'description' => 'Intel(R) Ethernet Connection I219-LM', 'status' => $status, 'mac' => 'AABBCCDDEE01', 'ips' => [$ip]];
    }

    private function fortinet(string $ip = '10.212.134.200', string $status = 'Up'): array
    {
        return ['name' => 'Ethernet 3', 'description' => 'Fortinet SSL VPN Virtual Ethernet Adapter', 'status' => $status, 'mac' => 'AABBCCDDEE02', 'ips' => [$ip]];
    }

    public function test_the_install_card_warns_when_the_adapter_that_carries_dms_is_a_vpn(): void
    {
        $device = $this->deviceWithState('VPN-PC-01', $this->readyState(['effective_state' => 'unprotected', 'display_status' => 'unprotected']), [
            'tags' => $this->tags([$this->ethernet(), $this->fortinet()], '10.212.134.200'),
        ]);

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->getContent();

        $this->assertStringContainsString('data-native-vpn-warning', $html);
        $this->assertStringContainsString('After each protected restart the PC stays offline in DMS until someone signs in and connects the VPN.', $html);
        $this->assertStringContainsString('Fortinet SSL VPN Virtual Ethernet Adapter', $html);
    }

    public function test_no_vpn_warning_when_the_request_ip_is_on_a_normal_adapter_even_if_a_vpn_adapter_is_up(): void
    {
        $device = $this->deviceWithState('VPN-PC-02', $this->readyState(['effective_state' => 'unprotected', 'display_status' => 'unprotected']), [
            'tags' => $this->tags([$this->ethernet(), $this->fortinet()], '10.1.2.30'),
        ]);

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->assertDontSee('data-native-vpn-warning', false);
    }

    public function test_without_a_request_ip_the_up_adapter_with_a_real_address_decides(): void
    {
        $this->assertNotNull(VpnAdapterDetector::detect($this->tags([$this->ethernet('10.1.2.30', 'Down'), $this->fortinet()])));
        $this->assertNull(VpnAdapterDetector::detect($this->tags([$this->ethernet(), $this->fortinet('10.212.134.200', 'Down')])));
        $this->assertNull(VpnAdapterDetector::detect($this->tags([$this->fortinet('169.254.3.4')])), 'a link-local address is not a real IPv4 address');
        $this->assertNull(VpnAdapterDetector::detect(null));
        $this->assertNull(VpnAdapterDetector::detect(['inventory' => ['network' => ['adapters' => []]]]));
    }

    public function test_every_known_vpn_name_is_recognised_case_insensitively(): void
    {
        foreach (['Cisco AnyConnect Secure Mobility Client', 'PANGP Virtual Ethernet Adapter', 'GlobalProtect', 'WireGuard Tunnel', 'OpenVPN Data Channel Offload', 'TAP-Windows Adapter V9', 'Zscaler Network Adapter', 'FORTINET virtual'] as $description) {
            $adapter = ['name' => 'Ethernet 9', 'description' => $description, 'status' => 'up', 'mac' => 'AABBCCDDEE09', 'ips' => ['192.168.50.7']];
            $this->assertNotNull(VpnAdapterDetector::detect($this->tags([$adapter], '192.168.50.7')), $description);
        }
        $this->assertNull(VpnAdapterDetector::detect($this->tags([$this->ethernet()], '10.1.2.30')));
    }

    public function test_no_vpn_warning_once_the_pc_runs_from_the_native_layout(): void
    {
        $device = $this->deviceWithState('VPN-PC-03', $this->nativeProtected(), ['tags' => $this->tags([$this->fortinet()], '10.212.134.200')]);

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->assertDontSee('data-native-vpn-warning', false);
    }

    public function test_the_install_card_states_the_disk_space_rule_and_the_untested_image_mode(): void
    {
        $device = $this->deviceWithState('NOTES-PC-01', $this->readyState(['effective_state' => 'unprotected', 'display_status' => 'unprotected']));

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('about 1.7 times the space Windows uses now')
            ->assertSee('Install from image has not been tested on real hardware yet.');
    }
}
