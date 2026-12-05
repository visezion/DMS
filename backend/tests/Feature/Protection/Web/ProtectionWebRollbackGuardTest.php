<?php

namespace Tests\Feature\Protection\Web;

use App\Models\ActionRollback;
use App\Models\AuditLog;
use App\Models\DmsJob;
use App\Models\RemediationAction;
use App\Models\RemediationActionResult;
use App\Models\RemediationPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * The console's "Rollback" button (admin.intelligence.remediation.actions.rollback) builds a job from a rollback hint that
 * the DEVICE reported. It must not become a way to create protection jobs or to run freeze tooling, exactly like the
 * REST rollback endpoint and POST /api/v1/admin/jobs.
 */
class ProtectionWebRollbackGuardTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    /**
     * @param  array<string,mixed>  $hint
     */
    private function actionWithRollbackHint(array $hint): RemediationAction
    {
        $plan = RemediationPlan::query()->create([
            'id' => (string) Str::uuid(),
            'source_type' => 'manual',
            'source_id' => (string) Str::uuid(),
            'risk_level' => 'medium',
            'status' => 'executing',
            'summary' => [],
        ]);
        $action = RemediationAction::query()->create([
            'id' => (string) Str::uuid(),
            'plan_id' => $plan->id,
            'action_order' => 1,
            'action_type' => 'run_approved_command',
            'target_device_id' => $this->makeDevice()->id,
            'args' => [],
            'guardrail_snapshot' => [],
            'approval_required' => true,
            'status' => 'failed',
        ]);
        RemediationActionResult::query()->create([
            'id' => (string) Str::uuid(),
            'action_id' => $action->id,
            'status' => 'failed',
            'evidence' => ['rollback_hint' => $hint],
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        return $action;
    }

    private function rollback(RemediationAction $action): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('admin.intelligence.remediation.actions.rollback', $action->id));
    }

    public function test_a_hint_that_names_a_protection_job_is_refused_with_403_and_creates_no_job(): void
    {
        $this->actingAs($this->makeUser(['remediation.execute']));

        $types = ['protection_set_mode', 'protection_engine_uninstall', 'protection_set_local_password', 'protection_maintenance', 'power_action', 'wake_on_lan', 'notify_users', 'PROTECTION_SET_MODE'];
        foreach ($types as $jobType) {
            $action = $this->actionWithRollbackHint(['possible' => true, 'job_type' => $jobType, 'payload' => ['mode' => 'thawed']]);

            $this->rollback($action)
                ->assertForbidden()
                ->assertJsonPath('code', 'protection_job_type_reserved')
                ->assertJsonPath('details.path', 'console.rollback')
                ->assertJsonStructure(['message', 'code', 'details']);
        }

        $this->assertSame(0, DmsJob::query()->count(), 'no job was created');
        $this->assertSame(0, ActionRollback::query()->count(), 'no rollback record was created');
        $this->assertSame(count($types), AuditLog::query()->where('action', 'remediation.rollback.blocked')->count(), 'every refusal is audited');
        $audit = AuditLog::query()->where('action', 'remediation.rollback.blocked')->firstOrFail();
        $this->assertSame('protection_job_type_reserved', $audit->after['code']);
        $this->assertNotNull($audit->actor_user_id);
    }

    public function test_a_run_command_hint_whose_script_calls_the_freeze_tooling_is_refused(): void
    {
        $this->actingAs($this->makeUser(['remediation.execute']));

        foreach (['uwfmgr filter disable', 'cmd /c "C:\\Windows\\System32\\UWFMGR.EXE volume unprotect C:"', 'Get-CimInstance -Namespace root\\standardcimv2\\embedded -ClassName UWF_Filter'] as $script) {
            $action = $this->actionWithRollbackHint(['possible' => true, 'job_type' => 'run_command', 'payload' => ['script' => $script]]);

            $this->rollback($action)->assertForbidden()->assertJsonPath('code', 'protection_tooling_reserved');
        }
        // The legacy "command" field of a hint is checked as well.
        $action = $this->actionWithRollbackHint(['possible' => true, 'job_type' => 'manual_review', 'payload' => ['command' => 'uwfmgr filter disable']]);
        $this->rollback($action)->assertForbidden()->assertJsonPath('code', 'protection_tooling_reserved');

        $this->assertSame(0, DmsJob::query()->count());
        $this->assertSame(0, ActionRollback::query()->count());
        $this->assertSame(4, AuditLog::query()->where('action', 'remediation.rollback.blocked')->count());
    }

    public function test_a_policy_rollback_that_carries_protection_rules_is_refused(): void
    {
        $this->actingAs($this->makeUser(['remediation.execute']));
        $action = $this->actionWithRollbackHint(['possible' => true, 'job_type' => 'apply_policy', 'payload' => ['rules' => [['type' => 'workstation_protection', 'config' => ['initial_mode' => 'thawed']]]]]);

        $this->rollback($action)->assertForbidden()->assertJsonPath('code', 'protection_rule_type_reserved');

        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_an_ordinary_rollback_still_works_and_a_hint_that_is_not_possible_creates_only_a_record(): void
    {
        $this->actingAs($this->makeUser(['remediation.execute']));

        $ordinary = $this->actionWithRollbackHint(['possible' => true, 'job_type' => 'run_command', 'payload' => ['script' => 'Write-Host rollback']]);
        $this->rollback($ordinary)->assertCreated();
        $this->assertSame(['run_command'], DmsJob::query()->pluck('job_type')->all());
        $this->assertSame(1, ActionRollback::query()->where('status', 'queued')->count());

        // Nothing is dispatched when the hint says a rollback is not possible, so there is nothing to guard.
        $manual = $this->actionWithRollbackHint(['possible' => false, 'job_type' => 'protection_set_mode', 'payload' => ['mode' => 'thawed']]);
        $this->rollback($manual)->assertCreated();
        $this->assertSame(1, DmsJob::query()->count());
        $this->assertSame(1, ActionRollback::query()->where('status', 'requested')->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'remediation.rollback.blocked')->count());
    }

    public function test_the_route_still_needs_the_remediation_execute_permission(): void
    {
        $action = $this->actionWithRollbackHint(['possible' => true, 'job_type' => 'protection_set_mode', 'payload' => ['mode' => 'thawed']]);

        $this->actingAs($this->makeUser(['remediation.read']));
        $this->rollback($action)->assertForbidden();
        $this->assertSame(0, AuditLog::query()->where('action', 'remediation.rollback.blocked')->count(), 'refused by the permission before the guard ran');
    }
}
