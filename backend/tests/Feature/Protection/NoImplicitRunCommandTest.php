<?php

namespace Tests\Feature\Protection;

use App\Models\DmsJob;
use App\Models\ProtectionCommand;
use App\Models\RemediationAction;
use App\Models\RemediationPlan;
use App\Services\Protection\ProtectionActionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * `run_command` is off on agents unless a signed agent policy enables it, so no server feature may send it implicitly.
 * Restart / shutdown travel as the typed `power_action` job (signed envelope, fixed arguments on the agent).
 */
class NoImplicitRunCommandTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_device_reboot_button_queues_a_typed_power_action_and_never_run_command(): void
    {
        $admin = $this->makeSuperAdmin();
        $device = $this->makeDevice();

        $this->actingAs($admin)
            ->from('/admin/devices')
            ->post(route('admin.devices.reboot', $device->id), ['admin_password' => 'password'])
            ->assertSessionHasNoErrors();

        $job = DmsJob::query()->sole();
        $this->assertSame('power_action', $job->job_type);
        $this->assertSame('restart', $job->payload['action']);
        $this->assertSame(0, (int) $job->payload['delay_seconds']);
        $this->assertArrayNotHasKey('script', $job->payload);
        $this->assertSame(0, DmsJob::query()->where('job_type', 'run_command')->count());
        $this->assertSame(1, ProtectionCommand::query()->where('action', ProtectionActionCatalog::POWER)->where('device_id', $device->id)->count());
    }

    public function test_a_wrong_admin_password_queues_nothing(): void
    {
        $admin = $this->makeSuperAdmin();
        $device = $this->makeDevice();

        $this->actingAs($admin)->post(route('admin.devices.reboot', $device->id), ['admin_password' => 'nope'])->assertSessionHasErrors('device_reboot');

        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_remediation_reboot_actions_are_blocked_and_never_become_a_shell_command(): void
    {
        $device = $this->makeDevice();
        $planner = app(\App\Domain\Remediation\RemediationPlannerService::class);

        foreach (['reboot_device', 'schedule_reboot'] as $actionType) {
            $plan = RemediationPlan::query()->create(['id' => (string) Str::uuid(), 'source_type' => 'manual', 'source_id' => (string) Str::uuid(), 'risk_level' => 'medium', 'status' => 'approved', 'requires_approval' => false, 'summary' => ['recommendation_confidence_score' => 1]]);
            $action = RemediationAction::query()->create(['id' => (string) Str::uuid(), 'plan_id' => $plan->id, 'action_order' => 1, 'action_type' => $actionType, 'target_device_id' => $device->id, 'args' => ['delay_seconds' => 10], 'guardrail_snapshot' => [], 'approval_required' => false, 'status' => 'pending']);

            $planner->execute($plan->fresh('actions'));

            $fresh = $action->fresh();
            $this->assertContains($fresh->status, ['blocked', 'pending_approval'], $actionType);
            if ($fresh->status === 'blocked') {
                $this->assertNotSame('queued', $fresh->status);
            }
        }

        $this->assertSame(0, DmsJob::query()->where('job_type', 'run_command')->count());
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_no_server_source_builds_a_power_command_line(): void
    {
        $offenders = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app')));
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            // Policy rules (scheduled tasks, UWF reboot_command) are applied by the agent's policy engine and may name shutdown.exe;
            // jobs must not.
            if (preg_match('/[\'"]script[\'"]\s*=>\s*[\'"][^\'"]*(shutdown\.exe|Restart-Computer|Stop-Computer)/i', $source) === 1) {
                $offenders[] = substr($file->getPathname(), strlen(base_path()) + 1);
            }
        }

        $this->assertSame([], $offenders, 'These files build a run_command script that restarts or shuts the device down; use power_action.');
    }

    public function test_the_run_command_form_states_the_agent_policy_requirement(): void
    {
        $admin = $this->makeSuperAdmin();

        $this->actingAs($admin)->get(route('admin.jobs'))
            ->assertOk()
            ->assertSee('run_command is off by default on agents', false)
            ->assertSee('signed agent policy', false);
    }

    public function test_queueing_run_command_warns_when_the_device_does_not_report_it_enabled(): void
    {
        $admin = $this->makeSuperAdmin();
        $off = $this->makeDevice(['tags' => ['agent_security' => ['run_command_enabled' => false]]]);

        $this->actingAs($admin)->post(route('admin.jobs.create'), [
            'job_type' => 'run_command',
            'target_type' => 'device',
            'target_id' => $off->id,
            'payload_json' => json_encode(['script' => 'whoami']),
            'approval_reason' => 'Check who the agent runs as',
            'confirm_password' => 'password',
        ])->assertSessionHas('warning');

        $on = $this->makeDevice(['tags' => ['agent_security' => ['run_command_enabled' => true]]]);
        $this->actingAs($admin)->post(route('admin.jobs.create'), [
            'job_type' => 'run_command',
            'target_type' => 'device',
            'target_id' => $on->id,
            'payload_json' => json_encode(['script' => 'whoami']),
            'approval_reason' => 'Check who the agent runs as',
            'confirm_password' => 'password',
        ])->assertSessionMissing('warning');
    }
}
