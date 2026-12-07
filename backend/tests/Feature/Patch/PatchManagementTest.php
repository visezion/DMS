<?php

namespace Tests\Feature\Patch;

use App\Domain\Remediation\ProtectionJobGuard;
use App\Integrations\EventCatalog;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Patch\PatchApproval;
use App\Models\Patch\PatchDeviceScan;
use App\Models\Patch\PatchDeviceUpdate;
use App\Models\Patch\PatchRing;
use App\Models\Patch\PatchRun;
use App\Models\Patch\PatchRunDevice;
use App\Models\Patch\PatchUpdate;
use App\Models\ProtectionCommand;
use App\Models\User;
use App\Services\Integrations\NotificationRouter;
use App\Services\Patch\PatchApprovalService;
use App\Services\Patch\PatchException;
use App\Services\Patch\PatchResultIngestor;
use App\Services\Patch\PatchRingService;
use App\Services\Patch\PatchRunEngine;
use App\Services\Patch\PatchRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class PatchManagementTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    private function protectDevice(Device $device, string $effective = 'protected', bool $engine = true): DeviceProtectionState
    {
        return DeviceProtectionState::query()->updateOrCreate(['device_id' => $device->id], [
            'id' => (string) Str::uuid(), 'engine_installed' => $engine, 'effective_state' => $effective,
            'display_status' => $effective, 'reported_at' => now(),
        ]);
    }

    /** @return array<string,mixed> */
    private function upd(string $id, string $kb, string $severity = 'critical', string $class = 'security'): array
    {
        return ['update_id' => $id, 'kb' => [$kb], 'title' => 'Update '.$kb, 'classification' => $class, 'severity' => $severity, 'size_bytes' => 5000000, 'reboot_behavior' => 'can_request', 'release_date' => now()->subDays(10)->toIso8601String()];
    }

    /** @param list<array<string,mixed>> $pending */
    private function scan(Device $device, array $pending, bool $reboot = false, bool $frozen = false): void
    {
        app(PatchResultIngestor::class)->ingestScan($device, ['pending' => $pending, 'reboot_required' => $reboot, 'frozen_session' => $frozen, 'protection_state' => 'protected', 'history' => [['title' => 'old', 'result' => 'succeeded']]]);
    }

    /** Completes a device job the way the check-in controller does: stores the result, then ingests patch results. */
    private function complete(?string $jobId, string $status, array $result): void
    {
        $this->assertNotNull($jobId);
        $run = JobRun::query()->where('job_id', $jobId)->firstOrFail();
        $run->forceFill(['status' => $status, 'result_payload' => $result])->save();
        $job = DmsJob::query()->findOrFail($jobId);
        if (str_starts_with($job->job_type, 'patch_')) {
            app(PatchResultIngestor::class)->ingestJobResult(Device::query()->findOrFail($run->device_id), $job, $result);
        }
    }

    private function rd(PatchRun $run): PatchRunDevice
    {
        return PatchRunDevice::query()->where('run_id', $run->id)->firstOrFail()->refresh();
    }

    private function tick(): array
    {
        return app(PatchRunEngine::class)->tick();
    }

    private function scenario(bool $protected = true, string $onFailure = 'keep_maintenance'): array
    {
        $device = $this->makeDevice();
        $this->protectDevice($device, $protected ? 'protected' : 'unprotected', $protected);
        $group = $this->makeGroup([$device->id], 'Pilot PCs');
        $ring = PatchRing::query()->create(['id' => (string) Str::uuid(), 'name' => 'Pilot', 'kind' => 'pilot', 'sort_order' => 1, 'device_group_id' => $group->id, 'quality_deferral_days' => 3, 'requires_approval' => true]);
        $this->scan($device, [$this->upd('id-1', 'KB1001'), $this->upd('id-2', 'KB1002', 'important')]);
        $requester = $this->makeUser(['patch.view', 'patch.run', 'patch.approve']);
        $approver = $this->makeUser(['patch.view', 'patch.approve', 'protection.operate']);
        app(PatchApprovalService::class)->decide(PatchUpdate::query()->where('update_id', 'id-1')->firstOrFail(), 'approved', null, $requester, 'human');
        $run = app(PatchRunService::class)->create(['name' => 'Pilot run', 'ring_id' => $ring->id, 'on_failure' => $onFailure, 'window_minutes' => 120], $requester, 'human');

        return [$device, $ring, $run, $requester, $approver];
    }

    // ---- scan ingestion and compliance -----------------------------------------------------------------------------

    public function test_a_scan_fills_the_catalogue_counts_by_severity_and_resolves_installed_updates(): void
    {
        $device = $this->makeDevice();
        $this->scan($device, [$this->upd('a', 'KB1'), $this->upd('b', 'KB2', 'important'), $this->upd('c', 'KB3', 'low', 'driver'), $this->upd('d', 'KB4', 'unknown', 'critical')]);

        $scan = PatchDeviceScan::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertSame(4, $scan->missing_total);
        $this->assertSame(2, $scan->missing_critical); // MSRC critical + Windows "Critical Updates" classification
        $this->assertSame(1, $scan->missing_important);
        $this->assertSame(1, $scan->missing_low);
        $this->assertSame(4, PatchUpdate::query()->count());

        $this->scan($device, [$this->upd('b', 'KB2', 'important')]);
        $this->assertSame(1, PatchDeviceUpdate::query()->where('device_id', $device->id)->where('state', 'missing')->count());
        $this->assertSame(3, PatchDeviceUpdate::query()->where('device_id', $device->id)->where('state', 'installed')->count());
        $this->assertSame(1, PatchUpdate::query()->where('update_id', 'b')->count()); // not duplicated
    }

    public function test_the_overview_never_counts_an_unscanned_device_as_up_to_date(): void
    {
        $scanned = $this->makeDevice();
        $this->makeDevice();
        $this->scan($scanned, []);
        $user = $this->makeUser(['patch.view']);
        $this->actingAs($user);

        $html = $this->get(route('admin.patch.index'))->assertOk()->getContent();
        $this->assertStringContainsString('1 of 2 PCs scanned', $html);
        $this->assertStringContainsString('1 PC(s) have not been scanned yet and are not counted as up to date', $html);
    }

    // ---- approvals ------------------------------------------------------------------------------------------------

    public function test_approvals_are_per_ring_declines_win_and_ai_cannot_approve(): void
    {
        $device = $this->makeDevice();
        $this->scan($device, [$this->upd('a', 'KB1')]);
        $update = PatchUpdate::query()->firstOrFail();
        $user = $this->makeUser(['patch.approve']);
        $ring = PatchRing::query()->create(['id' => (string) Str::uuid(), 'name' => 'Broad', 'kind' => 'broad', 'requires_approval' => true]);
        $svc = app(PatchApprovalService::class);

        $this->assertSame('pending', $svc->stateFor($update, $ring));
        $svc->decide($update, 'approved', $ring, $user, 'human');
        $this->assertSame('approved', $svc->stateFor($update, $ring));
        $this->assertSame('pending', $svc->stateFor($update, null));

        $svc->decide($update, 'declined', null, $user, 'human');
        $this->assertSame('declined', $svc->stateFor($update, $ring)); // a general decline beats the ring approval

        foreach (['ai', 'service'] as $actor) {
            try {
                $svc->decide($update, 'approved', null, $user, $actor);
                $this->fail('only a person may approve');
            } catch (PatchException $e) {
                $this->assertSame('human_required', $e->errorCode);
            }
        }
    }

    public function test_a_ring_without_approval_installs_everything_not_declined(): void
    {
        $device = $this->makeDevice();
        $group = $this->makeGroup([$device->id]);
        PatchRing::query()->create(['id' => (string) Str::uuid(), 'name' => 'Open', 'kind' => 'pilot', 'device_group_id' => $group->id, 'requires_approval' => false]);
        $this->scan($device, [$this->upd('a', 'KB1'), $this->upd('b', 'KB2')]);
        $user = $this->makeUser(['patch.approve']);
        $svc = app(PatchApprovalService::class);
        $svc->decide(PatchUpdate::query()->where('update_id', 'b')->firstOrFail(), 'declined', null, $user, 'human');

        $this->assertSame(['a'], array_map(fn ($u) => $u->update_id, $svc->approvedForDevice($device)));
    }

    public function test_auto_approval_waits_for_the_pilot_without_failures_and_never_touches_feature_updates(): void
    {
        $pilotDevice = $this->makeDevice();
        $broadDevice = $this->makeDevice();
        $pilot = PatchRing::query()->create(['id' => (string) Str::uuid(), 'name' => 'Pilot', 'kind' => 'pilot', 'sort_order' => 1, 'device_group_id' => $this->makeGroup([$pilotDevice->id])->id, 'requires_approval' => true,
            'auto_approve' => ['enabled' => true, 'classifications' => ['security'], 'severities' => [], 'soak_days' => 0]]);
        $broad = PatchRing::query()->create(['id' => (string) Str::uuid(), 'name' => 'Broad', 'kind' => 'broad', 'sort_order' => 2, 'device_group_id' => $this->makeGroup([$broadDevice->id])->id, 'requires_approval' => true,
            'auto_approve' => ['enabled' => true, 'classifications' => ['security'], 'severities' => [], 'soak_days' => 3]]);
        foreach ([$pilotDevice, $broadDevice] as $d) {
            $this->scan($d, [$this->upd('sec', 'KB10'), $this->upd('feat', 'KB11', 'low', 'feature')]);
        }
        $svc = app(PatchApprovalService::class);
        $sec = PatchUpdate::query()->where('update_id', 'sec')->firstOrFail();
        $sec->forceFill(['first_seen_at' => now()->subDays(1)])->save();

        $this->assertSame(1, $svc->runAutoApprovals());                       // pilot: soak 0 days, security only
        $this->assertSame('approved', $svc->stateFor($sec, $pilot));
        $this->assertSame('pending', $svc->stateFor(PatchUpdate::query()->where('update_id', 'feat')->firstOrFail(), $pilot));
        $this->assertSame('pending', $svc->stateFor($sec, $broad));            // not yet: not installed in the pilot, no waiting days

        // Installed in the pilot, but only 1 day ago: broad still waits for its 3 days.
        $this->scan($pilotDevice, [$this->upd('feat', 'KB11', 'low', 'feature')]);
        PatchApproval::query()->where('ring_id', $pilot->id)->update(['decided_at' => now()->subDays(1)]);
        $this->assertSame(0, $svc->runAutoApprovals());

        PatchApproval::query()->where('ring_id', $pilot->id)->update(['decided_at' => now()->subDays(4)]);
        $this->assertSame(1, $svc->runAutoApprovals());
        $this->assertSame('approved', $svc->stateFor($sec, $broad));
        $this->assertTrue(PatchApproval::query()->where('ring_id', $broad->id)->firstOrFail()->automatic);

        // A failure in the pilot blocks the next ring.
        $this->scan($broadDevice, [$this->upd('sec2', 'KB12')]);
        $this->scan($pilotDevice, [$this->upd('sec2', 'KB12')]);
        $sec2 = PatchUpdate::query()->where('update_id', 'sec2')->firstOrFail();
        $sec2->forceFill(['first_seen_at' => now()->subDays(9)])->save();
        $svc->runAutoApprovals();
        PatchApproval::query()->where('ring_id', $pilot->id)->where('patch_update_id', $sec2->id)->update(['decided_at' => now()->subDays(9)]);
        app(PatchResultIngestor::class)->ingestInstall($pilotDevice, ['failed' => [['update_id' => 'sec2', 'error' => 'boom']]]);
        $this->assertSame(0, $svc->runAutoApprovals());
        $this->assertSame('pending', $svc->stateFor($sec2, $broad));
    }

    // ---- rings ----------------------------------------------------------------------------------------------------

    public function test_ring_validation_matches_the_agent_limits_and_builds_the_policy_payload(): void
    {
        $user = $this->makeUser(['patch.approve']);
        $svc = app(PatchRingService::class);
        foreach ([['quality_deferral_days' => 31], ['feature_deferral_days' => 366], ['active_hours_start' => 2, 'active_hours_end' => 22], ['target_release_version' => 'latest'], ['auto_update_option' => 1]] as $bad) {
            try {
                $svc->save(['name' => 'X'] + $bad, $user, 'human');
                $this->fail('must reject '.json_encode($bad));
            } catch (PatchException $e) {
                $this->assertSame('invalid_ring', $e->errorCode);
            }
        }
        $ring = $svc->save(['name' => 'Pilot', 'kind' => 'pilot', 'quality_deferral_days' => 7, 'target_release_version' => '24H2', 'active_hours_start' => 8, 'active_hours_end' => 17, 'auto_update_option' => 4], $user, 'human');
        $policy = $svc->policyPayload($ring)['policy'];
        $this->assertSame(7, $policy['quality_deferral_days']);
        $this->assertSame('24H2', $policy['target_release_version']);
        $this->assertSame('Windows 11', $policy['target_product_version']);
        $this->assertSame(4, $policy['auto_update_option']);
        $this->assertTrue($policy['no_auto_reboot_with_logged_on_users']);
    }

    // ---- guardrails -----------------------------------------------------------------------------------------------

    public function test_ai_and_the_generic_job_endpoint_cannot_create_install_or_policy_jobs(): void
    {
        foreach (['patch_install', 'patch_policy', 'PATCH_INSTALL'] as $type) {
            $this->assertSame(ProtectionJobGuard::CODE_PATCH_JOB, ProtectionJobGuard::violation($type, [])['code'], $type);
        }
        $this->assertNull(ProtectionJobGuard::violation('patch_scan', []));
        try {
            app(PatchRunService::class)->create(['ring_id' => null, 'device_ids' => [$this->makeDevice()->id]], $this->makeUser(['patch.run']), 'ai');
            $this->fail('AI may not run patches');
        } catch (PatchException $e) {
            $this->assertSame('human_required', $e->errorCode);
        }

        $admin = $this->makeSuperAdmin();
        $device = $this->makeDevice();
        $this->postJson('/api/v1/admin/jobs', ['job_type' => 'patch_install', 'payload' => ['approved' => []], 'target_type' => 'device', 'target_id' => $device->id], $this->bearer($admin))->assertStatus(403);
    }

    // ---- permissions ----------------------------------------------------------------------------------------------

    public function test_pages_and_actions_need_their_permissions(): void
    {
        $nobody = $this->makeUser(['devices.read']);
        $this->actingAs($nobody);
        $this->get(route('admin.patch.index'))->assertForbidden();
        $this->get(route('admin.patch.runs'))->assertForbidden();

        $viewer = $this->makeUser(['patch.view']);
        $this->actingAs($viewer);
        $this->get(route('admin.patch.updates'))->assertOk();
        $this->get(route('admin.patch.rings'))->assertOk();
        $this->get(route('admin.patch.runs'))->assertOk();
        $this->post(route('admin.patch.runs.store'), ['target' => 'group:'.Str::uuid()])->assertForbidden();
        $this->post(route('admin.patch.rings.store'), ['name' => 'X'])->assertForbidden();
        $device = $this->makeDevice();
        $this->post(route('admin.patch.devices.scan', ['deviceId' => $device->id]))->assertForbidden();
    }

    public function test_the_approve_and_decline_buttons_work_from_the_page(): void
    {
        $device = $this->makeDevice();
        $this->scan($device, [$this->upd('a', 'KB777')]);
        $update = PatchUpdate::query()->firstOrFail();
        $user = $this->makeUser(['patch.view', 'patch.approve']);
        $this->actingAs($user);

        $this->get(route('admin.patch.updates'))->assertOk()->assertSee('KB777')->assertSee('Approve');
        $this->post(route('admin.patch.updates.decide', ['updateId' => $update->id]), ['decision' => 'approved'])->assertRedirect();
        $this->assertSame('approved', $update->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'patch.update.approved']);
    }

    // ---- runs: approval gate --------------------------------------------------------------------------------------

    public function test_a_run_with_protected_pcs_needs_one_person_with_the_protection_permission(): void
    {
        [, , $run, $requester, $approver] = $this->scenario();
        $this->assertSame('awaiting_approval', $run->status);
        $this->assertTrue($run->touches_protected);
        $this->assertSame(0, $this->tick()['started']); // not started before approval

        $noProtection = $this->makeUser(['patch.approve']);
        try {
            app(PatchRunService::class)->approve($run, $noProtection, 'human');
            $this->fail('needs protection.operate');
        } catch (PatchException $e) {
            $this->assertSame('protection_permission_required', $e->errorCode);
        }
        try {
            app(PatchRunService::class)->approve($run, $approver, 'ai');
            $this->fail('AI may not approve');
        } catch (PatchException $e) {
            $this->assertSame('human_required', $e->errorCode);
        }

        // The person who scheduled it may approve it too, once they hold the protection permission (no second person).
        $selfApprover = $this->makeUser(['patch.view', 'patch.run', 'patch.approve', 'protection.operate']);
        $run->forceFill(['requested_by' => $selfApprover->id])->save();
        app(PatchRunService::class)->approve($run, $selfApprover, 'human');
        $this->assertSame('scheduled', $run->fresh()->status);
        $this->assertSame($selfApprover->id, (int) $run->fresh()->approved_by);
    }

    public function test_scheduling_a_protected_run_asks_for_your_password_and_is_approved_at_once(): void
    {
        [, $ring, , , ] = $this->scenario();
        $admin = $this->makeUser(['patch.view', 'patch.run', 'patch.approve', 'protection.operate']);
        $this->actingAs($admin);
        $before = PatchRun::query()->count();

        $this->post(route('admin.patch.runs.store'), ['target' => 'ring:'.$ring->id, 'confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame($before, PatchRun::query()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'patch.run.create.denied']);

        $this->post(route('admin.patch.runs.store'), ['target' => 'ring:'.$ring->id, 'confirm_password' => 'password'])->assertSessionHasNoErrors();
        $run = PatchRun::query()->latest('created_at')->latest('id')->firstOrFail();
        $this->assertSame($before + 1, PatchRun::query()->count());
        $this->assertSame('scheduled', $run->status);
        $this->assertSame($admin->id, (int) $run->approved_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'patch.run.create.confirmed']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'patch.run.approve', 'entity_id' => $run->id]);
    }

    public function test_approving_a_waiting_run_needs_the_right_password(): void
    {
        [, , $run, $requester] = $this->scenario();
        $this->actingAs($this->makeUser(['patch.view', 'patch.approve', 'protection.operate']));
        $this->post(route('admin.patch.runs.approve', ['runId' => $run->id]), ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame('awaiting_approval', $run->fresh()->status);
        $this->post(route('admin.patch.runs.approve', ['runId' => $run->id]), ['confirm_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('scheduled', $run->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'patch.run.approve.confirmed']);
    }

    public function test_a_run_with_only_unprotected_pcs_needs_no_approval(): void
    {
        [, , $run] = $this->scenario(protected: false);
        $this->assertSame('scheduled', $run->status);
        $this->assertFalse($run->touches_protected);
    }

    // ---- runs: full sequences -------------------------------------------------------------------------------------

    public function test_protected_pc_is_thawed_patched_verified_and_frozen_again_in_order(): void
    {
        [$device, , $run, , $approver] = $this->scenario();
        app(PatchRunService::class)->approve($run, $approver, 'human');

        // prescan (works while frozen)
        $this->tick();
        $rd = $this->rd($run);
        $this->assertSame('prescan', $rd->state);
        $this->assertSame(0, ProtectionCommand::query()->count(), 'nothing is thawed before the scan came back');
        $this->complete($rd->current_job_id, 'success', ['state' => 'scanned', 'pending' => [$this->upd('id-1', 'KB1001'), $this->upd('id-2', 'KB1002', 'important')], 'reboot_required' => false, 'frozen_session' => true]);

        // thaw with restart
        $this->tick();
        $rd = $this->rd($run);
        $this->assertSame('thawing', $rd->state);
        $thaw = ProtectionCommand::query()->findOrFail($rd->current_command_id);
        $this->assertSame('set_mode', $thaw->action);
        $this->assertSame('thawed', $thaw->params['mode']);
        $this->assertSame('system', $thaw->origin);
        $this->tick();
        $this->assertSame('thawing', $this->rd($run)->state, 'still protected: keep waiting');

        $this->protectDevice($device, 'unprotected');
        $this->tick();
        $rd = $this->rd($run);
        $this->assertSame('applying_policy', $rd->state);
        $this->assertTrue($rd->thawed);
        $policyJob = DmsJob::query()->findOrFail($rd->current_job_id);
        $this->assertSame('patch_policy', $policyJob->job_type);
        $this->assertSame(3, $policyJob->payload['policy']['quality_deferral_days']);
        $this->complete($policyJob->id, 'success', ['state' => 'applied']);

        // install only the approved update
        $this->tick();
        $rd = $this->rd($run);
        $this->assertSame('installing', $rd->state);
        $installJob = DmsJob::query()->findOrFail($rd->current_job_id);
        $this->assertSame('patch_install', $installJob->job_type);
        $this->assertSame([['update_id' => 'id-1', 'kb' => 'KB1001']], $installJob->payload['approved']);
        $this->complete($installJob->id, 'success', ['state' => 'completed', 'installed' => [['update_id' => 'id-1', 'kb' => ['KB1001']]], 'failed' => [], 'reboot_required' => true]);

        // bounded restart while still thawed
        $this->tick();
        $rd = $this->rd($run);
        $this->assertSame('rebooting', $rd->state);
        $this->assertSame(1, $rd->reboot_cycles);
        $this->assertSame('power', ProtectionCommand::query()->findOrFail($rd->current_command_id)->action);
        $this->tick();
        $this->assertSame('rebooting', $this->rd($run)->state, 'too early to call the device back');
        Carbon::setTestNow(now()->addMinutes(3));
        $device->forceFill(['last_seen_at' => now()])->save();
        $this->tick();
        $rd = $this->rd($run);
        $this->assertSame('verifying', $rd->state);

        // verify: nothing approved missing, no restart pending -> refreeze
        $this->complete($rd->current_job_id, 'success', ['state' => 'scanned', 'pending' => [$this->upd('id-2', 'KB1002', 'important')], 'reboot_required' => false]);
        $this->tick();
        $rd = $this->rd($run);
        $this->assertSame('refreezing', $rd->state);
        $freeze = ProtectionCommand::query()->findOrFail($rd->current_command_id);
        $this->assertSame('frozen', $freeze->params['mode']);

        $this->tick();
        $this->assertSame('refreezing', $this->rd($run)->state, 'not done until the device reports protected');
        Carbon::setTestNow(now()->addMinutes(2));
        $this->protectDevice($device, 'protected');
        $this->tick();
        $rd = $this->rd($run);
        $this->assertSame('done', $rd->state);
        $this->assertSame('success', $rd->result);
        $this->assertSame('completed', $run->fresh()->status);
        $u1 = PatchUpdate::query()->where('update_id', 'id-1')->firstOrFail();
        $this->assertSame('installed', PatchDeviceUpdate::query()->where('device_id', $device->id)->where('patch_update_id', $u1->id)->firstOrFail()->state);
    }

    public function test_a_failed_verification_keeps_the_pc_unfrozen_and_alerts(): void
    {
        [$device, , $run, , $approver] = $this->scenario();
        app(PatchRunService::class)->approve($run, $approver, 'human');
        $this->mock(NotificationRouter::class, function ($mock): void {
            $mock->shouldReceive('publish')->once()->withArgs(fn ($type, $sev) => $type === EventCatalog::PATCH_FAILED && $sev === 'critical')->andReturn(1);
        });

        $this->tick();
        $this->complete($this->rd($run)->current_job_id, 'success', ['pending' => [$this->upd('id-1', 'KB1001')]]);
        $this->tick();
        $this->protectDevice($device, 'unprotected');
        $this->tick(); // policy job
        $this->complete($this->rd($run)->current_job_id, 'success', ['state' => 'applied']);
        $this->tick(); // install job
        $this->complete($this->rd($run)->current_job_id, 'failed', ['state' => 'completed_with_failures', 'installed' => [], 'failed' => [['update_id' => 'id-1', 'error' => 'install failed', 'hresult' => -2147024891]], 'reboot_required' => false]);
        $this->tick(); // verify job
        $rd = $this->rd($run);
        $this->assertSame('verifying', $rd->state);
        $this->complete($rd->current_job_id, 'success', ['pending' => [$this->upd('id-1', 'KB1001')], 'reboot_required' => false]);
        $this->tick();

        $rd = $this->rd($run);
        $this->assertSame('attention', $rd->state);
        $this->assertTrue($rd->alerted);
        $this->assertStringContainsString('failed to install', (string) $rd->error);
        $this->assertSame(1, ProtectionCommand::query()->where('action', 'set_mode')->count(), 'only the thaw exists: no silent re-freeze');
        $this->assertSame('needs_attention', $run->fresh()->status);
        $this->assertSame('failed', PatchDeviceUpdate::query()->where('device_id', $device->id)->firstOrFail()->state);
    }

    public function test_refreeze_anyway_is_an_explicit_run_choice_that_still_alerts_and_ends_failed(): void
    {
        [$device, , $run, , $approver] = $this->scenario(onFailure: 'refreeze_anyway');
        app(PatchRunService::class)->approve($run, $approver, 'human');
        $this->mock(NotificationRouter::class, function ($mock): void {
            $mock->shouldReceive('publish')->once()->andReturn(1);
        });

        $this->tick();
        $this->complete($this->rd($run)->current_job_id, 'success', ['pending' => [$this->upd('id-1', 'KB1001')]]);
        $this->tick();
        $this->protectDevice($device, 'unprotected');
        $this->tick();
        $this->complete($this->rd($run)->current_job_id, 'success', ['state' => 'applied']);
        $this->tick();
        $this->complete($this->rd($run)->current_job_id, 'failed', ['installed' => [], 'failed' => [['update_id' => 'id-1', 'error' => 'x']], 'reboot_required' => false]);
        $this->tick();
        $this->complete($this->rd($run)->current_job_id, 'success', ['pending' => [$this->upd('id-1', 'KB1001')], 'reboot_required' => false]);
        $this->tick();

        $rd = $this->rd($run);
        $this->assertSame('refreezing', $rd->state);
        $this->assertTrue($rd->alerted);
        Carbon::setTestNow(now()->addMinutes(2));
        $this->protectDevice($device, 'protected');
        $this->tick();
        $this->assertSame('failed', $this->rd($run)->state);
        $this->assertSame('needs_attention', $run->fresh()->status);
    }

    public function test_operator_can_check_again_after_attention_and_the_run_resumes(): void
    {
        [$device, , $run, , $approver] = $this->scenario();
        app(PatchRunService::class)->approve($run, $approver, 'human');
        $this->mock(NotificationRouter::class, function ($mock): void {
            $mock->shouldReceive('publish')->andReturn(1);
        });
        $this->tick();
        $rd = $this->rd($run);
        $rd->forceFill(['state' => 'attention', 'protected' => true, 'thawed' => true, 'result' => 'failed', 'error' => 'x'])->save();
        $run->forceFill(['status' => 'needs_attention'])->save();
        $this->protectDevice($device, 'unprotected');

        app(PatchRunEngine::class)->recheck($rd, (int) $approver->id);
        $rd = $this->rd($run);
        $this->assertSame('verifying', $rd->state);
        $this->assertSame('running', $run->fresh()->status);
        $this->complete($rd->current_job_id, 'success', ['pending' => [$this->upd('id-2', 'KB1002', 'important')], 'reboot_required' => false]);
        $this->tick();
        $this->assertSame('refreezing', $this->rd($run)->state);
    }

    public function test_frozen_deferral_on_a_pc_that_should_be_thawed_needs_attention_and_unprotected_pcs_are_deferred(): void
    {
        [$device, , $run] = $this->scenario(protected: false);
        $this->mock(NotificationRouter::class, function ($mock): void {
            $mock->shouldReceive('publish')->andReturn(1);
        });
        $this->tick();
        $this->complete($this->rd($run)->current_job_id, 'success', ['pending' => [$this->upd('id-1', 'KB1001')]]);
        $this->tick(); // policy
        $this->complete($this->rd($run)->current_job_id, 'success', ['state' => 'applied']);
        $this->tick(); // install
        $this->complete($this->rd($run)->current_job_id, 'failed', ['state' => 'deferred', 'deferred' => 'frozen_session', 'error_code' => 'state_conflict', 'message' => 'protected']);
        $this->tick();
        $rd = $this->rd($run);
        $this->assertSame('deferred', $rd->state);
        $this->assertSame('needs_attention', $run->fresh()->status);
    }

    public function test_devices_with_unknown_protection_state_and_offline_devices_are_not_touched(): void
    {
        $device = $this->makeDevice();
        $this->protectDevice($device, 'error', true);
        $offline = $this->makeDevice(['last_seen_at' => now()->subHours(3)]);
        $user = $this->makeUser(['patch.run']);
        $run = app(PatchRunService::class)->create(['device_ids' => [$device->id, $offline->id], 'name' => 'Odd'], $user, 'human');
        $this->tick();

        $unknown = PatchRunDevice::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertSame('skipped', $unknown->state);
        $this->assertStringContainsString('unknown', (string) collect($unknown->timeline)->last()['text']);
        $this->assertSame('queued', PatchRunDevice::query()->where('device_id', $offline->id)->firstOrFail()->state);
        $this->assertSame(0, DmsJob::query()->where('job_type', 'patch_install')->count());

        Carbon::setTestNow(now()->addHours(5)); // the window closes
        $this->tick();
        $this->assertSame('skipped', PatchRunDevice::query()->where('device_id', $offline->id)->firstOrFail()->state);
        $this->assertSame('completed', $run->fresh()->status);
    }

    public function test_nothing_approved_means_nothing_is_thawed(): void
    {
        $device = $this->makeDevice();
        $this->protectDevice($device);
        $this->scan($device, [$this->upd('x', 'KB9')]);
        $user = $this->makeUser(['patch.run']);
        $run = app(PatchRunService::class)->create(['device_ids' => [$device->id]], $user, 'human');
        $this->assertSame('awaiting_approval', $run->status);
        $approver = $this->makeUser(['patch.approve', 'protection.operate']);
        app(PatchRunService::class)->approve($run, $approver, 'human');
        $this->tick();
        $this->complete($this->rd($run)->current_job_id, 'success', ['pending' => [$this->upd('x', 'KB9')]]);
        $this->tick();
        $this->assertSame('done', $this->rd($run)->state);
        $this->assertSame(0, ProtectionCommand::query()->count());
    }

    public function test_cancel_skips_queued_devices_and_a_scheduled_run_can_be_cancelled(): void
    {
        [, , $run, $requester] = $this->scenario(protected: false);
        app(PatchRunService::class)->cancel($run, $requester, 'human');
        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertSame('skipped', $this->rd($run)->state);
        $this->assertSame(0, $this->tick()['started']);
    }

    public function test_run_pages_render_progress_and_the_attention_actions(): void
    {
        [$device, , $run, $requester, $approver] = $this->scenario();
        $this->actingAs($requester);
        $this->get(route('admin.patch.runs.show', ['runId' => $run->id]))->assertOk()->assertSee('Confirm with your password to approve it.', false)->assertSee('data-approve-run', false);
        $this->actingAs($approver);
        $this->get(route('admin.patch.runs.show', ['runId' => $run->id]))->assertOk()->assertSee('data-approve-run', false);
        $this->post(route('admin.patch.runs.approve', ['runId' => $run->id]), ['confirm_password' => 'password'])->assertRedirect();
        $this->assertSame('scheduled', $run->fresh()->status);

        $rd = $this->rd($run);
        $rd->forceFill(['state' => 'attention', 'protected' => true, 'thawed' => true, 'error' => 'Update failed'])->save();
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.patch.runs.show', ['runId' => $run->id]))->assertOk()->assertSee('data-attention-actions', false)->assertSee('Needs you: left unfrozen')->assertSee('Update failed');
        $this->get(route('admin.patch.devices.show', ['deviceId' => $device->id]))->assertOk()->assertSee('data-device-card', false);
        $this->scan($device, [$this->upd('id-3', 'KB1003')]);
        $this->get(route('admin.patch.index'))->assertOk()->assertSee('Worth a look')->assertSee('Suggestions only');
    }

    public function test_the_tick_command_queues_a_daily_scan_once_for_online_devices(): void
    {
        $device = $this->makeDevice();
        $this->artisan('dms:patch:tick')->assertSuccessful();
        $this->assertSame(1, DmsJob::query()->where('job_type', 'patch_scan')->where('target_id', $device->id)->count());
        $this->artisan('dms:patch:tick')->assertSuccessful();
        $this->assertSame(1, DmsJob::query()->where('job_type', 'patch_scan')->where('target_id', $device->id)->count());
    }
}
