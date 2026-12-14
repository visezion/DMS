<?php

namespace Tests\Feature\Diagnostics;

use App\Models\AgentRelease;
use App\Models\Device;
use App\Models\Diagnostics\DeviceDiagnosis;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Lockdown\AppControlReport;
use App\Services\Diagnostics\DiagnosticsJobs;
use App\Services\Diagnostics\DiagnosticsReportCleaner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Requesting a diagnosis, the job, the validation of what a PC reports, and the way a result reaches the stored diagnosis. */
class DiagnosticsIngestTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.endpoint_intelligence.device_request_auth_mode' => 'compat']);
    }

    /** @return array<string,mixed> */
    private function validReport(array $over = []): array
    {
        return array_replace([
            'schema' => 'dms.diagnostics.v1', 'collected_at' => now()->toIso8601String(),
            'agent' => ['version' => '1.14.0', 'service_started_at' => now()->subHour()->toIso8601String(), 'outbox_pending' => 0, 'signature_bypass' => false],
            'os' => ['caption' => 'Windows 11 Pro', 'build' => '26100', 'last_boot_at' => now()->subDay()->toIso8601String(), 'uptime_hours' => 24.5, 'pending_reboot' => false, 'pending_reboot_reasons' => []],
            'disks' => [['drive' => 'C:', 'total_bytes' => 100 * 1073741824, 'free_bytes' => 40 * 1073741824]],
            'services' => [['name' => 'Spooler', 'display_name' => 'Print Spooler', 'status' => 'running', 'start_type' => 'automatic']],
            'network' => ['server_host' => 'dms.example.org', 'dns_ok' => true, 'dns_ms' => 3, 'tcp_ok' => true, 'tcp_ms' => 5],
            'events' => [], 'agent_log' => [], 'protection' => null, 'printing' => null, 'errors' => [],
        ], $over);
    }

    private function postResult(JobRun $run, string $status, array $result)
    {
        return $this->postJson('/api/v1/device/job-result', [
            'job_run_id' => $run->id, 'device_id' => $run->device_id, 'status' => $status, 'exit_code' => $status === 'success' ? 0 : 1,
            'result_payload' => $result, 'idempotency_key' => $run->id.':1700000001:'.$status.':0',
        ]);
    }

    private function request(?Device $device = null): array
    {
        $device ??= $this->makeDevice(['agent_version' => '1.14.0']);
        $diagnosis = app(DiagnosticsJobs::class)->request($device, null);
        $job = DmsJob::query()->find($diagnosis->job_id);
        $run = JobRun::query()->where('job_id', $job?->id)->first();

        return [$device, $diagnosis, $job, $run];
    }

    public function test_the_job_type_is_allowed_by_the_agent_feature_level(): void
    {
        $this->assertTrue(version_compare(DiagnosticsJobs::MIN_AGENT_VERSION, \App\Services\Agent\AgentVersionGuard::SOURCE_FEATURE_LEVEL, '<='));
    }

    public function test_a_request_queues_a_read_only_job_and_waits(): void
    {
        [$device, $diagnosis, $job, $run] = $this->request();

        $this->assertSame('requested', $diagnosis->status);
        $this->assertSame('collect_diagnostics', $job->job_type);
        $this->assertSame((string) $device->id, (string) $job->target_id);
        $this->assertContains('events', $job->payload['sections']);
        $this->assertSame(24, $job->payload['event_hours']);
        $this->assertSame('pending', $run->status);
        $this->assertNotEmpty($diagnosis->findings, 'the server-side findings exist from the start');
    }

    public function test_an_old_agent_gets_a_server_only_diagnosis_at_once_and_no_job(): void
    {
        $device = $this->makeDevice(['agent_version' => '1.13.2']);

        $diagnosis = app(DiagnosticsJobs::class)->request($device, null);

        $this->assertSame('received', $diagnosis->status);
        $this->assertNull($diagnosis->job_id);
        $this->assertNull($diagnosis->report);
        $this->assertSame(DiagnosticsJobs::NOTE_OLD_AGENT, $diagnosis->note);
        $this->assertContains('pc_part_missing', array_column($diagnosis->findings, 'code'));
        $this->assertSame(0, DmsJob::query()->where('job_type', 'collect_diagnostics')->count());
    }

    public function test_an_offline_pc_gets_a_server_only_diagnosis_with_an_offline_finding(): void
    {
        $device = $this->makeDevice(['agent_version' => '1.14.0', 'last_seen_at' => now()->subHours(3)]);

        $diagnosis = app(DiagnosticsJobs::class)->request($device, null);

        $this->assertSame('received', $diagnosis->status);
        $this->assertSame(DiagnosticsJobs::NOTE_OFFLINE, $diagnosis->note);
        $this->assertContains('offline', array_column($diagnosis->findings, 'code'));
        $this->assertSame('warning', $diagnosis->worst);
        $this->assertSame(0, DmsJob::query()->where('job_type', 'collect_diagnostics')->count());
    }

    public function test_a_result_from_the_check_in_is_stored_cleaned_with_findings(): void
    {
        [$device, $diagnosis, , $run] = $this->request();
        $run->update(['status' => 'acked']);

        $this->postResult($run, 'success', $this->validReport([
            'agent' => ['version' => '1.14.0', 'outbox_pending' => 7, 'signature_bypass' => true],
            'secret_extra' => 'drop me',
            'events' => [['log' => 'Application', 'source' => 'SideBySide', 'event_id' => 33, 'level' => 'error', 'count' => 4, 'last_at' => now()->toIso8601String(), 'message' => 'Activation context generation failed for "C:\\x\\stats.exe" Microsoft.VC90.CRT password=Sup3rS3cret']],
        ]))->assertOk();

        $diagnosis->refresh();
        $this->assertSame('received', $diagnosis->status);
        $this->assertNotNull($diagnosis->received_at);
        $this->assertArrayNotHasKey('secret_extra', $diagnosis->report);
        $this->assertStringNotContainsString('Sup3rS3cret', json_encode($diagnosis->report));
        $codes = array_column($diagnosis->findings, 'code');
        $this->assertContains('signature_bypass', $codes);
        $this->assertContains('event_sidebyside', $codes);
        $this->assertSame('critical', $diagnosis->worst);
    }

    public function test_the_protection_copy_in_a_diagnosis_never_updates_the_protection_state(): void
    {
        // The diagnosis carries a shortened, redacted copy of the protection report: feeding it to the protection ingest would
        // overwrite the real state with altered data (independent review, 2026-12-15).
        [, $diagnosis, , $run] = $this->request();
        $run->update(['status' => 'acked']);
        $lifecycle = \Mockery::mock(\App\Services\Protection\ProtectionJobLifecycle::class)->makePartial();
        $lifecycle->shouldNotReceive('ingestResultReport');
        $this->app->instance(\App\Services\Protection\ProtectionJobLifecycle::class, $lifecycle);

        $this->postResult($run, 'success', $this->validReport([
            'protection' => ['schema' => 'dms.protection.v1', 'mode' => 'frozen', 'engine' => ['installed' => true, 'version' => '0.7.2']],
        ]))->assertOk();

        $this->assertSame('received', $diagnosis->refresh()->status);
        $this->assertSame('frozen', $diagnosis->report['protection']['mode'] ?? null, 'the copy is still shown in the diagnosis');
    }

    public function test_a_failed_run_marks_the_diagnosis_failed_and_is_not_retried(): void
    {
        [, $diagnosis, , $run] = $this->request();
        $run->update(['status' => 'acked']);

        $this->postResult($run, 'failed', ['error' => 'could not read the event log'])->assertOk()->assertJson(['retry_scheduled' => false]);

        $diagnosis->refresh();
        $this->assertSame('failed', $diagnosis->status);
        $this->assertStringContainsString('could not read the event log', (string) $diagnosis->note);
        $this->assertNotEmpty($diagnosis->findings);
    }

    public function test_garbage_and_wrong_schema_payloads_fail_the_diagnosis_without_an_error(): void
    {
        foreach ([['schema' => 'something.else', 'agent' => ['version' => '9']], ['hello' => 'world'], ['schema' => ['array']]] as $garbage) {
            [, $diagnosis, , $run] = $this->request();
            $run->update(['status' => 'acked']);

            $this->postResult($run, 'success', $garbage)->assertOk();

            $diagnosis->refresh();
            $this->assertSame('failed', $diagnosis->status);
            $this->assertSame(DiagnosticsJobs::NOTE_BAD_REPORT, $diagnosis->note);
            $this->assertNull($diagnosis->report);
        }
    }

    public function test_an_oversize_report_is_clamped(): void
    {
        $long = str_repeat('x ', 5000);
        $report = $this->validReport([
            'agent' => ['version' => $long, 'outbox_pending' => 99999999999999, 'signature_bypass' => 'yes'],
            'disks' => array_fill(0, 500, ['drive' => 'C:', 'total_bytes' => -5, 'free_bytes' => 'lots']),
            'services' => array_fill(0, 500, ['name' => $long, 'display_name' => 'x', 'status' => 'exploding', 'start_type' => 'whenever']),
            'events' => array_fill(0, 500, ['log' => 'System', 'source' => $long, 'event_id' => 99999999999, 'level' => 'error', 'count' => 3, 'message' => $long]),
            'agent_log' => array_fill(0, 500, ['at' => 'not a date', 'level' => 'error', 'message' => $long]),
            'errors' => array_fill(0, 500, ['section' => 'events', 'message' => $long]),
            'os' => ['caption' => $long, 'pending_reboot' => 'maybe', 'pending_reboot_reasons' => array_fill(0, 500, 'windows_update'), 'uptime_hours' => -3],
            'protection' => array_fill_keys(array_map(fn ($i) => 'k'.$i, range(1, 200)), 'v') + ['nested' => ['a' => 1]],
        ]);

        $clean = DiagnosticsReportCleaner::clean($report);

        $this->assertNotNull($clean);
        $this->assertCount(DiagnosticsReportCleaner::MAX_DISKS, $clean['disks']);
        $this->assertCount(DiagnosticsReportCleaner::MAX_SERVICES, $clean['services']);
        $this->assertCount(DiagnosticsReportCleaner::MAX_EVENTS, $clean['events']);
        $this->assertCount(DiagnosticsReportCleaner::MAX_LOG, $clean['agent_log']);
        $this->assertCount(DiagnosticsReportCleaner::MAX_ERRORS, $clean['errors']);
        $this->assertCount(DiagnosticsReportCleaner::MAX_REASONS, $clean['os']['pending_reboot_reasons']);
        $this->assertLessThanOrEqual(DiagnosticsReportCleaner::MESSAGE_MAX, mb_strlen($clean['events'][0]['message']));
        $this->assertLessThanOrEqual(40, mb_strlen((string) $clean['agent']['version']));
        $this->assertNull($clean['agent']['signature_bypass'], 'a non-boolean is not "true"');
        $this->assertNull($clean['os']['pending_reboot']);
        $this->assertSame(0, $clean['disks'][0]['total_bytes']);
        $this->assertNull($clean['disks'][0]['free_bytes']);
        $this->assertNull($clean['services'][0]['status']);
        $this->assertNull($clean['agent_log'][0]['at']);
        $this->assertSame(0.0, $clean['os']['uptime_hours']);
        $this->assertArrayNotHasKey('nested', (array) $clean['protection']);
        $this->assertLessThanOrEqual(DiagnosticsReportCleaner::MAX_SUMMARY_KEYS, count((array) $clean['protection']));
        $this->assertLessThan(60000, strlen(json_encode($clean)), 'the stored report stays small');
    }

    public function test_control_characters_and_invalid_utf8_are_removed(): void
    {
        $clean = DiagnosticsReportCleaner::clean($this->validReport(['agent_log' => [['at' => now()->toIso8601String(), 'level' => 'error', 'message' => "bad\x00\x07line\r\nnext \xC3\x28 end"]]]));

        $this->assertNotNull($clean);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F]/', $clean['agent_log'][0]['message']);
        $this->assertNotFalse(json_encode($clean), 'always valid JSON');
    }

    public function test_a_result_for_another_pc_or_a_finished_diagnosis_is_ignored(): void
    {
        [$device, $diagnosis, $job] = $this->request();
        $other = $this->makeDevice(['agent_version' => '1.14.0']);

        app(DiagnosticsJobs::class)->ingestJobResult($other, $job, $this->validReport(), 'success');
        $this->assertSame('requested', $diagnosis->refresh()->status, 'another PC cannot answer');

        app(DiagnosticsJobs::class)->ingestJobResult($device, $job, $this->validReport(), 'success');
        $this->assertSame('received', $diagnosis->refresh()->status);
        $first = $diagnosis->report;

        app(DiagnosticsJobs::class)->ingestJobResult($device, $job, $this->validReport(['agent' => ['version' => '9.9.9']]), 'success');
        $this->assertSame($first, $diagnosis->refresh()->report, 'a second answer does not overwrite the first');
    }

    public function test_a_diagnosis_nobody_answers_times_out_keeps_server_findings_and_a_late_answer_still_completes_it(): void
    {
        [$device, $diagnosis, $job] = $this->request();
        $this->assertSame(0, app(DiagnosticsJobs::class)->expireStale());

        $diagnosis->forceFill(['requested_at' => now()->subSeconds(DiagnosticsJobs::MANUAL_TIMEOUT_SECONDS + 5)])->save();
        $this->assertSame(1, app(DiagnosticsJobs::class)->expireStale());
        $diagnosis->refresh();
        $this->assertSame('timed_out', $diagnosis->status);
        $this->assertSame(DiagnosticsJobs::NOTE_TIMEOUT, $diagnosis->note);
        $this->assertContains('pc_part_missing', array_column($diagnosis->findings, 'code'));

        app(DiagnosticsJobs::class)->ingestJobResult($device, $job, $this->validReport(), 'success');
        $this->assertSame('received', $diagnosis->refresh()->status);
        $this->assertNull($diagnosis->note);
    }

    public function test_only_the_last_ten_diagnoses_of_a_pc_are_kept(): void
    {
        $device = $this->makeDevice(['agent_version' => '1.13.0']);
        foreach (range(1, 13) as $i) {
            $d = app(DiagnosticsJobs::class)->request($device, null);
            $d->forceFill(['requested_at' => now()->subMinutes(100 - $i)])->save();
        }

        $this->assertSame(10, DeviceDiagnosis::query()->where('device_id', $device->id)->count());
    }

    public function test_server_rules_use_the_real_data_of_the_pc(): void
    {
        AgentRelease::query()->create(['id' => (string) Str::uuid(), 'version' => '1.15.0', 'file_name' => 'a.zip', 'storage_path' => 'a.zip', 'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'is_active' => true]);
        $device = $this->makeDevice(['agent_version' => '1.14.0', 'tags' => ['inventory' => ['disks' => [['name' => 'C:', 'total_bytes' => 100 * 1073741824, 'free_bytes' => 2 * 1073741824]]]]]);
        AppControlReport::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'mode' => 'enforce', 'dms_blocked' => 3, 'report' => [], 'reboot_required' => true]);
        $run = JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => (string) Str::uuid(), 'device_id' => $device->id, 'status' => 'failed']);
        $run->forceFill(['last_error' => 'E_TIMEOUT waiting for the installer'])->save();

        $diagnosis = app(DiagnosticsJobs::class)->request($device, null);

        $codes = array_column($diagnosis->findings, 'code');
        foreach (['agent_old', 'low_disk', 'app_control_blocks_dms', 'pending_reboot', 'failed_jobs'] as $code) {
            $this->assertContains($code, $codes);
        }
        $failed = collect($diagnosis->findings)->firstWhere('code', 'failed_jobs');
        $this->assertStringContainsString('E_TIMEOUT', json_encode($failed['facts']));
    }
}
