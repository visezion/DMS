<?php

namespace Tests\Feature\Devices;

use App\Domain\Remediation\ProtectionJobGuard;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceDecommission;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\Identity\LapsAccount;
use App\Models\JobRun;
use App\Models\User;
use App\Services\Devices\DeviceDecommissionService;
use App\Services\GroupPolicy\GpoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * "Remove from DMS and the domain": the review shows what happens and what blocks it, the start needs the PC's name typed out and the
 * admin's own password, and every step waits for the PC's result before the next one is sent.
 */
class DeviceDecommissionTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser(['devices.read', 'devices.write', 'devices.decommission']);
        $this->actingAs($this->admin);
    }

    private function removablePc(string $hostname = 'LAB-PC-REMOVE'): Device
    {
        $device = $this->makeDevice(['hostname' => $hostname, 'last_seen_at' => now()->subMinute(), 'status' => 'online']);
        LapsAccount::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => $device->tenant_id, 'device_id' => $device->id, 'account_name' => 'dmsadmin',
            'sealed' => 'sealed-blob', 'key_id' => 'k1', 'generation' => 1, 'status' => 'ok', 'rotated_at' => now()->subDay(),
        ]);

        return $device;
    }

    private function startRun(Device $device): DeviceDecommission
    {
        $this->post(route('admin.devices.decommission.start', $device->id), [
            'reason' => 'PC goes back to the supplier',
            'confirm_hostname' => strtolower($device->hostname),
            'confirm_password' => 'password',
        ])->assertRedirect();

        return DeviceDecommission::query()->where('device_id', $device->id)->firstOrFail();
    }

    /** The open run of one job type for the device. */
    private function openRun(Device $device, string $jobType): JobRun
    {
        return JobRun::query()->join('jobs', 'jobs.id', '=', 'job_runs.job_id')->where('job_runs.device_id', $device->id)
            ->where('jobs.job_type', $jobType)->where('job_runs.status', 'pending')->select('job_runs.*')->firstOrFail();
    }

    private function finish(JobRun $run, string $status = 'success', array $result = []): void
    {
        $run->update(['status' => $status, 'finished_at' => now(), 'result_payload' => $result]);
    }

    public function test_the_review_lists_the_steps_and_the_device_page_links_to_it(): void
    {
        $device = $this->removablePc();

        $this->get(route('admin.devices.show', $device->id))->assertOk()->assertSee('Remove from DMS and the domain');
        $this->get(route('admin.devices.decommission.review', $device->id))->assertOk()
            ->assertSee('What happens, in this order')
            ->assertSee('Leave the domain.')
            ->assertSee('dmsadmin')
            ->assertSee('What stays')
            ->assertSee('data-decommission-form', false)
            ->assertSee('name="confirm_password"', false);
    }

    public function test_a_pc_that_is_offline_or_has_no_managed_local_admin_cannot_be_removed(): void
    {
        $offline = $this->makeDevice(['hostname' => 'LAB-PC-OFF', 'last_seen_at' => now()->subHours(3)]);

        $this->get(route('admin.devices.decommission.review', $offline->id))->assertOk()
            ->assertSee('This PC cannot be removed yet')
            ->assertSee('has not checked in')
            ->assertSee('No local administrator password is stored')
            ->assertDontSee('data-decommission-form', false);
        $this->post(route('admin.devices.decommission.start', $offline->id), ['reason' => 'Retired PC', 'confirm_hostname' => 'LAB-PC-OFF', 'confirm_password' => 'password'])
            ->assertSessionHasErrors('decommission');
        $this->assertSame(0, DeviceDecommission::query()->count());
    }

    public function test_the_start_needs_the_permission_the_typed_name_and_the_admins_password(): void
    {
        $device = $this->removablePc();

        $this->actingAs($this->makeUser(['devices.read', 'devices.write']));
        $this->post(route('admin.devices.decommission.start', $device->id), ['reason' => 'Retired PC', 'confirm_hostname' => $device->hostname, 'confirm_password' => 'password'])->assertForbidden();

        $this->actingAs($this->admin);
        $this->post(route('admin.devices.decommission.start', $device->id), ['reason' => 'Retired PC', 'confirm_hostname' => 'OTHER-PC', 'confirm_password' => 'password'])
            ->assertSessionHasErrors('confirm_hostname');
        $this->post(route('admin.devices.decommission.start', $device->id), ['reason' => 'Retired PC', 'confirm_hostname' => $device->hostname, 'confirm_password' => 'wrong'])
            ->assertSessionHasErrors('confirm_password');
        $this->assertSame(0, DeviceDecommission::query()->count());
        $this->assertSame(0, DmsJob::query()->count());
        $this->assertTrue(AuditLog::query()->where('action', 'device.decommission.denied')->exists());
    }

    public function test_a_run_goes_step_by_step_and_ends_with_the_pc_out_of_dms_and_the_domain(): void
    {
        $device = $this->removablePc();
        $this->mock(GpoService::class, function ($mock) {
            $mock->shouldReceive('requireManagement')->andReturnNull();
            $mock->shouldReceive('deleteComputer')->once()->with('LAB-PC-REMOVE', $this->admin->id)->andReturnNull();
        });
        $run = $this->startRun($device);

        // Nothing of protection, rights, apps or settings on this PC: those steps are skipped, the final password is the first job.
        $run->refresh();
        $this->assertSame('final_password', $run->current_step);
        $this->assertSame(['skipped', 'skipped', 'skipped', 'skipped'], array_column(array_slice($run->steps, 0, 4), 'status'));
        $this->assertSame(0, DmsJob::query()->where('job_type', DeviceDecommissionService::JOB_DOMAIN_LEAVE)->count(), 'the domain is left only after the password step');

        $this->finish($this->openRun($device, 'local_admin_rotate'));
        $this->assertSame('leave_domain', $run->fresh()->current_step);
        $leave = DmsJob::query()->where('job_type', 'domain_leave')->firstOrFail();
        $this->assertSame('WORKGROUP', $leave->payload['workgroup']);

        $this->finish($this->openRun($device, 'domain_leave'), 'success', ['previous_domain' => 'lab.example', 'restart_required' => true]);
        $this->assertSame('remove_agent', $run->fresh()->current_step);
        $uninstall = DmsJob::query()->where('job_type', 'uninstall_agent')->firstOrFail();
        $this->assertTrue($uninstall->payload['remove_device_certificate']);
        $this->assertSame(60, $uninstall->payload['restart_after_seconds']);
        $this->assertTrue($uninstall->payload['admin_confirmed']);
        $this->assertArrayNotHasKey('delete_device_after_uninstall', $uninstall->payload, 'the device record is kept');

        $this->finish($this->openRun($device, 'uninstall_agent'));
        $run->refresh();
        $this->assertSame('completed', $run->status);
        $device->refresh();
        $this->assertSame('decommissioned', $device->status);
        $this->assertArrayNotHasKey('decommission_id', $device->tags);
        $this->assertTrue(LapsAccount::query()->where('device_id', $device->id)->exists(), 'the escrowed password stays');
        $this->assertTrue(AuditLog::query()->where('action', 'device.decommission.completed')->exists());

        $this->get(route('admin.devices.decommission.show', [$device->id, $run->id]))->assertOk()
            ->assertSee('the PC was removed from DMS and the domain')
            ->assertSee('Show its password')
            ->assertSee('was not in AD');
    }

    public function test_a_failed_step_stops_the_run_and_can_be_retried_or_skipped(): void
    {
        $device = $this->removablePc();
        $run = $this->startRun($device);
        $this->finish($this->openRun($device, 'local_admin_rotate'));

        $this->finish($this->openRun($device, 'domain_leave'), 'failed', ['error_code' => 'E_UNSUPPORTED']);
        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('too old', (string) $run->last_error);
        $this->assertSame(0, DmsJob::query()->where('job_type', 'uninstall_agent')->count(), 'nothing after a failed step is sent');
        $this->get(route('admin.devices.decommission.show', [$device->id, $run->id]))->assertOk()->assertSee('Retry this step')->assertSee('Skip this step');

        $this->post(route('admin.devices.decommission.act', [$device->id, $run->id, 'retry']))->assertRedirect();
        $this->assertSame('running', $run->fresh()->status);
        $this->finish($this->openRun($device, 'domain_leave'), 'failed', ['error_code' => 'unjoin_failed', 'message' => 'Access is denied.']);
        $this->assertStringContainsString('Access is denied.', (string) $run->fresh()->last_error);

        $this->post(route('admin.devices.decommission.act', [$device->id, $run->id, 'skip']))->assertRedirect();
        $run->refresh();
        $this->assertSame('remove_agent', $run->current_step);
        $this->assertSame('skipped', $run->steps[5]['status']);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'uninstall_agent')->count());
    }

    public function test_cancelling_stops_the_run_and_withdraws_the_jobs_that_did_not_start(): void
    {
        $device = $this->removablePc();
        $run = $this->startRun($device);
        $pending = $this->openRun($device, 'local_admin_rotate');

        $this->post(route('admin.devices.decommission.act', [$device->id, $run->id, 'cancel']))->assertRedirect();

        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertSame('cancelled', $pending->fresh()->status);
        $this->assertArrayNotHasKey('decommission_id', $device->fresh()->tags ?? []);
        $this->get(route('admin.devices.decommission.review', $device->id))->assertOk()->assertSee('data-decommission-form', false);
    }

    private function withEngine(Device $device): DeviceProtectionState
    {
        return DeviceProtectionState::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => $device->tenant_id, 'device_id' => $device->id,
            'engine_installed' => true, 'engine_reachable' => true, 'engine_version' => '0.7.0', 'reported_at' => now()->subMinute(),
        ]);
    }

    public function test_removing_protection_needs_its_own_permission_and_says_so_before_anything_starts(): void
    {
        $device = $this->removablePc();
        $this->withEngine($device);

        $this->get(route('admin.devices.decommission.review', $device->id))->assertOk()
            ->assertSee('needs the protection.recovery permission')
            ->assertDontSee('data-decommission-form', false);
    }

    public function test_protection_is_removed_first_and_the_run_waits_until_the_pc_reports_it_gone(): void
    {
        $this->admin = $this->makeUser(['devices.read', 'devices.write', 'devices.decommission', 'protection.view', 'protection.recovery']);
        $this->actingAs($this->admin);
        $device = $this->removablePc();
        $state = $this->withEngine($device);
        $run = $this->startRun($device);

        $this->assertSame('remove_protection', $run->fresh()->current_step);
        $engine = $this->openRun($device, 'protection_engine_uninstall');
        $this->assertSame(0, DmsJob::query()->where('job_type', 'local_admin_rotate')->count(), 'nothing else is sent while protection is on');

        $this->finish($engine);
        $this->assertSame('remove_protection', $run->fresh()->current_step, 'the job result alone is not enough: the PC has to report the engine gone');

        $state->update(['engine_installed' => false, 'reported_at' => now()->addSecond()]);
        $this->artisan('dms:devices:decommission-run')->assertSuccessful();
        $run->refresh();
        $this->assertSame('done', $run->steps[0]['status']);
        $this->assertSame('final_password', $run->current_step);
    }

    public function test_the_pc_leaves_its_groups_so_nothing_is_re_applied(): void
    {
        $device = $this->removablePc();
        $groupId = (string) Str::uuid();
        DB::table('device_groups')->insert(['id' => $groupId, 'name' => 'Lab room 1', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('device_group_memberships')->insert(['device_group_id' => $groupId, 'device_id' => $device->id, 'created_at' => now()]);

        $run = $this->startRun($device);

        $this->assertSame(0, DB::table('device_group_memberships')->where('device_id', $device->id)->count());
        $this->assertStringContainsString('Groups the PC left: 1', (string) $run->fresh()->steps[2]['message']);
    }

    public function test_the_pages_are_fully_turkish(): void
    {
        $localizer = app(\App\Support\UiTextLocalizer::class);
        $ignore = ['DMS', 'AD', 'PC', 'WORKGROUP', 'Samba', 'LAB-PC-REMOVE', 'LAB-PC-OFF', 'dmsadmin'];
        $pages = [];

        $blocked = $this->makeDevice(['hostname' => 'LAB-PC-OFF', 'last_seen_at' => now()->subHours(3)]);
        $this->withEngine($blocked);
        $pages['blocked review'] = (string) $this->get(route('admin.devices.decommission.review', $blocked->id))->getContent();

        $device = $this->removablePc();
        $pages['review'] = (string) $this->get(route('admin.devices.decommission.review', $device->id))->getContent();
        $run = $this->startRun($device);
        $pages['running'] = (string) $this->get(route('admin.devices.decommission.show', [$device->id, $run->id]))->getContent();
        $this->finish($this->openRun($device, 'local_admin_rotate'));
        $this->finish($this->openRun($device, 'domain_leave'), 'failed', ['error_code' => 'E_UNSUPPORTED']);
        $pages['failed'] = (string) $this->get(route('admin.devices.decommission.show', [$device->id, $run->id]))->getContent();
        $this->post(route('admin.devices.decommission.act', [$device->id, $run->id, 'skip']));
        $this->finish($this->openRun($device, 'uninstall_agent'));
        $pages['completed'] = (string) $this->get(route('admin.devices.decommission.show', [$device->id, $run->id]))->getContent();

        $other = $this->removablePc('LAB-PC-CANCEL');
        $cancelled = $this->startRun($other);
        $this->post(route('admin.devices.decommission.act', [$other->id, $cancelled->id, 'cancel']));
        $pages['cancelled'] = (string) $this->get(route('admin.devices.decommission.show', [$other->id, $cancelled->id]))->getContent();

        $missing = [];
        foreach ($pages as $name => $html) {
            foreach ($localizer->untranslated($html, 'tr', [...$ignore, 'LAB-PC-CANCEL']) as $phrase) {
                $missing[$phrase] = $name;
            }
        }
        $this->assertSame([], $missing);
        $this->assertStringContainsString("DMS'den ve etki alanından kaldır",html_entity_decode($localizer->translateHtml((string) $this->get(route('admin.devices.show', $device->id))->getContent(), 'tr'), ENT_QUOTES));
    }

    public function test_leaving_the_domain_is_reserved_for_this_flow(): void
    {
        $this->assertSame('decommission_person_only', ProtectionJobGuard::violation('domain_leave', [])['code'] ?? null);
        $this->assertTrue(DeviceDecommissionService::isDecommissionJobType('DOMAIN_LEAVE'));
        $this->assertFalse(DeviceDecommissionService::isDecommissionJobType('uninstall_agent'));
    }
}
