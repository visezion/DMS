<?php

namespace Tests\Feature\Protection;

use App\Domain\Remediation\ActionCatalog;
use App\Domain\Remediation\ProtectionAiActions;
use App\Domain\Remediation\ProtectionJobGuard;
use App\Exceptions\ProtectionException;
use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\ProtectionCommand;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\NativeInstallFacts;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionCommandService;
use App\Services\Protection\ProtectionSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * DMS Native Protection (experimental) commands: validation, permissions, password confirmation, the refusal rules,
 * idempotency, progress persistence and the AI guardrails.
 */
class NativeInstallTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private const SHA = 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';

    private function service(): ProtectionCommandService
    {
        return app(ProtectionCommandService::class);
    }

    private function deviceWithEngine(array $state = []): Device
    {
        $device = $this->makeDevice();
        DeviceProtectionState::query()->create(array_merge([
            'id' => (string) Str::uuid(),
            'device_id' => $device->id,
            'tenant_id' => $device->tenant_id,
            'engine_installed' => true,
            'engine_version' => '0.6.5-preview',
            'effective_state' => 'unprotected',
            'display_status' => 'unprotected',
            'reported_at' => now(),
        ], $state));

        return $device;
    }

    private function vhdxDevice(): Device
    {
        return $this->deviceWithEngine([
            'active_provider' => 'vhdx',
            'effective_state' => 'protected',
            'providers' => [['id' => 'vhdx', 'available' => true, 'reason' => 'ok', 'details' => ['native_boot' => true]]],
            'boot' => ['provider' => 'vhdx', 'booted_from' => 'child_a', 'session' => 'frozen'],
        ]);
    }

    /** @return array<string,mixed> */
    private function passingChecks(): array
    {
        return [
            'checks' => [
                ['id' => 'edition', 'status' => 'pass', 'detail' => 'Windows 11 Pro.'],
                ['id' => 'bitlocker', 'status' => 'pass', 'detail' => 'BitLocker is off on C:.'],
                ['id' => 'fast_startup', 'status' => 'warn', 'detail' => 'Fast Startup will be turned off in the protected copy.'],
            ],
            'can_convert' => true,
            'estimate' => ['temp_mb' => 22000, 'minutes' => 35],
        ];
    }

    private function preflight(Device $device, array $result, string $status = 'success'): ProtectionCommand
    {
        $user = $this->makeUser(['protection.operate']);
        $command = $this->service()->submit(new CommandSubmission(action: 'native_preflight', deviceIds: [$device->id], requestedBy: $user->id))->commands[0];
        $this->postCheckin($device)->assertOk();
        $run = JobRun::query()->findOrFail($command->job_run_id);
        $this->postJson('/api/v1/device/job-ack', ['job_run_id' => $run->id, 'device_id' => $device->id])->assertOk();
        $this->postJson('/api/v1/device/job-result', [
            'job_run_id' => $run->id, 'device_id' => $device->id, 'status' => $status,
            'exit_code' => $status === 'success' ? 0 : 1, 'result_payload' => $result,
        ])->assertOk();

        return $command->refresh();
    }

    private function install(Device $device, array $params = ['mode' => 'convert'], ?int $by = null, array $extra = []): \App\Services\Protection\CommandBatchResult
    {
        return $this->service()->submit(new CommandSubmission(
            action: 'native_install',
            params: $params,
            deviceIds: [$device->id],
            requestedBy: $by,
            idempotencyKey: $extra['key'] ?? null,
            origin: $extra['origin'] ?? 'human',
        ));
    }

    // ------------------------------------------------------------------------------------------------
    // Catalog, permissions, payloads
    // ------------------------------------------------------------------------------------------------

    public function test_the_catalog_defines_the_four_native_actions_with_the_agreed_permissions_and_approvals(): void
    {
        $expected = [
            'native_preflight' => ['protection_native_preflight', 'protection.operate', false],
            'native_install' => ['protection_native_install', 'protection.manage', true],
            'native_uninstall' => ['protection_native_uninstall', 'protection.manage', true],
            'native_boot_once' => ['protection_native_boot_once', 'protection.operate', false],
        ];
        foreach ($expected as $action => [$jobType, $permission, $approval]) {
            $this->assertTrue(ProtectionActionCatalog::exists($action), $action);
            $this->assertSame($jobType, ProtectionActionCatalog::jobType($action));
            $this->assertSame($permission, ProtectionActionCatalog::permission($action));
            $this->assertSame($approval, ProtectionActionCatalog::requiresApproval($action, 'human'), $action);
            $this->assertTrue(ProtectionActionCatalog::disablesAutoRetry($jobType), 'never retried automatically: '.$action);
        }
        $this->assertTrue((bool) ProtectionActionCatalog::definition('native_uninstall')['reason_required']);
        $this->assertSame(ProtectionActionCatalog::NATIVE_ACTIONS, array_keys($expected));
    }

    public function test_the_api_requires_the_catalog_permission_per_action(): void
    {
        $device = $this->deviceWithEngine();
        $operator = $this->makeUser(['protection.view', 'protection.operate']);

        $this->postJson('/api/v1/protection/commands', ['action' => 'native_preflight', 'targets' => ['device_ids' => [$device->id]]], $this->bearer($operator))->assertSuccessful();
        $this->postJson('/api/v1/protection/commands', ['action' => 'native_install', 'targets' => ['device_ids' => [$device->id]], 'params' => ['mode' => 'convert']], $this->bearer($operator))->assertForbidden();
        $this->postJson('/api/v1/protection/commands', ['action' => 'native_uninstall', 'targets' => ['device_ids' => [$device->id]], 'reason' => 'Removing lab PC'], $this->bearer($operator))->assertForbidden();
    }

    public function test_preflight_creates_a_job_with_an_empty_payload_and_needs_no_approval(): void
    {
        $device = $this->deviceWithEngine();

        $result = $this->service()->submit(new CommandSubmission(action: 'native_preflight', deviceIds: [$device->id]));

        $this->assertFalse($result->pendingApproval());
        $command = $result->commands[0];
        $this->assertSame('queued', $command->status);
        $job = DmsJob::query()->findOrFail($command->job_id);
        $this->assertSame('protection_native_preflight', $job->job_type);
        $this->assertSame(['command_id' => $command->id], $job->payload);
    }

    public function test_boot_once_validates_the_target_and_only_sends_a_restart_when_asked(): void
    {
        $device = $this->vhdxDevice();

        $plain = $this->service()->submit(new CommandSubmission(action: 'native_boot_once', params: ['target' => 'service-os'], deviceIds: [$device->id]))->commands[0];
        $payload = DmsJob::query()->findOrFail($plain->job_id)->payload;
        $this->assertSame(['target' => 'service-os', 'command_id' => $plain->id], $payload);

        $withRestart = $this->service()->submit(new CommandSubmission(action: 'native_boot_once', params: ['target' => 'service-os', 'restart' => ['when' => 'now', 'delay_seconds' => 30, 'message' => 'Recovery boot']], deviceIds: [$device->id]))->commands[0];
        $this->assertSame('now', DmsJob::query()->findOrFail($withRestart->job_id)->payload['restart']['when']);

        $this->expectValidation('params.target', fn () => $this->service()->submit(new CommandSubmission(action: 'native_boot_once', params: ['target' => 'windows'], deviceIds: [$device->id])));
        $this->expectValidation('params.target', fn () => $this->service()->submit(new CommandSubmission(action: 'native_boot_once', params: [], deviceIds: [$device->id])));
    }

    // ------------------------------------------------------------------------------------------------
    // Validation of native_install
    // ------------------------------------------------------------------------------------------------

    public function test_install_params_are_validated(): void
    {
        $device = $this->deviceWithEngine();
        $try = fn (array $params) => fn () => $this->install($device, $params);

        $this->expectValidation('params.mode', $try([]));
        $this->expectValidation('params.mode', $try(['mode' => 'wipe']));
        $this->expectValidation('params.image', $try(['mode' => 'image']));
        $this->expectValidation('params.image', $try(['mode' => 'convert', 'image' => ['url' => 'https://lab/x.wim', 'sha256' => self::SHA, 'index' => 1]]));
        $this->expectValidation('params.image.url', $try(['mode' => 'image', 'image' => ['url' => 'ftp://lab/x.wim', 'sha256' => self::SHA, 'index' => 1]]));
        $this->expectValidation('params.image.url', $try(['mode' => 'image', 'image' => ['url' => 'http://localhost/x.wim', 'sha256' => self::SHA, 'index' => 1]]));
        $this->expectValidation('params.image.sha256', $try(['mode' => 'image', 'image' => ['url' => 'https://lab/x.wim', 'sha256' => 'abc', 'index' => 1]]));
        $this->expectValidation('params.image.index', $try(['mode' => 'image', 'image' => ['url' => 'https://lab/x.wim', 'sha256' => self::SHA, 'index' => 0]]));
        $this->expectValidation('params.fixed_vhdx', $try(['mode' => 'convert', 'fixed_vhdx' => 'yes']));
        $this->expectValidation('params.restart.when', $try(['mode' => 'convert', 'restart' => ['when' => 'later']]));
    }

    public function test_uninstall_requires_a_reason(): void
    {
        $device = $this->vhdxDevice();

        $this->expectValidation('reason', fn () => $this->service()->submit(new CommandSubmission(action: 'native_uninstall', deviceIds: [$device->id])));
    }

    // ------------------------------------------------------------------------------------------------
    // Refusal rules
    // ------------------------------------------------------------------------------------------------

    public function test_install_is_refused_without_a_preflight_result(): void
    {
        $device = $this->deviceWithEngine();

        $result = $this->install($device);

        $this->assertSame(0, $result->createdCount());
        $this->assertSame('preflight_missing', $result->skipped[0]['code']);
        $this->assertSame(0, ApprovalRequest::query()->count(), 'a refused install does not even ask for an approval');
    }

    public function test_install_is_refused_when_the_last_preflight_failed_or_could_not_run(): void
    {
        $failing = $this->deviceWithEngine();
        $this->preflight($failing, ['checks' => [['id' => 'bitlocker', 'status' => 'fail', 'detail' => 'BitLocker is on for C:. Turn it off first.']], 'can_convert' => false]);
        $result = $this->install($failing);
        $this->assertSame('preflight_failed', $result->skipped[0]['code']);
        $this->assertStringContainsString('BitLocker is on for C:', $result->skipped[0]['reason']);

        // A device that says "can convert" next to a failed check is not believed.
        $lying = $this->deviceWithEngine();
        $this->preflight($lying, ['checks' => [['id' => 'bitlocker', 'status' => 'fail', 'detail' => 'On.']], 'can_convert' => true]);
        $this->assertSame('preflight_failed', $this->install($lying)->skipped[0]['code']);

        $crashed = $this->deviceWithEngine();
        $this->preflight($crashed, ['error_code' => 'engine_unavailable'], 'failed');
        $this->assertSame('preflight_failed', $this->install($crashed)->skipped[0]['code']);

        $empty = $this->deviceWithEngine();
        $this->preflight($empty, ['message' => 'ok']);
        $this->assertSame('preflight_failed', $this->install($empty)->skipped[0]['code'], 'a success without checks proves nothing');
    }

    public function test_install_is_refused_when_the_preflight_is_stale(): void
    {
        $device = $this->deviceWithEngine();
        $this->preflight($device, $this->passingChecks());
        $this->assertSame(1, $this->install($device)->createdCount());

        $other = $this->deviceWithEngine();
        $this->preflight($other, $this->passingChecks());
        $this->travel(NativeInstallFacts::PREFLIGHT_MAX_AGE_HOURS + 1)->hours();

        $this->assertSame('preflight_stale', $this->install($other)->skipped[0]['code']);
    }

    public function test_install_is_refused_when_a_vhdx_layout_is_already_reported(): void
    {
        $device = $this->vhdxDevice();
        $this->preflight($device, $this->passingChecks());

        $result = $this->install($device);

        $this->assertSame(0, $result->createdCount());
        $this->assertSame('native_layout_present', $result->skipped[0]['code']);
    }

    public function test_a_provider_list_entry_alone_is_not_a_layout(): void
    {
        $device = $this->deviceWithEngine(['providers' => [['id' => 'vhdx', 'available' => false, 'reason' => 'boot_environment_not_ready', 'details' => ['implemented' => true, 'native_boot' => false]]]]);
        $this->preflight($device, $this->passingChecks());

        $this->assertSame(1, $this->install($device)->createdCount());
    }

    public function test_install_is_refused_on_an_engine_older_than_the_drive_letter_fix(): void
    {
        // E-lab-5: engines before 0.6.3 booted the protected Windows as D:; 0.6.3 failed every offline read-back. Before that they booted the protected Windows as D: and the PC looped at sign-in.
        foreach (['0.5.3', '0.6.2-preview', '0.6.3-preview', '0.6.4-preview', null] as $version) {
            $device = $this->deviceWithEngine(['engine_version' => $version]);
            $this->preflight($device, $this->passingChecks());

            $result = $this->install($device, ['mode' => 'convert']);

            $this->assertSame(0, $result->createdCount(), 'engine '.($version ?? 'unknown'));
            $this->assertSame('native_engine_outdated', $result->skipped[0]['code']);
        }

        $this->assertTrue(NativeInstallFacts::engineCanInstall('0.6.5-preview'));
        $this->assertTrue(NativeInstallFacts::engineCanInstall('0.7.0'));
        $this->assertFalse(NativeInstallFacts::engineCanInstall('0.6.4'));
    }

    public function test_a_second_install_with_other_params_is_refused_while_one_is_open(): void
    {
        $device = $this->deviceWithEngine();
        $this->preflight($device, $this->passingChecks());

        $first = $this->install($device, ['mode' => 'convert']);
        $this->assertSame(1, $first->createdCount());
        $second = $this->install($device, ['mode' => 'convert', 'fixed_vhdx' => true]);

        $this->assertSame(0, $second->createdCount());
        $this->assertSame('native_install_in_progress', $second->skipped[0]['code']);
    }

    public function test_uninstall_and_recovery_boot_need_a_reported_layout(): void
    {
        $device = $this->deviceWithEngine();

        $uninstall = $this->service()->submit(new CommandSubmission(action: 'native_uninstall', deviceIds: [$device->id], reason: 'Removing lab PC'));
        $boot = $this->service()->submit(new CommandSubmission(action: 'native_boot_once', params: ['target' => 'service-os'], deviceIds: [$device->id]));

        $this->assertSame('native_layout_missing', $uninstall->skipped[0]['code']);
        $this->assertSame('native_layout_missing', $boot->skipped[0]['code']);
        $this->assertSame(0, ProtectionCommand::query()->count());
    }

    public function test_devices_without_the_engine_are_skipped(): void
    {
        $device = $this->deviceWithEngine(['engine_installed' => false, 'engine_version' => null]);

        $this->assertSame('engine_not_installed', $this->service()->submit(new CommandSubmission(action: 'native_preflight', deviceIds: [$device->id]))->skipped[0]['code']);
    }

    // ------------------------------------------------------------------------------------------------
    // Password confirmation (no second person), payloads, idempotency, audit
    // ------------------------------------------------------------------------------------------------

    public function test_an_unconfirmed_install_waits_for_approval_then_sends_the_design_payload(): void
    {
        $device = $this->deviceWithEngine();
        $this->preflight($device, $this->passingChecks());
        $requester = $this->makeUser(['protection.view', 'protection.manage']);

        $params = ['mode' => 'image', 'fixed_vhdx' => true, 'image' => ['url' => 'https://lab.example/images/win11.wim', 'sha256' => strtoupper(self::SHA), 'index' => 3], 'restart' => ['when' => 'if_no_users', 'delay_seconds' => 120, 'message' => 'Installing']];
        $result = $this->install($device, $params, $requester->id);

        $this->assertTrue($result->pendingApproval());
        $command = $result->commands[0];
        $this->assertSame('pending_approval', $command->status);
        $this->assertSame(0, DmsJob::query()->where('job_type', 'protection_native_install')->count(), 'no job before the approval');
        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail();
        $this->assertSame('protection.manage', $approval->required_role);
        $this->assertSame('critical', $approval->risk_level);

        // The approver needs the permission the action needs.
        try {
            $this->service()->approve($approval, $this->makeUser(['protection.view', 'protection.operate']));
            $this->fail('approval needs protection.manage');
        } catch (ProtectionException $e) {
            $this->assertSame(403, $e->status);
        }

        // The requester may approve their own request (there is no second-person rule).
        $this->service()->approve($approval, $requester, 'Lab PC 7, backup verified');

        $command->refresh();
        $this->assertSame('queued', $command->status);
        $job = DmsJob::query()->findOrFail($command->job_id);
        $this->assertSame('protection_native_install', $job->job_type);
        $this->assertSame([
            'mode' => 'image',
            'fixed_vhdx' => true,
            'restart' => ['when' => 'if_no_users', 'delay_seconds' => 120, 'message' => 'Installing'],
            'image' => ['url' => 'https://lab.example/images/win11.wim', 'sha256' => self::SHA, 'index' => 3],
            'command_id' => $command->id,
        ], $job->payload);
        $this->assertDatabaseHas('audit_logs', ['action' => 'protection.command.approved']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'protection.command.create', 'entity_id' => $command->id]);
    }

    public function test_the_convert_payload_has_no_image(): void
    {
        $device = $this->deviceWithEngine();
        $this->preflight($device, $this->passingChecks());
        $requester = $this->makeUser(['protection.manage']);
        $this->install($device, ['mode' => 'convert'], $requester->id);
        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail();

        $command = $this->service()->approve($approval, $this->makeUser(['protection.manage']))[0];

        $payload = DmsJob::query()->findOrFail($command->job_id)->payload;
        $this->assertSame('convert', $payload['mode']);
        $this->assertFalse($payload['fixed_vhdx']);
        $this->assertArrayNotHasKey('image', $payload);
        $this->assertSame(['when' => 'none', 'delay_seconds' => 0, 'message' => ''], $payload['restart']);
    }

    public function test_a_preflight_that_became_stale_before_the_approval_fails_the_command_and_creates_no_job(): void
    {
        $device = $this->deviceWithEngine();
        $this->preflight($device, $this->passingChecks());
        $this->install($device, ['mode' => 'convert'], $this->makeUser(['protection.manage'])->id);
        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail();

        $this->travel(NativeInstallFacts::PREFLIGHT_MAX_AGE_HOURS + 1)->hours();
        $approval->forceFill(['expires_at' => now()->addHour()])->save();
        $released = $this->service()->approve($approval, $this->makeUser(['protection.manage']));

        $this->assertSame('failed', $released[0]->status);
        $this->assertSame('preflight_stale', $released[0]->error_code);
        $this->assertSame(0, DmsJob::query()->where('job_type', 'protection_native_install')->count());
    }

    public function test_an_unconfirmed_uninstall_waits_for_approval_and_the_requester_may_approve_it(): void
    {
        $device = $this->vhdxDevice();
        $requester = $this->makeUser(['protection.manage']);

        $result = $this->service()->submit(new CommandSubmission(action: 'native_uninstall', deviceIds: [$device->id], reason: 'Lab PC returns to class use', requestedBy: $requester->id));

        $this->assertTrue($result->pendingApproval());
        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail();
        $this->assertSame(0, DmsJob::query()->count());

        $command = $this->service()->approve($approval, $requester)[0];

        $this->assertSame('queued', $command->status);
        $this->assertSame('protection_native_uninstall', DmsJob::query()->findOrFail($command->job_id)->job_type);
    }

    public function test_a_password_confirmed_install_and_uninstall_run_at_once(): void
    {
        $device = $this->deviceWithEngine();
        $this->preflight($device, $this->passingChecks());
        $admin = $this->makeUser(['protection.view', 'protection.manage']);

        $install = $this->service()->submit(new CommandSubmission(action: 'native_install', params: ['mode' => 'convert'], deviceIds: [$device->id], requestedBy: $admin->id, confirmedBy: $admin));

        $this->assertFalse($install->pendingApproval());
        $this->assertSame('queued', $install->commands[0]->status);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'protection_native_install')->count());
        $this->assertSame('approved', ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail()->status);

        $vhdx = $this->vhdxDevice();
        $uninstall = $this->service()->submit(new CommandSubmission(action: 'native_uninstall', deviceIds: [$vhdx->id], reason: 'Lab PC returns to class use', requestedBy: $admin->id, confirmedBy: $admin));

        $this->assertSame('queued', $uninstall->commands[0]->status);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'protection_native_uninstall')->count());
    }

    public function test_a_single_administrator_approves_their_own_pending_install(): void
    {
        $device = $this->deviceWithEngine();
        $this->preflight($device, $this->passingChecks());
        $admin = $this->makeUser(['protection.view', 'protection.manage']);

        $result = $this->install($device, ['mode' => 'convert'], $admin->id);
        $this->assertTrue($result->pendingApproval(), 'an unconfirmed install waits for an explicit decision');
        $this->assertSame(0, DmsJob::query()->where('job_type', 'protection_native_install')->count());

        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail();
        $this->assertSame('critical', $approval->risk_level);
        $command = $this->service()->approve($approval, $admin, 'Spare lab PC, backup taken')[0];

        $this->assertSame('queued', $command->status);
        $this->assertSame('protection_native_install', DmsJob::query()->findOrFail($command->job_id)->job_type);
        $this->assertSame('approved', $approval->fresh()->status);
    }

    public function test_uninstall_job_payload_is_the_reason_after_it_is_approved(): void
    {
        $device = $this->vhdxDevice();
        $this->service()->submit(new CommandSubmission(action: 'native_uninstall', deviceIds: [$device->id], reason: 'Lab PC returns to class use', requestedBy: $this->makeUser(['protection.manage'])->id));
        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail();

        $command = $this->service()->approve($approval, $this->makeUser(['protection.manage']))[0];

        $this->assertSame(['reason' => 'Lab PC returns to class use', 'command_id' => $command->id], DmsJob::query()->findOrFail($command->job_id)->payload);
    }

    public function test_install_is_idempotent_per_key_and_per_identical_open_request(): void
    {
        $device = $this->deviceWithEngine();
        $this->preflight($device, $this->passingChecks());
        $user = $this->makeUser(['protection.manage'])->id;

        $first = $this->install($device, ['mode' => 'convert'], $user, ['key' => 'native-install-1']);
        $replay = $this->install($device, ['mode' => 'convert'], $user, ['key' => 'native-install-1']);

        $this->assertSame(1, $first->createdCount());
        $this->assertSame(0, $replay->createdCount());
        $this->assertSame($first->commands[0]->id, $replay->commands[0]->id);
        $this->assertSame(1, ProtectionCommand::query()->where('action', 'native_install')->count());

        // Other params while the first install is open: refused with its own code.
        $other = $this->install($device, ['mode' => 'convert', 'fixed_vhdx' => true], $user, ['key' => 'native-install-1']);
        $this->assertSame('native_install_in_progress', $other->skipped[0]['code']);
        $this->assertSame(1, ProtectionCommand::query()->where('action', 'native_install')->count());
    }

    public function test_waves_spread_delivery_and_must_be_given_together(): void
    {
        $devices = [];
        for ($i = 0; $i < 5; $i++) {
            $devices[] = $d = $this->deviceWithEngine();
            $this->preflight($d, $this->passingChecks());
        }
        $submission = fn (?int $size, ?int $gap) => new CommandSubmission(
            action: 'native_install', params: ['mode' => 'convert'], deviceIds: array_map(fn ($d) => $d->id, $devices),
            requestedBy: $this->makeUser(['protection.manage'])->id, waveSize: $size, waveGapMinutes: $gap,
        );

        $this->expectValidation('wave_size', fn () => $this->service()->submit($submission(2, null)));

        $result = $this->service()->submit($submission(2, 30));
        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail();
        $this->service()->approve($approval, $this->makeUser(['protection.manage']));

        $delays = [];
        foreach (ProtectionCommand::query()->where('batch_id', $result->batchId)->get() as $command) {
            $run = JobRun::query()->findOrFail($command->fresh()->job_run_id);
            $delays[] = $run->next_retry_at === null ? 0 : (int) round(now()->diffInSeconds($run->next_retry_at, false) / 60);
        }
        sort($delays);
        $this->assertEqualsWithDelta([0, 0, 30, 30, 60], $delays, 1, 'two devices per wave, a wave every 30 minutes');
    }

    // ------------------------------------------------------------------------------------------------
    // Pre-flight storage, progress persistence and outcome
    // ------------------------------------------------------------------------------------------------

    public function test_the_preflight_result_is_stored_typed_and_bounded(): void
    {
        $device = $this->deviceWithEngine();
        $command = $this->preflight($device, [
            'checks' => array_merge($this->passingChecks()['checks'], [['id' => 'weird', 'status' => 'maybe', 'detail' => 'dropped'], ['id' => 'long', 'status' => 'pass', 'detail' => str_repeat('x', 900)]]),
            'can_convert' => true,
            'estimate' => ['temp_mb' => 22000, 'minutes' => 35, 'junk' => 1],
        ]);

        $native = $command->result_summary['native'];
        $this->assertSame(['edition', 'bitlocker', 'fast_startup', 'long'], array_column($native['checks'], 'id'));
        $this->assertSame(400, mb_strlen($native['checks'][3]['detail']));
        $this->assertTrue($native['can_convert']);
        $this->assertSame(['temp_mb' => 22000, 'minutes' => 35], $native['estimate']);

        $facts = NativeInstallFacts::preflight($device->id);
        $this->assertSame('passed', $facts['state']);
        $this->assertSame(['pass' => 3, 'warn' => 1, 'fail' => 0], $facts['counts']);
    }

    public function test_install_progress_events_are_persisted_and_the_facts_show_phase_percent_and_outcome(): void
    {
        $device = $this->deviceWithEngine();
        $this->preflight($device, $this->passingChecks());
        $requester = $this->makeUser(['protection.manage']);
        $this->install($device, ['mode' => 'convert'], $requester->id);
        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail();

        $facts = NativeInstallFacts::forDevice($device);
        $this->assertSame('awaiting_approval', $facts['install']['state']);
        $this->assertFalse($facts['can_install']);

        $command = $this->service()->approve($approval, $this->makeUser(['protection.manage']))[0];
        $this->assertSame('queued', NativeInstallFacts::forDevice($device)['install']['state']);

        $this->postCheckin($device)->assertOk();
        $this->postJson('/api/v1/device/job-ack', ['job_run_id' => $command->job_run_id, 'device_id' => $device->id])->assertOk();
        $this->assertSame('running', NativeInstallFacts::forDevice($device)['install']['state']);

        // Progress arrives as engine events (here with the job result, the same ingestion as a check-in).
        $progress = fn (string $phase, int $percent, string $at) => ['id' => (string) Str::uuid(), 'type' => 'native_install_progress', 'severity' => 'info', 'occurred_at' => $at, 'details' => ['phase' => $phase, 'percent' => $percent]];
        $this->postCheckin($device, $this->protectionReport(['events' => [
            $progress('capture', 20, now()->addSeconds(5)->toIso8601String()),
            $progress('apply', 55, now()->addSeconds(30)->toIso8601String()),
        ]]))->assertOk();

        $facts = NativeInstallFacts::forDevice($device);
        $this->assertSame('apply', $facts['install']['phase']);
        $this->assertSame(55, $facts['install']['percent']);
        $this->assertSame('Writing Windows into the protected disk', $facts['install']['phase_label']);
        $this->assertTrue($facts['active']);

        // A running job result may carry the progress too; the newer engine event wins while it exists.
        $this->postJson('/api/v1/device/job-result', [
            'job_run_id' => $command->job_run_id, 'device_id' => $device->id, 'status' => 'running',
            'result_payload' => ['phase' => 'provision', 'percent' => 80],
        ])->assertOk();
        $this->assertSame('running', $command->fresh()->status);
        $this->assertSame(80, $command->fresh()->result_summary['native']['progress']['percent']);

        $this->postJson('/api/v1/device/job-result', [
            'job_run_id' => $command->job_run_id, 'device_id' => $device->id, 'status' => 'success', 'exit_code' => 0,
            'result_payload' => ['restart_scheduled' => true],
        ])->assertOk();

        $facts = NativeInstallFacts::forDevice($device);
        $this->assertSame('succeeded', $facts['install']['state']);
        $this->assertSame(100, $facts['install']['percent']);
        $this->assertSame('done', $facts['install']['phase']);
        $this->assertTrue($facts['install']['restart_scheduled']);
        $this->assertFalse($facts['active']);
    }

    public function test_a_failed_install_keeps_its_error_code_and_is_not_retried(): void
    {
        $device = $this->deviceWithEngine();
        $this->preflight($device, $this->passingChecks());
        $this->install($device, ['mode' => 'convert'], $this->makeUser(['protection.manage'])->id);
        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail();
        $command = $this->service()->approve($approval, $this->makeUser(['protection.manage']))[0];
        $this->postCheckin($device)->assertOk();

        $this->postJson('/api/v1/device/job-result', [
            'job_run_id' => $command->job_run_id, 'device_id' => $device->id, 'status' => 'failed', 'exit_code' => 1,
            'result_payload' => ['error_code' => 'state_conflict', 'message' => 'BitLocker is on for C:.', 'details' => ['reason' => 'bitlocker_host']],
        ])->assertOk();

        $command->refresh();
        $this->assertSame('failed', $command->status);
        $this->assertSame('state_conflict', $command->error_code);
        $this->assertSame('failed', JobRun::query()->findOrFail($command->job_run_id)->status, 'no automatic retry of a conversion');
        $facts = NativeInstallFacts::forDevice($device);
        $this->assertSame('failed', $facts['install']['state']);
        $this->assertSame('BitLocker is on for C:.', $facts['install']['message']);
    }

    public function test_progress_values_are_sanitised(): void
    {
        $this->assertNull(NativeInstallFacts::sanitizeProgress(['percent' => 10]));
        $this->assertNull(NativeInstallFacts::sanitizeProgress(['phase' => 'Bad Phase!', 'percent' => 10]));
        $this->assertSame(100, NativeInstallFacts::sanitizeProgress(['phase' => 'apply', 'percent' => 250])['percent']);
        $this->assertSame(0, NativeInstallFacts::sanitizeProgress(['phase' => 'apply', 'percent' => -5])['percent']);
        $this->assertNull(NativeInstallFacts::sanitizeProgress(['phase' => 'apply', 'percent' => 'lots'])['percent']);
    }

    public function test_the_device_detail_api_carries_the_native_facts_for_polling(): void
    {
        $device = $this->deviceWithEngine();
        $this->preflight($device, $this->passingChecks());
        $viewer = $this->makeUser(['protection.view']);

        $json = $this->getJson('/api/v1/protection/devices/'.$device->id, $this->bearer($viewer))->assertOk()->json('native');

        $this->assertFalse($json['layout_present']);
        $this->assertSame('passed', $json['preflight']['state']);
        $this->assertTrue($json['can_install']);
        $this->assertNull($json['install']);
    }

    // ------------------------------------------------------------------------------------------------
    // AI guardrails
    // ------------------------------------------------------------------------------------------------

    public function test_the_api_accepts_waves_and_needs_the_password_for_an_install(): void
    {
        $device = $this->deviceWithEngine();
        $this->preflight($device, $this->passingChecks());
        $manager = $this->makeUser(['protection.view', 'protection.manage']);
        $body = ['action' => 'native_install', 'targets' => ['device_ids' => [$device->id]], 'params' => ['mode' => 'convert']];

        $this->postJson('/api/v1/protection/commands', $body + ['wave_size' => 2], $this->bearer($manager))->assertStatus(422);

        $this->postJson('/api/v1/protection/commands', $body + ['wave_size' => 2, 'wave_gap_minutes' => 30], $this->bearer($manager))->assertStatus(422)->assertJsonStructure(['errors' => ['confirm_password']]);
        $this->postJson('/api/v1/protection/commands', $body + ['wave_size' => 2, 'wave_gap_minutes' => 30, 'confirm_password' => 'nope'], $this->bearer($manager))->assertStatus(422);
        $this->assertSame(0, ProtectionCommand::query()->where('action', 'native_install')->count());

        $body['confirm_password'] = 'password';
        $response = $this->postJson('/api/v1/protection/commands', $body + ['wave_size' => 2, 'wave_gap_minutes' => 30], $this->bearer($manager))->assertStatus(201);
        $this->assertSame('queued', $response->json('commands.0.status'));
        $this->assertSame(['wave_size' => 2, 'wave_gap_minutes' => 30], collect(ProtectionCommand::query()->firstWhere('action', 'native_install')->target_scope['delivery'])->only(['wave_size', 'wave_gap_minutes'])->all());

        // Same request, nothing new; without a pre-flight the API says why nothing was created.
        $other = $this->deviceWithEngine();
        $refused = $this->postJson('/api/v1/protection/commands', ['targets' => ['device_ids' => [$other->id]]] + $body, $this->bearer($manager))->assertOk();
        $this->assertSame('preflight_missing', $refused->json('skipped.0.code'));
    }

    public function test_the_native_actions_are_human_only_and_reserved_against_ai_and_the_generic_job_paths(): void
    {
        $keys = array_keys(app(ActionCatalog::class)->all());
        foreach (ProtectionActionCatalog::NATIVE_ACTIONS as $action) {
            $this->assertContains($action, ProtectionAiActions::HUMAN_ONLY_MODULE_ACTIONS);
            foreach ([$action, 'protection_'.$action] as $key) {
                $this->assertNotContains($key, $keys, $key);
                $this->assertFalse(ProtectionAiActions::isVetted($key), $key);
                $this->assertTrue(ProtectionAiActions::isReservedButNotVetted($key), $key);
            }
            $this->assertNotNull(ProtectionJobGuard::violation(ProtectionActionCatalog::jobType($action), []), $action);
        }
        foreach (['vhdx_boot_once', 'native_install', 'boot_once'] as $key) {
            $this->assertTrue(ProtectionAiActions::isReservedButNotVetted($key), $key);
        }
        $this->assertSame('protection_tooling_reserved', ProtectionJobGuard::violation('run_command', ['script' => 'dmsfreeze vhdx convert --fixed'])['code']);
    }

    public function test_ai_origin_native_commands_are_approval_gated_but_the_admin_job_api_refuses_the_job_types(): void
    {
        foreach (ProtectionActionCatalog::NATIVE_ACTIONS as $action) {
            $this->assertTrue(ProtectionActionCatalog::requiresApproval($action, 'ai'), $action);
        }

        $admin = $this->makeSuperAdmin();
        $this->postJson('/api/v1/admin/jobs', ['job_type' => 'protection_native_install', 'target_type' => 'device', 'target_id' => $this->makeDevice()->id, 'payload' => ['mode' => 'convert']], $this->bearer($admin))
            ->assertForbidden()->assertJsonPath('code', 'protection_job_type_reserved');
    }

    // ------------------------------------------------------------------------------------------------

    private function expectValidation(string $field, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected a validation error for '.$field);
        } catch (ProtectionException $e) {
            $this->assertArrayHasKey($field, $e->errors, $field.' in '.json_encode(array_keys($e->errors)));
        }
    }
}
