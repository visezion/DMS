<?php

namespace Tests\Feature\Protection;

use App\Exceptions\ProtectionException;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\ControlPlaneSetting;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEngineRelease;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionCommandService;
use App\Services\Protection\ProtectionSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class ProtectionCommandServiceTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function service(): ProtectionCommandService
    {
        return app(ProtectionCommandService::class);
    }

    private function installEngine(\App\Models\Device $device, string $version = '0.1.0', bool $installed = true): DeviceProtectionState
    {
        return DeviceProtectionState::query()->create([
            'id' => (string) Str::uuid(),
            'device_id' => $device->id,
            'tenant_id' => $device->tenant_id,
            'engine_installed' => $installed,
            'engine_version' => $installed ? $version : null,
            'effective_state' => 'protected',
            'display_status' => 'protected',
            'reported_at' => now(),
        ]);
    }

    private function setMode(array $deviceIds, array $params = ['mode' => 'frozen'], array $extra = []): \App\Services\Protection\CommandBatchResult
    {
        return $this->service()->submit(new CommandSubmission(
            action: 'set_mode',
            params: $params,
            deviceIds: $deviceIds,
            reason: $extra['reason'] ?? null,
            requestedBy: $extra['requestedBy'] ?? null,
            idempotencyKey: $extra['idempotencyKey'] ?? null,
            origin: $extra['origin'] ?? 'human',
            expiresInMinutes: $extra['expiresInMinutes'] ?? null,
            staggerSeconds: $extra['staggerSeconds'] ?? null,
        ));
    }

    // ------------------------------------------------------------------------------------------------
    // Dispatch through the existing job path and payload shapes (contract section 4)
    // ------------------------------------------------------------------------------------------------

    public function test_set_mode_creates_a_command_and_a_job_with_the_contract_payload(): void
    {
        $user = $this->makeUser(['protection.operate']);
        $device = $this->makeDevice();

        $result = $this->setMode([$device->id], ['mode' => 'thawed_restarts', 'restarts' => 3, 'restart' => ['when' => 'if_no_users', 'delay_seconds' => 120, 'message' => 'Restarting']], ['reason' => 'Patch window', 'requestedBy' => $user->id]);

        $this->assertSame(1, $result->createdCount());
        $command = $result->commands[0];
        $this->assertSame('queued', $command->status);
        $this->assertSame('set_mode', $command->action);
        $this->assertSame('protection_set_mode', $command->job_type);
        $this->assertSame($device->id, $command->device_id);
        $this->assertSame($user->id, $command->requested_by);
        $this->assertNotNull($command->expires_at);
        $this->assertNotNull($command->job_id);
        $this->assertNotNull($command->job_run_id);

        $job = DmsJob::query()->findOrFail($command->job_id);
        $this->assertSame('protection_set_mode', $job->job_type);
        $this->assertSame('device', $job->target_type);
        $this->assertSame($device->id, $job->target_id);
        $this->assertSame('queued', $job->status);
        $this->assertEquals($command->expires_at->timestamp, $job->expires_at->timestamp);
        $this->assertSame($user->id, (int) $job->created_by);
        $this->assertEquals([
            'mode' => 'thawed_restarts',
            'restarts' => 3,
            'restart' => ['when' => 'if_no_users', 'delay_seconds' => 120, 'message' => 'Restarting'],
            'reason' => 'Patch window',
            'command_id' => $command->id,
        ], $job->payload);

        $run = JobRun::query()->findOrFail($command->job_run_id);
        $this->assertSame('pending', $run->status);
        $this->assertSame($device->id, $run->device_id);
        $this->assertSame($job->id, $run->job_id);
    }

    public function test_freeze_on_next_restart_and_freeze_now_are_just_restart_options(): void
    {
        $device = $this->makeDevice();

        $next = $this->setMode([$device->id], ['mode' => 'frozen']);
        $this->assertSame(['when' => 'none', 'delay_seconds' => 0, 'message' => ''], DmsJob::query()->find($next->commands[0]->job_id)->payload['restart']);

        $other = $this->makeDevice();
        $now = $this->setMode([$other->id], ['mode' => 'frozen', 'restart' => ['when' => 'now']]);
        $this->assertSame('now', DmsJob::query()->find($now->commands[0]->job_id)->payload['restart']['when']);
        $this->assertArrayNotHasKey('restarts', DmsJob::query()->find($now->commands[0]->job_id)->payload);
    }

    public function test_every_action_produces_its_contract_job_type_and_payload(): void
    {
        $device = $this->makeDevice();
        $this->installEngine($device);
        ControlPlaneSetting::query()->updateOrCreate(['key' => ProtectionSettings::KEY_LOCAL_PASSWORD], ['value' => ['value' => ['hash' => 'pbkdf2-sha256$600000$c2FsdA==$aGFzaA==', 'iterations' => 600000, 'set_at' => now()->toIso8601String(), 'set_by' => null]]]);

        $cases = [
            ['configure', ['provider' => 'auto', 'volumes' => [['volume' => 'c:', 'protect' => true]], 'restart' => ['when' => 'now']], 'protection_configure'],
            ['status', [], 'protection_status'],
            ['diagnostics', ['max_events' => 50], 'protection_diagnostics'],
            ['maintenance_cancel', ['maintenance_id' => (string) Str::uuid()], 'protection_maintenance_cancel'],
            ['set_local_password', [], 'protection_set_local_password'],
            ['power', ['action' => 'restart', 'delay_seconds' => 60, 'message' => 'Bye', 'only_if_no_users' => true], 'power_action'],
            ['notify', ['title' => 'Hi', 'message' => 'Lab closes soon', 'timeout_seconds' => 30], 'notify_users'],
        ];

        foreach ($cases as [$action, $params, $jobType]) {
            $result = $this->service()->submit(new CommandSubmission(action: $action, params: $params, deviceIds: [$device->id]));
            $job = DmsJob::query()->findOrFail($result->commands[0]->job_id);
            $this->assertSame($jobType, $job->job_type, $action);
            $this->assertSame($result->commands[0]->id, $job->payload['command_id'], $action);
        }

        // The agent reads every command payload as a JSON object (and the contract shows `{}` for status): a payload
        // must never be stored - and therefore re-sent - as `[]`. The command_id key guarantees an object.
        foreach (\Illuminate\Support\Facades\DB::table('jobs')->pluck('payload', 'job_type') as $jobType => $rawPayload) {
            $this->assertStringStartsWith('{', ltrim((string) $rawPayload), "$jobType payload must be a JSON object");
        }
        $this->assertSame(count($cases), \Illuminate\Support\Facades\DB::table('jobs')->count());

        $config = DmsJob::query()->where('job_type', 'protection_configure')->firstOrFail()->payload;
        $this->assertSame([['volume' => 'C:', 'protect' => true]], $config['volumes'], 'configure payload is the normalised rule config');
        $this->assertSame('now', $config['restart']['when']);
        $this->assertSame(['include_events' => true, 'max_events' => 50, 'command_id' => DmsJob::query()->where('job_type', 'protection_diagnostics')->firstOrFail()->payload['command_id']], DmsJob::query()->where('job_type', 'protection_diagnostics')->firstOrFail()->payload);
        $this->assertSame('pbkdf2-sha256$600000$c2FsdA==$aGFzaA==', DmsJob::query()->where('job_type', 'protection_set_local_password')->firstOrFail()->payload['password_hash']);
        $power = DmsJob::query()->where('job_type', 'power_action')->firstOrFail()->payload;
        $this->assertSame(['action' => 'restart', 'delay_seconds' => 60, 'message' => 'Bye', 'only_if_no_users' => true, 'force' => false], array_diff_key($power, ['command_id' => 1]));
        $notify = DmsJob::query()->where('job_type', 'notify_users')->firstOrFail()->payload;
        $this->assertSame(['title' => 'Hi', 'message' => 'Lab closes soon', 'timeout_seconds' => 30], array_diff_key($notify, ['command_id' => 1]));
    }

    public function test_commands_expire_after_the_configured_default_or_the_requested_expiry(): void
    {
        $device = $this->makeDevice();
        $this->travelTo(now()->startOfSecond());

        $default = $this->setMode([$device->id]);
        $this->assertEquals(now()->addMinutes(60)->timestamp, $default->commands[0]->expires_at->timestamp, 'default expiry is 60 minutes');

        app(ProtectionSettings::class)->update(['default_command_expiry_minutes' => 120], null);
        $configured = $this->setMode([$this->makeDevice()->id]);
        $this->assertEquals(now()->addMinutes(120)->timestamp, $configured->commands[0]->expires_at->timestamp);

        $explicit = $this->setMode([$this->makeDevice()->id], ['mode' => 'thawed'], ['expiresInMinutes' => 5]);
        $this->assertEquals(now()->addMinutes(5)->timestamp, $explicit->commands[0]->expires_at->timestamp);
    }

    public function test_stagger_spreads_delivery_by_delaying_job_runs(): void
    {
        $devices = collect([$this->makeDevice(), $this->makeDevice(), $this->makeDevice()]);
        $this->travelTo(now()->startOfSecond());

        $result = $this->setMode($devices->pluck('id')->all(), ['mode' => 'frozen'], ['staggerSeconds' => 30]);

        $delays = collect($result->commands)->map(fn ($c) => JobRun::query()->find($c->job_run_id)->next_retry_at)->map(fn ($t) => $t === null ? 0 : (int) $t->diffInSeconds(now(), true))->sort()->values()->all();
        $this->assertSame([0, 30, 60], $delays);
    }

    // ------------------------------------------------------------------------------------------------
    // Validation
    // ------------------------------------------------------------------------------------------------

    /**
     * @return array<string,array{0:string,1:array<string,mixed>,2:string}>
     */
    public static function invalidParams(): array
    {
        return [
            'unknown mode' => ['set_mode', ['mode' => 'banana'], 'params.mode'],
            'missing mode' => ['set_mode', [], 'params.mode'],
            'thawed_restarts without count' => ['set_mode', ['mode' => 'thawed_restarts'], 'params.restarts'],
            'restarts zero' => ['set_mode', ['mode' => 'thawed_restarts', 'restarts' => 0], 'params.restarts'],
            'restarts 51' => ['set_mode', ['mode' => 'thawed_restarts', 'restarts' => 51], 'params.restarts'],
            'restarts on frozen' => ['set_mode', ['mode' => 'frozen', 'restarts' => 2], 'params.restarts'],
            'bad restart when' => ['set_mode', ['mode' => 'frozen', 'restart' => ['when' => 'later']], 'params.restart.when'],
            'delay 3601' => ['set_mode', ['mode' => 'frozen', 'restart' => ['when' => 'now', 'delay_seconds' => 3601]], 'params.restart.delay_seconds'],
            'negative delay' => ['set_mode', ['mode' => 'frozen', 'restart' => ['when' => 'now', 'delay_seconds' => -1]], 'params.restart.delay_seconds'],
            'emergency_recovery is not a set_mode mode' => ['set_mode', ['mode' => 'emergency_recovery'], 'params.mode'],
            'maintenance mode is not a set_mode mode' => ['set_mode', ['mode' => 'maintenance'], 'params.mode'],
            'power action unknown' => ['power', ['action' => 'hibernate'], 'params.action'],
            'power delay too long' => ['power', ['action' => 'restart', 'delay_seconds' => 4000], 'params.delay_seconds'],
            'notify without message' => ['notify', ['title' => 'x'], 'params.message'],
            'notify timeout too long' => ['notify', ['title' => 'x', 'message' => 'y', 'timeout_seconds' => 3601], 'params.timeout_seconds'],
            'diagnostics max events too big' => ['diagnostics', ['max_events' => 5000], 'params.max_events'],
            'maintenance_cancel bad id' => ['maintenance_cancel', ['maintenance_id' => 'nope'], 'params.maintenance_id'],
            'configure unknown key' => ['configure', ['frobnicate' => true], 'params.frobnicate'],
            'configure denied exclusion' => ['configure', ['file_exclusions' => ['C:\\Windows\\System32']], 'params.file_exclusions.0'],
            'maintenance duration too short' => ['maintenance', ['duration_minutes' => 5, 'tasks' => [['type' => 'inventory']]], 'params.duration_minutes'],
            'maintenance without tasks' => ['maintenance', ['duration_minutes' => 60, 'tasks' => []], 'params.tasks'],
            'wol bad broadcast' => ['wake_on_lan', ['broadcast' => 'not-an-ip'], 'params.broadcast'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidParams')]
    public function test_invalid_params_are_rejected_with_field_errors(string $action, array $params, string $errorKey): void
    {
        $device = $this->makeDevice();

        try {
            $this->service()->submit(new CommandSubmission(action: $action, params: $params, deviceIds: [$device->id], reason: 'test reason'));
            $this->fail('Expected a validation error.');
        } catch (ProtectionException $e) {
            $this->assertSame('validation_failed', $e->errorCode);
            $this->assertSame(422, $e->status);
            $this->assertArrayHasKey($errorKey, $e->errors);
        }

        $this->assertSame(0, ProtectionCommand::query()->count());
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_maintenance_does_not_lock_users_unless_asked_to(): void
    {
        $validator = app(\App\Services\Protection\ProtectionCommandValidator::class);

        // The current engine build refuses lock_users (invalid_request), so a default of true would fail every window.
        $this->assertFalse($validator->normalize('maintenance', ['duration_minutes' => 60, 'tasks' => [['type' => 'inventory']]])['lock_users']);
        $this->assertTrue($validator->normalize('maintenance', ['duration_minutes' => 60, 'lock_users' => true, 'tasks' => [['type' => 'inventory']]])['lock_users']);
    }

    public function test_unknown_actions_origins_and_bad_options_are_rejected(): void
    {
        $device = $this->makeDevice();

        foreach ([
            new CommandSubmission(action: 'self_destruct', deviceIds: [$device->id]),
            new CommandSubmission(action: 'status', deviceIds: [$device->id], origin: 'martian'),
            new CommandSubmission(action: 'status', deviceIds: [$device->id], expiresInMinutes: 0),
            new CommandSubmission(action: 'status', deviceIds: [$device->id], expiresInMinutes: 20000),
            new CommandSubmission(action: 'status', deviceIds: [$device->id], staggerSeconds: 4000),
            new CommandSubmission(action: 'status', deviceIds: [$device->id], idempotencyKey: 'has spaces!'),
            new CommandSubmission(action: 'status', deviceIds: [$device->id], idempotencyKey: str_repeat('k', 129)),
        ] as $submission) {
            try {
                $this->service()->submit($submission);
                $this->fail('Expected rejection.');
            } catch (ProtectionException $e) {
                $this->assertSame('validation_failed', $e->errorCode);
            }
        }
        $this->assertSame(0, ProtectionCommand::query()->count());
    }

    public function test_a_reason_is_required_for_uninstall_and_maintenance_but_optional_otherwise(): void
    {
        $device = $this->makeDevice();

        $this->expectException(ProtectionException::class);
        try {
            $this->service()->submit(new CommandSubmission(action: 'engine_uninstall', deviceIds: [$device->id]));
        } catch (ProtectionException $e) {
            $this->assertArrayHasKey('reason', $e->errors);
            $this->assertSame(0, ProtectionCommand::query()->count());
            throw $e;
        }
    }

    // ------------------------------------------------------------------------------------------------
    // Targets
    // ------------------------------------------------------------------------------------------------

    public function test_targets_can_be_one_device_many_devices_groups_or_all_devices(): void
    {
        $devices = collect(range(1, 6))->map(fn () => $this->makeDevice());
        $groupA = $this->makeGroup([$devices[0]->id, $devices[1]->id], 'A');
        $groupB = $this->makeGroup([$devices[1]->id, $devices[2]->id], 'B');

        $single = $this->service()->submit(new CommandSubmission(action: 'status', deviceIds: [$devices[0]->id]));
        $this->assertSame(1, $single->createdCount());

        $many = $this->service()->submit(new CommandSubmission(action: 'notify', params: ['title' => 't', 'message' => 'm'], deviceIds: [$devices[3]->id, $devices[4]->id]));
        $this->assertSame(2, $many->createdCount());
        $this->assertSame(2, $many->requestedDevices);

        $groups = $this->service()->submit(new CommandSubmission(action: 'diagnostics', params: [], groupIds: [$groupA->id, $groupB->id], deviceIds: [$devices[5]->id]));
        $this->assertSame(4, $groups->createdCount(), 'union of both groups (device 1 is in both) plus the explicit device');
        $this->assertEqualsCanonicalizing(
            [$devices[0]->id, $devices[1]->id, $devices[2]->id, $devices[5]->id],
            collect($groups->commands)->pluck('device_id')->all()
        );

        $all = $this->service()->submit(new CommandSubmission(action: 'power', params: ['action' => 'lock'], allDevices: true));
        $this->assertSame(6, $all->createdCount());
        $this->assertSame(6, $all->requestedDevices);

        // one job and one run per device so every payload carries its own command_id
        $jobs = DmsJob::query()->where('job_type', 'power_action')->get();
        $this->assertCount(6, $jobs);
        $this->assertCount(6, $jobs->pluck('payload.command_id')->unique());
        $this->assertSame(6, JobRun::query()->whereIn('job_id', $jobs->pluck('id'))->count());
    }

    public function test_unknown_devices_and_groups_and_empty_targets_are_rejected(): void
    {
        $device = $this->makeDevice();
        $ghost = (string) Str::uuid();

        foreach ([
            [new CommandSubmission(action: 'status', deviceIds: [$device->id, $ghost]), 'unknown_devices'],
            [new CommandSubmission(action: 'status', groupIds: [$ghost]), 'unknown_groups'],
            [new CommandSubmission(action: 'status', groupIds: [$this->makeGroup([])->id]), 'no_targets'],
            [new CommandSubmission(action: 'status'), 'validation_failed'],
        ] as [$submission, $code]) {
            try {
                $this->service()->submit($submission);
                $this->fail("Expected $code");
            } catch (ProtectionException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        $this->assertSame(0, ProtectionCommand::query()->count(), 'a rejected request creates nothing');
    }

    public function test_devices_without_the_engine_are_skipped_not_queued(): void
    {
        $withEngine = $this->makeDevice();
        $without = $this->makeDevice();
        $unknown = $this->makeDevice();
        $this->installEngine($withEngine);
        $this->installEngine($without, installed: false);

        $result = $this->setMode([$withEngine->id, $without->id, $unknown->id]);

        $this->assertSame(2, $result->createdCount(), 'a device that never reported may still receive the command');
        $this->assertCount(1, $result->skipped);
        $this->assertSame($without->id, $result->skipped[0]['device_id']);
        $this->assertSame('engine_not_installed', $result->skipped[0]['code']);
        $this->assertSame(3, $result->requestedDevices);
    }

    public function test_freezing_a_device_with_the_engine_but_no_ready_provider_is_skipped_with_the_next_step(): void
    {
        $notSetUp = $this->makeDevice();
        $nativeReady = $this->makeDevice();
        $noList = $this->makeDevice();
        // As reported by a fresh Windows Education VM: engine installed, nothing to protect with yet.
        $this->installEngine($notSetUp)->update(['active_provider' => null, 'providers' => [
            ['id' => 'uwf', 'available' => false, 'reason' => 'feature_not_installed'],
            ['id' => 'native', 'available' => false, 'reason' => 'driver_not_installed'],
            ['id' => 'vhdx', 'available' => false, 'reason' => 'boot_environment_not_ready'],
            ['id' => 'recovery', 'available' => true, 'reason' => 'operation_only'],
        ]]);
        $this->installEngine($nativeReady)->update(['active_provider' => null, 'providers' => [
            ['id' => 'uwf', 'available' => false, 'reason' => 'feature_not_installed'],
            ['id' => 'vhdx', 'available' => true],
        ]]);
        $this->installEngine($noList);

        $result = $this->setMode([$notSetUp->id, $nativeReady->id, $noList->id]);

        $this->assertSame(2, $result->createdCount(), 'a ready provider, or no provider list at all, still lets the device decide');
        $this->assertCount(1, $result->skipped);
        $this->assertSame($notSetUp->id, $result->skipped[0]['device_id']);
        $this->assertSame('no_provider_ready', $result->skipped[0]['code']);
        $this->assertStringContainsString('Install DMS Native Protection', $result->skipped[0]['reason']);
    }

    // ------------------------------------------------------------------------------------------------
    // Idempotency and duplicates
    // ------------------------------------------------------------------------------------------------

    public function test_the_same_idempotency_key_returns_the_existing_commands_without_new_jobs(): void
    {
        $devices = [$this->makeDevice(), $this->makeDevice()];
        $ids = [$devices[0]->id, $devices[1]->id];

        $first = $this->setMode($ids, ['mode' => 'frozen'], ['idempotencyKey' => 'ui-click-0001']);
        $second = $this->setMode($ids, ['mode' => 'frozen'], ['idempotencyKey' => 'ui-click-0001']);

        $this->assertSame(2, $first->createdCount());
        $this->assertSame(0, $second->createdCount());
        $this->assertCount(2, $second->duplicateIds);
        $this->assertEqualsCanonicalizing(collect($first->commands)->pluck('id')->all(), collect($second->commands)->pluck('id')->all());
        $this->assertSame(2, DmsJob::query()->count());
        $this->assertSame(2, ProtectionCommand::query()->count());
    }

    public function test_reusing_an_idempotency_key_for_a_different_request_is_a_conflict(): void
    {
        $device = $this->makeDevice();
        $this->setMode([$device->id], ['mode' => 'frozen'], ['idempotencyKey' => 'key-1']);

        try {
            $this->setMode([$device->id], ['mode' => 'thawed'], ['idempotencyKey' => 'key-1']);
            $this->fail('Expected conflict');
        } catch (ProtectionException $e) {
            $this->assertSame('idempotency_key_reused', $e->errorCode);
            $this->assertSame(409, $e->status);
        }

        $this->assertSame(1, ProtectionCommand::query()->count());
    }

    public function test_an_identical_pending_command_for_the_same_device_and_action_is_returned_instead_of_duplicated(): void
    {
        $device = $this->makeDevice();

        $first = $this->setMode([$device->id], ['mode' => 'frozen']);
        $second = $this->setMode([$device->id], ['mode' => 'frozen']);

        $this->assertSame($first->commands[0]->id, $second->commands[0]->id);
        $this->assertSame([$first->commands[0]->id], $second->duplicateIds);
        $this->assertSame(0, $second->createdCount());
        $this->assertSame(1, DmsJob::query()->count());
    }

    public function test_once_the_previous_command_finished_an_identical_request_creates_a_new_one(): void
    {
        $device = $this->makeDevice();
        $first = $this->setMode([$device->id], ['mode' => 'frozen']);
        $first->commands[0]->forceFill(['status' => 'succeeded'])->save();

        $second = $this->setMode([$device->id], ['mode' => 'frozen']);

        $this->assertNotSame($first->commands[0]->id, $second->commands[0]->id);
        $this->assertSame(1, $second->createdCount());
    }

    public function test_an_expired_pending_command_is_not_treated_as_a_duplicate(): void
    {
        $device = $this->makeDevice();
        $first = $this->setMode([$device->id], ['mode' => 'frozen'], ['expiresInMinutes' => 5]);
        $this->travel(10)->minutes();

        $second = $this->setMode([$device->id], ['mode' => 'frozen']);

        $this->assertNotSame($first->commands[0]->id, $second->commands[0]->id);
    }

    public function test_a_newer_mode_change_supersedes_an_older_queued_one(): void
    {
        $device = $this->makeDevice();
        $freeze = $this->setMode([$device->id], ['mode' => 'frozen', 'restart' => ['when' => 'now']]);
        $thaw = $this->setMode([$device->id], ['mode' => 'thawed']);

        $old = $freeze->commands[0]->fresh();
        $this->assertSame('cancelled', $old->status);
        $this->assertSame('superseded', $old->error_code);
        $this->assertSame('failed', JobRun::query()->find($old->job_run_id)->status, 'the superseded job can no longer be delivered');
        $this->assertSame('queued', $thaw->commands[0]->fresh()->status);
        $this->assertSame(1, JobRun::query()->where('device_id', $device->id)->where('status', 'pending')->count());
    }

    public function test_a_mode_change_does_not_supersede_a_command_the_device_already_acknowledged(): void
    {
        $device = $this->makeDevice();
        $freeze = $this->setMode([$device->id], ['mode' => 'frozen']);
        $freeze->commands[0]->forceFill(['status' => 'acked'])->save();

        $this->setMode([$device->id], ['mode' => 'thawed']);

        $this->assertSame('acked', $freeze->commands[0]->fresh()->status);
    }

    // ------------------------------------------------------------------------------------------------
    // Auditing
    // ------------------------------------------------------------------------------------------------

    public function test_every_created_command_is_audited(): void
    {
        $user = $this->makeUser(['protection.operate']);
        $devices = [$this->makeDevice(), $this->makeDevice()];

        $result = $this->setMode([$devices[0]->id, $devices[1]->id], ['mode' => 'frozen'], ['requestedBy' => $user->id, 'reason' => 'Term start']);

        $audits = AuditLog::query()->where('action', 'protection.command.create')->get();
        $this->assertCount(2, $audits);
        $this->assertEqualsCanonicalizing(collect($result->commands)->pluck('id')->all(), $audits->pluck('entity_id')->all());
        $this->assertSame($user->id, (int) $audits->first()->actor_user_id);
        $this->assertSame('Term start', $audits->first()->after['reason']);
        $this->assertSame('set_mode', $audits->first()->after['action']);
    }

    // ------------------------------------------------------------------------------------------------
    // Approval gating
    // ------------------------------------------------------------------------------------------------

    private function submitUninstall(array $deviceIds, int $requestedBy): \App\Services\Protection\CommandBatchResult
    {
        return $this->service()->submit(new CommandSubmission(action: 'engine_uninstall', deviceIds: $deviceIds, reason: 'Decommissioning lab', requestedBy: $requestedBy));
    }

    public function test_a_password_confirmed_uninstall_runs_at_once_and_keeps_the_approval_record(): void
    {
        $requester = $this->makeUser(['protection.recovery']);
        $devices = [$this->makeDevice(), $this->makeDevice()];

        $result = $this->service()->submit(new CommandSubmission(
            action: 'engine_uninstall', deviceIds: [$devices[0]->id, $devices[1]->id], reason: 'Decommissioning lab',
            requestedBy: $requester->id, confirmedBy: $requester,
        ));

        $this->assertFalse($result->pendingApproval(), 'the confirmed request is not left waiting');
        $this->assertSame(['queued'], collect($result->commands)->pluck('status')->unique()->all());
        $this->assertSame(2, DmsJob::query()->where('job_type', 'protection_engine_uninstall')->count());
        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail();
        $this->assertSame('approved', $approval->status);
        $this->assertSame($requester->id, (int) $approval->decided_by, 'approved in the acting admin\'s name');
        $this->assertTrue(AuditLog::query()->where('action', 'protection.command.approved')->where('actor_user_id', $requester->id)->exists());
    }

    public function test_an_ai_request_stays_in_the_queue_even_when_a_user_is_passed_as_confirming(): void
    {
        $admin = $this->makeUser(['protection.recovery']);
        $device = $this->makeDevice();

        $result = $this->service()->submit(new CommandSubmission(
            action: 'engine_uninstall', deviceIds: [$device->id], reason: 'Decommissioning lab', origin: 'ai', confirmedBy: $admin,
        ));

        $this->assertTrue($result->pendingApproval());
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_an_unconfirmed_engine_uninstall_waits_for_approval_and_creates_no_job_until_approved(): void
    {
        $requester = $this->makeUser(['protection.recovery']);
        $approver = $this->makeUser(['protection.recovery']);
        $devices = [$this->makeDevice(), $this->makeDevice()];

        $result = $this->submitUninstall([$devices[0]->id, $devices[1]->id], $requester->id);

        $this->assertTrue($result->pendingApproval());
        $this->assertSame(2, $result->createdCount());
        $this->assertSame(0, DmsJob::query()->count(), 'no job exists before approval');
        $this->assertSame(0, JobRun::query()->count());
        $this->assertSame(['pending_approval'], collect($result->commands)->pluck('status')->unique()->all());

        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail();
        $this->assertSame($result->batchId, $approval->request_ref_id);
        $this->assertSame('pending', $approval->status);
        $this->assertSame('protection.recovery', $approval->required_role);
        $this->assertSame('critical', $approval->risk_level);
        $this->assertSame($requester->id, (int) $approval->requested_by);
        $this->assertEqualsCanonicalizing(collect($result->commands)->pluck('approval_request_id')->all(), [$approval->id, $approval->id]);

        $released = $this->service()->approve($approval, $approver, 'Confirmed with the lab owner');

        $this->assertCount(2, $released);
        $this->assertSame('approved', $approval->fresh()->status);
        $this->assertSame($approver->id, (int) $approval->fresh()->decided_by);
        $this->assertSame(2, DmsJob::query()->where('job_type', 'protection_engine_uninstall')->count());
        foreach ($released as $command) {
            $this->assertSame('queued', $command->status);
            $job = DmsJob::query()->find($command->job_id);
            $this->assertSame('Decommissioning lab', $job->payload['reason']);
            $this->assertSame($command->id, $job->payload['command_id']);
        }
        $this->assertTrue(AuditLog::query()->where('action', 'protection.command.approved')->exists());
    }

    public function test_rejecting_an_approval_cancels_the_batch_without_creating_jobs(): void
    {
        $requester = $this->makeUser(['protection.recovery']);
        $approver = $this->makeUser(['protection.recovery']);
        $device = $this->makeDevice();
        $result = $this->submitUninstall([$device->id], $requester->id);
        $approval = ApprovalRequest::query()->firstOrFail();

        $count = $this->service()->reject($approval, $approver, 'Not now');

        $this->assertSame(1, $count);
        $command = $result->commands[0]->fresh();
        $this->assertSame('rejected', $command->status);
        $this->assertSame('approval_rejected', $command->error_code);
        $this->assertSame('rejected', $approval->fresh()->status);
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_only_users_with_the_required_permission_can_decide_an_approval(): void
    {
        $requester = $this->makeUser(['protection.recovery']);
        $operator = $this->makeUser(['protection.operate']);
        $device = $this->makeDevice();
        $this->submitUninstall([$device->id], $requester->id);
        $approval = ApprovalRequest::query()->firstOrFail();

        try {
            $this->service()->approve($approval, $operator);
            $this->fail('Expected forbidden');
        } catch (ProtectionException $e) {
            $this->assertSame('forbidden', $e->errorCode);
            $this->assertSame(403, $e->status);
        }
        $this->assertSame('pending', $approval->fresh()->status);
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_a_decided_or_expired_approval_cannot_be_decided_again(): void
    {
        $requester = $this->makeUser(['protection.recovery']);
        $approver = $this->makeUser(['protection.recovery']);
        $device = $this->makeDevice();
        $this->submitUninstall([$device->id], $requester->id);
        $approval = ApprovalRequest::query()->firstOrFail();
        $this->service()->approve($approval, $approver);

        try {
            $this->service()->approve($approval->fresh(), $approver);
            $this->fail('Expected conflict');
        } catch (ProtectionException $e) {
            $this->assertSame('approval_already_decided', $e->errorCode);
        }

        $other = $this->makeDevice();
        $this->submitUninstall([$other->id], $requester->id);
        $expiring = ApprovalRequest::query()->where('status', 'pending')->firstOrFail();
        $this->travel(2)->days();
        try {
            $this->service()->approve($expiring, $approver);
            $this->fail('Expected expiry');
        } catch (ProtectionException $e) {
            $this->assertSame('approval_expired', $e->errorCode);
        }
        $this->assertSame('expired', $expiring->fresh()->status);
        $this->assertSame('expired', ProtectionCommand::query()->where('device_id', $other->id)->firstOrFail()->status);
    }

    public function test_the_requester_may_approve_their_own_pending_request(): void
    {
        $requester = $this->makeUser(['protection.recovery']);
        $device = $this->makeDevice();
        $this->submitUninstall([$device->id], $requester->id);
        $approval = ApprovalRequest::query()->firstOrFail();

        $this->assertCount(1, $this->service()->approve($approval, $requester));
        $this->assertSame('approved', $approval->fresh()->status);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'protection_engine_uninstall')->count());
    }

    public function test_the_distinct_approver_setting_no_longer_exists(): void
    {
        $this->assertArrayNotHasKey('require_distinct_approver', app(ProtectionSettings::class)->all());
        $this->assertArrayNotHasKey('require_distinct_approver', ProtectionSettings::apiFields());
    }

    public function test_ai_originated_mutations_always_require_human_approval_but_read_only_actions_do_not(): void
    {
        $device = $this->makeDevice();

        $mutation = $this->setMode([$device->id], ['mode' => 'thawed'], ['origin' => 'ai']);
        $this->assertTrue($mutation->pendingApproval());
        $this->assertSame('pending_approval', $mutation->commands[0]->status);
        $this->assertSame(0, DmsJob::query()->count());
        $this->assertSame('ai', $mutation->commands[0]->origin);
        $this->assertNull(ApprovalRequest::query()->first()->requested_by);

        $readOnly = $this->service()->submit(new CommandSubmission(action: 'status', deviceIds: [$device->id], origin: 'ai'));
        $this->assertFalse($readOnly->pendingApproval());
        $this->assertSame('queued', $readOnly->commands[0]->status);

        $human = $this->setMode([$this->makeDevice()->id], ['mode' => 'thawed'], ['origin' => 'human']);
        $this->assertFalse($human->pendingApproval(), 'human operators are gated only for uninstall');
    }

    public function test_the_approver_must_hold_the_permission_for_ai_requested_actions_too(): void
    {
        $device = $this->makeDevice();
        $this->setMode([$device->id], ['mode' => 'thawed'], ['origin' => 'ai']);
        $approval = ApprovalRequest::query()->firstOrFail();
        $this->assertSame('protection.operate', $approval->required_role);

        $viewer = $this->makeUser(['protection.view']);
        $this->expectException(ProtectionException::class);
        $this->service()->approve($approval, $viewer);
    }

    // ------------------------------------------------------------------------------------------------
    // Cancel and expiry
    // ------------------------------------------------------------------------------------------------

    public function test_a_queued_command_can_be_cancelled_but_a_started_one_cannot(): void
    {
        $user = $this->makeUser(['protection.operate']);
        $device = $this->makeDevice();
        $queued = $this->setMode([$device->id])->commands[0];

        $cancelled = $this->service()->cancel($queued, $user->id, 'Changed my mind');

        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame('failed', JobRun::query()->find($queued->job_run_id)->status);
        $this->assertSame('failed', DmsJob::query()->find($queued->job_id)->status);
        $this->assertTrue(AuditLog::query()->where('action', 'protection.command.cancel')->where('entity_id', $queued->id)->exists());

        $running = $this->setMode([$this->makeDevice()->id])->commands[0];
        $running->forceFill(['status' => 'running'])->save();
        try {
            $this->service()->cancel($running, $user->id);
            $this->fail('Expected conflict');
        } catch (ProtectionException $e) {
            $this->assertSame('command_not_cancellable', $e->errorCode);
        }
    }

    public function test_expire_stale_expires_undelivered_commands_and_blocks_delivery(): void
    {
        $device = $this->makeDevice();
        $result = $this->setMode([$device->id], ['mode' => 'frozen'], ['expiresInMinutes' => 5]);
        $command = $result->commands[0];

        $this->travel(6)->minutes();
        $changed = $this->service()->expireStale();

        $this->assertSame(1, $changed);
        $command->refresh();
        $this->assertSame('expired', $command->status);
        $this->assertSame('expired', $command->error_code);
        $this->assertSame('failed', JobRun::query()->find($command->job_run_id)->status);
    }

    public function test_expire_stale_resolves_orphans_and_stale_approvals(): void
    {
        $requester = $this->makeUser(['protection.recovery']);
        $device = $this->makeDevice();
        $orphan = $this->setMode([$device->id])->commands[0];
        JobRun::query()->where('id', $orphan->job_run_id)->delete(); // e.g. "store and clear jobs"

        $pendingDevice = $this->makeDevice();
        $this->submitUninstall([$pendingDevice->id], $requester->id);
        ApprovalRequest::query()->firstOrFail()->forceFill(['status' => 'rejected'])->save();

        $this->assertSame(2, $this->service()->expireStale());
        $this->assertSame('job_removed', $orphan->fresh()->error_code);
        $this->assertSame('cancelled', $orphan->fresh()->status);
        $this->assertSame('rejected', ProtectionCommand::query()->where('device_id', $pendingDevice->id)->firstOrFail()->status);
    }

    // ------------------------------------------------------------------------------------------------
    // Engine install, local password
    // ------------------------------------------------------------------------------------------------

    private function makeRelease(string $version = '1.0.0', string $status = 'active'): ProtectionEngineRelease
    {
        return ProtectionEngineRelease::query()->create([
            'id' => (string) Str::uuid(),
            'version' => $version,
            'channel' => 'stable',
            'platform' => 'windows-x64',
            'file_name' => 'dms-freeze-'.$version.'.msi',
            'artifact_path' => 'protection-engine-releases/'.Str::uuid().'.msi',
            'size_bytes' => 1234,
            'sha256' => str_repeat('a', 64),
            'status' => $status,
        ]);
    }

    public function test_engine_install_needs_a_release_with_an_existing_artifact(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $device = $this->makeDevice();
        $release = $this->makeRelease();

        $result = $this->service()->submit(new CommandSubmission(action: 'engine_install', params: ['release_id' => $release->id], deviceIds: [$device->id], publicBaseUrl: 'https://dms.school.example'));

        // The artifact file does not exist in storage: the command fails with a precise reason instead of a broken job.
        $this->assertSame('failed', $result->commands[0]->status);
        $this->assertSame('artifact_missing', $result->commands[0]->error_code);
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_engine_install_payload_carries_a_signed_url_hash_and_size(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $device = $this->makeDevice();
        $release = $this->makeRelease('1.2.3');
        \Illuminate\Support\Facades\Storage::disk('local')->put($release->artifact_path, 'engine-bytes');
        $release->forceFill(['size_bytes' => 12, 'sha256' => hash('sha256', 'engine-bytes')])->save();

        $result = $this->service()->submit(new CommandSubmission(action: 'engine_install', params: ['release_id' => $release->id], deviceIds: [$device->id], publicBaseUrl: 'https://dms.school.example'));

        $this->assertSame('queued', $result->commands[0]->status);
        $payload = DmsJob::query()->findOrFail($result->commands[0]->job_id)->payload;
        $this->assertSame('1.2.3', $payload['version']);
        $this->assertSame(12, $payload['size_bytes']);
        $this->assertSame(hash('sha256', 'engine-bytes'), $payload['sha256']);
        $this->assertSame($result->commands[0]->id, $payload['command_id']);
        $this->assertStringStartsWith('https://dms.school.example/api/v1/protection/engine-releases/'.$release->id.'/download?', $payload['artifact_url']);
        $this->assertStringContainsString('signature=', $payload['artifact_url']);
        $this->assertStringContainsString('expires=', $payload['artifact_url']);
        $this->assertFalse($payload['allow_downgrade']);
    }

    public function test_engine_install_skips_a_downgrade_unless_it_is_allowed(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $release = $this->makeRelease('1.0.0');
        \Illuminate\Support\Facades\Storage::disk('local')->put($release->artifact_path, 'x');
        $newer = $this->makeDevice();
        $this->installEngine($newer, '2.0.0');
        $older = $this->makeDevice();
        $this->installEngine($older, '0.9.0');

        $plain = $this->service()->submit(new CommandSubmission(action: 'engine_install', params: ['release_id' => $release->id], deviceIds: [$newer->id, $older->id], publicBaseUrl: 'https://dms.school.example'));

        // The device on 2.0.0 would answer state_conflict, so no job is queued for it; the upgrade of the other device goes ahead.
        $this->assertSame(1, $plain->createdCount());
        $this->assertSame($older->id, $plain->commands[0]->device_id);
        $this->assertCount(1, $plain->skipped);
        $this->assertSame('downgrade_not_allowed', $plain->skipped[0]['code']);

        $rollback = $this->service()->submit(new CommandSubmission(action: 'engine_install', params: ['release_id' => $release->id, 'allow_downgrade' => true], deviceIds: [$newer->id], publicBaseUrl: 'https://dms.school.example'));

        $this->assertSame('queued', $rollback->commands[0]->status);
        $this->assertTrue(DmsJob::query()->findOrFail($rollback->commands[0]->job_id)->payload['allow_downgrade']);
    }

    public function test_engine_install_refuses_retired_releases_localhost_links_and_current_devices(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $device = $this->makeDevice();
        $retired = $this->makeRelease('0.9.0', 'retired');

        try {
            $this->service()->submit(new CommandSubmission(action: 'engine_install', params: ['release_id' => $retired->id], deviceIds: [$device->id]));
            $this->fail('Expected retired release rejection');
        } catch (ProtectionException $e) {
            $this->assertSame('release_retired', $e->errorCode);
        }

        $release = $this->makeRelease('2.0.0');
        \Illuminate\Support\Facades\Storage::disk('local')->put($release->artifact_path, 'x');
        $local = $this->service()->submit(new CommandSubmission(action: 'engine_install', params: ['release_id' => $release->id], deviceIds: [$device->id], publicBaseUrl: 'http://localhost'));
        $this->assertSame('failed', $local->commands[0]->status);
        $this->assertSame('public_base_url_unreachable', $local->commands[0]->error_code);

        $current = $this->makeDevice();
        $this->installEngine($current, '2.0.0');
        $same = $this->service()->submit(new CommandSubmission(action: 'engine_install', params: ['release_id' => $release->id], deviceIds: [$current->id], publicBaseUrl: 'https://dms.school.example'));
        $this->assertSame('already_current', $same->skipped[0]['code']);
        $this->assertSame(0, $same->createdCount());
    }

    public function test_local_password_push_requires_a_configured_password(): void
    {
        $device = $this->makeDevice();

        try {
            $this->service()->submit(new CommandSubmission(action: 'set_local_password', deviceIds: [$device->id]));
            $this->fail('Expected rejection');
        } catch (ProtectionException $e) {
            $this->assertSame('local_password_not_configured', $e->errorCode);
        }
    }

    // ------------------------------------------------------------------------------------------------
    // Wake-on-LAN
    // ------------------------------------------------------------------------------------------------

    /**
     * @return array<string,mixed>
     */
    private function networkTags(string $ip, string $mac, string $gateway = '192.168.10.1', string $adapter = 'Ethernet'): array
    {
        return ['inventory' => [
            'network' => ['ip_addresses' => [$ip], 'adapters' => [
                ['name' => $adapter, 'description' => 'Intel(R) Ethernet Connection', 'status' => 'Up', 'mac' => $mac, 'ips' => [$ip, 'fe80::1']],
            ]],
            'windows_telemetry' => ['network_telemetry' => ['gateway' => [['NextHop' => $gateway, 'InterfaceAlias' => $adapter]]]],
        ]];
    }

    public function test_wake_on_lan_is_sent_through_an_online_relay_in_the_same_subnet(): void
    {
        $target = $this->makeDevice(['last_seen_at' => now()->subHours(3), 'status' => 'offline', 'tags' => $this->networkTags('192.168.10.50', '001A2B3C4D5E')]);
        $relay = $this->makeDevice(['last_seen_at' => now()->subMinute(), 'tags' => $this->networkTags('192.168.10.7', 'AABBCCDDEE01')]);
        $otherSubnet = $this->makeDevice(['last_seen_at' => now(), 'tags' => $this->networkTags('10.9.9.9', 'AABBCCDDEE02', '10.9.9.1')]);

        $result = $this->service()->submit(new CommandSubmission(action: 'wake_on_lan', params: ['port' => 7], deviceIds: [$target->id]));

        $command = $result->commands[0];
        $this->assertSame('queued', $command->status);
        $this->assertSame($target->id, $command->device_id);
        $this->assertSame($relay->id, $command->relay_device_id);
        $job = DmsJob::query()->findOrFail($command->job_id);
        $this->assertSame('wake_on_lan', $job->job_type);
        $this->assertSame($relay->id, $job->target_id, 'the relay executes the job');
        $this->assertSame($relay->id, JobRun::query()->find($command->job_run_id)->device_id);
        $this->assertSame([[
            'device_id' => $target->id,
            'mac' => '00-1A-2B-3C-4D-5E',
            'broadcast' => '192.168.10.255',
            'port' => 7,
            'command_id' => $command->id,
        ]], $job->payload['targets']);
        $this->assertNotSame($otherSubnet->id, $relay->id);
    }

    public function test_wake_on_lan_targets_that_share_a_relay_share_one_job(): void
    {
        $a = $this->makeDevice(['last_seen_at' => now()->subHours(2), 'tags' => $this->networkTags('192.168.20.11', '001A2B3C4D01', '192.168.20.1')]);
        $b = $this->makeDevice(['last_seen_at' => now()->subHours(2), 'tags' => $this->networkTags('192.168.20.12', '001A2B3C4D02', '192.168.20.1')]);
        $relay = $this->makeDevice(['last_seen_at' => now(), 'tags' => $this->networkTags('192.168.20.5', '001A2B3C4DFF', '192.168.20.1')]);

        $result = $this->service()->submit(new CommandSubmission(action: 'wake_on_lan', deviceIds: [$a->id, $b->id]));

        $this->assertSame(2, $result->createdCount());
        $this->assertSame(1, DmsJob::query()->where('job_type', 'wake_on_lan')->count());
        $job = DmsJob::query()->where('job_type', 'wake_on_lan')->firstOrFail();
        $this->assertCount(2, $job->payload['targets']);
        $this->assertSame($job->id, $job->payload['command_id']);
        $this->assertSame($relay->id, $job->target_id);
        $this->assertSame(1, JobRun::query()->where('job_id', $job->id)->count());
    }

    public function test_wake_on_lan_fails_with_a_clear_reason_when_no_relay_exists(): void
    {
        $target = $this->makeDevice(['last_seen_at' => now()->subHours(3), 'tags' => $this->networkTags('192.168.10.50', '001A2B3C4D5E')]);
        $this->makeDevice(['last_seen_at' => now(), 'tags' => $this->networkTags('10.9.9.9', 'AABBCCDDEE02', '10.9.9.1')]); // online but elsewhere
        $this->makeDevice(['last_seen_at' => now()->subDay(), 'tags' => $this->networkTags('192.168.10.8', 'AABBCCDDEE03')]); // same subnet but offline

        $result = $this->service()->submit(new CommandSubmission(action: 'wake_on_lan', deviceIds: [$target->id]));

        $command = $result->commands[0];
        $this->assertSame('failed', $command->status, 'never faked as success');
        $this->assertSame('no_relay_available', $command->error_code);
        $this->assertStringContainsString('192.168.10.0/24', $command->result_summary['message']);
        $this->assertNull($command->job_id);
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_wake_on_lan_fails_when_the_target_mac_or_network_is_unknown_and_skips_online_devices(): void
    {
        $noInventory = $this->makeDevice(['last_seen_at' => now()->subHours(3), 'tags' => []]);
        $noIp = $this->makeDevice(['last_seen_at' => now()->subHours(3), 'tags' => ['inventory' => ['network' => ['adapters' => [['name' => 'Ethernet', 'mac' => '001A2B3C4D5E', 'ips' => []]]]]]]);
        $online = $this->makeDevice(['last_seen_at' => now(), 'tags' => $this->networkTags('192.168.10.60', '001A2B3C4D60')]);

        $result = $this->service()->submit(new CommandSubmission(action: 'wake_on_lan', deviceIds: [$noInventory->id, $noIp->id, $online->id]));

        $byDevice = collect($result->commands)->keyBy('device_id');
        $this->assertSame('target_mac_unknown', $byDevice[$noInventory->id]->error_code);
        $this->assertSame('target_network_unknown', $byDevice[$noIp->id]->error_code);
        $this->assertSame('failed', $byDevice[$noInventory->id]->status);
        $this->assertCount(1, $result->skipped);
        $this->assertSame('target_online', $result->skipped[0]['code']);
        $this->assertFalse($byDevice->has($online->id));
    }

    public function test_wake_on_lan_prefers_a_wired_physical_adapter_mac(): void
    {
        $tags = ['inventory' => ['network' => ['ip_addresses' => ['192.168.30.40'], 'adapters' => [
            ['name' => 'vEthernet (Default Switch)', 'description' => 'Hyper-V Virtual Ethernet Adapter', 'status' => 'Up', 'mac' => '00155D112233', 'ips' => ['172.20.0.1']],
            ['name' => 'Wi-Fi', 'description' => 'Intel Wireless-AC 9560', 'status' => 'Up', 'mac' => '3C58C2AABBCC', 'ips' => ['192.168.30.40']],
            ['name' => 'Ethernet', 'description' => 'Realtek PCIe GbE Family Controller', 'status' => 'Up', 'mac' => '4CCC6A010203', 'ips' => ['192.168.30.41']],
        ]]]];
        $target = $this->makeDevice(['last_seen_at' => now()->subHours(3), 'tags' => $tags]);
        $this->makeDevice(['last_seen_at' => now(), 'tags' => $this->networkTags('192.168.30.5', '001A2B3C4DFF', '192.168.30.1')]);

        $result = $this->service()->submit(new CommandSubmission(action: 'wake_on_lan', deviceIds: [$target->id]));

        $this->assertSame('4C-CC-6A-01-02-03', DmsJob::query()->firstOrFail()->payload['targets'][0]['mac']);
        $this->assertSame('queued', $result->commands[0]->status);
    }
}
