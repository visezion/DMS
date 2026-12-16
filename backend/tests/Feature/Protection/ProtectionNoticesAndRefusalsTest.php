<?php

namespace Tests\Feature\Protection;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEvent;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionCommandService;
use App\Services\Protection\ProtectionPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Contract section 4, "Changes on a protected device": the `protection_notice` on software / run_command / update_agent
 * results, the `state_conflict` refusals of uninstall_agent and protection_engine_install, and the report-only,
 * critical `state_not_durable` error (contract sections 2 and 6).
 */
class ProtectionNoticesAndRefusalsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function notice(array $overrides = []): array
    {
        return array_merge([
            'code' => 'changes_discarded_on_restart',
            'effective_state' => 'protected',
            'message' => 'This device is protected: changes made by this job are discarded at the next restart.',
        ], $overrides);
    }

    private function runFor(Device $device, string $jobType, array $payload = ['x' => 1]): JobRun
    {
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(), 'job_type' => $jobType, 'status' => 'queued', 'priority' => 100,
            'payload' => $payload, 'target_type' => 'device', 'target_id' => $device->id,
        ]);

        return JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);
    }

    private function postResult(JobRun $run, string $status, array $result, ?int $exitCode = null): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/device/job-result', [
            'job_run_id' => $run->id,
            'device_id' => $run->device_id,
            'status' => $status,
            'exit_code' => $exitCode ?? ($status === 'success' ? 0 : 1),
            'result_payload' => $result,
        ]);
    }

    /**
     * @return list<ProtectionEvent>
     */
    private function events(string $deviceId, string $type): array
    {
        return ProtectionEvent::query()->where('device_id', $deviceId)->where('type', $type)->get()->all();
    }

    // ------------------------------------------------------------------------------------------------
    // protection_notice
    // ------------------------------------------------------------------------------------------------

    /**
     * @return array<string,array{0:string}>
     */
    public static function noticeJobTypes(): array
    {
        return [
            'install_msi' => ['install_msi'],
            'install_exe' => ['install_exe'],
            'install_package' => ['install_package'],
            'install_archive' => ['install_archive'],
            'uninstall_package' => ['uninstall_package'],
            'run_command' => ['run_command'],
            'update_agent' => ['update_agent'],
        ];
    }

    #[DataProvider('noticeJobTypes')]
    public function test_a_protection_notice_on_a_result_is_kept_and_recorded_once_per_job_run(string $jobType): void
    {
        $device = $this->makeDevice();
        $run = $this->runFor($device, $jobType);

        $this->postResult($run, 'success', ['installed' => true, 'protection_notice' => $this->notice()])->assertOk();
        $this->postResult($run, 'success', ['installed' => true, 'protection_notice' => $this->notice()])->assertOk(); // the agent re-posts

        // The raw result - notice included - stays where every job result is stored.
        $stored = $run->fresh()->result_payload;
        $this->assertSame('changes_discarded_on_restart', $stored['protection_notice']['code']);
        $this->assertSame('protected', $stored['protection_notice']['effective_state']);
        $this->assertSame(['code' => 'changes_discarded_on_restart', 'effective_state' => 'protected', 'message' => $this->notice()['message']], ProtectionPresenter::resultNotice($stored));

        // And one event makes it visible next to the other protection events of the device.
        $events = $this->events($device->id, 'protection_notice');
        $this->assertCount(1, $events, 'a re-posted result does not repeat the event');
        $this->assertSame('warning', $events[0]->severity);
        $this->assertSame('server', $events[0]->source);
        $this->assertSame($this->notice()['message'], $events[0]->message);
        $this->assertSame(
            ['code' => 'changes_discarded_on_restart', 'effective_state' => 'protected', 'job_type' => $jobType, 'job_id' => $run->job_id, 'job_run_id' => $run->id, 'job_status' => 'success'],
            $events[0]->details
        );
    }

    public function test_notices_show_up_in_the_event_feed_and_the_device_detail(): void
    {
        $device = $this->makeDevice();
        $run = $this->runFor($device, 'install_msi');
        $this->postResult($run, 'success', ['protection_notice' => $this->notice()])->assertOk();
        $headers = $this->bearer($this->makeUser(['protection.view']));

        $feed = $this->getJson('/api/v1/protection/events?type=protection_notice', $headers)->assertOk();
        $this->assertSame(1, $feed->json('meta.total'));
        $this->assertSame($device->hostname, $feed->json('data.0.hostname'));
        $this->assertSame($run->id, $feed->json('data.0.details.job_run_id'));
        $this->assertContains('protection_notice', $this->getJson('/api/v1/protection/events/types', $headers)->json('types'));

        $detail = $this->getJson('/api/v1/protection/devices/'.$device->id, $headers)->assertOk();
        $this->assertContains('protection_notice', array_column($detail->json('events'), 'type'));
    }

    public function test_a_notice_works_on_a_failed_result_but_not_while_a_retry_is_pending(): void
    {
        $device = $this->makeDevice();
        $failed = $this->runFor($device, 'install_msi');

        // First failure is retried by the existing retry loop: nothing is recorded yet.
        $first = $this->postResult($failed, 'failed', ['error' => 'msiexec failed', 'protection_notice' => $this->notice()]);
        $first->assertOk()->assertJsonPath('retry_scheduled', true);
        $this->assertCount(0, $this->events($device->id, 'protection_notice'));

        // The result that finally sticks records it.
        JobRun::query()->whereKey($failed->id)->update(['attempt_count' => 3]);
        $last = $this->postResult($failed, 'failed', ['error' => 'msiexec failed', 'protection_notice' => $this->notice()]);
        $last->assertOk()->assertJsonPath('retry_scheduled', false);
        $this->assertCount(1, $this->events($device->id, 'protection_notice'));
    }

    /**
     * @return array<string,array{0:mixed}>
     */
    public static function malformedNotices(): array
    {
        return [
            'a string' => ['changes will be discarded'],
            'a list' => [['changes_discarded_on_restart']],
            'empty object' => [[]],
            'no code' => [['message' => 'hello']],
            'numeric code' => [['code' => 5]],
            'code with spaces and symbols' => [['code' => 'drop table; --']],
            'too long code' => [['code' => str_repeat('a', 65)]],
            'null' => [null],
        ];
    }

    #[DataProvider('malformedNotices')]
    public function test_a_malformed_notice_is_ignored_without_failing_the_result(mixed $notice): void
    {
        $device = $this->makeDevice();
        $run = $this->runFor($device, 'run_command');

        $this->postResult($run, 'success', ['output' => 'ok', 'protection_notice' => $notice])->assertOk()->assertJsonPath('ok', true);

        $this->assertNull(ProtectionPresenter::resultNotice($run->fresh()->result_payload));
        $this->assertCount(0, $this->events($device->id, 'protection_notice'));
        $this->assertSame('success', $run->fresh()->status);
    }

    public function test_notice_fields_are_bounded_and_normalised(): void
    {
        $notice = ProtectionPresenter::resultNotice(['protection_notice' => [
            'code' => '  Changes_Discarded_On_Restart ', 'effective_state' => str_repeat('p', 80), 'message' => str_repeat('m', 900), 'extra' => 'dropped',
        ]]);

        $this->assertSame('changes_discarded_on_restart', $notice['code']);
        $this->assertSame(32, strlen($notice['effective_state']));
        $this->assertSame(500, strlen($notice['message']));
        $this->assertSame(['code', 'effective_state', 'message'], array_keys($notice));
        $this->assertNull(ProtectionPresenter::resultNotice(null));
        $this->assertNull(ProtectionPresenter::resultNotice(['other' => 1]));
        $this->assertSame(['code' => 'x_y', 'effective_state' => null, 'message' => null], ProtectionPresenter::resultNotice(['protection_notice' => ['code' => 'x_y', 'effective_state' => '', 'message' => '  ']]));
    }

    // ------------------------------------------------------------------------------------------------
    // state_conflict refusals
    // ------------------------------------------------------------------------------------------------

    public function test_uninstall_agent_refused_on_a_protected_device_fails_once_with_a_visible_reason(): void
    {
        $device = $this->makeDevice();
        $run = $this->runFor($device, 'uninstall_agent', ['admin_confirmed' => true]);
        $jobsBefore = DmsJob::query()->count();

        $response = $this->postResult($run, 'failed', ['error_code' => 'state_conflict', 'message' => 'A volume is protected in the current session.']);

        $response->assertOk();
        $response->assertJsonPath('retry_scheduled', false);
        $response->assertJsonPath('next_retry_at', null);
        $response->assertJsonPath('fallback_job_id', null);
        $response->assertJsonPath('device_deleted', false);
        $run->refresh();
        $this->assertSame('failed', $run->status, 'no pointless automatic retries of a refusal');
        $this->assertSame('state_conflict', $run->last_error, 'the Jobs pages show why it failed');
        $this->assertNull($run->next_retry_at);
        $this->assertSame($jobsBefore, DmsJob::query()->count(), 'no fallback uninstall job (a script would bypass the refusal)');
        $this->assertNotNull(Device::query()->find($device->id));

        // The same result posted again changes nothing and records nothing more.
        $this->postResult($run, 'failed', ['error_code' => 'state_conflict'])->assertOk();
        $events = $this->events($device->id, 'job_state_conflict');
        $this->assertCount(1, $events);
        $this->assertSame('warning', $events[0]->severity);
        $this->assertSame(['error_code' => 'state_conflict', 'job_type' => 'uninstall_agent', 'job_id' => $run->job_id, 'job_run_id' => $run->id], $events[0]->details);
        $this->assertStringContainsString('uninstall_agent', (string) $events[0]->message);
    }

    public function test_the_code_is_also_recognised_when_the_agent_sends_it_as_the_legacy_error_field(): void
    {
        $device = $this->makeDevice();
        $run = $this->runFor($device, 'uninstall_agent', ['admin_confirmed' => true]);

        $this->postResult($run, 'failed', ['error' => 'state_conflict'])->assertOk()->assertJsonPath('retry_scheduled', false);

        $this->assertSame('failed', $run->fresh()->status);
        $this->assertSame('state_conflict', $run->fresh()->last_error);
        $this->assertCount(1, $this->events($device->id, 'job_state_conflict'));
    }

    public function test_ordinary_failures_of_the_same_job_are_still_retried_as_before(): void
    {
        $device = $this->makeDevice();
        $run = $this->runFor($device, 'uninstall_agent', ['admin_confirmed' => true]);

        $response = $this->postResult($run, 'failed', ['error' => 'service stop timed out']);

        $response->assertOk()->assertJsonPath('retry_scheduled', true);
        $this->assertSame('pending', $run->fresh()->status);
        $this->assertSame('service stop timed out', $run->fresh()->last_error);
        $this->assertCount(0, $this->events($device->id, 'job_state_conflict'));
    }

    public function test_the_unsupported_agent_uninstall_fallback_is_untouched(): void
    {
        $device = $this->makeDevice();
        $run = $this->runFor($device, 'uninstall_agent', ['admin_confirmed' => true]);

        $response = $this->postResult($run, 'failed', ['error' => 'E_UNSUPPORTED']);

        $response->assertOk()->assertJsonPath('retry_scheduled', false);
        $this->assertNotNull($response->json('fallback_job_id'), 'the existing legacy fallback still applies to genuinely unsupported agents');
    }

    public function test_a_state_conflict_on_any_other_job_type_is_not_retried_either(): void
    {
        $device = $this->makeDevice();
        $run = $this->runFor($device, 'install_msi');

        $response = $this->postResult($run, 'failed', ['error_code' => 'state_conflict']);

        $response->assertOk()->assertJsonPath('retry_scheduled', false);
        $this->assertSame('state_conflict', $run->fresh()->last_error);
        $this->assertCount(1, $this->events($device->id, 'job_state_conflict'));
    }

    public function test_a_refused_engine_install_ends_failed_with_the_engine_error_code(): void
    {
        $device = $this->makeDevice();
        DeviceProtectionState::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $device->id, 'engine_installed' => true, 'engine_version' => '0.1.0',
            'effective_state' => 'protected', 'display_status' => 'protected', 'reported_at' => now(),
        ]);
        $release = \App\Models\ProtectionEngineRelease::query()->create([
            'id' => (string) Str::orderedUuid(), 'version' => '0.2.0', 'channel' => 'stable', 'platform' => 'windows-x64',
            'file_name' => 'engine.msi', 'artifact_path' => 'protection-engine-releases/engine.msi', 'size_bytes' => 10,
            'sha256' => str_repeat('a', 64), 'status' => 'active',
        ]);
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::disk('local')->put('protection-engine-releases/engine.msi', 'binary-bytes');
        $result = app(ProtectionCommandService::class)->submit(new CommandSubmission(
            action: 'engine_install',
            params: ['release_id' => $release->id],
            deviceIds: [$device->id],
            publicBaseUrl: 'https://dms.school.example',
        ));
        $command = $result->commands[0];
        $this->assertSame('queued', $command->status);
        $run = JobRun::query()->findOrFail($command->job_run_id);

        $response = $this->postResult($run, 'failed', [
            'error_code' => 'state_conflict',
            'message' => 'The current session is protected; install the engine inside a maintenance window.',
            'protection' => $this->protectionReport(),
        ]);

        $response->assertOk()->assertJsonPath('retry_scheduled', false);
        $command->refresh();
        $this->assertSame(ProtectionCommand::STATUS_FAILED, $command->status);
        $this->assertSame('state_conflict', $command->error_code);
        $this->assertStringContainsString('protected', (string) ($command->result_summary['message'] ?? ''));

        // Posting the same result again neither duplicates the finished event nor changes the outcome.
        $this->postResult($run, 'failed', ['error_code' => 'state_conflict'])->assertOk();
        $this->assertSame(1, ProtectionEvent::query()->where('device_id', $device->id)->where('type', 'command_finished')->count());
        $this->assertSame(0, ProtectionEvent::query()->where('device_id', $device->id)->where('type', 'job_state_conflict')->count(), 'protection commands report refusals through command_finished');
    }

    // ------------------------------------------------------------------------------------------------
    // state_not_durable
    // ------------------------------------------------------------------------------------------------

    public function test_the_report_only_state_not_durable_error_is_critical_and_makes_the_device_show_as_error(): void
    {
        $device = $this->makeDevice();
        $this->postCheckin($device, $this->protectionReport())->assertOk();
        $this->assertSame('protected', DeviceProtectionState::query()->where('device_id', $device->id)->value('display_status'));

        $this->postCheckin($device, $this->protectionReport([
            'effective_state' => 'protected',
            'state_revision' => 43,
            'errors' => [[
                'code' => 'state_not_durable', 'severity' => 'critical',
                'message' => 'The engine state directory is not excluded in the current session.',
            ]],
        ]))->assertOk();

        $state = DeviceProtectionState::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertSame('error', $state->display_status, 'a critical report error wins over effective_state protected (contract 1.5 rule 4)');
        $this->assertSame('protected', $state->effective_state, 'the reported state itself is kept as reported');
        $this->assertTrue((bool) $state->has_critical_error);
        $this->assertSame('state_not_durable', $state->errors[0]['code']);
        $this->assertSame('critical', $state->errors[0]['severity']);

        $headers = $this->bearer($this->makeUser(['protection.view']));
        $detail = $this->getJson('/api/v1/protection/devices/'.$device->id, $headers)->assertOk();
        $detail->assertJsonPath('protection.display_status', 'error');
        $detail->assertJsonPath('protection.errors.0.code', 'state_not_durable');
        $change = ProtectionEvent::query()->where('device_id', $device->id)->where('type', 'display_status_changed')->latest('created_at')->firstOrFail();
        $this->assertSame('critical', $change->severity);
        $this->assertSame(['from' => 'protected', 'to' => 'error'], $change->details);

        $list = $this->getJson('/api/v1/protection/devices?status=error', $headers)->assertOk();
        $this->assertSame([$device->id], array_column($list->json('data'), 'device_id'));

        // Once the engine stops reporting it, the device is protected again.
        $this->postCheckin($device, $this->protectionReport(['state_revision' => 44, 'errors' => []]))->assertOk();
        $this->assertSame('protected', DeviceProtectionState::query()->where('device_id', $device->id)->value('display_status'));
        $this->assertSame(['restart_pending', 'recovery_key_withheld', 'state_not_durable', 'driver_filter_without_driver', 'layout_moved', 'state_space_unavailable', 'host_volume_low_space', 'boot_configuration_tampered', 'baseline_integrity_failed', 'child_rotation_failed', 'native_boot_not_active'], \App\Services\Protection\ProtectionStatus::REPORT_ONLY_ERROR_CODES);
    }

    public function test_state_not_durable_is_not_a_code_an_operation_may_return(): void
    {
        $this->assertNotContains('state_not_durable', \App\Services\Protection\ProtectionStatus::ERROR_CODES, 'it is report-only (contract section 6)');
    }
}
