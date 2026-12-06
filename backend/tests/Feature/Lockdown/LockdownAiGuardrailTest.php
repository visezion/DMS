<?php

namespace Tests\Feature\Lockdown;

use App\Domain\Remediation\GuardrailService;
use App\Domain\Remediation\ProtectionJobGuard;
use App\Exceptions\ProtectionException;
use App\Models\DmsJob;
use App\Models\Lockdown\LockdownApproval;
use App\Services\Lockdown\LockdownActor;
use App\Services\Lockdown\LockdownException;
use App\Services\Lockdown\LockdownPolicyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesLockdownFixtures;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * AI and automation may read and propose; they may never enforce, remove, approve or (by default) use the kill switch.
 */
class LockdownAiGuardrailTest extends TestCase
{
    use CreatesLockdownFixtures;
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_app_control_and_device_control_rules_are_reserved_from_ai_payloads(): void
    {
        $this->assertContains('app_control', ProtectionJobGuard::RESERVED_RULE_TYPES);
        $this->assertContains('device_control', ProtectionJobGuard::RESERVED_RULE_TYPES);

        foreach (['app_control', 'device_control'] as $type) {
            $violation = ProtectionJobGuard::violation('apply_policy', ['rules' => [['type' => $type, 'config' => ['mode' => 'enforce']]]]);
            $this->assertSame(ProtectionJobGuard::CODE_RULE_TYPE, $violation['code'], $type);
        }
        $this->assertNull(ProtectionJobGuard::violation('apply_policy', ['rules' => [['type' => 'registry', 'config' => []]]]));
    }

    public function test_app_control_jobs_are_reserved_from_ai_paths_including_the_kill_switch(): void
    {
        foreach (['app_control_revert_to_audit', 'app_control_remove', 'app_control_report', 'APP_CONTROL_REMOVE'] as $jobType) {
            $violation = ProtectionJobGuard::violation($jobType, []);
            $this->assertSame(ProtectionJobGuard::CODE_LOCKDOWN_JOB, $violation['code'], $jobType);
            try {
                ProtectionJobGuard::assertAllowed($jobType, [], 'test');
                $this->fail('assertAllowed must refuse '.$jobType);
            } catch (ProtectionException $e) {
                $this->assertSame(403, $e->status);
            }
        }
    }

    public function test_the_kill_switch_stays_closed_to_ai_unless_the_install_opens_it(): void
    {
        $this->assertFalse((bool) config('lockdown.ai_may_use_kill_switch'));
        $this->assertNotNull(ProtectionJobGuard::violation('app_control_revert_to_audit', []));
        // Removal and report stay closed even when the kill switch is opened.
        config(['lockdown.ai_may_use_kill_switch' => true]);
        $this->assertNull(ProtectionJobGuard::violation('app_control_revert_to_audit', []));
        $this->assertNotNull(ProtectionJobGuard::violation('app_control_remove', []));
    }

    public function test_the_guardrail_service_refuses_an_ai_proposed_app_control_policy(): void
    {
        $result = app(GuardrailService::class)->evaluate([
            'action_type' => 'apply_policy',
            'arguments' => ['rules' => [['type' => 'app_control', 'config' => ['mode' => 'enforce']]]],
        ]);

        $this->assertFalse($result['allowed']);
        $this->assertSame(ProtectionJobGuard::CODE_RULE_TYPE, $result['code']);
    }

    public function test_a_non_human_actor_cannot_enforce_approve_allow_remove_or_create(): void
    {
        $alice = $this->lockdownUser();
        $bob = $this->lockdownUser();
        [$policy, $devices] = $this->auditPolicyOnGroup($alice, 1);
        $this->storeReport($devices[0]);
        $service = app(LockdownPolicyService::class);

        foreach ([LockdownActor::SERVICE, LockdownActor::AI] as $actorType) {
            $calls = [
                'request' => fn () => $service->requestEnforce($policy, $alice, $actorType),
                'allow' => fn () => $service->allowApp($policy, ['kind' => 'hash', 'sha256' => str_repeat('AB', 32), 'name' => 'x'], $alice, $actorType),
                'remove' => fn () => $service->removeFromDevice($devices[0], $alice, $actorType),
                'create' => fn () => $service->createFromPreset('app_control_audit', 'device', $devices[0]->id, $alice, $actorType),
            ];
            foreach ($calls as $name => $call) {
                try {
                    $call();
                    $this->fail("$actorType must not be able to $name");
                } catch (LockdownException $e) {
                    $this->assertSame('human_required', $e->errorCode, "$actorType $name");
                }
            }
        }

        // Approving is human only too: a real request decided by an AI actor is refused and stays pending.
        $approval = $service->requestEnforce($policy, $alice, LockdownActor::HUMAN);
        try {
            $service->decide($approval, $bob, LockdownActor::AI, true);
            $this->fail('AI must not approve');
        } catch (LockdownException $e) {
            $this->assertSame('human_required', $e->errorCode);
        }
        $this->assertSame('pending', $approval->fresh()->status);
        $this->assertSame('audit', $service->current($policy)['config']['mode']);
    }

    public function test_an_approval_recorded_for_an_ai_requester_is_not_accepted_by_the_validator(): void
    {
        $alice = $this->lockdownUser();
        $bob = $this->lockdownUser();
        [$policy, $devices] = $this->auditPolicyOnGroup($alice, 1);
        $this->storeReport($devices[0]);
        $service = app(LockdownPolicyService::class);
        $approval = $service->requestEnforce($policy, $alice, LockdownActor::HUMAN);
        $service->decide($approval, $bob, LockdownActor::HUMAN, true);
        $config = $service->current($policy)['config'];
        $this->assertTrue(app(\App\Services\Lockdown\AppControlRuleValidator::class)->validate($config)['valid']);

        LockdownApproval::query()->whereKey($approval->id)->update(['requested_actor_type' => 'ai']);
        $this->assertFalse(app(\App\Services\Lockdown\AppControlRuleValidator::class)->validate($config)['valid']);

        LockdownApproval::query()->whereKey($approval->id)->update(['requested_actor_type' => 'human', 'approver_type' => 'service']);
        $this->assertFalse(app(\App\Services\Lockdown\AppControlRuleValidator::class)->validate($config)['valid']);
    }

    public function test_the_kill_switch_service_refuses_non_humans_by_default(): void
    {
        $alice = $this->lockdownUser();
        $device = $this->makeDevice();
        $service = app(LockdownPolicyService::class);

        try {
            $service->killSwitch($device, $alice, LockdownActor::AI, 'looks bad');
            $this->fail('AI must not use the kill switch by default');
        } catch (LockdownException $e) {
            $this->assertSame('ai_not_allowed', $e->errorCode);
        }
        $this->assertSame(0, DmsJob::query()->where('job_type', 'app_control_revert_to_audit')->count());

        config(['lockdown.ai_may_use_kill_switch' => true]);
        $service->killSwitch($device, $alice, LockdownActor::AI, 'configured');
        $this->assertSame(1, DmsJob::query()->where('job_type', 'app_control_revert_to_audit')->count());
    }

    public function test_an_api_token_session_is_never_a_human_actor_and_the_admin_job_api_refuses_lockdown_jobs(): void
    {
        $admin = $this->makeSuperAdmin();
        $device = $this->makeDevice();
        $headers = $this->bearer($admin);

        foreach (['app_control_revert_to_audit', 'app_control_remove', 'app_control_report'] as $type) {
            $this->postJson('/api/v1/admin/jobs', ['job_type' => $type, 'payload' => ['reason' => 'x'], 'target_type' => 'device', 'target_id' => $device->id], $headers)
                ->assertStatus(403)->assertJsonPath('code', 'lockdown_job_type_reserved');
        }
        $this->postJson('/api/v1/admin/jobs', ['job_type' => 'apply_policy', 'payload' => ['rules' => [['type' => 'app_control', 'config' => ['mode' => 'enforce']]]], 'target_type' => 'device', 'target_id' => $device->id], $headers)
            ->assertStatus(422)->assertJsonPath('code', 'lockdown_rule_invalid');
        $this->assertSame(0, DmsJob::query()->count());

        $request = \Illuminate\Http\Request::create('/x');
        $request->setUserResolver(fn () => $admin);
        $this->assertSame(LockdownActor::HUMAN, LockdownActor::fromRequest($request));
        $tokenUser = $admin->withAccessToken($admin->createToken('t')->accessToken);
        $request->setUserResolver(fn () => $tokenUser);
        $this->assertSame(LockdownActor::SERVICE, LockdownActor::fromRequest($request));
    }

    public function test_there_is_no_api_route_that_creates_or_decides_an_approval(): void
    {
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/') && (str_contains($route->uri(), 'lockdown') || str_contains($route->uri(), 'app-control') || str_contains($route->uri(), 'app_control'))) {
                $this->fail('API route that touches lockdown approvals: '.$route->uri());
            }
        }
        $this->assertTrue(true);
    }
}
