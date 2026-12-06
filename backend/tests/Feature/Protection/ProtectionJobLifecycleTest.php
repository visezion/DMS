<?php

namespace Tests\Feature\Protection;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\MaintenanceExecution;
use App\Models\MaintenanceSchedule;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEvent;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionCommandService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Protection commands through the real device endpoints: check-in dispatch, job-ack and job-result.
 */
class ProtectionJobLifecycleTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function submit(string $action, array $params, Device $device, array $extra = []): ProtectionCommand
    {
        $result = app(ProtectionCommandService::class)->submit(new CommandSubmission(
            action: $action,
            params: $params,
            deviceIds: [$device->id],
            reason: $extra['reason'] ?? null,
            expiresInMinutes: $extra['expiresInMinutes'] ?? null,
        ));

        return $result->commands[0];
    }

    private function postResult(ProtectionCommand $command, string $status, array $result, ?int $exitCode = null): \Illuminate\Testing\TestResponse
    {
        $run = JobRun::query()->findOrFail($command->job_run_id);

        return $this->postJson('/api/v1/device/job-result', [
            'job_run_id' => $run->id,
            'device_id' => $run->device_id,
            'status' => $status,
            'exit_code' => $exitCode ?? ($status === 'success' ? 0 : 1),
            'result_payload' => $result,
        ]);
    }

    public function test_checkin_delivers_the_signed_command_and_marks_it_sent(): void
    {
        $device = $this->makeDevice();
        $command = $this->submit('set_mode', ['mode' => 'frozen', 'restart' => ['when' => 'now']], $device);
        $this->assertSame('queued', $command->status);

        $response = $this->postCheckin($device);

        $response->assertOk();
        $envelope = $response->json('commands.0.envelope');
        $this->assertSame('protection_set_mode', $envelope['type']);
        $this->assertSame($command->job_run_id, $envelope['command_id'], 'envelope command id is the job run id (existing behaviour)');
        $this->assertSame($command->id, $envelope['payload']['command_id'], 'payload carries the protection command id');
        $this->assertSame('frozen', $envelope['payload']['mode']);
        $this->assertNotEmpty($response->json('commands.0.signature.sig'));
        $this->assertSame('sent', $command->fresh()->status);
        $this->assertNotNull($command->fresh()->dispatched_at);
    }

    public function test_a_command_the_device_never_acks_stops_being_redelivered_and_fails_visibly(): void
    {
        $device = $this->makeDevice();
        $command = $this->submit('set_mode', ['mode' => 'frozen'], $device);

        for ($i = 0; $i < 20; $i++) {
            $this->assertCount(1, $this->postCheckin($device)->json('commands'), "delivery {$i}");
        }
        $this->assertCount(1, $this->postCheckin($device)->json('commands'), 'the cap alone never fails a command still inside its TTL');
        $this->travel(16)->minutes();
        $response = $this->postCheckin($device);

        $response->assertOk();
        $this->assertSame([], $response->json('commands'));
        $run = JobRun::query()->findOrFail($command->job_run_id);
        $this->assertSame('failed', $run->status);
        $this->assertSame('failed', DmsJob::query()->find($run->job_id)->status);
        $this->assertSame('failed', $command->fresh()->status);
        $this->assertSame('delivery_unacked', $command->fresh()->error_code);
        $this->assertSame(1, \App\Models\JobEvent::query()->where('job_run_id', $run->id)->where('event_type', 'dispatch_exhausted')->count());
        $this->assertSame([], $this->postCheckin($device)->json('commands'));
    }

    public function test_a_real_result_overrides_a_delivery_unacked_failure_and_late_progress_does_not_reopen_a_run(): void
    {
        $device = $this->makeDevice();
        $command = $this->submit('set_mode', ['mode' => 'frozen'], $device);
        for ($i = 0; $i < 20; $i++) {
            $this->postCheckin($device);
        }
        $this->travel(16)->minutes();
        $this->postCheckin($device);
        $this->assertSame('delivery_unacked', $command->fresh()->error_code);

        $this->postResult($command, 'success', ['ok' => true], 0)->assertOk();
        $this->assertSame('succeeded', $command->fresh()->status);
        $this->assertSame('success', JobRun::query()->find($command->job_run_id)->status);

        $this->postResult($command, 'running', [])->assertOk()->assertJsonPath('ignored', 'late_progress');
        $this->assertSame('success', JobRun::query()->find($command->job_run_id)->status);
    }

    public function test_a_command_waiting_behind_a_long_running_job_is_not_failed_by_the_cap(): void
    {
        $device = $this->makeDevice();
        $command = $this->submit('set_mode', ['mode' => 'frozen'], $device);
        $run = JobRun::query()->findOrFail($command->job_run_id);
        for ($i = 0; $i < 25; $i++) {
            \App\Models\JobEvent::query()->create(['job_run_id' => $run->id, 'event_type' => 'dispatched', 'event_payload' => []]);
        }
        $job2 = DmsJob::query()->findOrFail($run->job_id)->replicate(); $job2->id = (string) Str::uuid(); $job2->save();
        $busy = $run->replicate(); $busy->job_id = $job2->id; $busy->id = (string) Str::uuid(); $busy->status = 'acked'; $busy->acked_at = now(); $busy->save();

        $this->travel(16)->minutes();

        $this->assertCount(1, $this->postCheckin($device)->json('commands'));
        $this->assertSame('pending', $run->fresh()->status);
    }

    public function test_deliveries_before_a_retry_do_not_count_towards_the_unacked_cap(): void
    {
        $device = $this->makeDevice();
        $command = $this->submit('set_mode', ['mode' => 'frozen'], $device);
        $run = JobRun::query()->findOrFail($command->job_run_id);
        for ($i = 0; $i < 25; $i++) {
            \App\Models\JobEvent::query()->create(['job_run_id' => $run->id, 'event_type' => 'dispatched', 'event_payload' => []]);
        }
        $this->travel(1)->minutes();
        $run->forceFill(['finished_at' => now()])->save();
        $this->travel(1)->minutes();

        $this->assertCount(1, $this->postCheckin($device)->json('commands'));
        $this->assertSame('pending', $run->fresh()->status);
    }

    public function test_expired_commands_are_not_delivered(): void
    {
        $device = $this->makeDevice();
        $command = $this->submit('set_mode', ['mode' => 'frozen'], $device, ['expiresInMinutes' => 5]);

        $this->travel(6)->minutes();
        $response = $this->postCheckin($device);

        $response->assertOk();
        $this->assertSame([], $response->json('commands'));
        $this->assertSame('queued', $command->fresh()->status, 'housekeeping, not the check-in, resolves the command');
    }

    public function test_jobs_without_an_expiry_are_still_delivered_unchanged(): void
    {
        $device = $this->makeDevice();
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'reconcile_software_inventory', 'status' => 'queued', 'priority' => 100, 'payload' => [], 'target_type' => 'device', 'target_id' => $device->id]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

        $response = $this->postCheckin($device);

        $this->assertSame('reconcile_software_inventory', $response->json('commands.0.envelope.type'));
    }

    public function test_job_ack_marks_the_command_acked(): void
    {
        $device = $this->makeDevice();
        $command = $this->submit('set_mode', ['mode' => 'frozen'], $device);
        $this->postCheckin($device)->assertOk();

        $this->postJson('/api/v1/device/job-ack', ['job_run_id' => $command->job_run_id, 'device_id' => $device->id])->assertOk();

        $command->refresh();
        $this->assertSame('acked', $command->status);
        $this->assertNotNull($command->acked_at);
    }

    public function test_a_restart_the_engine_did_not_schedule_is_kept_in_the_summary_and_shown_to_the_operator(): void
    {
        $device = $this->makeDevice();
        $command = $this->submit('set_mode', ['mode' => 'thawed', 'restart' => ['when' => 'now']], $device);
        $this->postCheckin($device)->assertOk();
        $this->postJson('/api/v1/device/job-ack', ['job_run_id' => $command->job_run_id, 'device_id' => $device->id])->assertOk();

        $this->postResult($command, 'success', [
            'message' => 'Mode thawed requested and verified for the next session.',
            'restart' => ['requested' => 'now', 'scheduled' => false, 'deferred_reason' => 'restart_loop_guard'],
            'warnings' => ['A restart was requested but not scheduled (restart_loop_guard). The change applies at the next restart.'],
        ])->assertOk();

        $command->refresh();
        $this->assertSame('succeeded', $command->status);
        $this->assertSame(['requested' => 'now', 'scheduled' => false, 'deferred_reason' => 'restart_loop_guard'], $command->result_summary['restart']);
        $this->assertCount(1, $command->result_summary['warnings']);
        $this->assertStringContainsString('Waiting for restart: The PC did not restart because it already restarted several times in the last hour (restart loop guard).', \App\Support\Protection\ProtectionFormat::restartNotice($command->result_summary));
        $this->assertNull(\App\Support\Protection\ProtectionFormat::restartNotice(['restart' => ['requested' => 'now', 'scheduled' => true]]));
    }

    public function test_a_successful_result_with_a_report_finishes_the_command_and_updates_device_state(): void
    {
        $device = $this->makeDevice();
        $command = $this->submit('set_mode', ['mode' => 'frozen', 'restart' => ['when' => 'now']], $device);
        $this->postCheckin($device)->assertOk();
        $this->postJson('/api/v1/device/job-ack', ['job_run_id' => $command->job_run_id, 'device_id' => $device->id])->assertOk();

        $response = $this->postResult($command, 'success', [
            'protection' => $this->protectionReport(['effective_state' => 'unprotected', 'requested_mode' => 'frozen', 'restart_required' => true, 'pending' => ['mode' => 'frozen', 'reason' => 'freeze now']]),
        ]);

        $response->assertOk()->assertJsonPath('ok', true);
        $response->assertJsonPath('protection_ack.event_ids', []);

        $command->refresh();
        $this->assertSame('succeeded', $command->status);
        $this->assertSame('success', $command->result_status);
        $this->assertNull($command->error_code);
        $this->assertNotNull($command->finished_at);
        $this->assertSame('success', $command->result_summary['status']);

        $state = DeviceProtectionState::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertSame('pending_restart', $state->display_status, 'a result report updates device state like a check-in report');
        $this->assertSame('job_result', $state->last_report_channel);
        $this->assertTrue($state->restart_required);

        $this->assertSame('success', JobRun::query()->find($command->job_run_id)->status);
        $this->assertSame('success', DmsJob::query()->find($command->job_id)->status);
        $this->assertTrue(ProtectionEvent::query()->where('device_id', $device->id)->where('type', 'command_finished')->exists());
    }

    public function test_a_failed_result_records_the_contract_error_code_and_is_not_retried_automatically(): void
    {
        $device = $this->makeDevice();
        $command = $this->submit('set_mode', ['mode' => 'frozen'], $device);
        $this->postCheckin($device)->assertOk();

        $response = $this->postResult($command, 'failed', ['error_code' => 'state_conflict', 'message' => 'Maintenance is active.']);

        $response->assertOk()->assertJsonPath('retry_scheduled', false);
        $command->refresh();
        $this->assertSame('failed', $command->status);
        $this->assertSame('state_conflict', $command->error_code);
        $this->assertSame('Maintenance is active.', $command->result_summary['message']);
        $run = JobRun::query()->find($command->job_run_id);
        $this->assertSame('failed', $run->status);
        $this->assertNull($run->next_retry_at);
        $this->assertSame('state_conflict', $run->last_error, 'last_error falls back to the contract error code');
    }

    public function test_other_job_types_keep_their_existing_retry_behaviour(): void
    {
        $device = $this->makeDevice();
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'run_command', 'status' => 'queued', 'priority' => 100, 'payload' => ['script' => 'x'], 'target_type' => 'device', 'target_id' => $device->id]);
        $run = JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

        $response = $this->postJson('/api/v1/device/job-result', ['job_run_id' => $run->id, 'device_id' => $device->id, 'status' => 'failed', 'exit_code' => 1, 'result_payload' => ['error' => 'boom']]);

        $response->assertOk()->assertJsonPath('retry_scheduled', true);
        $this->assertSame('pending', $run->fresh()->status);
    }

    public function test_an_agent_requested_transient_retry_is_still_honoured_for_protection_jobs(): void
    {
        $device = $this->makeDevice();
        $command = $this->submit('set_mode', ['mode' => 'frozen'], $device);
        $this->postCheckin($device)->assertOk();

        $response = $this->postResult($command, 'failed', ['error' => 'E_TRANSIENT', 'error_code' => 'engine_unavailable']);

        $response->assertOk()->assertJsonPath('retry_scheduled', true);
        $command->refresh();
        $this->assertSame('queued', $command->status, 'back in the queue, not failed');
        $this->assertTrue($command->result_summary['retry_scheduled']);
        $this->assertSame('pending', JobRun::query()->find($command->job_run_id)->status);
    }

    public function test_the_recovery_secret_in_a_result_is_ingested_but_never_persisted_in_clear_text(): void
    {
        $device = $this->makeDevice();
        $command = $this->submit('status', [], $device);
        $this->postCheckin($device)->assertOk();
        $secret = base64_encode(random_bytes(32));

        $response = $this->postResult($command, 'success', [
            'protection' => $this->protectionReport(['recovery_key' => ['key_id' => 'k-77', 'secret_b64' => $secret]]),
        ]);

        $response->assertOk()->assertJsonPath('protection_ack.recovery_key_id', 'k-77');
        $this->assertStringNotContainsString($secret, $response->getContent());

        $state = DeviceProtectionState::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertSame($secret, Crypt::decryptString($state->recovery_secret_encrypted), 'stored encrypted');

        $run = JobRun::query()->find($command->job_run_id);
        $this->assertStringNotContainsString($secret, json_encode($run->toArray()), 'not in job_runs.result_payload');
        $this->assertSame('[redacted]', $run->result_payload['protection']['recovery_key']['secret_b64']);
        $this->assertStringNotContainsString($secret, json_encode(AuditLog::query()->get()->toArray()), 'not in the audit log');
        $this->assertStringNotContainsString($secret, json_encode(ProtectionCommand::query()->get()->toArray()));
        $this->assertStringNotContainsString($secret, json_encode(ProtectionEvent::query()->get()->toArray()));
    }

    public function test_diagnostics_results_store_events_idempotently_and_a_bounded_summary(): void
    {
        $device = $this->makeDevice();
        $command = $this->submit('diagnostics', ['max_events' => 10], $device);
        $this->postCheckin($device)->assertOk();
        $eventId = (string) Str::uuid();

        $result = [
            'protection' => $this->protectionReport(),
            'preflight' => [['check' => 'engine_reachable', 'status' => 'pass', 'detail' => 'ok'], ['check' => 'disk_space', 'status' => 'warn', 'detail' => '12 GB free']],
            'events' => [['id' => $eventId, 'type' => 'overlay_warning', 'severity' => 'warning', 'occurred_at' => '2026-11-27T09:00:00Z', 'details' => ['used_mb' => 3100]]],
            'engine_log_tail' => array_map(fn ($i) => "line $i", range(1, 500)),
        ];
        $first = $this->postResult($command, 'success', $result);
        $first->assertOk()->assertJsonPath('protection_ack.event_ids', [$eventId]);

        $summary = $command->fresh()->result_summary;
        $this->assertCount(2, $summary['preflight']);
        $this->assertCount(200, $summary['engine_log_tail'], 'the log tail is bounded');
        $this->assertSame('line 500', end($summary['engine_log_tail']));
        $this->assertSame(1, $summary['events_received']);
        $this->assertSame(1, ProtectionEvent::query()->where('engine_event_id', $eventId)->count());

        // The same result again (agent retry) must not duplicate the event.
        $this->postResult($command, 'success', $result)->assertOk();
        $this->assertSame(1, ProtectionEvent::query()->where('engine_event_id', $eventId)->count());
    }

    public function test_notify_result_records_the_session_count_and_failures_keep_the_device_error(): void
    {
        $device = $this->makeDevice();
        $notify = $this->submit('notify', ['title' => 'Hi', 'message' => 'Closing'], $device);
        $this->postCheckin($device)->assertOk();

        $this->postResult($notify, 'success', ['sessions' => 0])->assertOk();

        $notify->refresh();
        $this->assertSame('succeeded', $notify->status);
        $this->assertSame(0, $notify->result_summary['sessions'], 'no session present is a valid success with sessions = 0');

        $power = $this->submit('power', ['action' => 'restart', 'delay_seconds' => 30], $device);
        $this->postCheckin($device)->assertOk();
        $this->postResult($power, 'failed', ['error_code' => 'not_elevated', 'error' => 'access denied'])->assertOk();
        $this->assertSame('failed', $power->fresh()->status);
        $this->assertSame('not_elevated', $power->fresh()->error_code);
    }

    public function test_wake_on_lan_results_are_mapped_per_target(): void
    {
        $tags = fn (string $ip, string $mac) => ['inventory' => ['network' => ['ip_addresses' => [$ip], 'adapters' => [['name' => 'Ethernet', 'description' => 'Realtek', 'status' => 'Up', 'mac' => $mac, 'ips' => [$ip]]]]]];
        $a = $this->makeDevice(['last_seen_at' => now()->subHours(2), 'tags' => $tags('192.168.40.11', '001A2B3C4D01')]);
        $b = $this->makeDevice(['last_seen_at' => now()->subHours(2), 'tags' => $tags('192.168.40.12', '001A2B3C4D02')]);
        $relay = $this->makeDevice(['last_seen_at' => now(), 'tags' => $tags('192.168.40.5', '001A2B3C4DFF')]);

        $batch = app(ProtectionCommandService::class)->submit(new CommandSubmission(action: 'wake_on_lan', deviceIds: [$a->id, $b->id]));
        $byDevice = collect($batch->commands)->keyBy('device_id');
        $this->assertSame($byDevice[$a->id]->job_run_id, $byDevice[$b->id]->job_run_id);

        $this->postCheckin($relay)->assertOk();
        $this->postResult($byDevice[$a->id], 'failed', [
            'targets' => [
                ['device_id' => $a->id, 'status' => 'sent'],
                ['device_id' => $b->id, 'status' => 'failed', 'error_code' => 'internal_error', 'error' => 'socket error'],
            ],
        ])->assertOk();

        $this->assertSame('succeeded', $byDevice[$a->id]->fresh()->status);
        $failed = $byDevice[$b->id]->fresh();
        $this->assertSame('failed', $failed->status);
        $this->assertSame('internal_error', $failed->error_code);
        $this->assertSame('socket error', $failed->result_summary['target']['error']);
    }

    public function test_maintenance_results_finalise_the_execution_and_the_schedule_status(): void
    {
        $device = $this->makeDevice();
        $schedule = MaintenanceSchedule::query()->create([
            'id' => (string) Str::uuid(), 'name' => 'Nightly', 'target_type' => 'device', 'target_id' => $device->id,
            'recurrence_type' => 'daily', 'start_date' => '2026-11-27', 'local_start_time' => '02:00', 'timezone' => 'UTC',
            'duration_minutes' => 120, 'tasks' => [['type' => 'inventory']], 'enabled' => true,
        ]);
        $command = $this->submit('maintenance', ['duration_minutes' => 60, 'tasks' => [['type' => 'inventory']]], $device, ['reason' => 'Patch Tuesday']);
        $execution = MaintenanceExecution::query()->where('protection_command_id', $command->id)->firstOrFail();
        $execution->forceFill(['schedule_id' => $schedule->id])->save();
        $this->assertSame('dispatched', $execution->status);

        $this->postCheckin($device)->assertOk();
        $this->postJson('/api/v1/device/job-ack', ['job_run_id' => $command->job_run_id, 'device_id' => $device->id])->assertOk();
        $this->assertSame('running', $execution->fresh()->status);
        $this->assertNotNull($execution->fresh()->started_at);

        $this->postResult($command, 'success', [
            'phase' => 'completed',
            'phases' => [['phase' => 'preflight', 'status' => 'ok'], ['phase' => 'executing', 'status' => 'ok']],
            'tasks' => [['job_type' => 'reconcile_software_inventory', 'status' => 'success']],
            'protection' => $this->protectionReport(),
        ])->assertOk();

        $execution->refresh();
        $this->assertSame('completed', $execution->status);
        $this->assertSame('completed', $execution->phase);
        $this->assertNotNull($execution->finished_at);
        $this->assertCount(2, $execution->details['phases']);
        $this->assertSame('completed', $schedule->fresh()->last_run_status);
        $this->assertSame('succeeded', $command->fresh()->status);
        $this->assertTrue(ProtectionEvent::query()->where('type', 'maintenance_finished')->where('device_id', $device->id)->exists());
    }

    public function test_a_failed_or_timed_out_maintenance_is_reflected_in_the_execution(): void
    {
        $device = $this->makeDevice();
        $failedCommand = $this->submit('maintenance', ['duration_minutes' => 60, 'tasks' => [['type' => 'inventory']]], $device, ['reason' => 'x test']);
        $this->postCheckin($device)->assertOk();
        $this->postResult($failedCommand, 'failed', ['error_code' => 'verification_failed', 'phase' => 'failed'])->assertOk();

        $execution = MaintenanceExecution::query()->where('protection_command_id', $failedCommand->id)->firstOrFail();
        $this->assertSame('failed', $execution->status);
        $this->assertSame('verification_failed', $execution->outcome);
        $this->assertSame('failed', $failedCommand->fresh()->status);

        $other = $this->makeDevice();
        $timedOut = $this->submit('maintenance', ['duration_minutes' => 60, 'tasks' => [['type' => 'inventory']]], $other, ['reason' => 'y test']);
        $this->postCheckin($other)->assertOk();
        $this->postResult($timedOut, 'failed', ['phase' => 'timed_out', 'error_code' => 'timeout'])->assertOk();
        $this->assertSame('timed_out', MaintenanceExecution::query()->where('protection_command_id', $timedOut->id)->firstOrFail()->status);
    }

    public function test_a_running_maintenance_run_is_never_touched_by_housekeeping(): void
    {
        $device = $this->makeDevice();
        $command = $this->submit('maintenance', ['duration_minutes' => 120, 'tasks' => [['type' => 'inventory']]], $device, ['reason' => 'long window']);
        $this->postCheckin($device)->assertOk();
        $this->postJson('/api/v1/device/job-ack', ['job_run_id' => $command->job_run_id, 'device_id' => $device->id])->assertOk();

        // The device restarts several times; hours pass without a result.
        $this->travel(3)->hours();
        $changed = app(ProtectionCommandService::class)->expireStale();

        $this->assertSame(0, $changed);
        $this->assertSame('acked', $command->fresh()->status);
        $this->assertSame('acked', JobRun::query()->find($command->job_run_id)->status);
    }

    public function test_a_late_result_for_an_expired_command_still_records_what_really_happened(): void
    {
        $device = $this->makeDevice();
        $command = $this->submit('set_mode', ['mode' => 'frozen'], $device, ['expiresInMinutes' => 5]);
        $this->postCheckin($device)->assertOk();
        $this->travel(6)->minutes();
        app(ProtectionCommandService::class)->expireStale();
        $this->assertSame('expired', $command->fresh()->status);

        $this->postResult($command, 'success', ['protection' => $this->protectionReport()])->assertOk();

        $this->assertSame('succeeded', $command->fresh()->status);
    }

    public function test_results_for_jobs_without_a_protection_command_are_unaffected(): void
    {
        $device = $this->makeDevice();
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'run_command', 'status' => 'queued', 'priority' => 100, 'payload' => ['script' => 'x'], 'target_type' => 'device', 'target_id' => $device->id]);
        $run = JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

        $response = $this->postJson('/api/v1/device/job-result', ['job_run_id' => $run->id, 'device_id' => $device->id, 'status' => 'success', 'exit_code' => 0, 'result_payload' => ['stdout' => 'ok']]);

        $response->assertOk();
        $response->assertJsonMissingPath('protection_ack');
        $this->assertSame('success', $run->fresh()->status);
        $this->assertSame(0, ProtectionCommand::query()->count());
        $this->assertSame(0, DeviceProtectionState::query()->count());
    }

    public function test_a_protection_job_created_through_the_generic_jobs_api_still_updates_device_state(): void
    {
        $device = $this->makeDevice();
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'protection_status', 'status' => 'queued', 'priority' => 100, 'payload' => [], 'target_type' => 'device', 'target_id' => $device->id]);
        $run = JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

        $this->postJson('/api/v1/device/job-result', [
            'job_run_id' => $run->id, 'device_id' => $device->id, 'status' => 'success', 'exit_code' => 0,
            'result_payload' => ['protection' => $this->protectionReport()],
        ])->assertOk();

        $this->assertSame('protected', DeviceProtectionState::query()->where('device_id', $device->id)->firstOrFail()->display_status);
    }

    private function finishedNativeInstall(string $firstStatus): array
    {
        $device = $this->makeDevice();
        $command = $this->submit('set_mode', ['mode' => 'frozen'], $device);
        $this->postCheckin($device)->assertOk();
        $this->postJson('/api/v1/device/job-ack', ['job_run_id' => $command->job_run_id, 'device_id' => $device->id])->assertOk();
        $this->postResult($command, $firstStatus, $firstStatus === 'success' ? ['message' => 'done'] : ['error_code' => 'install_failed'])->assertOk();

        return [$device, $command->fresh()];
    }

    private function lateEvents(Device $device)
    {
        return ProtectionEvent::query()->withoutGlobalScopes()->where('device_id', $device->id)->where('type', 'late_result_ignored')->get();
    }

    public function test_a_later_failed_result_does_not_override_a_succeeded_command(): void
    {
        [$device, $command] = $this->finishedNativeInstall('success');
        $this->assertSame('succeeded', $command->status);
        $finishedAt = $command->finished_at;
        $summary = $command->result_summary;

        $this->travel(3)->minutes();
        $response = $this->postResult($command, 'failed', ['error_code' => 'install_failed']);
        $response->assertOk()->assertJson(['ok' => true, 'retry_scheduled' => false]);
        // Posting the same late result again stays a single event.
        $this->postResult($command, 'failed', ['error_code' => 'install_failed'])->assertOk();

        $command->refresh();
        $this->assertSame('succeeded', $command->status);
        $this->assertSame('success', $command->result_status);
        $this->assertNull($command->error_code);
        $this->assertEquals($finishedAt, $command->finished_at);
        $this->assertSame($summary, $command->result_summary);
        $this->assertSame('success', JobRun::query()->find($command->job_run_id)->status);
        $this->assertSame(1, ProtectionEvent::query()->withoutGlobalScopes()->where('device_id', $device->id)->where('type', 'command_finished')->count());

        $events = $this->lateEvents($device);
        $this->assertCount(1, $events);
        $this->assertSame('warning', $events[0]->severity);
        $this->assertSame('failed', $events[0]->details['incoming_status']);
        $this->assertSame('install_failed', $events[0]->details['incoming_error_code']);
        $this->assertSame('succeeded', $events[0]->details['kept_status']);
    }

    public function test_a_later_success_does_not_override_a_failed_command(): void
    {
        [$device, $command] = $this->finishedNativeInstall('failed');
        $this->assertSame('failed', $command->status);

        $this->postResult($command, 'success', ['message' => 'done'])->assertOk();

        $command->refresh();
        $this->assertSame('failed', $command->status);
        $this->assertSame('install_failed', $command->error_code);
        $this->assertCount(1, $this->lateEvents($device));
        $this->assertSame(1, ProtectionEvent::query()->withoutGlobalScopes()->where('device_id', $device->id)->where('type', 'command_finished')->count());
    }

    public function test_an_identical_repost_of_a_finished_result_records_no_late_event(): void
    {
        [$device, $command] = $this->finishedNativeInstall('success');

        $this->postResult($command, 'success', ['message' => 'done'])->assertOk();

        $this->assertSame('succeeded', $command->fresh()->status);
        $this->assertCount(0, $this->lateEvents($device));
        $this->assertSame(1, ProtectionEvent::query()->withoutGlobalScopes()->where('device_id', $device->id)->where('type', 'command_finished')->count());
    }
}
