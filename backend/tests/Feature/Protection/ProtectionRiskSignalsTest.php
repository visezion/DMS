<?php

namespace Tests\Feature\Protection;

use App\Domain\Common\DeviceTelemetryDataBuilder;
use App\Domain\Risk\RiskScoringService;
use App\Jobs\BuildDeviceIntelligenceJob;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\DeviceRiskScore;
use App\Models\ThreatFinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionAiFixtures;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Workstation Protection signals of the risk engine: derived only from stored protection data
 * (device_protection_states, protection_events, maintenance_executions, active protection policies), additive to the
 * existing rules, and absent for a device without protection data.
 */
class ProtectionRiskSignalsTest extends TestCase
{
    use CreatesProtectionAiFixtures;
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function metrics(Device $device): array
    {
        return app(DeviceTelemetryDataBuilder::class)->build($device)['metrics'];
    }

    private function score(array $metrics): array
    {
        return app(RiskScoringService::class)->score($metrics);
    }

    /**
     * @return array<string,float>
     */
    private function protectionFactors(Device $device): array
    {
        return $this->onlyProtection($this->score($this->metrics($device)));
    }

    /**
     * @param  array<string,mixed>  $score
     * @return array<string,float>
     */
    private function onlyProtection(array $score): array
    {
        return array_filter($score['factor_breakdown'], fn ($key) => str_starts_with((string) $key, 'protection_'), ARRAY_FILTER_USE_KEY);
    }

    // ------------------------------------------------------------------------------------------------
    // No data, no signal; existing weights unchanged
    // ------------------------------------------------------------------------------------------------

    public function test_the_existing_rules_keep_their_exact_weights(): void
    {
        $score = $this->score(['failed_logins_24h' => 6, 'defender_enabled' => false, 'patch_gap_count' => 4]);

        $this->assertSame(45.2, $score['score']);
        $this->assertSame(['failed_logins' => 13.2, 'defender_disabled' => 20.0, 'patch_gaps' => 12.0], $score['factor_breakdown']);
        $this->assertSame('medium', $score['severity']);
    }

    public function test_a_device_without_protection_data_has_no_protection_metric_and_scores_as_before(): void
    {
        $device = $this->makeDevice(['tags' => ['inventory' => ['security_posture' => ['defender_enabled' => false, 'firewall_enabled' => false]]]]);

        $before = $this->metrics($device);
        $this->assertArrayNotHasKey('protection', $before);
        $scoreBefore = $this->score($before);
        $this->assertSame([], $this->onlyProtection($scoreBefore));

        // A row that never carried a report (only a recovery key was stored) is still "no protection data".
        DeviceProtectionState::query()->create([
            'id' => (string) Str::uuid(),
            'device_id' => $device->id,
            'effective_state' => 'unknown',
            'display_status' => 'unknown',
            'recovery_key_id' => 'key-1',
            'reported_at' => null,
        ]);

        $after = $this->metrics($device);
        $this->assertArrayNotHasKey('protection', $after);
        $this->assertSame($scoreBefore, $this->score($after));
    }

    public function test_a_protection_report_adds_the_protection_metric_and_leaves_every_other_metric_alone(): void
    {
        $device = $this->makeDevice(['tags' => ['inventory' => ['security_posture' => ['defender_enabled' => false]]]]);
        $without = $this->metrics($device);

        $this->makeProtectionState($device);
        $with = $this->metrics($device);

        $this->assertArrayHasKey('protection', $with);
        $this->assertSame('protected', $with['protection']['display_status']);
        unset($with['protection']);
        $this->assertSame($without, $with);
    }

    public function test_a_healthy_protected_device_adds_no_risk(): void
    {
        $device = $this->makeDevice();
        $this->makeProtectionState($device);

        $this->assertSame([], $this->protectionFactors($device));
    }

    public function test_unprotected_without_any_expectation_of_protection_is_not_a_risk(): void
    {
        // Requested mode "thawed" and no protection policy: nobody expects this device to be protected.
        $device = $this->makeDevice();
        $this->makeUnprotectedState($device, 3000, ['requested_mode' => 'thawed']);

        $facts = $this->metrics($device)['protection'];
        $this->assertFalse($facts['expected_protected']);
        $this->assertSame([], $this->protectionFactors($device));
    }

    // ------------------------------------------------------------------------------------------------
    // protection_not_enforced
    // ------------------------------------------------------------------------------------------------

    public function test_not_enforced_fires_after_the_threshold_for_a_device_that_should_be_frozen(): void
    {
        $device = $this->makeDevice();
        $this->makeUnprotectedState($device, 600);

        $facts = $this->metrics($device)['protection'];
        $this->assertTrue($facts['expected_protected']);
        $this->assertSame('requested_mode_frozen', $facts['expected_reason']);
        $this->assertSame('unprotected', $facts['display_status']);
        $this->assertSame(600, $facts['status_minutes']);

        $score = $this->score($this->metrics($device));
        $this->assertSame(['protection_not_enforced' => 18.0], $this->onlyProtection($score));
        $finding = collect($score['findings'])->firstWhere('fingerprint', 'protection_not_enforced');
        $this->assertSame('protection_not_enforced', $finding['finding_type']);
        $this->assertSame('medium', $finding['severity']);
        $this->assertSame(600, $finding['evidence']['status_minutes']);
    }

    public function test_not_enforced_is_silent_before_the_threshold_and_escalates_after_a_day(): void
    {
        $recent = $this->makeDevice();
        $this->makeUnprotectedState($recent, 239);
        $this->assertSame([], $this->protectionFactors($recent), 'just under 240 minutes');

        $boundary = $this->makeDevice();
        $this->makeUnprotectedState($boundary, 240);
        $this->assertSame(['protection_not_enforced' => 18.0], $this->protectionFactors($boundary));

        $prolonged = $this->makeDevice();
        $this->makeUnprotectedState($prolonged, 1500);
        $score = $this->score($this->metrics($prolonged));
        $this->assertSame(['protection_not_enforced' => 24.0], $this->onlyProtection($score));
        $this->assertSame('high', collect($score['findings'])->firstWhere('fingerprint', 'protection_not_enforced')['severity']);
    }

    public function test_not_enforced_counts_the_error_status_too(): void
    {
        $device = $this->makeDevice();
        $this->makeProtectionState($device, ['effective_state' => 'error', 'display_status' => 'error', 'requested_mode' => 'frozen']);
        $this->makeProtectionEvent($device, 'display_status_changed', ['from' => 'protected', 'to' => 'error'], now()->subHours(6), 'critical');

        $this->assertSame(['protection_not_enforced' => 18.0], $this->protectionFactors($device));
    }

    public function test_the_duration_starts_at_the_latest_transition_into_the_current_status(): void
    {
        $device = $this->makeDevice();
        $this->makeProtectionState($device, ['effective_state' => 'unprotected', 'display_status' => 'unprotected', 'requested_mode' => 'frozen']);
        // unprotected 10 h ago, protected again 8 h ago, unprotected again 1 h ago: only the last run counts.
        $this->makeProtectionEvent($device, 'display_status_changed', ['from' => 'protected', 'to' => 'unprotected'], now()->subHours(10));
        $this->makeProtectionEvent($device, 'display_status_changed', ['from' => 'unprotected', 'to' => 'protected'], now()->subHours(8), 'info');
        $this->makeProtectionEvent($device, 'display_status_changed', ['from' => 'protected', 'to' => 'unprotected'], now()->subHours(1));

        $this->assertSame(60, $this->metrics($device)['protection']['status_minutes']);
        $this->assertSame([], $this->protectionFactors($device));
    }

    public function test_the_first_report_marks_the_start_when_the_device_never_changed_status(): void
    {
        $device = $this->makeDevice();
        $this->makeProtectionState($device, ['effective_state' => 'unprotected', 'display_status' => 'unprotected']);
        $this->makeProtectionEvent($device, 'first_report', ['display_status' => 'unprotected', 'effective_state' => 'unprotected'], now()->subHours(9), 'info');

        $this->assertSame(540, $this->metrics($device)['protection']['status_minutes']);
        $this->assertSame(['protection_not_enforced' => 18.0], $this->protectionFactors($device));
    }

    public function test_an_active_protection_policy_makes_protection_expected(): void
    {
        $viaDevice = $this->makeDevice();
        $this->makeUnprotectedState($viaDevice, 600, ['requested_mode' => 'thawed']);
        $this->assignProtectionPolicy($viaDevice);
        $facts = $this->metrics($viaDevice)['protection'];
        $this->assertTrue($facts['expected_protected']);
        $this->assertSame('protection_policy', $facts['expected_reason']);
        $this->assertSame(['protection_not_enforced' => 18.0], $this->protectionFactors($viaDevice));

        $viaGroup = $this->makeDevice();
        $group = $this->makeGroup([$viaGroup->id]);
        $this->makeUnprotectedState($viaGroup, 600, ['requested_mode' => 'thawed_locked']);
        $this->assignProtectionPolicy($viaGroup, [], $group->id);
        $this->assertSame(['protection_not_enforced' => 18.0], $this->protectionFactors($viaGroup));
    }

    public function test_a_policy_that_does_not_expect_protection_is_not_an_expectation(): void
    {
        $draft = $this->makeDevice();
        $this->makeUnprotectedState($draft, 600, ['requested_mode' => 'thawed']);
        $this->assignProtectionPolicy($draft, [], null, 'draft');
        $this->assertSame([], $this->protectionFactors($draft), 'a draft policy is not in force');

        $thawedStart = $this->makeDevice();
        $this->makeUnprotectedState($thawedStart, 600, ['requested_mode' => 'thawed']);
        $this->assignProtectionPolicy($thawedStart, ['initial_mode' => 'thawed']);
        $this->assertSame([], $this->protectionFactors($thawedStart), 'the policy starts the device thawed');

        $recovery = $this->makeDevice();
        $this->makeUnprotectedState($recovery, 600, ['requested_mode' => 'emergency_recovery']);
        $this->assignProtectionPolicy($recovery);
        $this->assertSame([], $this->protectionFactors($recovery), 'an operator in emergency recovery is expected to be unprotected');
    }

    public function test_an_offline_device_has_no_current_state_signals(): void
    {
        $device = $this->makeDevice(['last_seen_at' => now()->subHours(3)]);
        $this->makeUnprotectedState($device, 3000, [
            'overlay_status' => 'exhausted',
            'errors' => [['code' => 'state_not_durable', 'severity' => 'critical', 'message' => 'x']],
            'has_critical_error' => true,
            'restart_required' => true,
            'engine_reachable' => false,
        ]);

        $facts = $this->metrics($device)['protection'];
        $this->assertFalse($facts['fresh']);
        $this->assertSame('offline', $facts['display_status']);
        $this->assertSame('unprotected', $facts['last_reported_display_status']);
        $this->assertSame([], $this->protectionFactors($device), 'the last report may no longer be true: unknown is not a risk');
    }

    // ------------------------------------------------------------------------------------------------
    // overlay, durability, engine, provider
    // ------------------------------------------------------------------------------------------------

    public function test_overlay_critical_and_exhausted_are_scored_separately(): void
    {
        foreach (['normal' => null, 'warning' => null, 'critical' => ['protection_overlay_critical' => 10.0], 'exhausted' => ['protection_overlay_exhausted' => 16.0]] as $status => $expected) {
            $device = $this->makeDevice();
            $this->makeProtectionState($device, ['overlay_status' => $status, 'overlay_used_mb' => 3900.0]);

            $this->assertSame($expected ?? [], $this->protectionFactors($device), 'overlay '.$status);
        }
    }

    public function test_state_not_durable_error_is_scored(): void
    {
        $device = $this->makeDevice();
        // Not expected to be protected, so the only signal is the durability error itself.
        $this->makeProtectionState($device, [
            'requested_mode' => 'thawed',
            'effective_state' => 'protected',
            'display_status' => 'error',
            'errors' => [['code' => 'state_not_durable', 'severity' => 'critical', 'message' => 'engine state not excluded']],
            'has_critical_error' => true,
        ]);

        $facts = $this->metrics($device)['protection'];
        $this->assertTrue($facts['state_not_durable']);
        $this->assertSame(['state_not_durable'], $facts['error_codes']);
        $score = $this->score($this->metrics($device));
        $this->assertSame(['protection_state_not_durable' => 14.0], $this->onlyProtection($score));
        $this->assertSame('high', collect($score['findings'])->firstWhere('fingerprint', 'protection_state_not_durable')['severity']);

        $other = $this->makeDevice();
        $this->makeProtectionState($other, ['errors' => [['code' => 'overlay_critical', 'severity' => 'warning', 'message' => 'x']]]);
        $this->assertSame([], $this->protectionFactors($other));
    }

    public function test_an_installed_engine_that_does_not_answer_is_scored(): void
    {
        $unreachable = $this->makeDevice();
        $this->makeProtectionState($unreachable, ['engine_installed' => true, 'engine_reachable' => false, 'requested_mode' => null, 'effective_state' => 'unknown', 'display_status' => 'unknown', 'source' => 'agent_probe']);
        $this->assertSame(['protection_engine_unreachable' => 8.0], $this->protectionFactors($unreachable));

        $absent = $this->makeDevice();
        $this->makeProtectionState($absent, ['engine_installed' => false, 'engine_reachable' => false, 'requested_mode' => null, 'effective_state' => 'unprotected', 'display_status' => 'unprotected']);
        $this->assertSame([], $this->protectionFactors($absent), 'no engine installed is not "installed but unreachable"');

        $unknown = $this->makeDevice();
        $this->makeProtectionState($unknown, ['engine_installed' => true, 'engine_reachable' => null]);
        $this->assertSame([], $this->protectionFactors($unknown), 'reachability that was never reported is unknown, not unreachable');
    }

    public function test_an_unsupported_provider_is_scored_only_while_protection_is_assigned(): void
    {
        $assigned = $this->makeDevice();
        $this->makeProtectionState($assigned, ['requested_mode' => null, 'effective_state' => 'unsupported', 'display_status' => 'unsupported', 'protection_capable' => false, 'engine_installed' => false]);
        $this->assignProtectionPolicy($assigned);
        $this->assertSame(['protection_provider_unsupported' => 6.0], $this->protectionFactors($assigned));

        $unassigned = $this->makeDevice();
        $this->makeProtectionState($unassigned, ['requested_mode' => null, 'effective_state' => 'unsupported', 'display_status' => 'unsupported', 'protection_capable' => false, 'engine_installed' => false]);
        $this->assertSame([], $this->protectionFactors($unassigned), 'a Windows Pro lab PC nobody assigned protection to is not a finding');
    }

    // ------------------------------------------------------------------------------------------------
    // maintenance failures, pending restart
    // ------------------------------------------------------------------------------------------------

    public function test_two_consecutive_failed_maintenance_runs_are_scored(): void
    {
        $device = $this->makeDevice();
        $this->makeProtectionState($device);
        $this->makeMaintenanceRun($device, 'timed_out', 60 * 24 * 3);
        $this->makeMaintenanceRun($device, 'failed', 60 * 24 * 1);

        $facts = $this->metrics($device)['protection'];
        $this->assertSame(2, $facts['maintenance_failures']);
        $this->assertNotNull($facts['maintenance_last_failure_at']);
        $this->assertSame(['protection_maintenance_failures' => 8.0], $this->protectionFactors($device));
    }

    public function test_a_successful_run_ends_the_failure_streak_and_other_runs_are_ignored(): void
    {
        $single = $this->makeDevice();
        $this->makeProtectionState($single);
        $this->makeMaintenanceRun($single, 'failed', 60 * 24);
        $this->assertSame([], $this->protectionFactors($single), 'one failure is not "repeated"');

        $recovered = $this->makeDevice();
        $this->makeProtectionState($recovered);
        $this->makeMaintenanceRun($recovered, 'failed', 60 * 24 * 5);
        $this->makeMaintenanceRun($recovered, 'failed', 60 * 24 * 4);
        $this->makeMaintenanceRun($recovered, 'completed', 60 * 24 * 2);
        $this->assertSame([], $this->protectionFactors($recovered), 'the latest run succeeded');

        $noise = $this->makeDevice();
        $this->makeProtectionState($noise);
        $this->makeMaintenanceRun($noise, 'failed', 60 * 24 * 4);
        $this->makeMaintenanceRun($noise, 'skipped', 60 * 24 * 3);
        $this->makeMaintenanceRun($noise, 'cancelled', 60 * 24 * 2);
        $this->makeMaintenanceRun($noise, 'failed', 60 * 24);
        $this->assertSame(['protection_maintenance_failures' => 8.0], $this->protectionFactors($noise), 'skipped and cancelled runs say nothing about success');

        $old = $this->makeDevice();
        $this->makeProtectionState($old);
        $this->makeMaintenanceRun($old, 'failed', 60 * 24 * 40);
        $this->makeMaintenanceRun($old, 'failed', 60 * 24 * 30);
        $this->assertSame([], $this->protectionFactors($old), 'failures outside the 14 day window');
    }

    public function test_maintenance_history_still_counts_for_an_offline_device(): void
    {
        $device = $this->makeDevice(['last_seen_at' => now()->subDay()]);
        $this->makeProtectionState($device);
        $this->makeMaintenanceRun($device, 'failed', 60 * 24 * 3);
        $this->makeMaintenanceRun($device, 'failed', 60 * 24 * 2);

        $this->assertSame(['protection_maintenance_failures' => 8.0], $this->protectionFactors($device));
    }

    public function test_a_restart_that_stays_pending_for_a_long_time_is_scored(): void
    {
        $long = $this->makeDevice();
        $this->makeProtectionState($long, ['effective_state' => 'protected', 'display_status' => 'pending_restart', 'restart_required' => true, 'requested_mode' => 'thawed']);
        $this->makeProtectionEvent($long, 'restart_required_changed', ['from' => false, 'to' => true], now()->subHours(30), 'info');
        $this->assertSame(['protection_restart_pending' => 5.0], $this->protectionFactors($long));

        $short = $this->makeDevice();
        $this->makeProtectionState($short, ['effective_state' => 'protected', 'display_status' => 'pending_restart', 'restart_required' => true, 'requested_mode' => 'thawed']);
        $this->makeProtectionEvent($short, 'restart_required_changed', ['from' => false, 'to' => true], now()->subHours(2), 'info');
        $this->assertSame([], $this->protectionFactors($short));
    }

    // ------------------------------------------------------------------------------------------------
    // additive, bounded, wired into the intelligence job
    // ------------------------------------------------------------------------------------------------

    public function test_protection_signals_are_additive_to_the_existing_rules_and_clamped(): void
    {
        $base = ['failed_logins_24h' => 6, 'defender_enabled' => false];
        $protection = [
            'fresh' => true, 'expected_protected' => true, 'display_status' => 'error', 'status_minutes' => 3000,
            'overlay_status' => 'exhausted', 'state_not_durable' => true, 'engine_installed' => true, 'engine_reachable' => false,
            'provider_unsupported' => true, 'maintenance_failures' => 3, 'restart_required' => true, 'restart_minutes' => 3000,
        ];

        $plain = $this->score($base);
        $with = $this->score($base + ['protection' => $protection]);

        $this->assertSame(33.2, $plain['score']);
        $this->assertSame([
            'protection_not_enforced' => 24.0,
            'protection_overlay_exhausted' => 16.0,
            'protection_state_not_durable' => 14.0,
            'protection_engine_unreachable' => 8.0,
            'protection_provider_unsupported' => 6.0,
            'protection_maintenance_failures' => 8.0,
            'protection_restart_pending' => 5.0,
        ], $this->onlyProtection($with));
        // 33.2 + 24 + 16 + 14 + 8 + 6 + 8 + 5 = 114.2, clamped to 100 like every other rule set.
        $this->assertEquals(100, $with['score']);
        $this->assertSame('critical', $with['severity']);

        // The existing factors are untouched by the additions.
        foreach ($plain['factor_breakdown'] as $key => $value) {
            $this->assertSame($value, $with['factor_breakdown'][$key]);
        }
    }

    public function test_scoring_without_the_key_or_with_an_empty_value_is_identical(): void
    {
        $metrics = ['failed_logins_24h' => 7, 'usb_events_24h' => 2];

        $this->assertSame($this->score($metrics), $this->score($metrics + ['protection' => []]));
        $this->assertSame($this->score($metrics), $this->score($metrics + ['protection' => null]));
    }

    public function test_the_intelligence_job_stores_protection_findings_only_for_devices_with_protection_data(): void
    {
        $withData = $this->makeDevice();
        $this->makeUnprotectedState($withData, 600, ['overlay_status' => 'critical']);
        $without = $this->makeDevice();

        BuildDeviceIntelligenceJob::dispatchSync($withData->id);
        BuildDeviceIntelligenceJob::dispatchSync($without->id);

        $types = ThreatFinding::query()->where('device_id', $withData->id)->pluck('finding_type')->all();
        $this->assertContains('protection_not_enforced', $types);
        $this->assertContains('protection_overlay_critical', $types);

        $risk = DeviceRiskScore::query()->where('device_id', $withData->id)->latest('scored_at')->firstOrFail();
        $this->assertSame(18.0, (float) $risk->factor_breakdown['protection_not_enforced']);
        $this->assertSame(10.0, (float) $risk->factor_breakdown['protection_overlay_critical']);

        $this->assertSame([], ThreatFinding::query()->where('device_id', $without->id)->where('finding_type', 'like', 'protection_%')->pluck('finding_type')->all());
        $riskWithout = DeviceRiskScore::query()->where('device_id', $without->id)->latest('scored_at')->firstOrFail();
        $this->assertSame([], array_filter(array_keys($riskWithout->factor_breakdown), fn ($key) => str_starts_with((string) $key, 'protection_')));
    }
}
