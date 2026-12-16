<?php

namespace Tests\Feature\Lockdown;

use App\Models\DmsJob;
use App\Models\Lockdown\LockdownApproval;
use App\Services\Lockdown\LockdownActor;
use App\Services\Lockdown\LockdownPolicyService;
use App\Services\Lockdown\LockdownText;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesLockdownFixtures;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class LockdownPagesTest extends TestCase
{
    use CreatesLockdownFixtures;
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_pages_need_the_view_permission(): void
    {
        $nobody = $this->makeUser(['devices.read']);
        $this->actingAs($nobody);
        $device = $this->makeDevice();

        $this->get(route('admin.lockdown.index'))->assertForbidden();
        $this->get(route('admin.lockdown.policies'))->assertForbidden();
        $this->get(route('admin.lockdown.devices.show', ['deviceId' => $device->id]))->assertForbidden();
        $this->post(route('admin.lockdown.devices.kill-switch', ['deviceId' => $device->id]))->assertForbidden();
    }

    public function test_actions_need_their_own_permission(): void
    {
        $viewer = $this->lockdownUser(['app_control.view']);
        [$policy, $devices] = $this->auditPolicyOnGroup($this->lockdownUser(), 1);
        $this->actingAs($viewer);

        $this->post(route('admin.lockdown.policies.request-enforce', ['policyId' => $policy->id]), ['confirm' => 'ENFORCE'])->assertForbidden();
        $this->post(route('admin.lockdown.devices.kill-switch', ['deviceId' => $devices[0]->id]))->assertForbidden();
        $this->post(route('admin.lockdown.policies.back-to-audit', ['policyId' => $policy->id]))->assertForbidden();
        $this->post(route('admin.lockdown.policies.store'), ['preset' => 'app_control_audit', 'target' => 'device:'.$devices[0]->id])->assertForbidden();
        $this->assertSame(0, DmsJob::query()->where('job_type', 'app_control_revert_to_audit')->count());
    }

    public function test_the_fleet_page_shows_modes_audit_progress_apps_ready_list_and_the_honest_notes(): void
    {
        $alice = $this->lockdownUser();
        [$policy, [$a, $b]] = $this->auditPolicyOnGroup($alice, 2);
        $this->storeReport($a, ['audit_hours' => 96]);
        $this->storeReport($b, ['audit_hours' => 12]);
        $this->actingAs($alice);

        $html = $this->get(route('admin.lockdown.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Application control', $html);
        $this->assertStringContainsString('Apps to approve', $html);
        $this->assertStringContainsString('labtool.exe', $html);
        $this->assertStringContainsString('Allow this app', $html);
        $this->assertStringContainsString('Ready to enforce', $html);
        $this->assertMatchesRegularExpression('/96 \/ 72 hours/', $html);
        $this->assertMatchesRegularExpression('/12 \/ 72 hours/', $html);
        $this->assertStringContainsString('1 of 2 PCs ready', $html);
        $this->assertStringContainsString(LockdownText::UNSIGNED_NOTE, $html);
        $this->assertStringContainsString('Users should not be local administrators', $html);
        $this->assertStringContainsString('data-lockdown-devices', $html);
        // Phone width and dark theme: the shared protection shell, wrapped tables and no fixed-width page.
        $this->assertStringContainsString('protection-shell', $html);
        $this->assertStringContainsString('overflow-x-auto', $html);
        $this->assertStringContainsString('name="viewport"', $html);
    }

    public function test_the_fleet_page_renders_with_nothing_reported(): void
    {
        $this->actingAs($this->lockdownUser());
        $html = $this->get(route('admin.lockdown.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Nothing to approve right now', $html);
        $this->assertStringContainsString('No application control policy yet', $html);
    }

    public function test_the_ready_card_offers_the_enforce_request_only_when_every_pc_passed(): void
    {
        $alice = $this->lockdownUser();
        [$policy, [$a, $b]] = $this->auditPolicyOnGroup($alice, 2);
        $this->storeReport($a);
        $this->actingAs($alice);

        $this->assertStringContainsString('data-ready="0"', $this->get(route('admin.lockdown.index'))->getContent());
        $show = $this->get(route('admin.lockdown.policies.show', ['policyId' => $policy->id]))->assertOk()->getContent();
        $this->assertStringContainsString('Not available yet', $show);
        $this->assertStringNotContainsString('data-request-enforce', $show);

        $this->storeReport($b);
        $this->assertStringContainsString('data-ready="1"', $this->get(route('admin.lockdown.index'))->getContent());
        $show = $this->get(route('admin.lockdown.policies.show', ['policyId' => $policy->id]))->getContent();
        $this->assertStringContainsString('data-request-enforce', $show);
        $this->assertStringContainsString('Type ENFORCE', $show);
    }

    public function test_requesting_enforce_through_the_page_is_refused_server_side_when_the_gate_fails_and_needs_the_typed_word(): void
    {
        $alice = $this->lockdownUser();
        [$policy, [$a, $b]] = $this->auditPolicyOnGroup($alice, 2);
        $this->storeReport($a);
        $this->storeReport($b, ['audit_hours' => 3]);
        $this->actingAs($alice);

        // The page hides the button, but the route itself refuses too.
        $this->post(route('admin.lockdown.policies.request-enforce', ['policyId' => $policy->id]), ['confirm' => 'ENFORCE', 'confirm_password' => 'password'])
            ->assertSessionHas('lockdown_error.code', 'gate_refused');
        $this->post(route('admin.lockdown.policies.request-enforce', ['policyId' => $policy->id]), ['confirm' => 'yes', 'confirm_password' => 'password'])
            ->assertSessionHasErrors('confirm');
        $this->assertSame(0, LockdownApproval::query()->count());

        $this->storeReport($b);
        $this->post(route('admin.lockdown.policies.request-enforce', ['policyId' => $policy->id]), ['confirm' => 'ENFORCE', 'confirm_password' => 'password', 'reason' => 'Monday'])
            ->assertSessionHas('status');
        $this->assertSame(0, LockdownApproval::query()->where('status', 'pending')->count());
        $this->assertSame(1, LockdownApproval::query()->where('status', 'approved')->count());
        $this->assertSame('enforce', app(LockdownPolicyService::class)->current($policy)['config']['mode']);
    }

    public function test_an_older_pending_approval_shows_on_the_pages_with_a_password_field_for_everyone_with_permission(): void
    {
        $alice = $this->lockdownUser();
        $bob = $this->lockdownUser();
        [$policy, $devices] = $this->auditPolicyOnGroup($alice, 1);
        $this->storeReport($devices[0]);
        $approval = app(LockdownPolicyService::class)->requestEnforce($policy, $alice, LockdownActor::HUMAN);

        $mine = $this->actingAs($alice)->get(route('admin.lockdown.index'))->getContent();
        $this->assertStringContainsString($approval->display_id, $mine);
        $this->assertStringNotContainsString('someone else has to approve it', $mine);
        $this->assertStringContainsString('data-approve', $mine);
        $this->assertStringContainsString('name="confirm_password"', $mine);

        $theirs = $this->actingAs($bob)->get(route('admin.lockdown.index'))->getContent();
        $this->assertStringContainsString('data-approve', $theirs);
        $policies = $this->actingAs($bob)->get(route('admin.lockdown.policies'))->getContent();
        $this->assertStringContainsString('Waiting for approval', $policies);
        $this->assertStringNotContainsString('second person', $policies);
    }

    public function test_the_device_page_shows_lockdown_and_the_kill_switch_works_in_one_click(): void
    {
        $alice = $this->lockdownUser();
        [, [$device]] = $this->auditPolicyOnGroup($alice, 1);
        $this->storeReport($device, ['events' => ['dms_component_would_block' => 2], 'mode' => 'audit']);
        $this->actingAs($alice);

        $html = $this->get(route('admin.lockdown.devices.show', ['deviceId' => $device->id]))->assertOk()->getContent();
        $this->assertStringContainsString('Revert to audit now', $html);
        $this->assertStringContainsString('data-mode="audit"', $html);
        $this->assertStringContainsString('Programs seen', $html);
        $this->assertStringContainsString('DMS App Control', $html);

        $this->post(route('admin.lockdown.devices.kill-switch', ['deviceId' => $device->id]))->assertSessionHas('status');
        $this->assertSame(1, DmsJob::query()->where('job_type', 'app_control_revert_to_audit')->where('target_id', $device->id)->count());
        $this->assertStringContainsString('reverted to audit', $this->get(route('admin.lockdown.devices.show', ['deviceId' => $device->id]))->getContent());
    }

    public function test_the_last_refusal_is_explained_in_plain_words_and_system_policies_are_marked(): void
    {
        $alice = $this->lockdownUser();
        [, [$device]] = $this->auditPolicyOnGroup($alice, 1);
        $report = $this->agentReport();
        $report['active_policies'][] = ['policy_id' => '11111111-1111-1111-1111-111111111111', 'base_policy_id' => null, 'name' => 'Windows Default', 'version' => '1.0', 'system_policy' => true, 'signed' => true, 'enforced' => true, 'source' => 'citool'];
        app(\App\Services\Lockdown\AppControlReportIngestor::class)->store($device, $report, 'enforce_refused (audit_period_not_met): audit has run for 10 h', 'audit_period_not_met');
        $this->actingAs($alice);

        $html = $this->get(route('admin.lockdown.devices.show', ['deviceId' => $device->id]))->assertOk()->getContent();
        $this->assertStringContainsString('Audit has not run long enough on this PC yet.', $html);
        $this->assertStringContainsString('never changed by DMS', $html);
    }

    public function test_the_policies_page_lists_presets_without_the_enforce_one_and_creates_a_usb_policy(): void
    {
        $alice = $this->lockdownUser();
        $group = $this->makeGroup([$this->makeDevice()->id], 'Room 4');
        $this->actingAs($alice);

        $html = $this->get(route('admin.lockdown.policies'))->assertOk()->getContent();
        $this->assertStringContainsString('App Control — audit (recommended start)', $html);
        $this->assertStringContainsString('Block USB storage', $html);
        $this->assertStringContainsString('Read-only USB storage', $html);
        $this->assertStringNotContainsString('enforce (after audit)', $html);

        $this->post(route('admin.lockdown.policies.store'), ['preset' => 'usb_storage_read_only', 'target' => 'group:'.$group->id])->assertSessionHas('status');
        $job = DmsJob::query()->where('job_type', 'apply_policy')->firstOrFail();
        $this->assertSame('device_control', $job->payload['rules'][0]['type']);
        $this->assertSame('read_only', $job->payload['rules'][0]['config']['removable_storage']['removable_disks']);
        $this->assertStringContainsString('Read-only USB storage', $this->get(route('admin.lockdown.policies'))->getContent());

        // Enforce cannot be created directly through the form either.
        $this->post(route('admin.lockdown.policies.store'), ['preset' => 'app_control_enforce', 'target' => 'group:'.$group->id])->assertSessionHas('lockdown_error.code', 'enforce_needs_approval');
    }

    public function test_the_device_detail_page_carries_the_lockdown_section_and_the_layout_has_one_nav_link(): void
    {
        $alice = $this->lockdownUser(array_merge($this->lockdownPermissions, ['devices.read']));
        [, [$device]] = $this->auditPolicyOnGroup($alice, 1);
        $this->storeReport($device);
        $this->actingAs($alice);

        $html = $this->get(route('admin.devices.show', ['deviceId' => $device->id]))->assertOk()->getContent();
        $this->assertStringContainsString('data-lockdown-card', $html);
        $this->assertStringContainsString('Lockdown (application control)', $html);
        // One link on desktop and one on mobile.
        $this->assertSame(2, substr_count($html, 'data-lockdown-nav'));
    }

    public function test_users_without_the_permission_do_not_see_the_nav_link_or_the_device_card(): void
    {
        $user = $this->makeUser(['devices.read']);
        $device = $this->makeDevice();
        $this->actingAs($user);

        $html = $this->get(route('admin.devices.show', ['deviceId' => $device->id]))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-lockdown-nav', $html);
        $this->assertStringNotContainsString('data-lockdown-card', $html);
    }

    public function test_remove_needs_the_typed_word(): void
    {
        $alice = $this->lockdownUser();
        $device = $this->makeDevice();
        $this->actingAs($alice);

        $this->post(route('admin.lockdown.devices.remove', ['deviceId' => $device->id]), ['confirm' => 'no'])->assertSessionHasErrors('confirm');
        $this->assertSame(0, DmsJob::query()->where('job_type', 'app_control_remove')->count());
        $this->post(route('admin.lockdown.devices.remove', ['deviceId' => $device->id]), ['confirm' => 'REMOVE'])->assertSessionHas('status');
        $this->assertSame(1, DmsJob::query()->where('job_type', 'app_control_remove')->count());
    }

    public function test_remove_also_takes_the_policy_assigned_to_this_pc_off_it_and_names_a_group_that_still_reaches_it(): void
    {
        $alice = $this->lockdownUser();
        $this->actingAs($alice);
        $service = app(LockdownPolicyService::class);

        $direct = $this->makeDevice();
        $policy = $service->createFromPreset('app_control_audit', 'device', $direct->id, $alice, LockdownActor::HUMAN);
        $this->assertSame($policy->id, $service->policyForDevice($direct->id)?->id);

        $this->post(route('admin.lockdown.devices.remove', ['deviceId' => $direct->id]), ['confirm' => 'REMOVE'])
            ->assertSessionHas('status', 'Removal sent to "'.$direct->hostname.'". The policy "'.$policy->name.'" is no longer assigned to this PC.');
        $this->assertNull($service->policyForDevice($direct->id));
        $this->assertSame(1, DmsJob::query()->where('job_type', 'app_control_remove')->count());

        $member = $this->makeDevice(['hostname' => 'LAB-07']);
        $group = $this->makeGroup([$member->id], 'Lab Seven');
        $service->createFromPreset('app_control_audit', 'group', $group->id, $alice, LockdownActor::HUMAN);
        $status = $this->post(route('admin.lockdown.devices.remove', ['deviceId' => $member->id]), ['confirm' => 'REMOVE'])->getSession()->get('status');
        $this->assertSame('Removal sent to "LAB-07". It still reaches this PC through the group "'.$group->name.'", so DMS will deploy it again: take the PC out of that group, or remove the assignment of that group on the Policies page.', $status);
        $this->assertNotNull($service->policyForDevice($member->id), 'a group assignment stays: other PCs of the group still need it');

        $tr = app(UiTextLocalizer::class)->translatePlain($status, 'tr');
        $this->assertSame('', $tr['untranslated']);
        $this->assertStringContainsString('"LAB-07"', $tr['text']);
        $this->assertStringContainsString('"'.$group->name.'"', $tr['text']);
    }
}
