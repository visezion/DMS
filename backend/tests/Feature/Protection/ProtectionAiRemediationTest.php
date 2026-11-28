<?php

namespace Tests\Feature\Protection;

use App\Domain\Autonomy\AutonomousDecisionExecutor;
use App\Domain\Autonomy\AutonomousResponseEngine;
use App\Domain\Remediation\ActionCatalog;
use App\Domain\Remediation\GuardrailService;
use App\Domain\Remediation\ProtectionActionExecutor;
use App\Domain\Remediation\RemediationPlannerService;
use App\Jobs\BuildDeviceIntelligenceJob;
use App\Models\AiRecommendation;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\AutonomousDecision;
use App\Models\ControlPlaneSetting;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\ProtectionCommand;
use App\Models\RemediationAction;
use App\Models\RemediationActionResult;
use App\Models\RemediationPlan;
use App\Models\RiskActionMapping;
use App\Models\User;
use App\Models\AutonomousResponsePolicy;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionCommandService;
use Database\Seeders\AutonomousResponseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CreatesProtectionAiFixtures;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * AI-proposed protection actions end to end: a recommendation becomes a plan, a human approves the plan, the plan
 * executes through ProtectionCommandService with origin "ai" (so the protection module's approval gate and audit apply),
 * and a second human decision releases the job. The autonomous engine only ever recommends them.
 */
class ProtectionAiRemediationTest extends TestCase
{
    use CreatesProtectionAiFixtures;
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function operator(array $permissions = ['protection.operate', 'remediation.plan', 'remediation.approve', 'remediation.execute']): User
    {
        return $this->makeUser($permissions);
    }

    private function recommendation(string $actionType, array $targetScope, bool $approvalRequired = true): AiRecommendation
    {
        return AiRecommendation::query()->create([
            'id' => (string) Str::uuid(),
            'investigation_id' => (string) Str::uuid(),
            'reasoning_summary' => 'Test recommendation',
            'evidence' => [],
            'confidence_score' => 0.9,
            'risk_level' => 'medium',
            'recommended_actions' => [[
                'action_type' => $actionType,
                'target_scope' => $targetScope,
                'arguments' => [],
                'why_this_action' => 'Test',
                'rollback_possible' => false,
                'approval_required' => $approvalRequired,
            ]],
            'why_this_action' => 'Test',
            'rollback_possible' => false,
            'approval_required' => $approvalRequired,
            'status' => 'generated',
        ]);
    }

    private function plan(Device $device, string $actionType, User $actor, bool $approve = true, bool $execute = true): RemediationPlan
    {
        $planner = app(RemediationPlannerService::class);
        $plan = $planner->createPlanFromRecommendation($this->recommendation($actionType, ['type' => 'device', 'id' => $device->id]), $actor);
        if ($approve) {
            $planner->approve($plan, $actor);
        }

        return $execute ? $planner->execute($plan->fresh('actions'), $actor) : $plan->fresh('actions');
    }

    private function unprotectedDevice(string $hostname = 'LAB-GUARD-01'): Device
    {
        $device = $this->makeDevice(['hostname' => $hostname]);
        $this->makeUnprotectedState($device, 600);

        return $device;
    }

    // ------------------------------------------------------------------------------------------------
    // The re-freeze: plan approval, then the protection module's own gate
    // ------------------------------------------------------------------------------------------------

    public function test_an_approved_plan_submits_the_refreeze_as_an_ai_command_that_still_waits_for_the_protection_approval(): void
    {
        $device = $this->unprotectedDevice();
        $operator = $this->operator();

        $plan = $this->plan($device, 'protection_refreeze', $operator);
        $action = $plan->actions->first();

        $command = ProtectionCommand::query()->sole();
        $this->assertSame('ai', $command->origin);
        $this->assertSame('set_mode', $command->action);
        $this->assertSame('protection_set_mode', $command->job_type);
        $this->assertSame($device->id, $command->device_id);
        $this->assertSame('frozen', $command->params['mode']);
        $this->assertSame('none', $command->params['restart']['when'], 'freeze on the next restart: no restart is forced');
        $this->assertSame('pending_approval', $command->status);
        $this->assertSame($operator->id, $command->requested_by);
        $this->assertSame('ai-remediation-'.$action->id, $command->idempotency_key);
        $this->assertStringContainsString('remediation plan '.$plan->id, (string) $command->reason);
        $this->assertNull($command->job_id, 'no job exists until a human decides');

        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->sole();
        $this->assertSame($approval->id, $command->approval_request_id);
        $this->assertSame('protection.operate', $approval->required_role);
        $this->assertSame('pending', $approval->status);
        $this->assertStringContainsString('automated assistant', (string) $approval->reason);

        $this->assertSame(0, DmsJob::query()->count(), 'the AI path created no raw job');
        $this->assertSame(0, JobRun::query()->count());

        // Remediation side: handed over, waiting for the second approval.
        $this->assertSame('pending_approval', $action->fresh()->status);
        $this->assertSame('executing', $plan->fresh()->status);
        $result = RemediationActionResult::query()->where('action_id', $action->id)->sole();
        $this->assertSame('pending_approval', $result->status);
        $this->assertSame($command->id, $result->evidence['protection']['command_id']);
        $this->assertSame($approval->id, $result->evidence['protection']['approval_request_id']);
        $this->assertSame('ai', $result->evidence['protection']['origin']);

        // The module audited the AI-origin command, and so did the remediation layer.
        $created = AuditLog::query()->where('action', 'protection.command.create')->sole();
        $this->assertSame('ai', $created->after['origin']);
        $this->assertSame('pending_approval', $created->after['status']);
        $linked = AuditLog::query()->where('action', 'remediation.protection_action.submitted')->sole();
        $this->assertSame($command->id, $linked->after['command_id']);
        $this->assertSame($plan->id, $linked->after['plan_id']);
    }

    public function test_the_protection_approval_releases_the_job_and_the_remediation_action_follows_it_to_completion(): void
    {
        $device = $this->unprotectedDevice();
        $plan = $this->plan($device, 'protection_refreeze', $this->operator());
        $action = $plan->actions->first();
        $command = ProtectionCommand::query()->sole();

        $approver = $this->makeUser(['protection.operate']);
        app(ProtectionCommandService::class)->approve(ApprovalRequest::query()->where('request_type', 'protection_batch')->sole(), $approver, 'Looks right');

        $command->refresh();
        $this->assertSame('queued', $command->status);
        $job = DmsJob::query()->findOrFail($command->job_id);
        $this->assertSame('protection_set_mode', $job->job_type);
        $this->assertSame($device->id, $job->target_id);
        $this->assertSame('frozen', $job->payload['mode']);
        $this->assertSame('none', $job->payload['restart']['when']);
        $this->assertSame($command->id, $job->payload['command_id']);
        $this->assertStringContainsString('Re-freeze proposed by the DMS AI', $job->payload['reason']);

        $this->assertSame('queued', $action->fresh()->status);
        $result = RemediationActionResult::query()->where('action_id', $action->id)->sole();
        $this->assertSame($job->id, $result->job_id);
        $this->assertSame($command->job_run_id, $result->job_run_id);

        // The device runs it and reports back through the normal result endpoint.
        $this->postJson('/api/v1/device/job-result', [
            'job_run_id' => $command->job_run_id,
            'device_id' => $device->id,
            'status' => 'success',
            'exit_code' => 0,
            'result_payload' => ['message' => 'Next session configured as protected.'],
        ])->assertOk();

        $this->assertSame('succeeded', $command->fresh()->status);
        $this->assertSame('completed', $action->fresh()->status);
        $this->assertSame('success', $result->fresh()->status);
    }

    public function test_a_rejected_protection_approval_ends_the_remediation_action(): void
    {
        $device = $this->unprotectedDevice();
        $plan = $this->plan($device, 'protection_refreeze', $this->operator());
        $action = $plan->actions->first();

        app(ProtectionCommandService::class)->reject(ApprovalRequest::query()->where('request_type', 'protection_batch')->sole(), $this->makeUser(['protection.operate']), 'Not now');

        $this->assertSame('rejected', ProtectionCommand::query()->sole()->status);
        $this->assertSame(0, DmsJob::query()->count());
        $this->assertSame('blocked', $action->fresh()->status);
        $result = RemediationActionResult::query()->where('action_id', $action->id)->sole();
        $this->assertSame('rejected', $result->status);
        $this->assertSame('approval_rejected', $result->error_text);
        $this->assertNotNull($result->finished_at);
    }

    public function test_the_approver_needs_the_protection_permission_not_just_the_remediation_one(): void
    {
        $device = $this->unprotectedDevice();
        $this->plan($device, 'protection_refreeze', $this->operator());

        $this->expectException(\App\Exceptions\ProtectionException::class);
        $this->expectExceptionMessage('protection.operate');

        app(ProtectionCommandService::class)->approve(ApprovalRequest::query()->where('request_type', 'protection_batch')->sole(), $this->makeUser(['remediation.approve', 'autonomous.approve']));
    }

    public function test_the_generic_approval_endpoint_cannot_release_an_ai_protection_command(): void
    {
        $device = $this->unprotectedDevice();
        $this->plan($device, 'protection_refreeze', $this->operator());
        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->sole();

        $this->withHeaders($this->bearer($this->makeUser(['remediation.approve', 'protection.operate'])))
            ->postJson('/api/v1/admin/approvals/'.$approval->id.'/approve')
            ->assertStatus(409);

        $this->assertSame('pending', $approval->fresh()->status);
        $this->assertSame('pending_approval', ProtectionCommand::query()->sole()->status);
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_a_plan_that_was_not_approved_creates_no_protection_command(): void
    {
        $device = $this->unprotectedDevice();
        $operator = $this->operator();
        $plan = $this->plan($device, 'protection_refreeze', $operator, approve: false, execute: false);
        $this->assertTrue($plan->requires_approval);

        try {
            app(RemediationPlannerService::class)->execute($plan, $operator);
            $this->fail('An unapproved plan must not execute.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $this->assertSame(0, ProtectionCommand::query()->count());
        $this->assertSame(0, ApprovalRequest::query()->where('request_type', 'protection_batch')->count());
    }

    public function test_the_ai_cannot_waive_the_approval_of_a_protection_action(): void
    {
        $device = $this->unprotectedDevice();
        $operator = $this->operator();
        $planner = app(RemediationPlannerService::class);

        // The model claims no approval is needed and is confident: the plan is a draft that was never approved.
        $plan = $planner->createPlanFromRecommendation($this->recommendation('protection_refreeze', ['type' => 'device', 'id' => $device->id], false), $operator);
        $this->assertFalse($plan->requires_approval);
        $this->assertSame('draft', $plan->status);
        $this->assertTrue($plan->actions->first()->approval_required, 'the catalog decides, not the model');

        $planner->execute($plan->fresh('actions'), $operator);

        $this->assertSame('pending_approval', $plan->actions->first()->fresh()->status);
        $this->assertSame(0, ProtectionCommand::query()->count());
        $this->assertSame(0, DmsJob::query()->count());

        // A human approves the plan afterwards: the held-back action is picked up (and still meets the module's gate).
        $planner->approve($plan->fresh(), $operator);
        $planner->execute($plan->fresh('actions'), $operator);

        $command = ProtectionCommand::query()->sole();
        $this->assertSame('ai', $command->origin);
        $this->assertSame('pending_approval', $command->status);
        $this->assertSame(0, DmsJob::query()->count());

        // Executing the plan again does not submit it a second time.
        $planner->execute($plan->fresh('actions'), $operator);
        $this->assertSame(1, ProtectionCommand::query()->count());
    }

    // ------------------------------------------------------------------------------------------------
    // Read-only actions
    // ------------------------------------------------------------------------------------------------

    public function test_read_only_actions_are_queued_through_the_module_without_a_second_approval(): void
    {
        $device = $this->makeDevice();
        $this->makeProtectionState($device);
        $operator = $this->operator();

        $statusPlan = $this->plan($device, 'protection_refresh_status', $operator);
        $diagnosticsPlan = $this->plan($device, 'protection_collect_diagnostics', $operator);

        $status = ProtectionCommand::query()->where('action', 'status')->sole();
        $this->assertSame('ai', $status->origin);
        $this->assertSame('protection_status', $status->job_type);
        $this->assertSame('queued', $status->status);
        $this->assertNull($status->approval_request_id);
        $statusJob = DmsJob::query()->findOrFail($status->job_id);
        $this->assertSame('protection_status', $statusJob->job_type);
        $this->assertSame($status->id, $statusJob->payload['command_id']);

        $diagnostics = ProtectionCommand::query()->where('action', 'diagnostics')->sole();
        $this->assertSame('ai', $diagnostics->origin);
        $this->assertSame('queued', $diagnostics->status);
        $this->assertSame(['include_events' => true, 'max_events' => 100], $diagnostics->params);
        $this->assertSame('protection_diagnostics', DmsJob::query()->findOrFail($diagnostics->job_id)->job_type);

        $this->assertSame(0, ApprovalRequest::query()->where('request_type', 'protection_batch')->count());
        $this->assertSame('queued', $statusPlan->actions->first()->fresh()->status);
        $this->assertSame('queued', $diagnosticsPlan->actions->first()->fresh()->status);
        $this->assertSame('executing', $statusPlan->fresh()->status);

        // The job is linked on the remediation result, so the device's report completes the action as for any job.
        $this->assertSame($status->job_id, RemediationActionResult::query()->where('action_id', $statusPlan->actions->first()->id)->sole()->job_id);
    }

    // ------------------------------------------------------------------------------------------------
    // Preconditions are re-checked at execution time
    // ------------------------------------------------------------------------------------------------

    public function test_a_refreeze_that_no_longer_makes_sense_is_blocked_with_its_reason(): void
    {
        $scenarios = [
            'not_expected_protected' => function (): array {
                $device = $this->makeDevice();
                $this->makeUnprotectedState($device, 600, ['requested_mode' => 'thawed']);

                return [$device, null];
            },
            'not_unprotected' => function (): array {
                $device = $this->makeDevice();
                $this->makeProtectionState($device);

                return [$device, null];
            },
            'device_offline' => function (): array {
                $device = $this->makeDevice(['last_seen_at' => now()->subHours(3)]);
                $this->makeUnprotectedState($device, 600);

                return [$device, null];
            },
            'no_protection_data' => function (): array {
                return [$this->makeDevice(), null];
            },
            'engine_not_installed' => function (): array {
                $device = $this->makeDevice();
                $this->makeUnprotectedState($device, 600, ['engine_installed' => false]);

                return [$device, null];
            },
            'emergency_recovery_active' => function (): array {
                $device = $this->makeDevice();
                $this->makeUnprotectedState($device, 600, ['requested_mode' => 'emergency_recovery']);

                return [$device, null];
            },
            'maintenance_active' => function (): array {
                $device = $this->makeDevice();
                $this->makeUnprotectedState($device, 600, ['maintenance_phase' => 'executing']);

                return [$device, null];
            },
            'conflicting_command_open' => function (): array {
                $device = $this->makeDevice();
                $this->makeUnprotectedState($device, 600);
                app(ProtectionCommandService::class)->submit(new CommandSubmission(action: 'set_mode', params: ['mode' => 'thawed'], deviceIds: [$device->id], origin: 'human', requestedBy: $this->makeUser(['protection.operate'])->id));

                return [$device, null];
            },
            'kill_switch_enabled' => function (): array {
                ControlPlaneSetting::query()->create(['key' => 'jobs.kill_switch', 'value' => ['value' => true]]);
                $device = $this->makeDevice();
                $this->makeUnprotectedState($device, 600);

                return [$device, null];
            },
            'permission_denied' => function (): array {
                $device = $this->makeDevice();
                $this->makeUnprotectedState($device, 600);

                return [$device, $this->makeUser(['remediation.plan', 'remediation.approve', 'remediation.execute'])];
            },
        ];

        foreach ($scenarios as $code => $setup) {
            [$device, $actor] = $setup();
            $before = ProtectionCommand::query()->where('origin', 'ai')->count();

            $plan = $this->plan($device, 'protection_refreeze', $actor ?? $this->operator());
            $action = $plan->actions->first()->fresh();

            $this->assertSame('blocked', $action->status, $code);
            $this->assertSame($code, $action->guardrail_snapshot['runtime_decision']['code'], $code);
            $this->assertNotSame('', (string) $action->guardrail_snapshot['runtime_decision']['reason'], $code);
            $this->assertSame($before, ProtectionCommand::query()->where('origin', 'ai')->count(), $code.': no AI command was created');
            $this->assertSame('blocked', $plan->fresh()->status, $code);

            if ($code === 'kill_switch_enabled') {
                ControlPlaneSetting::query()->where('key', 'jobs.kill_switch')->delete();
            }
        }
    }

    public function test_a_retried_execution_returns_the_first_command(): void
    {
        $device = $this->unprotectedDevice();
        $operator = $this->operator();
        $plan = $this->plan($device, 'protection_refreeze', $operator, execute: false);
        $action = $plan->actions->first();
        $executor = app(ProtectionActionExecutor::class);

        $first = $executor->execute($action, $plan, $operator);
        $second = $executor->execute($action->fresh(), $plan, $operator);

        $this->assertSame('submitted', $first['status']);
        $this->assertFalse($first['duplicate']);
        $this->assertSame('submitted', $second['status']);
        $this->assertTrue($second['duplicate']);
        $this->assertSame($first['command']->id, $second['command']->id);
        $this->assertSame(1, ProtectionCommand::query()->count());
    }

    public function test_protection_actions_target_one_device_only(): void
    {
        $operator = $this->operator();
        $group = $this->makeGroup([$this->makeDevice()->id]);
        $planner = app(RemediationPlannerService::class);

        foreach ([['type' => 'group', 'id' => $group->id], ['type' => 'fleet', 'id' => 'fleet']] as $scope) {
            $plan = $planner->createPlanFromRecommendation($this->recommendation('protection_refresh_status', $scope), $operator);
            $planner->approve($plan, $operator);
            $plan = $planner->execute($plan->fresh('actions'), $operator);

            $action = $plan->actions->first()->fresh();
            $this->assertSame('blocked', $action->status);
            $this->assertSame('Protection actions can target exactly one device.', $action->guardrail_snapshot['reason']);
        }

        $this->assertSame(0, ProtectionCommand::query()->count());
        $this->assertSame(0, DmsJob::query()->count());
    }

    // ------------------------------------------------------------------------------------------------
    // The planner never turns a protection control into a raw job
    // ------------------------------------------------------------------------------------------------

    public function test_the_planner_refuses_protection_controls_even_when_the_guardrails_would_let_them_through(): void
    {
        $permissive = \Mockery::mock(GuardrailService::class);
        $permissive->shouldReceive('evaluate')->andReturn(['allowed' => true, 'approval_required' => false, 'reason' => 'ok']);
        $planner = new RemediationPlannerService($permissive, app(ProtectionActionExecutor::class));
        $device = $this->makeDevice();

        $cases = [
            'protection_tooling_reserved' => ['run_approved_command', ['script' => 'uwfmgr filter disable']],
            'protection_rule_type_reserved' => ['apply_policy', ['policy_version_id' => (string) Str::uuid(), 'rules' => [['type' => 'workstation_protection', 'config' => ['initial_mode' => 'thawed']]]]],
        ];
        foreach ($cases as $code => [$actionType, $args]) {
            $plan = RemediationPlan::query()->create(['id' => (string) Str::uuid(), 'source_type' => 'manual', 'source_id' => (string) Str::uuid(), 'risk_level' => 'medium', 'status' => 'approved', 'requires_approval' => false, 'summary' => ['recommendation_confidence_score' => 1]]);
            $action = RemediationAction::query()->create(['id' => (string) Str::uuid(), 'plan_id' => $plan->id, 'action_order' => 1, 'action_type' => $actionType, 'target_device_id' => $device->id, 'args' => $args, 'guardrail_snapshot' => [], 'approval_required' => false, 'status' => 'pending']);

            $planner->execute($plan->fresh('actions'));

            $this->assertSame('blocked', $action->fresh()->status, $code);
            $this->assertSame($code, $action->fresh()->guardrail_snapshot['runtime_decision']['code']);
        }
        $this->assertSame(0, DmsJob::query()->count());

        // Control: the same planner still creates an ordinary job.
        $plan = RemediationPlan::query()->create(['id' => (string) Str::uuid(), 'source_type' => 'manual', 'source_id' => (string) Str::uuid(), 'risk_level' => 'medium', 'status' => 'approved', 'requires_approval' => false, 'summary' => ['recommendation_confidence_score' => 1]]);
        $ordinary = RemediationAction::query()->create(['id' => (string) Str::uuid(), 'plan_id' => $plan->id, 'action_order' => 1, 'action_type' => 'run_approved_command', 'target_device_id' => $device->id, 'args' => ['script' => 'Get-Date'], 'guardrail_snapshot' => [], 'approval_required' => false, 'status' => 'pending']);
        $planner->execute($plan->fresh('actions'));
        $this->assertSame('queued', $ordinary->fresh()->status);
        $this->assertSame('run_command', DmsJob::query()->sole()->job_type);
    }

    public function test_an_action_the_catalog_does_not_know_never_becomes_a_job(): void
    {
        $operator = $this->operator();
        $device = $this->makeDevice();
        $planner = app(RemediationPlannerService::class);

        foreach (['protection_thaw', 'thaw_device', 'protection_set_mode', 'power_action', 'wake_on_lan', 'protection_engine_uninstall'] as $actionType) {
            $plan = $planner->createPlanFromRecommendation($this->recommendation($actionType, ['type' => 'device', 'id' => $device->id]), $operator);
            $planner->approve($plan, $operator);
            $planner->execute($plan->fresh('actions'), $operator);

            $this->assertSame('blocked', $plan->actions->first()->fresh()->status, $actionType);
        }

        $this->assertSame(0, DmsJob::query()->count());
        $this->assertSame(0, ProtectionCommand::query()->count());
    }

    // ------------------------------------------------------------------------------------------------
    // Supersession fix: an unapproved AI proposal must not cancel a human command
    // ------------------------------------------------------------------------------------------------

    private function humanThaw(Device $device, User $user): ProtectionCommand
    {
        return app(ProtectionCommandService::class)->submit(new CommandSubmission(
            action: 'set_mode',
            params: ['mode' => 'thawed', 'restart' => ['when' => 'none']],
            deviceIds: [$device->id],
            origin: 'human',
            requestedBy: $user->id,
        ))->commands[0];
    }

    public function test_an_unapproved_ai_command_does_not_cancel_a_humans_queued_command(): void
    {
        $device = $this->makeDevice();
        $human = $this->humanThaw($device, $this->makeUser(['protection.operate']));
        $this->assertSame('queued', $human->status);

        $ai = app(ProtectionCommandService::class)->submit(new CommandSubmission(action: 'set_mode', params: ['mode' => 'frozen'], deviceIds: [$device->id], origin: 'ai'));

        $this->assertSame('pending_approval', $ai->commands[0]->status);
        $this->assertSame('queued', $human->fresh()->status, 'the proposal has not been decided yet');
        $this->assertSame('pending', JobRun::query()->findOrFail($human->job_run_id)->status, 'the human job can still be delivered');

        // Rejecting the proposal leaves the human command alone.
        app(ProtectionCommandService::class)->reject($ai->approval, $this->makeUser(['protection.operate']));
        $this->assertSame('queued', $human->fresh()->status);
        $this->assertSame('pending', JobRun::query()->findOrFail($human->job_run_id)->status);
    }

    public function test_an_approved_ai_command_supersedes_an_older_queued_mode_change(): void
    {
        $device = $this->makeDevice();
        $human = $this->humanThaw($device, $this->makeUser(['protection.operate']));
        $ai = app(ProtectionCommandService::class)->submit(new CommandSubmission(action: 'set_mode', params: ['mode' => 'frozen'], deviceIds: [$device->id], origin: 'ai'));

        app(ProtectionCommandService::class)->approve($ai->approval, $this->makeUser(['protection.operate']));

        $human->refresh();
        $this->assertSame('cancelled', $human->status);
        $this->assertSame('superseded', $human->error_code);
        $this->assertSame('failed', JobRun::query()->findOrFail($human->job_run_id)->status, 'the superseded job can no longer be delivered');
        $this->assertSame('queued', $ai->commands[0]->fresh()->status);
        $this->assertNotNull($ai->commands[0]->fresh()->job_id);
    }

    // ------------------------------------------------------------------------------------------------
    // Autonomous response: recommendations only
    // ------------------------------------------------------------------------------------------------

    private function mapping(string $trigger, array $actions): RiskActionMapping
    {
        return RiskActionMapping::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Map '.$trigger.' '.Str::random(4),
            'trigger_type' => $trigger,
            'minimum_risk_score' => 0,
            'candidate_actions' => collect($actions)->values()->map(fn ($key, $index) => ['action_key' => $key, 'priority' => $index + 1])->all(),
            'enabled' => true,
            'priority' => 1,
        ]);
    }

    private function autonomyPolicy(array $overrides = []): AutonomousResponsePolicy
    {
        return AutonomousResponsePolicy::query()->create(array_merge([
            'id' => (string) Str::uuid(),
            'tenant_id' => null,
            'name' => 'Test policy',
            'scope_type' => 'global',
            'scope_id' => null,
            'trigger_type' => 'any',
            'allowed_actions' => [],
            'blocked_actions' => [],
            'autonomy_mode' => 'auto_execute',
            'minimum_confidence' => 10,
            'enabled' => true,
        ], $overrides));
    }

    private function evaluate(Device $device, string $trigger = 'protection_not_enforced'): AutonomousDecision
    {
        return app(AutonomousResponseEngine::class)->evaluate([
            'trigger_source' => 'finding_created',
            'trigger_type' => $trigger,
            'device_id' => $device->id,
            // High enough for the plan-level confidence floor (0.65), so execution reaches the protection checks.
            'severity' => 'critical',
            'risk_score' => 95,
        ]);
    }

    public function test_the_autonomous_engine_recommends_the_refreeze_but_never_auto_executes_it(): void
    {
        $device = $this->unprotectedDevice();
        $this->mapping('protection_not_enforced', ['protection_refreeze']);
        $this->autonomyPolicy(['allowed_actions' => ['protection_refreeze'], 'autonomy_mode' => 'auto_execute']);

        $decision = $this->evaluate($device);

        $this->assertSame('protection_refreeze', $decision->recommended_action);
        $this->assertSame('approval_required', $decision->decision_mode);
        $this->assertSame('pending_approval', $decision->status);
        $this->assertNotNull($decision->approval_request_id);
        $this->assertSame('autonomous_decision', ApprovalRequest::query()->findOrFail($decision->approval_request_id)->request_type);
        $this->assertSame(0, ProtectionCommand::query()->count());
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_the_engine_itself_caps_a_mutating_protection_action_even_if_the_catalog_said_auto_execute(): void
    {
        // Defence in depth: the catalog pins the approval mode, and the engine does not trust it either.
        $loosened = \Mockery::mock(ActionCatalog::class)->makePartial();
        $loosened->shouldReceive('get')->andReturnUsing(function (string $key): array {
            $definition = (new ActionCatalog())->get($key);

            return $key === 'protection_refreeze'
                ? array_merge($definition, ['recommended_approval_mode' => 'auto_execute', 'approval_required' => false, 'execution_strategy' => 'job'])
                : $definition;
        });
        $this->app->instance(ActionCatalog::class, $loosened);

        $device = $this->unprotectedDevice();
        $this->mapping('protection_not_enforced', ['protection_refreeze']);
        $this->autonomyPolicy(['allowed_actions' => ['protection_refreeze'], 'autonomy_mode' => 'auto_execute']);

        $decision = $this->evaluate($device);

        $this->assertSame('protection_refreeze', $decision->recommended_action);
        $this->assertSame('approval_required', $decision->decision_mode);
        $this->assertNotSame('executing', $decision->status);
    }

    public function test_read_only_protection_recommendations_still_need_the_plan_approval_to_run(): void
    {
        $device = $this->makeDevice();
        $this->makeProtectionState($device);
        $this->mapping('protection_overlay_critical', ['protection_collect_diagnostics']);
        $this->autonomyPolicy(['allowed_actions' => ['protection_collect_diagnostics'], 'autonomy_mode' => 'auto_execute']);

        $decision = $this->evaluate($device, 'protection_overlay_critical');
        $this->assertSame('protection_collect_diagnostics', $decision->recommended_action);

        app(AutonomousDecisionExecutor::class)->execute($decision);

        $this->assertSame(0, ProtectionCommand::query()->count(), 'nothing runs without a human approving the proposal');
        $this->assertSame(0, DmsJob::query()->count());
        $this->assertSame('pending_approval', RemediationAction::query()->where('action_type', 'protection_collect_diagnostics')->sole()->status);
    }

    public function test_an_approved_decision_submits_the_refreeze_as_an_ai_command_and_nothing_else(): void
    {
        $device = $this->unprotectedDevice();
        $this->mapping('protection_not_enforced', ['protection_refreeze']);
        $this->autonomyPolicy(['allowed_actions' => ['protection_refreeze'], 'autonomy_mode' => 'approval_required']);
        $decision = $this->evaluate($device);
        $this->assertSame('pending_approval', $decision->status);

        $approver = $this->operator(['protection.operate', 'autonomous.approve', 'autonomous.execute']);
        $decision->update(['status' => 'approved', 'approved_by' => $approver->id, 'approved_at' => now()]);

        $executed = app(AutonomousDecisionExecutor::class)->execute($decision->fresh(), $approver);

        $this->assertSame('executed', $executed->status);
        $command = ProtectionCommand::query()->sole();
        $this->assertSame('ai', $command->origin);
        $this->assertSame('set_mode', $command->action);
        $this->assertSame('pending_approval', $command->status, 'the protection module still waits for its own decision');
        $this->assertSame(0, DmsJob::query()->count(), 'no raw job was created by the autonomy path');
        $this->assertSame(1, ApprovalRequest::query()->where('request_type', 'protection_batch')->count());
    }

    public function test_the_kill_switch_and_the_policy_lists_apply_to_protection_actions(): void
    {
        $this->mapping('protection_not_enforced', ['protection_refreeze']);
        $policy = $this->autonomyPolicy(['allowed_actions' => ['protection_refreeze'], 'autonomy_mode' => 'auto_execute']);

        // Control: with nothing in the way the engine recommends the re-freeze (as an approval).
        $control = $this->evaluate($this->unprotectedDevice('LAB-CTRL-01'));
        $this->assertSame('protection_refreeze', $control->recommended_action);
        $this->assertSame('approval_required', $control->decision_mode);

        // Kill switch: recommendation only.
        ControlPlaneSetting::query()->create(['key' => 'jobs.kill_switch', 'value' => ['value' => true]]);
        $killed = $this->evaluate($this->unprotectedDevice('LAB-KILL-01'));
        $this->assertSame('protection_refreeze', $killed->recommended_action);
        $this->assertSame('recommend_only', $killed->decision_mode);
        $this->assertStringContainsString('kill switch', strtolower((string) $killed->failure_reason));
        ControlPlaneSetting::query()->where('key', 'jobs.kill_switch')->delete();

        // Paused autonomy: recommendation only.
        ControlPlaneSetting::query()->create(['key' => 'autonomous_response.pause', 'value' => ['value' => true]]);
        $paused = $this->evaluate($this->unprotectedDevice('LAB-PAUSE-01'));
        $this->assertSame('recommend_only', $paused->decision_mode);
        $this->assertStringContainsString('paused', strtolower((string) $paused->failure_reason));
        ControlPlaneSetting::query()->where('key', 'autonomous_response.pause')->delete();

        // Blocked by the policy: not recommended at all.
        $policy->update(['blocked_actions' => ['protection_refreeze']]);
        $blocked = $this->evaluate($this->unprotectedDevice('LAB-BLOCK-01'));
        $this->assertSame('recommend_only', $blocked->decision_mode);
        $this->assertStringContainsString('blocked', strtolower((string) $blocked->failure_reason));
        $this->assertNotSame('protection_refreeze', $blocked->recommended_action);

        // Not on the policy's allow-list: not recommended either.
        $policy->update(['blocked_actions' => [], 'allowed_actions' => ['notify_admin']]);
        $unlisted = $this->evaluate($this->unprotectedDevice('LAB-LIST-01'));
        $this->assertNotSame('protection_refreeze', $unlisted->recommended_action);
        $this->assertSame('recommend_only', $unlisted->decision_mode);

        $this->assertSame(0, ProtectionCommand::query()->count());
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_protection_actions_are_only_candidates_where_they_apply(): void
    {
        $this->mapping('protection_not_enforced', ['protection_refreeze', 'protection_refresh_status']);
        $this->autonomyPolicy(['allowed_actions' => ['protection_refreeze', 'protection_refresh_status'], 'autonomy_mode' => 'approval_required']);

        // Thawed on purpose (no frozen request, no policy): no re-freeze is offered, the read-only action still is.
        $thawed = $this->makeDevice();
        $this->makeUnprotectedState($thawed, 600, ['requested_mode' => 'thawed']);
        $this->assertSame('protection_refresh_status', $this->evaluate($thawed)->recommended_action);

        // No protection data: still no re-freeze.
        $plain = $this->makeDevice();
        $this->assertSame('protection_refresh_status', $this->evaluate($plain)->recommended_action);

        // An open command of a human blocks the re-freeze too.
        $busy = $this->unprotectedDevice('LAB-BUSY-01');
        $this->humanThaw($busy, $this->makeUser(['protection.operate']));
        $this->assertSame('protection_refresh_status', $this->evaluate($busy)->recommended_action);

        // A device that should be protected and is not gets both candidates (the re-freeze needs more evidence, so refresh ranks first).
        $guarded = $this->unprotectedDevice('LAB-GUARD-02');
        $decision = $this->evaluate($guarded);
        $this->assertContains($decision->recommended_action, ['protection_refresh_status', 'protection_refreeze']);
        $this->assertNotSame('auto_execute', $decision->decision_mode);
        $this->assertContains('protection_refreeze', array_merge([$decision->recommended_action], collect($decision->alternative_actions)->pluck('action_key')->all()), 'applicable here, so it is among the candidates');

        // Without a device there is nothing to protect.
        $fleet = app(AutonomousResponseEngine::class)->evaluate(['trigger_source' => 'manual', 'trigger_type' => 'protection_not_enforced', 'severity' => 'medium', 'risk_score' => 60]);
        $this->assertSame('require_manual_investigation', $fleet->recommended_action);
    }

    public function test_a_protection_finding_reaches_the_autonomous_engine_as_a_recommendation_only(): void
    {
        $this->seed(AutonomousResponseSeeder::class);
        $device = $this->unprotectedDevice();

        BuildDeviceIntelligenceJob::dispatchSync($device->id);

        $decision = AutonomousDecision::query()->where('device_id', $device->id)->where('trigger_source', 'finding_created')->where('recommended_action', 'like', 'protection_%')->first();
        $this->assertNotNull($decision, 'the protection_not_enforced finding produced a decision');
        $this->assertSame('protection_refresh_status', $decision->recommended_action);
        $this->assertNotSame('auto_execute', $decision->decision_mode);
        $this->assertContains('protection_refreeze', collect($decision->alternative_actions)->pluck('action_key')->all());
        $this->assertSame(0, ProtectionCommand::query()->count(), 'nothing was executed');
        $this->assertSame(0, DmsJob::query()->where('job_type', 'like', 'protection_%')->count());
    }
}
