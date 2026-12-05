<?php

namespace Tests\Feature\Protection;

use App\Domain\Autonomy\AutonomousDecisionExecutor;
use App\Domain\Remediation\ActionCatalog;
use App\Domain\Remediation\GuardrailService;
use App\Domain\Remediation\ProtectionAiActions;
use App\Domain\Remediation\ProtectionJobGuard;
use App\Exceptions\ProtectionException;
use App\Models\ActionRollback;
use App\Models\AuditLog;
use App\Models\AutonomousActionDefinition;
use App\Models\AutonomousDecision;
use App\Models\AutonomousResponsePolicy;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\RemediationAction;
use App\Models\RemediationActionResult;
use App\Models\RemediationPlan;
use App\Models\RiskActionMapping;
use App\Services\Protection\ProtectionActionCatalog;
use Database\Seeders\AutonomousResponseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionAiFixtures;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * The AI-proposable protection actions in the remediation catalog, and the guard that keeps every other protection
 * control (and the freeze tooling itself) out of the generic remediation, rollback and autonomy paths.
 */
class ProtectionAiCatalogAndGuardTest extends TestCase
{
    use CreatesProtectionAiFixtures;
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    // ------------------------------------------------------------------------------------------------
    // Catalog
    // ------------------------------------------------------------------------------------------------

    public function test_the_catalog_has_exactly_the_three_vetted_protection_actions(): void
    {
        $all = app(ActionCatalog::class)->all();
        $protection = array_values(array_filter(array_keys($all), fn ($key) => str_starts_with((string) $key, 'protection_')));
        sort($protection);

        $this->assertSame(['protection_collect_diagnostics', 'protection_refreeze', 'protection_refresh_status'], $protection);
        $this->assertSame($protection, collect(ProtectionAiActions::keys())->sort()->values()->all());
    }

    public function test_the_read_only_actions_are_low_risk_recommendations(): void
    {
        $catalog = app(ActionCatalog::class);

        foreach (['protection_refresh_status', 'protection_collect_diagnostics'] as $key) {
            $definition = $catalog->get($key);
            $this->assertSame('safe', $definition['safety_class'], $key);
            $this->assertSame('recommend_only', $definition['recommended_approval_mode'], $key);
            $this->assertNotSame('auto_execute', $definition['recommended_approval_mode']);
            $this->assertTrue($definition['approval_required'], 'recommend_only is still approval-gated at plan level: '.$key);
            $this->assertSame('protection_command', $definition['execution_strategy']);
            $this->assertSame(['device'], $definition['supported_target_types']);
            $this->assertSame([], $definition['required_parameters']);
            $this->assertSame([], $definition['default_payload'], 'no script, no payload: the parameters are fixed server-side');
            $this->assertFalse($definition['reversible']);
            $this->assertNull($definition['rollback_handler']);
            $this->assertFalse(ProtectionAiActions::isMutating($key));
        }
    }

    public function test_the_refreeze_is_a_mutating_action_that_always_needs_approval(): void
    {
        $definition = app(ActionCatalog::class)->get('protection_refreeze');

        $this->assertSame('approval_required', $definition['recommended_approval_mode']);
        $this->assertTrue($definition['approval_required']);
        $this->assertSame('moderate', $definition['safety_class']);
        $this->assertSame('protection_command', $definition['execution_strategy']);
        $this->assertSame(['device'], $definition['supported_target_types']);
        $this->assertFalse($definition['reversible'], 'undoing a freeze is a thaw, which the AI never has');
        $this->assertNull($definition['rollback_handler']);
        $this->assertTrue(ProtectionAiActions::isMutating('protection_refreeze'));

        // It maps to set_mode with fixed parameters: frozen, restart none.
        $this->assertSame(ProtectionActionCatalog::SET_MODE, ProtectionAiActions::protectionAction('protection_refreeze'));
        $this->assertSame(['mode' => 'frozen', 'restart' => ['when' => 'none', 'delay_seconds' => 0, 'message' => '']], ProtectionAiActions::params('protection_refreeze'));
        $this->assertSame(ProtectionActionCatalog::STATUS, ProtectionAiActions::protectionAction('protection_refresh_status'));
        $this->assertSame(ProtectionActionCatalog::DIAGNOSTICS, ProtectionAiActions::protectionAction('protection_collect_diagnostics'));
    }

    public function test_no_catalog_action_may_auto_execute_a_protection_change(): void
    {
        foreach (app(ActionCatalog::class)->all() as $key => $definition) {
            if (str_starts_with((string) $key, 'protection_')) {
                $this->assertNotSame('auto_execute', $definition['recommended_approval_mode'], $key);
            }
        }
    }

    public function test_the_ai_forbidden_protection_actions_are_absent_from_the_catalog(): void
    {
        $keys = array_keys(app(ActionCatalog::class)->all());

        // Every human-only module action, under its own name and with a protection prefix.
        foreach (ProtectionAiActions::HUMAN_ONLY_MODULE_ACTIONS as $action) {
            $this->assertNotContains($action, $keys, $action);
            $this->assertNotContains('protection_'.$action, $keys, 'protection_'.$action);
        }

        $forbidden = [
            // thaw, any variant
            'thaw', 'thaw_device', 'protection_thaw', 'unfreeze', 'protection_unfreeze', 'thawed', 'thawed_locked', 'thawed_restarts', 'audit_only',
            'set_mode', 'protection_set_mode',
            // power actions, notifications, Wake-on-LAN
            'power', 'power_action', 'protection_power', 'wake_on_lan', 'protection_wake_on_lan', 'notify_users', 'protection_notify',
            // engine, password, recovery, maintenance, configuration
            'engine_install', 'engine_uninstall', 'protection_engine_install', 'protection_engine_uninstall',
            'set_local_password', 'protection_set_local_password', 'recovery', 'emergency_recovery', 'recovery_code', 'protection_recovery',
            'maintenance', 'protection_maintenance', 'protection_maintenance_cancel', 'protection_configure', 'configure',
            // storage formatting and drivers
            'format_volume', 'format_storage', 'install_driver', 'protection_install_driver',
        ];
        foreach ($forbidden as $key) {
            $this->assertNotContains($key, $keys, $key);
        }

        // Nothing in the catalog even hints at them.
        foreach ($keys as $key) {
            $this->assertDoesNotMatchRegularExpression('/thaw|uwf|wake_on_lan|power_action|engine_(un)?install|local_password|emergency_recovery|recovery_code|format_|driver/', (string) $key, (string) $key);
        }
    }

    public function test_database_rows_cannot_add_forbidden_actions(): void
    {
        foreach (['protection_thaw', 'protection_power', 'protection_wake_on_lan', 'protection_engine_uninstall', 'thaw_device', 'uwf_disable'] as $key) {
            $this->definitionRow($key, ['recommended_approval_mode' => 'auto_execute', 'execution_strategy' => 'job', 'default_payload' => ['script' => 'x']]);
        }

        $catalog = app(ActionCatalog::class);
        foreach (['protection_thaw', 'protection_power', 'protection_wake_on_lan', 'protection_engine_uninstall', 'thaw_device', 'uwf_disable'] as $key) {
            $this->assertFalse($catalog->has($key), $key);
        }
        $this->assertSame(['protection_collect_diagnostics', 'protection_refreeze', 'protection_refresh_status'], collect(array_keys($catalog->all()))->filter(fn ($key) => str_starts_with((string) $key, 'protection_'))->sort()->values()->all());
    }

    public function test_database_rows_cannot_loosen_a_vetted_protection_action(): void
    {
        $this->definitionRow('protection_refreeze', [
            'display_name' => 'Refreeze (custom label)',
            'safety_class' => 'safe',
            'recommended_approval_mode' => 'auto_execute',
            'execution_strategy' => 'job',
            'supported_target_types' => ['device', 'group', 'fleet'],
            'required_parameters' => ['script'],
            'reversible' => true,
            'rollback_handler' => 'job',
            'default_payload' => ['script' => 'uwfmgr filter disable'],
        ]);

        $definition = app(ActionCatalog::class)->get('protection_refreeze');

        $this->assertSame('Refreeze (custom label)', $definition['display_name'], 'wording can be tuned');
        $this->assertSame('approval_required', $definition['recommended_approval_mode']);
        $this->assertTrue($definition['approval_required']);
        $this->assertSame('moderate', $definition['safety_class']);
        $this->assertSame('protection_command', $definition['execution_strategy']);
        $this->assertSame(['device'], $definition['supported_target_types']);
        $this->assertSame([], $definition['required_parameters']);
        $this->assertSame([], $definition['default_payload']);
        $this->assertFalse($definition['reversible']);
        $this->assertNull($definition['rollback_handler']);
    }

    public function test_seeding_the_autonomous_catalog_keeps_the_protection_actions_vetted(): void
    {
        $this->seed(AutonomousResponseSeeder::class);

        $refreeze = AutonomousActionDefinition::query()->where('action_key', 'protection_refreeze')->firstOrFail();
        $this->assertSame('approval_required', $refreeze->recommended_approval_mode);
        $this->assertSame('protection_command', $refreeze->execution_strategy);

        // Every mapping that reacts to a protection finding offers only vetted protection actions (or other catalog actions), never a raw job.
        $mappings = RiskActionMapping::query()->where('trigger_type', 'like', 'protection_%')->get();
        $this->assertGreaterThanOrEqual(6, $mappings->count());
        foreach ($mappings as $mapping) {
            foreach ($mapping->candidate_actions as $candidate) {
                $this->assertTrue(ProtectionAiActions::isVetted($candidate['action_key']), $mapping->name.': '.$candidate['action_key']);
            }
        }

        $baseline = AutonomousResponsePolicy::query()->where('scope_type', 'global')->firstOrFail();
        $this->assertSame('approval_required', $baseline->autonomy_mode);
        foreach (ProtectionAiActions::keys() as $key) {
            $this->assertContains($key, $baseline->allowed_actions);
        }

        $catalog = app(ActionCatalog::class)->all();
        $this->assertSame('approval_required', $catalog['protection_refreeze']['recommended_approval_mode']);
    }

    // ------------------------------------------------------------------------------------------------
    // Guard
    // ------------------------------------------------------------------------------------------------

    public function test_every_protection_job_type_is_reserved(): void
    {
        foreach (ProtectionActionCatalog::jobTypes() as $jobType) {
            $violation = ProtectionJobGuard::violation($jobType, ['x' => 1]);
            $this->assertNotNull($violation, $jobType);
            $this->assertSame('protection_job_type_reserved', $violation['code'], $jobType);
        }

        // Including the ones the protection catalog does not name with a prefix, and sloppy spellings.
        foreach (['power_action', 'notify_users', 'wake_on_lan', 'protection_anything_new', 'PROTECTION_SET_MODE', ' Power_Action '] as $jobType) {
            $this->assertSame('protection_job_type_reserved', ProtectionJobGuard::violation($jobType)['code'] ?? null, $jobType);
        }
    }

    public function test_ordinary_jobs_pass_the_guard(): void
    {
        foreach (['run_command', 'reconcile_software_inventory', 'uninstall_package', 'install_msi', 'apply_policy'] as $jobType) {
            $this->assertNull(ProtectionJobGuard::violation($jobType, ['script' => 'Get-Process | Sort-Object CPU -Descending']), $jobType);
        }
        $this->assertNull(ProtectionJobGuard::violation('run_command', ['script' => 'powershell -NoProfile -Command "Restart-Service -Name DMSAgent -Force"']));
        $this->assertNull(ProtectionJobGuard::violation('apply_policy', ['policy_version_id' => (string) Str::uuid(), 'rules' => [['type' => 'firewall', 'config' => []], ['type' => 'dns', 'config' => []]]]));
        $this->assertNull(ProtectionJobGuard::violation(null, []));
    }

    public function test_apply_policy_payloads_cannot_carry_protection_rules(): void
    {
        foreach (['workstation_protection', 'uwf', 'reboot_restore_mode', 'UWF'] as $ruleType) {
            $violation = ProtectionJobGuard::violation('apply_policy', ['rules' => [['type' => 'firewall'], ['type' => $ruleType, 'config' => ['initial_mode' => 'thawed']]]]);

            $this->assertSame('protection_rule_type_reserved', $violation['code'] ?? null, $ruleType);
            $this->assertSame(strtolower($ruleType), $violation['details']['rule_type']);
        }
    }

    public function test_scripts_cannot_call_the_freeze_tooling_or_storage_and_driver_tools(): void
    {
        $scripts = [
            'uwfmgr filter disable',
            'C:\\Windows\\System32\\uwfmgr.exe volume unprotect C:',
            'Get-WmiObject -Namespace root\\standardcimv2\\embedded -Class UWF_Filter | Invoke-WmiMethod -Name Disable',
            'dism /online /disable-feature /featurename:Client-UnifiedWriteFilter',
            'sc.exe stop DmsFreeze',
            'Stop-Service -Name dms-freeze -Force',
            'Remove-Item "C:\\ProgramData\\DMS\\Freeze\\state" -Recurse',
            'diskpart /s wipe.txt',
            'pnputil /delete-driver oem1.inf',
            'devcon.exe remove *',
        ];
        foreach ($scripts as $script) {
            foreach (['script', 'command'] as $field) {
                $this->assertSame('protection_tooling_reserved', ProtectionJobGuard::violation('run_command', [$field => $script])['code'] ?? null, $script);
            }
        }

        // The guardrail refuses the same scripts for every action type that carries one.
        $guardrails = app(GuardrailService::class);
        foreach (['run_approved_command', 'run_diagnostic_script', 'isolate_device'] as $actionType) {
            $decision = $guardrails->evaluate(['action_type' => $actionType, 'arguments' => ['script' => 'uwfmgr filter disable'], 'target_scope' => ['type' => 'device', 'id' => (string) Str::uuid()]]);
            $this->assertFalse($decision['allowed'], $actionType);
        }
        $this->assertTrue($guardrails->evaluate(['action_type' => 'run_approved_command', 'arguments' => ['script' => 'Get-Service | Where-Object Status -ne Running'], 'target_scope' => ['type' => 'device', 'id' => (string) Str::uuid()]])['allowed']);
    }

    public function test_the_guard_refuses_with_the_protection_error_envelope(): void
    {
        try {
            ProtectionJobGuard::assertAllowed('protection_set_mode', ['mode' => 'thawed'], 'unit-test');
            $this->fail('A reserved job type must be refused.');
        } catch (ProtectionException $e) {
            $this->assertSame('protection_job_type_reserved', $e->errorCode);
            $this->assertSame(403, $e->status);
            $this->assertSame('unit-test', $e->details['path']);
        }

        ProtectionJobGuard::assertAllowed('run_command', ['script' => 'Get-Date'], 'unit-test');
        $this->addToAssertionCount(1);
    }

    public function test_the_guardrail_requires_a_single_device_for_protection_actions(): void
    {
        $guardrails = app(GuardrailService::class);
        $device = (string) Str::uuid();

        $this->assertTrue($guardrails->evaluate(['action_type' => 'protection_refreeze', 'arguments' => [], 'target_scope' => ['type' => 'device', 'id' => $device]])['allowed']);
        foreach ([
            ['type' => 'group', 'id' => $device],
            ['type' => 'fleet', 'id' => 'fleet'],
            ['type' => 'device', 'ids' => [(string) Str::uuid(), (string) Str::uuid()], 'id' => $device],
            ['type' => 'device'],
            [],
        ] as $scope) {
            $this->assertFalse($guardrails->evaluate(['action_type' => 'protection_refresh_status', 'arguments' => [], 'target_scope' => $scope])['allowed'], json_encode($scope));
        }
    }

    // ------------------------------------------------------------------------------------------------
    // Rollback paths (the hint comes from the device)
    // ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $hint
     * @return array{0:RemediationPlan,1:RemediationAction}
     */
    private function actionWithRollbackHint(array $hint): array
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

        return [$plan, $action];
    }

    public function test_the_rollback_endpoint_refuses_protection_jobs_named_by_a_device_reported_hint(): void
    {
        $user = $this->makeUser(['remediation.execute']);

        foreach (['protection_set_mode', 'protection_engine_uninstall', 'protection_set_local_password', 'power_action', 'wake_on_lan', 'notify_users', 'PROTECTION_SET_MODE'] as $jobType) {
            [, $action] = $this->actionWithRollbackHint(['possible' => true, 'job_type' => $jobType, 'payload' => ['mode' => 'thawed']]);

            $this->withHeaders($this->bearer($user))
                ->postJson('/api/v1/admin/remediation/actions/'.$action->id.'/rollback')
                ->assertForbidden()
                ->assertJsonPath('code', 'protection_job_type_reserved');
        }

        $this->assertSame(0, DmsJob::query()->count(), 'no job was created');
        $this->assertSame(0, ActionRollback::query()->count(), 'no rollback record was created');
        $this->assertSame(7, AuditLog::query()->where('action', 'remediation.rollback.blocked')->count());
    }

    public function test_the_rollback_endpoint_refuses_protection_rules_and_tooling_in_ordinary_job_types(): void
    {
        $user = $this->makeUser(['remediation.execute']);

        [, $rules] = $this->actionWithRollbackHint(['possible' => true, 'job_type' => 'apply_policy', 'payload' => ['rules' => [['type' => 'workstation_protection', 'config' => ['initial_mode' => 'thawed']]]]]);
        $this->withHeaders($this->bearer($user))->postJson('/api/v1/admin/remediation/actions/'.$rules->id.'/rollback')
            ->assertForbidden()->assertJsonPath('code', 'protection_rule_type_reserved');

        [, $script] = $this->actionWithRollbackHint(['possible' => true, 'job_type' => 'run_command', 'payload' => ['script' => 'uwfmgr filter disable']]);
        $this->withHeaders($this->bearer($user))->postJson('/api/v1/admin/remediation/actions/'.$script->id.'/rollback')
            ->assertForbidden()->assertJsonPath('code', 'protection_tooling_reserved');

        // A manual-review hint (no job type) still maps to the ordinary run_command path.
        [, $ordinary] = $this->actionWithRollbackHint(['possible' => true, 'job_type' => 'run_command', 'payload' => ['command' => 'Write-Host rollback']]);
        $this->withHeaders($this->bearer($user))->postJson('/api/v1/admin/remediation/actions/'.$ordinary->id.'/rollback')->assertCreated();

        $this->assertSame(1, DmsJob::query()->count());
        $this->assertSame('run_command', DmsJob::query()->value('job_type'));
    }

    public function test_a_device_cannot_plant_a_protection_control_in_a_rollback_hint(): void
    {
        $device = $this->makeDevice();
        $plan = RemediationPlan::query()->create(['id' => (string) Str::uuid(), 'source_type' => 'manual', 'source_id' => (string) Str::uuid(), 'risk_level' => 'medium', 'status' => 'executing', 'summary' => []]);

        $report = function (array $hint) use ($device, $plan): RemediationActionResult {
            $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'run_command', 'status' => 'queued', 'priority' => 70, 'payload' => ['script' => 'Get-Date'], 'target_type' => 'device', 'target_id' => $device->id]);
            $run = JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);
            $action = RemediationAction::query()->create(['id' => (string) Str::uuid(), 'plan_id' => $plan->id, 'action_order' => RemediationAction::query()->where('plan_id', $plan->id)->count() + 1, 'action_type' => 'run_approved_command', 'target_device_id' => $device->id, 'args' => [], 'guardrail_snapshot' => [], 'approval_required' => false, 'status' => 'queued']);
            $result = RemediationActionResult::query()->create(['id' => (string) Str::uuid(), 'action_id' => $action->id, 'job_id' => $job->id, 'job_run_id' => $run->id, 'status' => 'queued', 'started_at' => now()]);

            $this->postJson('/api/v1/device/job-result', [
                'job_run_id' => $run->id,
                'device_id' => $device->id,
                'status' => 'failed',
                'exit_code' => 1,
                'result_payload' => ['error' => 'boom'],
                'rollback_hint' => $hint,
            ])->assertOk();

            return $result->fresh();
        };

        foreach (['protection_set_mode', 'power_action', 'wake_on_lan', 'notify_users'] as $jobType) {
            $stored = $report(['possible' => true, 'job_type' => $jobType, 'payload' => ['mode' => 'thawed']])->evidence['rollback_hint'];

            $this->assertSame(['possible' => false, 'blocked' => 'protection_job_type_reserved', 'blocked_job_type' => $jobType], $stored, $jobType);
        }
        $this->assertSame(0, ActionRollback::query()->count(), 'no rollback became available');

        // An ordinary hint is stored exactly as reported.
        $hint = ['possible' => true, 'job_type' => 'run_command', 'payload' => ['script' => 'Write-Host rollback']];
        $this->assertSame($hint, $report($hint)->evidence['rollback_hint']);
        $this->assertSame(1, ActionRollback::query()->where('status', 'available')->count());
    }

    public function test_the_autonomous_rollback_records_a_blocked_rollback_instead_of_creating_a_protection_job(): void
    {
        foreach (['protection_set_mode', 'power_action', 'wake_on_lan'] as $jobType) {
            [$plan] = $this->actionWithRollbackHint(['possible' => true, 'job_type' => $jobType, 'payload' => ['mode' => 'thawed']]);
            $device = RemediationAction::query()->where('plan_id', $plan->id)->value('target_device_id');
            $decision = AutonomousDecision::query()->create([
                'id' => (string) Str::uuid(),
                'device_id' => $device,
                'trigger_source' => 'test',
                'recommended_action' => 'run_approved_command',
                'decision_mode' => 'approval_required',
                'status' => 'executed',
                'execution_reference' => $plan->id,
            ]);

            $result = app(AutonomousDecisionExecutor::class)->rollback($decision);

            $this->assertSame('executed', $result->status, 'nothing was rolled back, so the decision is not marked rolled back');
            $this->assertNull($result->rollback_reference);
            $blocked = ActionRollback::query()->where('rollback_action_type', $jobType)->firstOrFail();
            $this->assertSame('blocked', $blocked->status);
            $this->assertSame('protection_job_type_reserved', $blocked->result['blocked']);
        }

        $this->assertSame(0, DmsJob::query()->count());
        $this->assertSame(3, AuditLog::query()->where('action', 'autonomous.decision.rollback_blocked')->count());
    }

    public function test_the_autonomous_rollback_still_creates_ordinary_rollback_jobs(): void
    {
        [$plan] = $this->actionWithRollbackHint(['possible' => true, 'job_type' => 'run_command', 'payload' => ['script' => 'Write-Host rollback']]);
        $decision = AutonomousDecision::query()->create([
            'id' => (string) Str::uuid(),
            'device_id' => RemediationAction::query()->where('plan_id', $plan->id)->value('target_device_id'),
            'trigger_source' => 'test',
            'recommended_action' => 'run_approved_command',
            'decision_mode' => 'approval_required',
            'status' => 'executed',
            'execution_reference' => $plan->id,
        ]);

        $result = app(AutonomousDecisionExecutor::class)->rollback($decision);

        $this->assertSame('rolled_back', $result->status);
        $this->assertSame('run_command', DmsJob::query()->value('job_type'));
    }

    /**
     * @param  array<string,mixed>  $overrides
     */
    private function definitionRow(string $key, array $overrides = []): AutonomousActionDefinition
    {
        return AutonomousActionDefinition::query()->create(array_merge([
            'id' => (string) Str::uuid(),
            'tenant_id' => null,
            'action_key' => $key,
            'display_name' => Str::headline($key),
            'description' => 'test row',
            'supported_target_types' => ['device'],
            'required_parameters' => [],
            'safety_class' => 'moderate',
            'reversible' => false,
            'rollback_handler' => null,
            'recommended_approval_mode' => 'approval_required',
            'cooldown_minutes' => 15,
            'requires_online' => true,
            'supports_offline' => false,
            'tenant_compatible' => true,
            'execution_strategy' => 'job',
            'default_payload' => [],
            'enabled' => true,
        ], $overrides));
    }
}
