<?php

namespace Tests\Feature\Protection;

use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\ProtectionCommand;
use App\Services\Protection\ProtectionActionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class ProtectionCommandApiTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function operator(): array
    {
        return $this->bearer($this->makeUser(['protection.operate', 'protection.view']));
    }

    private function freezeBody(array $deviceIds, array $overrides = []): array
    {
        return array_merge([
            'action' => 'set_mode',
            'params' => ['mode' => 'frozen', 'restart' => ['when' => 'if_no_users', 'delay_seconds' => 300, 'message' => 'Restarting to freeze']],
            'targets' => ['device_ids' => $deviceIds],
            'reason' => 'Start of term',
        ], $overrides);
    }

    // ------------------------------------------------------------------------------------------------
    // Creating commands
    // ------------------------------------------------------------------------------------------------

    public function test_an_operator_creates_a_bulk_command_for_many_devices(): void
    {
        $devices = [$this->makeDevice(), $this->makeDevice(), $this->makeDevice()];
        $user = $this->makeUser(['protection.operate']);

        $response = $this->postJson('/api/v1/protection/commands', $this->freezeBody(array_map(fn ($d) => $d->id, $devices)), $this->bearer($user));

        $response->assertStatus(201);
        $response->assertJsonPath('status', 'queued');
        $response->assertJsonPath('summary', ['requested' => 3, 'created' => 3, 'duplicates' => 0, 'skipped' => 0]);
        $this->assertCount(3, $response->json('commands'));
        $batchId = $response->json('batch_id');
        $this->assertTrue(Str::isUuid($batchId));

        $first = $response->json('commands.0');
        $this->assertSame('set_mode', $first['action']);
        $this->assertSame('protection_set_mode', $first['job_type']);
        $this->assertSame('queued', $first['status']);
        $this->assertSame($user->id, $first['requested_by']);
        $this->assertSame('human', $first['origin']);
        $this->assertSame('Start of term', $first['reason']);
        $this->assertNotNull($first['expires_at']);
        $this->assertNotEmpty($first['hostname']);
        $this->assertFalse($first['duplicate']);

        $job = DmsJob::query()->findOrFail($first['job_id']);
        $this->assertSame(['when' => 'if_no_users', 'delay_seconds' => 300, 'message' => 'Restarting to freeze'], $job->payload['restart']);
        $this->assertSame($first['id'], $job->payload['command_id']);
        $this->assertSame('pending', JobRun::query()->findOrFail($first['job_run_id'])->status);
        $this->assertSame(3, AuditLog::query()->where('action', 'protection.command.create')->where('actor_user_id', $user->id)->count());
    }

    public function test_commands_can_target_groups_and_all_devices(): void
    {
        $in = $this->makeDevice();
        $this->makeDevice();
        $group = $this->makeGroup([$in->id]);
        $headers = $this->operator();

        $byGroup = $this->postJson('/api/v1/protection/commands', ['action' => 'status', 'targets' => ['group_ids' => [$group->id]]], $headers);
        $byGroup->assertStatus(201)->assertJsonPath('summary.created', 1);

        $all = $this->postJson('/api/v1/protection/commands', ['action' => 'notify', 'params' => ['title' => 'Hi', 'message' => 'Closing in 10 minutes'], 'targets' => ['all' => true]], $headers);
        $all->assertStatus(201)->assertJsonPath('summary.created', 2);
    }

    public function test_the_idempotency_key_header_replays_instead_of_duplicating(): void
    {
        $devices = [$this->makeDevice(), $this->makeDevice()];
        $headers = $this->operator() + ['Idempotency-Key' => 'ui-submit-42'];
        $body = $this->freezeBody(array_map(fn ($d) => $d->id, $devices));

        $first = $this->postJson('/api/v1/protection/commands', $body, $headers)->assertStatus(201);
        $replay = $this->postJson('/api/v1/protection/commands', $body, $headers);

        $replay->assertStatus(200);
        $replay->assertJsonPath('status', 'unchanged');
        $replay->assertJsonPath('summary.created', 0);
        $replay->assertJsonPath('summary.duplicates', 2);
        $this->assertTrue($replay->json('commands.0.duplicate'));
        $this->assertEqualsCanonicalizing(array_column($first->json('commands'), 'id'), array_column($replay->json('commands'), 'id'));
        $this->assertSame(2, DmsJob::query()->count());

        // A replay reports the batch the commands really belong to, so a client can still follow it.
        $this->assertSame($first->json('batch_id'), $replay->json('batch_id'));
        $this->getJson('/api/v1/protection/command-batches/'.$replay->json('batch_id'), $this->operator())->assertOk()->assertJsonPath('total', 2);

        // The same key for a different request is refused.
        $conflict = $this->postJson('/api/v1/protection/commands', $this->freezeBody(array_map(fn ($d) => $d->id, $devices), ['params' => ['mode' => 'thawed']]), $headers);
        $conflict->assertStatus(409)->assertJsonPath('code', 'idempotency_key_reused');
    }

    public function test_the_idempotency_key_can_also_be_sent_in_the_body_but_must_not_contradict_the_header(): void
    {
        $device = $this->makeDevice();
        $headers = $this->operator();

        $this->postJson('/api/v1/protection/commands', $this->freezeBody([$device->id], ['idempotency_key' => 'body-key']), $headers)->assertStatus(201);
        $this->postJson('/api/v1/protection/commands', $this->freezeBody([$device->id], ['idempotency_key' => 'body-key']), $headers)->assertStatus(200)->assertJsonPath('summary.duplicates', 1);
        $this->postJson('/api/v1/protection/commands', $this->freezeBody([$device->id], ['idempotency_key' => 'body-key']), $headers + ['Idempotency-Key' => 'other'])->assertStatus(422);
    }

    public function test_identical_pending_requests_return_the_existing_command_and_duplicates_are_flagged(): void
    {
        $device = $this->makeDevice();
        $headers = $this->operator();

        $first = $this->postJson('/api/v1/protection/commands', $this->freezeBody([$device->id]), $headers)->assertStatus(201);
        $second = $this->postJson('/api/v1/protection/commands', $this->freezeBody([$device->id]), $headers)->assertStatus(200);

        $this->assertSame($first->json('commands.0.id'), $second->json('commands.0.id'));
        $this->assertTrue($second->json('commands.0.duplicate'));
        $this->assertSame(1, ProtectionCommand::query()->count());
    }

    public function test_skipped_devices_are_reported_not_silently_dropped(): void
    {
        $with = $this->makeDevice();
        $without = $this->makeDevice();
        DeviceProtectionState::query()->create(['id' => (string) Str::uuid(), 'device_id' => $without->id, 'engine_installed' => false, 'effective_state' => 'unprotected', 'display_status' => 'unprotected']);

        $response = $this->postJson('/api/v1/protection/commands', $this->freezeBody([$with->id, $without->id]), $this->operator());

        $response->assertStatus(201);
        $response->assertJsonPath('summary', ['requested' => 2, 'created' => 1, 'duplicates' => 0, 'skipped' => 1]);
        $response->assertJsonPath('skipped.0.device_id', $without->id);
        $response->assertJsonPath('skipped.0.code', 'engine_not_installed');
    }

    public function test_a_request_that_creates_nothing_never_reports_a_batch_id_that_does_not_exist(): void
    {
        $a = $this->makeDevice();
        $b = $this->makeDevice();
        $skippedOnly = $this->makeDevice();
        DeviceProtectionState::query()->create(['id' => (string) Str::uuid(), 'device_id' => $skippedOnly->id, 'engine_installed' => false, 'effective_state' => 'unprotected', 'display_status' => 'unprotected']);
        $headers = $this->operator();

        // Everything skipped: nothing was created, so there is no batch.
        $none = $this->postJson('/api/v1/protection/commands', $this->freezeBody([$skippedOnly->id]), $headers)->assertStatus(200);
        $none->assertJsonPath('status', 'unchanged');
        $none->assertJsonPath('summary.skipped', 1);
        $this->assertNull($none->json('batch_id'));

        // Duplicates that live in two different batches: ambiguous, so no single batch id is claimed.
        $first = $this->postJson('/api/v1/protection/commands', $this->freezeBody([$a->id]), $headers)->assertStatus(201);
        $second = $this->postJson('/api/v1/protection/commands', $this->freezeBody([$b->id]), $headers)->assertStatus(201);
        $this->assertNotSame($first->json('batch_id'), $second->json('batch_id'));
        $both = $this->postJson('/api/v1/protection/commands', $this->freezeBody([$a->id, $b->id]), $headers)->assertStatus(200);
        $both->assertJsonPath('summary.duplicates', 2);
        $this->assertNull($both->json('batch_id'));
        $this->assertEqualsCanonicalizing([$first->json('batch_id'), $second->json('batch_id')], array_column($both->json('commands'), 'batch_id'));

        // New work plus a duplicate: the batch id is the new batch (it holds the created command).
        $c = $this->makeDevice();
        $mixed = $this->postJson('/api/v1/protection/commands', $this->freezeBody([$a->id, $c->id]), $headers)->assertStatus(201);
        $mixed->assertJsonPath('summary.created', 1);
        $this->getJson('/api/v1/protection/command-batches/'.$mixed->json('batch_id'), $headers)->assertOk()->assertJsonPath('total', 1);
    }

    /**
     * @return array<string,array{0:array<string,mixed>,1:string}>
     */
    public static function invalidBodies(): array
    {
        return [
            'no action' => [['targets' => ['all' => true]], 'action'],
            'unknown action' => [['action' => 'format_everything', 'targets' => ['all' => true]], 'action'],
            'no targets' => [['action' => 'status'], 'targets'],
            'empty targets' => [['action' => 'status', 'targets' => []], 'targets'],
            'bad device id' => [['action' => 'status', 'targets' => ['device_ids' => ['not-a-uuid']]], 'targets.device_ids.0'],
            'bad group id' => [['action' => 'status', 'targets' => ['group_ids' => [123]]], 'targets.group_ids.0'],
            'bad mode' => [['action' => 'set_mode', 'params' => ['mode' => 'banana'], 'targets' => ['all' => true]], 'params.mode'],
            'restarts out of range' => [['action' => 'set_mode', 'params' => ['mode' => 'thawed_restarts', 'restarts' => 99], 'targets' => ['all' => true]], 'params.restarts'],
            'delay out of range' => [['action' => 'set_mode', 'params' => ['mode' => 'frozen', 'restart' => ['when' => 'now', 'delay_seconds' => 99999]], 'targets' => ['all' => true]], 'params.restart.delay_seconds'],
            'expiry out of range' => [['action' => 'status', 'targets' => ['all' => true], 'expires_in_minutes' => 0], 'expires_in_minutes'],
            'stagger out of range' => [['action' => 'status', 'targets' => ['all' => true], 'stagger_seconds' => 5000], 'stagger_seconds'],
            'bad base url' => [['action' => 'status', 'targets' => ['all' => true], 'public_base_url' => 'not a url'], 'public_base_url'],
            'reason too long' => [['action' => 'status', 'targets' => ['all' => true], 'reason' => 'x'], 'reason'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidBodies')]
    public function test_invalid_requests_get_the_consistent_error_envelope(array $body, string $errorKey): void
    {
        $this->makeDevice();
        if ($errorKey === 'reason') {
            $body['reason'] = str_repeat('x', 501);
        }

        $response = $this->postJson('/api/v1/protection/commands', $body, $this->bearer($this->makeSuperAdmin()));

        $response->assertStatus(422);
        $response->assertJsonPath('code', 'validation_failed');
        $response->assertJsonStructure(['message', 'code', 'errors']);
        $this->assertArrayHasKey($errorKey, $response->json('errors'), json_encode($response->json('errors')));
        $this->assertSame(0, ProtectionCommand::query()->count());
    }

    public function test_unknown_target_devices_are_a_422_with_the_missing_ids(): void
    {
        $ghost = (string) Str::uuid();

        $response = $this->postJson('/api/v1/protection/commands', ['action' => 'status', 'targets' => ['device_ids' => [$ghost]]], $this->operator());

        $response->assertStatus(422)->assertJsonPath('code', 'unknown_devices')->assertJsonPath('details.device_ids', [$ghost]);
    }

    // ------------------------------------------------------------------------------------------------
    // Permissions per action
    // ------------------------------------------------------------------------------------------------

    public function test_each_action_requires_the_permission_the_contract_assigns_to_it(): void
    {
        $device = $this->makeDevice();
        $release = \App\Models\ProtectionEngineRelease::query()->create(['id' => (string) Str::uuid(), 'version' => '1.0.0', 'channel' => 'stable', 'platform' => 'windows-x64', 'file_name' => 'x.msi', 'artifact_path' => 'protection-engine-releases/x.msi', 'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'status' => 'active']);
        $bodies = [
            'set_mode' => ['action' => 'set_mode', 'params' => ['mode' => 'frozen']],
            'configure' => ['action' => 'configure', 'params' => ['provider' => 'auto']],
            'status' => ['action' => 'status'],
            'diagnostics' => ['action' => 'diagnostics'],
            'maintenance' => ['action' => 'maintenance', 'params' => ['duration_minutes' => 60, 'tasks' => [['type' => 'inventory']]], 'reason' => 'testing'],
            'maintenance_cancel' => ['action' => 'maintenance_cancel', 'params' => ['maintenance_id' => (string) Str::uuid()]],
            'discard_maintenance' => ['action' => 'discard_maintenance', 'reason' => 'update broke the image'],
            'engine_install' => ['action' => 'engine_install', 'params' => ['release_id' => $release->id]],
            'engine_uninstall' => ['action' => 'engine_uninstall', 'reason' => 'decommission'],
            'set_local_password' => ['action' => 'set_local_password'],
            'power' => ['action' => 'power', 'params' => ['action' => 'restart']],
            'notify' => ['action' => 'notify', 'params' => ['title' => 'a', 'message' => 'b']],
            'wake_on_lan' => ['action' => 'wake_on_lan'],
            'native_preflight' => ['action' => 'native_preflight'],
            'native_install' => ['action' => 'native_install', 'params' => ['mode' => 'convert']],
            'native_uninstall' => ['action' => 'native_uninstall', 'reason' => 'decommission'],
            'native_boot_once' => ['action' => 'native_boot_once', 'params' => ['target' => 'service-os']],
        ];
        $required = ProtectionActionCatalog::permissionMap();
        $this->assertSame(array_keys($bodies), array_keys($required), 'every catalog action is covered');

        foreach ($bodies as $action => $body) {
            $body['targets'] = ['device_ids' => [$device->id]];
            foreach (['protection.view', 'protection.operate', 'protection.manage', 'protection.recovery', 'protection.releases'] as $permission) {
                $response = $this->postJson('/api/v1/protection/commands', $body, $this->bearer($this->makeUser([$permission])));
                if ($permission === $required[$action]) {
                    $this->assertNotSame(403, $response->status(), "$action must be allowed for $permission");
                } else {
                    $response->assertStatus(403);
                    $response->assertJsonPath('code', 'forbidden');
                }
            }
        }
        $this->assertSame(0, ProtectionCommand::query()->whereIn('action', ['set_mode', 'status'])->where('origin', '!=', 'human')->count());
    }

    public function test_unauthenticated_and_view_only_users_cannot_create_or_cancel_commands(): void
    {
        $device = $this->makeDevice();

        $this->postJson('/api/v1/protection/commands', $this->freezeBody([$device->id]))->assertStatus(401);
        $this->postJson('/api/v1/protection/commands', $this->freezeBody([$device->id]), $this->bearer($this->makeUser(['protection.view'])))->assertStatus(403);
        $this->assertSame(0, ProtectionCommand::query()->count());

        $created = $this->postJson('/api/v1/protection/commands', $this->freezeBody([$device->id]), $this->operator());
        $commandId = $created->json('commands.0.id');
        $this->postJson("/api/v1/protection/commands/{$commandId}/cancel", [], $this->bearer($this->makeUser(['protection.view'])))->assertStatus(403);
        $this->postJson("/api/v1/protection/commands/{$commandId}/cancel", [], $this->bearer($this->makeUser(['protection.manage'])))->assertStatus(403);
        $this->assertSame('queued', ProtectionCommand::query()->findOrFail($commandId)->status);
    }

    // ------------------------------------------------------------------------------------------------
    // Reading and cancelling
    // ------------------------------------------------------------------------------------------------

    public function test_commands_can_be_listed_filtered_shown_and_cancelled(): void
    {
        $a = $this->makeDevice(['hostname' => 'PC-A']);
        $b = $this->makeDevice(['hostname' => 'PC-B']);
        $operator = $this->operator();
        $first = $this->postJson('/api/v1/protection/commands', $this->freezeBody([$a->id]), $operator)->assertStatus(201);
        $this->postJson('/api/v1/protection/commands', ['action' => 'status', 'targets' => ['device_ids' => [$b->id]]], $operator)->assertStatus(201);
        $commandId = $first->json('commands.0.id');

        $list = $this->getJson('/api/v1/protection/commands', $operator)->assertOk();
        $this->assertSame(2, $list->json('meta.total'));
        $this->assertSame(['status', 'set_mode'], array_column($list->json('data'), 'action'), 'newest first');

        $get = fn (string $query) => array_column($this->getJson('/api/v1/protection/commands?'.$query, $operator)->assertOk()->json('data'), 'action');
        $this->assertSame(['set_mode'], $get('device_id='.$a->id));
        $this->assertSame(['status'], $get('action=status'));
        $this->assertSame(['status', 'set_mode'], $get('status=queued,sent'));
        $this->assertSame([], $get('status=failed'));
        $this->assertSame(['set_mode'], $get('search=PC-A'));
        $this->assertSame(['set_mode'], $get('search='.$commandId));
        $this->assertSame(['set_mode'], $get('batch_id='.$first->json('batch_id')));
        $this->assertSame(['status', 'set_mode'], $get('origin=human'));
        $this->assertSame([], $get('origin=ai'));

        $show = $this->getJson("/api/v1/protection/commands/{$commandId}", $operator)->assertOk();
        $show->assertJsonPath('id', $commandId)->assertJsonPath('hostname', 'PC-A')->assertJsonPath('params.mode', 'frozen');

        $batch = $this->getJson('/api/v1/protection/command-batches/'.$first->json('batch_id'), $operator)->assertOk();
        $batch->assertJsonPath('total', 1)->assertJsonPath('by_status.queued', 1);

        $cancelled = $this->postJson("/api/v1/protection/commands/{$commandId}/cancel", ['reason' => 'Wrong lab'], $operator)->assertOk();
        $cancelled->assertJsonPath('command.status', 'cancelled')->assertJsonPath('command.error_code', 'cancelled');
        $this->postJson("/api/v1/protection/commands/{$commandId}/cancel", [], $operator)->assertStatus(409)->assertJsonPath('code', 'command_not_cancellable');

        $this->getJson('/api/v1/protection/commands/'.Str::uuid(), $operator)->assertStatus(404)->assertJsonPath('code', 'not_found');
        $this->getJson('/api/v1/protection/command-batches/'.Str::uuid(), $operator)->assertStatus(404);
        $this->postJson('/api/v1/protection/commands/'.Str::uuid().'/cancel', [], $operator)->assertStatus(404);
        $this->getJson('/api/v1/protection/commands?status=queued&per_page=0', $operator)->assertStatus(422);
    }

    public function test_the_catalog_tells_the_ui_which_actions_the_caller_may_use(): void
    {
        $response = $this->getJson('/api/v1/protection/commands/catalog', $this->operator())->assertOk();

        $actions = collect($response->json('actions'))->keyBy('action');
        $this->assertCount(count(ProtectionActionCatalog::actions()), $actions);
        $this->assertTrue($actions['discard_maintenance']['requires_approval']);
        $this->assertTrue($actions['discard_maintenance']['reason_required']);
        $this->assertFalse($actions['discard_maintenance']['allowed'], 'needs protection.manage');
        $this->assertTrue($actions['native_install']['requires_approval']);
        $this->assertFalse($actions['native_install']['allowed'], 'needs protection.manage');
        $this->assertTrue($actions['native_preflight']['allowed']);
        $this->assertFalse($actions['native_preflight']['requires_approval']);
        $this->assertTrue($actions['set_mode']['allowed']);
        $this->assertTrue($actions['power']['allowed']);
        $this->assertFalse($actions['configure']['allowed'], 'needs protection.manage');
        $this->assertFalse($actions['engine_install']['allowed'], 'needs protection.releases');
        $this->assertFalse($actions['engine_uninstall']['allowed'], 'needs protection.recovery');
        $this->assertTrue($actions['engine_uninstall']['requires_approval']);
        $this->assertTrue($actions['engine_uninstall']['reason_required']);
        $this->assertFalse($actions['set_mode']['requires_approval']);
        $this->assertSame('protection_set_mode', $actions['set_mode']['job_type']);
        $response->assertJsonPath('limits.restarts', ['min' => 1, 'max' => 50]);
        $response->assertJsonPath('limits.delay_seconds', ['min' => 0, 'max' => 3600]);
        $this->assertContains('thawed_restarts', $response->json('modes'));
        $this->assertNotContains('emergency_recovery', $response->json('modes'));
    }

    // ------------------------------------------------------------------------------------------------
    // Approval gating through the API
    // ------------------------------------------------------------------------------------------------

    /** A request that is still pending (an AI request, or one made before the password confirmation replaced the second person). */
    private function pendingUninstall(\App\Models\Device $device, ?\App\Models\User $requester = null): string
    {
        $result = app(\App\Services\Protection\ProtectionCommandService::class)->submit(new \App\Services\Protection\CommandSubmission(
            action: 'engine_uninstall', deviceIds: [$device->id], reason: 'Retiring lab 3', requestedBy: $requester?->id,
        ));
        $this->assertTrue($result->pendingApproval());

        return $result->approval->id;
    }

    public function test_engine_uninstall_with_the_admins_own_password_runs_at_once(): void
    {
        $device = $this->makeDevice();
        $admin = $this->makeUser(['protection.recovery']);

        $created = $this->postJson('/api/v1/protection/commands', ['action' => 'engine_uninstall', 'reason' => 'Retiring lab 3', 'confirm_password' => 'password', 'targets' => ['device_ids' => [$device->id]]], $this->bearer($admin));

        $created->assertStatus(201);
        $created->assertJsonPath('status', 'queued');
        $created->assertJsonPath('approval.status', 'approved');
        $created->assertJsonPath('commands.0.status', 'queued');
        $this->assertNotNull($created->json('commands.0.job_id'));
        $this->assertSame('protection_engine_uninstall', DmsJob::query()->firstOrFail()->job_type);
        $this->assertSame('Retiring lab 3', DmsJob::query()->firstOrFail()->payload['reason']);
        $this->assertTrue(\App\Models\AuditLog::query()->where('action', 'protection.engine_uninstall.confirmed')->where('actor_user_id', $admin->id)->exists());
    }

    public function test_engine_uninstall_without_or_with_a_wrong_password_changes_nothing(): void
    {
        $device = $this->makeDevice();
        $admin = $this->makeUser(['protection.recovery']);
        $body = ['action' => 'engine_uninstall', 'reason' => 'Retiring lab 3', 'targets' => ['device_ids' => [$device->id]]];

        $this->postJson('/api/v1/protection/commands', $body, $this->bearer($admin))->assertStatus(422)->assertJsonStructure(['errors' => ['confirm_password']]);
        $this->postJson('/api/v1/protection/commands', $body + ['confirm_password' => 'wrong'], $this->bearer($admin))->assertStatus(422)->assertJsonStructure(['errors' => ['confirm_password']]);

        $this->assertSame(0, ProtectionCommand::query()->count());
        $this->assertSame(0, ApprovalRequest::query()->count());
        $this->assertSame(0, DmsJob::query()->count());
        $this->assertTrue(\App\Models\AuditLog::query()->where('action', 'protection.engine_uninstall.denied')->exists());
    }

    public function test_a_pending_approval_is_decided_with_the_deciders_own_password(): void
    {
        $device = $this->makeDevice();
        $requester = $this->makeUser(['protection.recovery']);
        $approver = $this->makeUser(['protection.recovery']);
        $approvalId = $this->pendingUninstall($device, $requester);

        // The generic approval endpoints must not be able to flip it behind the module's back.
        $generic = $this->makeUser(['remediation.approve']);
        $this->postJson("/api/v1/admin/approvals/{$approvalId}/approve", [], $this->bearer($generic))->assertStatus(409);
        $this->assertSame('pending', ApprovalRequest::query()->findOrFail($approvalId)->status);

        // A user without the permission cannot decide it.
        $this->postJson("/api/v1/protection/approvals/{$approvalId}/approve", ['confirm_password' => 'password'], $this->bearer($this->makeUser(['protection.operate'])))->assertStatus(403);

        // No password or a wrong one: nothing changes.
        $this->postJson("/api/v1/protection/approvals/{$approvalId}/approve", [], $this->bearer($approver))->assertStatus(422)->assertJsonStructure(['errors' => ['confirm_password']]);
        $this->postJson("/api/v1/protection/approvals/{$approvalId}/approve", ['confirm_password' => 'wrong'], $this->bearer($approver))->assertStatus(422);
        $this->assertSame('pending', ApprovalRequest::query()->findOrFail($approvalId)->status);
        $this->assertSame(0, DmsJob::query()->count());

        $approved = $this->postJson("/api/v1/protection/approvals/{$approvalId}/approve", ['note' => 'OK', 'confirm_password' => 'password'], $this->bearer($approver));
        $approved->assertOk();
        $approved->assertJsonPath('approval.status', 'approved')->assertJsonPath('released', 1)->assertJsonPath('commands.0.status', 'queued');
        $this->assertSame('protection_engine_uninstall', DmsJob::query()->firstOrFail()->job_type);

        $this->postJson("/api/v1/protection/approvals/{$approvalId}/approve", ['confirm_password' => 'password'], $this->bearer($approver))->assertStatus(409)->assertJsonPath('code', 'approval_already_decided');
    }

    public function test_rejecting_an_uninstall_creates_no_job(): void
    {
        $device = $this->makeDevice();
        $approvalId = $this->pendingUninstall($device);

        $rejected = $this->postJson("/api/v1/protection/approvals/{$approvalId}/reject", ['note' => 'Not approved'], $this->bearer($this->makeUser(['protection.recovery'])));

        $rejected->assertOk()->assertJsonPath('approval.status', 'rejected')->assertJsonPath('rejected', 1);
        $this->assertSame(0, DmsJob::query()->count());
        $this->assertSame('rejected', ProtectionCommand::query()->firstOrFail()->status);
    }

    public function test_deciding_unknown_or_unrelated_approvals_is_a_404(): void
    {
        $unrelated = ApprovalRequest::query()->create(['id' => (string) Str::uuid(), 'request_type' => 'remediation_plan', 'request_ref_id' => (string) Str::uuid(), 'status' => 'pending']);
        $headers = $this->bearer($this->makeSuperAdmin());

        $this->postJson('/api/v1/protection/approvals/'.Str::uuid().'/approve', [], $headers)->assertStatus(404);
        $this->postJson("/api/v1/protection/approvals/{$unrelated->id}/approve", [], $headers)->assertStatus(404);
        $this->assertSame('pending', $unrelated->fresh()->status);
    }

    public function test_the_requester_may_approve_their_own_pending_request_through_the_api(): void
    {
        $device = $this->makeDevice();
        $requester = $this->makeUser(['protection.recovery', 'protection.manage']);
        $approvalId = $this->pendingUninstall($device, $requester);

        $this->postJson("/api/v1/protection/approvals/{$approvalId}/approve", ['confirm_password' => 'password'], $this->bearer($requester))->assertOk()->assertJsonPath('approval.status', 'approved');
    }

    public function test_the_settings_api_no_longer_has_a_distinct_approver_rule(): void
    {
        $user = $this->makeUser(['protection.manage', 'protection.view']);

        $this->getJson('/api/v1/protection/settings', $this->bearer($user))->assertOk()->assertJsonMissingPath('require_distinct_approver');
        $this->putJson('/api/v1/protection/settings', ['require_distinct_approver' => true], $this->bearer($user))->assertOk()->assertJsonMissingPath('require_distinct_approver');
    }

    public function test_uninstall_requires_a_reason(): void
    {
        $device = $this->makeDevice();

        $this->postJson('/api/v1/protection/commands', ['action' => 'engine_uninstall', 'confirm_password' => 'password', 'targets' => ['device_ids' => [$device->id]]], $this->bearer($this->makeUser(['protection.recovery'])))
            ->assertStatus(422)->assertJsonStructure(['errors' => ['reason']]);
    }
}
