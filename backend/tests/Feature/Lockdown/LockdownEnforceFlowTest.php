<?php

namespace Tests\Feature\Lockdown;

use App\Models\AuditLog;
use App\Models\DmsJob;
use App\Models\Lockdown\LockdownApproval;
use App\Models\Lockdown\LockdownKillSwitchEvent;
use App\Models\Lockdown\LockdownRevision;
use App\Services\Lockdown\AppControlRuleValidator;
use App\Services\Lockdown\LockdownActor;
use App\Services\Lockdown\LockdownException;
use App\Services\Lockdown\LockdownPolicyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesLockdownFixtures;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Enforce needs a ready audit on every PC and the acting admin's own password. Refusals are server-side.
 */
class LockdownEnforceFlowTest extends TestCase
{
    use CreatesLockdownFixtures;
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function service(): LockdownPolicyService
    {
        return app(LockdownPolicyService::class);
    }

    private function refusal(callable $fn): LockdownException
    {
        try {
            $fn();
        } catch (LockdownException $e) {
            return $e;
        }
        $this->fail('Expected a LockdownException.');
    }

    public function test_creating_the_audit_policy_assigns_it_records_revision_one_and_queues_the_job(): void
    {
        $alice = $this->lockdownUser();
        [$policy, $devices, $group] = $this->auditPolicyOnGroup($alice);

        $current = $this->service()->current($policy);
        $this->assertSame('audit', $current['config']['mode']);
        $this->assertSame(1, LockdownRevision::query()->where('policy_id', $policy->id)->count());
        $this->assertDatabaseHas('policy_assignments', ['policy_version_id' => $current['version']->id, 'target_type' => 'group', 'target_id' => $group->id]);

        $job = DmsJob::query()->where('job_type', 'apply_policy')->first();
        $this->assertSame('app_control', $job->payload['rules'][0]['type']);
        $this->assertSame('audit', $job->payload['rules'][0]['config']['mode']);
        $this->assertDatabaseCount('job_runs', count($devices));
    }

    public function test_the_enforce_preset_cannot_be_created_directly_and_a_pc_has_only_one_policy(): void
    {
        $alice = $this->lockdownUser();
        [, , $group] = $this->auditPolicyOnGroup($alice);

        $e = $this->refusal(fn () => $this->service()->createFromPreset('app_control_enforce', 'group', $group->id, $alice, LockdownActor::HUMAN));
        $this->assertSame('enforce_needs_approval', $e->errorCode);

        $e = $this->refusal(fn () => $this->service()->createFromPreset('app_control_audit', 'group', $group->id, $alice, LockdownActor::HUMAN));
        $this->assertSame('already_assigned', $e->errorCode);
    }

    public function test_enforce_is_refused_for_every_gate_failure(): void
    {
        $alice = $this->lockdownUser();
        [$policy, [$a, $b]] = $this->auditPolicyOnGroup($alice);
        $ask = fn () => $this->service()->requestEnforce($policy, $alice, LockdownActor::HUMAN);

        // No report at all.
        $e = $this->refusal($ask);
        $this->assertSame('gate_refused', $e->errorCode);
        $this->assertSame('no_report', collect($e->details['devices'])->firstWhere('device_id', $a->id)['code']);

        // One device far short of the audit hours.
        $this->storeReport($a, ['audit_hours' => 96]);
        $this->storeReport($b, ['audit_hours' => 10]);
        $e = $this->refusal($ask);
        $this->assertSame('audit_period_not_met', collect($e->details['devices'])->firstWhere('device_id', $b->id)['code']);
        $this->assertStringContainsString('1 of 2', $e->getMessage());

        // DMS itself would be blocked on one device.
        $this->storeReport($b, ['audit_hours' => 96, 'events' => ['dms_component_would_block' => 3]]);
        $e = $this->refusal($ask);
        $this->assertSame('dms_component_would_block', collect($e->details['devices'])->firstWhere('device_id', $b->id)['code']);

        // The log could not be read.
        $this->storeReport($b, ['audit_hours' => 96]);
        \App\Models\Lockdown\AppControlReport::query()->where('device_id', $b->id)->update(['events_available' => false]);
        $e = $this->refusal($ask);
        $this->assertSame('audit_events_unavailable', collect($e->details['devices'])->firstWhere('device_id', $b->id)['code']);

        // The DMS policy is gone from the PC.
        $this->storeReport($b, ['dms_policy_present' => false]);
        $e = $this->refusal($ask);
        $this->assertSame('dms_policy_missing', collect($e->details['devices'])->firstWhere('device_id', $b->id)['code']);

        // A stale report is not evidence.
        $this->storeReport($b);
        \App\Models\Lockdown\AppControlReport::query()->where('device_id', $b->id)->update(['collected_at' => now()->subDays(5)]);
        $e = $this->refusal($ask);
        $this->assertSame('stale_report', collect($e->details['devices'])->firstWhere('device_id', $b->id)['code']);

        $this->assertSame(0, LockdownApproval::query()->count());
        $this->assertSame('audit', $this->service()->current($policy)['config']['mode']);
    }

    public function test_a_policy_without_devices_cannot_be_enforced(): void
    {
        $alice = $this->lockdownUser();
        $group = $this->makeGroup([], 'Empty');
        $policy = $this->service()->createFromPreset('app_control_audit', 'group', $group->id, $alice, LockdownActor::HUMAN);

        $this->assertSame('no_devices', $this->refusal(fn () => $this->service()->requestEnforce($policy, $alice, LockdownActor::HUMAN))->errorCode);
    }

    public function test_an_older_pending_request_can_be_approved_by_anyone_with_permission_even_the_requester_and_the_rule_carries_a_server_built_approval(): void
    {
        $alice = $this->lockdownUser();
        $bob = $this->lockdownUser();
        [$policy, $devices] = $this->auditPolicyOnGroup($alice);
        foreach ($devices as $device) {
            $this->storeReport($device);
        }

        $approval = $this->service()->requestEnforce($policy, $alice, LockdownActor::HUMAN, 'Term starts Monday');
        $this->assertSame('pending', $approval->status);
        $this->assertSame('human', $approval->requested_actor_type);
        $this->assertNotNull($approval->gate_snapshot);
        // Nothing is enforced yet.
        $this->assertSame('audit', $this->service()->current($policy)['config']['mode']);

        // The requester may approve too: there is no second-person rule any more.
        $done = $this->service()->decide($approval, $bob, LockdownActor::HUMAN, true);
        $this->assertSame('approved', $done->status);
        $this->assertSame('human', $done->approver_type);

        $config = $this->service()->current($policy)['config'];
        $this->assertSame('enforce', $config['mode']);
        $this->assertSame($approval->display_id, $config['approval']['approval_id']);
        $this->assertSame($bob->email, $config['approval']['approved_by']);
        $this->assertSame('human', $config['approval']['approver_type']);
        $this->assertTrue(app(AppControlRuleValidator::class)->validate($config)['valid']);

        // The enforce version was queued for the PCs, with the approval in the payload.
        $job = DmsJob::query()->where('job_type', 'apply_policy')->latest('created_at')->get()->first(fn ($j) => ($j->payload['rules'][0]['config']['mode'] ?? null) === 'enforce');
        $this->assertNotNull($job);
        $this->assertSame('human', $job->payload['rules'][0]['config']['approval']['approver_type']);

        // Revisions, approvals and the audit trail were persisted.
        $this->assertTrue(LockdownRevision::query()->where('policy_id', $policy->id)->where('mode', 'enforce')->where('approval_id', $approval->id)->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'lockdown.approval.request')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'lockdown.approval.approve')->exists());

        // Changing the content after the approval invalidates it for the validator.
        $tampered = $config;
        $tampered['allow_paths'] = ['C:\\Program Files\\Vendor\\*'];
        $result = app(AppControlRuleValidator::class)->validate($tampered);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('different content', $result['errors'][0]['message']);
    }

    public function test_the_requester_can_approve_their_own_request_and_it_stays_recorded(): void
    {
        $alice = $this->lockdownUser();
        [$policy, $devices] = $this->auditPolicyOnGroup($alice, 1);
        $this->storeReport($devices[0]);

        $approval = $this->service()->requestEnforce($policy, $alice, LockdownActor::HUMAN);
        $this->service()->decide($approval, $alice, LockdownActor::HUMAN, true);

        $this->assertSame('enforce', $this->service()->current($policy)['config']['mode']);
        $this->assertSame($alice->email, LockdownApproval::query()->first()->approved_by_label);
    }

    public function test_enforce_with_the_right_password_publishes_at_once_with_an_approval_by_the_same_admin_and_a_wrong_password_changes_nothing(): void
    {
        $alice = $this->lockdownUser();
        [$policy, $devices] = $this->auditPolicyOnGroup($alice, 1);
        $this->storeReport($devices[0]);
        $url = route('admin.lockdown.policies.request-enforce', ['policyId' => $policy->id]);
        $this->actingAs($alice);

        // Wrong password: refused, nothing created, denial audited.
        $this->post($url, ['confirm' => 'ENFORCE', 'confirm_password' => 'not-it'])->assertSessionHasErrors('confirm_password');
        $this->post($url, ['confirm' => 'ENFORCE'])->assertSessionHasErrors('confirm_password');
        $this->assertSame(0, LockdownApproval::query()->count());
        $this->assertSame('audit', $this->service()->current($policy)['config']['mode']);
        $this->assertTrue(AuditLog::query()->where('action', 'lockdown.enforce.denied')->exists());

        // Right password: one step, published at once.
        $this->post($url, ['confirm' => 'ENFORCE', 'confirm_password' => 'password', 'reason' => 'Monday'])->assertSessionHas('status');
        $config = $this->service()->current($policy)['config'];
        $this->assertSame('enforce', $config['mode']);
        $this->assertTrue(AuditLog::query()->where('action', 'lockdown.enforce.confirmed')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'lockdown.approval.approve')->exists());

        // The agent contract: an approval object made by the admin who confirmed, human, fresh, and accepted by the server validator.
        $approval = LockdownApproval::query()->firstOrFail();
        $this->assertSame('approved', $approval->status);
        $this->assertSame($alice->id, $approval->requested_by);
        $this->assertSame($alice->id, $approval->approved_by);
        $this->assertSame($approval->display_id, $config['approval']['approval_id']);
        $this->assertSame($alice->email, $config['approval']['approved_by']);
        $this->assertSame('human', $config['approval']['approver_type']);
        $at = \Carbon\Carbon::parse($config['approval']['approved_at_utc']);
        $this->assertTrue($at->between(now()->subMinutes(2), now()->addMinute()));
        $this->assertTrue(app(AppControlRuleValidator::class)->validate($config)['valid']);
        $job = DmsJob::query()->where('job_type', 'apply_policy')->latest('created_at')->get()->first(fn ($j) => ($j->payload['rules'][0]['config']['mode'] ?? null) === 'enforce');
        $this->assertNotNull($job);
        $this->assertSame($alice->email, $job->payload['rules'][0]['config']['approval']['approved_by']);
    }

    public function test_the_gate_is_checked_again_when_the_approval_is_decided(): void
    {
        $alice = $this->lockdownUser();
        $bob = $this->lockdownUser();
        [$policy, [$a, $b]] = $this->auditPolicyOnGroup($alice);
        $this->storeReport($a);
        $this->storeReport($b);
        $approval = $this->service()->requestEnforce($policy, $alice, LockdownActor::HUMAN);

        // Between the request and the decision DMS would be blocked on a PC.
        $this->storeReport($b, ['events' => ['dms_component_would_block' => 1]]);
        $e = $this->refusal(fn () => $this->service()->decide($approval, $bob, LockdownActor::HUMAN, true));

        $this->assertSame('gate_refused', $e->errorCode);
        $this->assertSame('pending', $approval->fresh()->status);
        $this->assertSame('audit', $this->service()->current($policy)['config']['mode']);
    }

    public function test_a_request_goes_stale_when_the_policy_changed_after_it_was_made(): void
    {
        $alice = $this->lockdownUser();
        $bob = $this->lockdownUser();
        [$policy, $devices] = $this->auditPolicyOnGroup($alice);
        foreach ($devices as $d) {
            $this->storeReport($d);
        }
        $approval = $this->service()->requestEnforce($policy, $alice, LockdownActor::HUMAN);

        // A new allowed app is published (audit mode: applies immediately) while the request waits.
        $this->service()->allowApp($policy, ['kind' => 'hash', 'sha256' => str_repeat('CD', 32), 'name' => 'Tool'], $alice, LockdownActor::HUMAN);

        $this->assertSame('stale_request', $this->refusal(fn () => $this->service()->decide($approval, $bob, LockdownActor::HUMAN, true))->errorCode);
        $this->assertSame('audit', $this->service()->current($policy)['config']['mode']);
    }

    public function test_supplemental_changes_do_not_restart_the_audit_requirement_but_base_changes_do(): void
    {
        $alice = $this->lockdownUser();
        [$policy, $devices] = $this->auditPolicyOnGroup($alice, 1);
        $this->storeReport($devices[0], ['revision' => 1]);

        // Allowing an app: revision 2, base content unchanged. The PC still reports revision 1 and still passes the gate.
        $this->service()->allowApp($policy, ['kind' => 'hash', 'sha256' => str_repeat('CD', 32), 'name' => 'Tool'], $alice, LockdownActor::HUMAN);
        $config = $this->service()->current($policy)['config'];
        $this->assertSame(2, $config['revision']);
        $readiness = app(\App\Services\Lockdown\EnforceReadiness::class);
        $this->assertSame(1, $readiness->baseRevision($policy->id, $config));
        $this->assertTrue($readiness->forPolicy($policy->id, $config)['ready']);

        // A base change (deny list) at revision 3: a PC that only deployed revision 2 has not audited this base yet.
        $base = $config;
        $base['revision'] = 3;
        $base['include_default_deny'] = false;
        LockdownRevision::query()->create(['policy_id' => $policy->id, 'revision' => 3, 'mode' => 'audit', 'config_sha256' => \App\Services\Lockdown\LockdownConfig::hash($base), 'config' => $base, 'change_kind' => 'edit']);
        $this->assertSame(3, $readiness->baseRevision($policy->id, $base));
        $this->storeReport($devices[0], ['revision' => 2]);
        $gate = $readiness->forPolicy($policy->id, $base);
        $this->assertFalse($gate['ready']);
        $this->assertSame('audit_outdated', $gate['devices'][0]['code']);
    }

    public function test_a_rejected_request_changes_nothing_and_an_expired_one_cannot_be_approved(): void
    {
        $alice = $this->lockdownUser();
        $bob = $this->lockdownUser();
        [$policy, $devices] = $this->auditPolicyOnGroup($alice, 1);
        $this->storeReport($devices[0]);

        $approval = $this->service()->requestEnforce($policy, $alice, LockdownActor::HUMAN);
        $this->service()->decide($approval, $bob, LockdownActor::HUMAN, false);
        $this->assertSame('rejected', $approval->fresh()->status);
        $this->assertSame('audit', $this->service()->current($policy)['config']['mode']);

        $second = $this->service()->requestEnforce($policy, $alice, LockdownActor::HUMAN);
        $second->update(['expires_at' => now()->subMinute()]);
        $this->assertSame('expired', $this->refusal(fn () => $this->service()->decide($second, $bob, LockdownActor::HUMAN, true))->errorCode);
    }

    public function test_the_approver_needs_the_enforce_permission(): void
    {
        $alice = $this->lockdownUser();
        $viewer = $this->lockdownUser(['app_control.view', 'app_control.audit']);
        [$policy, $devices] = $this->auditPolicyOnGroup($alice, 1);
        $this->storeReport($devices[0]);
        $approval = $this->service()->requestEnforce($policy, $alice, LockdownActor::HUMAN);

        $this->assertSame('forbidden', $this->refusal(fn () => $this->service()->decide($approval, $viewer, LockdownActor::HUMAN, true))->errorCode);
    }

    public function test_the_kill_switch_is_one_call_without_approval_and_is_audited(): void
    {
        $alice = $this->lockdownUser(['app_control.view', 'app_control.killswitch']);
        $device = $this->makeDevice();

        $event = $this->service()->killSwitch($device, $alice, LockdownActor::HUMAN, 'Lab is locked out');

        $job = DmsJob::query()->where('job_type', 'app_control_revert_to_audit')->first();
        $this->assertSame($device->id, $job->target_id);
        $this->assertSame('Lab is locked out', $job->payload['reason']);
        $this->assertTrue($job->expires_at->lt(now()->addMinutes(20)), 'short expiry');
        $this->assertDatabaseHas('job_runs', ['job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);
        $this->assertSame('human', LockdownKillSwitchEvent::query()->find($event->id)->actor_type);
        $this->assertTrue(AuditLog::query()->where('action', 'lockdown.kill_switch')->where('entity_id', $device->id)->exists());
        $this->assertSame(0, LockdownApproval::query()->count());
    }

    public function test_back_to_audit_publishes_audit_and_kills_every_pc_and_drops_pending_requests(): void
    {
        $alice = $this->lockdownUser();
        $bob = $this->lockdownUser();
        [$policy, $devices] = $this->auditPolicyOnGroup($alice);
        foreach ($devices as $d) {
            $this->storeReport($d);
        }
        $this->service()->decide($this->service()->requestEnforce($policy, $alice, LockdownActor::HUMAN), $bob, LockdownActor::HUMAN, true);
        $this->assertSame('enforce', $this->service()->current($policy)['config']['mode']);

        $count = $this->service()->revertPolicyToAudit($policy, $alice, LockdownActor::HUMAN, 'Exam day problem');

        $this->assertSame(2, $count);
        $config = $this->service()->current($policy)['config'];
        $this->assertSame('audit', $config['mode']);
        $this->assertArrayNotHasKey('approval', $config);
        $this->assertSame(2, DmsJob::query()->where('job_type', 'app_control_revert_to_audit')->count());
        $kinds = LockdownRevision::query()->where('policy_id', $policy->id)->pluck('change_kind')->all();
        $this->assertContains('enforce', $kinds);
        $this->assertContains('back_to_audit', $kinds);
    }
}
