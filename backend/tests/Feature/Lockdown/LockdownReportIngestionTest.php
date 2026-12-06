<?php

namespace Tests\Feature\Lockdown;

use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Lockdown\AppControlObservation;
use App\Models\Lockdown\AppControlReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesLockdownFixtures;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class LockdownReportIngestionTest extends TestCase
{
    use CreatesLockdownFixtures;
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function submit(string $jobType, array $payload, array $result, string $status = 'success'): \App\Models\Device
    {
        $device = $this->makeDevice();
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => $jobType, 'status' => 'queued', 'priority' => 100, 'payload' => $payload, 'target_type' => 'device', 'target_id' => $device->id]);
        $run = JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

        $this->postJson('/api/v1/device/job-result', [
            'job_run_id' => $run->id, 'device_id' => $device->id, 'status' => $status, 'exit_code' => $status === 'success' ? 0 : 2, 'result_payload' => $result,
        ])->assertStatus(200);

        return $device;
    }

    public function test_an_apply_policy_result_with_an_app_control_row_stores_the_report_and_the_files(): void
    {
        $device = $this->submit('apply_policy', ['rules' => [['type' => 'app_control']]], [
            'compliance_status' => 'non_compliant',
            'rules' => [[
                'type' => 'app_control', 'enforce' => true, 'compliant' => false,
                'message' => 'enforce_refused (audit_period_not_met): audit has run for 10 h, 72 h are required; running in audit mode',
                'mode' => 'audit', 'requested_mode' => 'enforce', 'effective_mode' => 'audit', 'error_code' => 'enforce_refused', 'refusal' => 'audit_period_not_met',
                'app_control_report' => $this->agentReport(['audit_hours' => 10]),
            ]],
        ], 'non_compliant');

        $row = AppControlReport::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertSame('audit', $row->mode);
        $this->assertSame(10, $row->audit_hours);
        $this->assertSame(14, $row->would_block_total);
        $this->assertSame(0, $row->dms_would_block);
        $this->assertTrue($row->dms_policy_present);
        $this->assertTrue($row->events_available);
        $this->assertSame('audit_period_not_met', $row->last_refusal);
        $this->assertStringContainsString('enforce_refused', $row->last_message);
        $this->assertSame('10.1.0.1', $row->policy_version);
        $this->assertSame('DMS App Control', $row->report['active_policies'][0]['name']);
        $this->assertSame(2, AppControlObservation::query()->where('device_id', $device->id)->count());
    }

    public function test_an_app_control_report_job_result_is_the_report_itself(): void
    {
        $device = $this->submit('app_control_report', ['top' => 25, 'window_hours' => 24], $this->agentReport(['mode' => 'enforce', 'enforced_since_utc' => now()->subDay()->toIso8601String()]));

        $row = AppControlReport::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertSame('enforce', $row->mode);
        $this->assertNotNull($row->enforced_since_at);
    }

    public function test_kill_switch_and_remove_results_carry_the_report_under_details(): void
    {
        $device = $this->submit('app_control_revert_to_audit', ['reason' => 'x'], [
            'message' => 'reverted to audit',
            'details' => ['mode' => 'audit', 'kill_switch_at_utc' => now()->toIso8601String(), 'app_control_report' => $this->agentReport(['kill_switch_at_utc' => now()->toIso8601String()])],
        ]);
        $row = AppControlReport::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertNotNull($row->kill_switch_at);
        $this->assertSame('reverted to audit', $row->last_message);
    }

    public function test_a_second_report_replaces_the_first_and_the_files_with_it(): void
    {
        $device = $this->makeDevice();
        $this->storeReport($device);
        $this->assertSame(2, AppControlObservation::query()->where('device_id', $device->id)->count());

        $this->storeReport($device, ['audit_hours' => 100, 'events' => ['top' => [['file' => 'C:\\Only\\one.exe', 'sha256_authenticode' => null, 'process' => null, 'would_block' => 1, 'blocked' => 0, 'last_seen_utc' => now()->toIso8601String(), 'dms_component' => false]]]]);

        $this->assertSame(1, AppControlReport::query()->where('device_id', $device->id)->count());
        $this->assertSame(100, AppControlReport::query()->where('device_id', $device->id)->value('audit_hours'));
        $this->assertSame(['C:\\Only\\one.exe'], AppControlObservation::query()->where('device_id', $device->id)->pluck('file')->all());
    }

    public function test_a_report_with_events_null_keeps_the_old_files_and_marks_events_unavailable(): void
    {
        $device = $this->makeDevice();
        $this->storeReport($device);
        app(\App\Services\Lockdown\AppControlReportIngestor::class)->store($device, array_replace($this->agentReport(), ['events' => null]));

        $row = AppControlReport::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertFalse($row->events_available);
        $this->assertSame(2, AppControlObservation::query()->where('device_id', $device->id)->count());
    }

    public function test_hostile_report_values_are_clamped(): void
    {
        $device = $this->makeDevice();
        $top = [];
        for ($i = 0; $i < 60; $i++) {
            $top[] = ['file' => str_repeat('X', 600).$i, 'sha256_authenticode' => 'not-a-hash', 'process' => str_repeat('p', 900), 'would_block' => -5, 'blocked' => 'many', 'last_seen_utc' => 'yesterday-ish', 'dms_component' => false];
        }
        $this->storeReport($device, ['mode' => 'bogus', 'audit_hours' => 'lots', 'events' => ['top' => $top]]);

        $row = AppControlReport::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertSame('none', $row->mode);
        $this->assertNull($row->audit_hours);
        $this->assertLessThanOrEqual(25, AppControlObservation::query()->where('device_id', $device->id)->count());
        $this->assertLessThanOrEqual(260, mb_strlen((string) AppControlObservation::query()->where('device_id', $device->id)->value('file')));
        $this->assertNull(AppControlObservation::query()->where('device_id', $device->id)->value('sha256'));
    }

    public function test_other_job_results_do_not_create_a_report(): void
    {
        $this->submit('apply_policy', ['rules' => []], ['compliance_status' => 'compliant', 'rules' => [['type' => 'registry', 'compliant' => true, 'message' => 'ok']]]);
        $this->assertSame(0, AppControlReport::query()->count());
    }
}
