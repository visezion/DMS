<?php

namespace Tests\Feature\Jobs;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Jobs\JobHousekeeping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Nothing stays "queued" forever: deleted devices, expired jobs and silent devices all end in a closed run and job. */
class JobHousekeepingTest extends TestCase
{
    use RefreshDatabase;

    private function device(string $name = 'PC-1'): Device
    {
        return Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => $name, 'os_name' => 'Windows', 'status' => 'online', 'last_seen_at' => now(), 'agent_version' => '1.7.10',
        ]);
    }

    /** @param  list<array{0:string,1:string}>  $runs  [device id, run status] */
    private function job(array $runs, array $attributes = []): DmsJob
    {
        $job = DmsJob::query()->create($attributes + [
            'id' => (string) Str::uuid(), 'job_type' => 'run_script', 'status' => 'queued', 'priority' => 50, 'payload' => [],
            'target_type' => 'device', 'target_id' => $runs[0][0] ?? (string) Str::uuid(),
        ]);
        foreach ($runs as [$deviceId, $status]) {
            JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $deviceId, 'status' => $status]);
        }

        return $job;
    }

    private function admin(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true, 'password' => 'password123']);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'Ops', 'slug' => 'ops-'.Str::lower(Str::random(6))]);
        $ids = collect($permissions)->map(fn ($slug) => Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug])->id);
        $role->permissions()->sync($ids->all());
        $user->roles()->sync([$role->id]);

        return $user;
    }

    public function test_deleting_a_device_cancels_the_jobs_that_only_waited_for_it(): void
    {
        $device = $this->device();
        $other = $this->device('PC-2');
        $own = $this->job([[$device->id, 'pending']]);
        $shared = $this->job([[$device->id, 'pending'], [$other->id, 'pending']], ['target_type' => 'group']);

        $this->actingAs($this->admin(['devices.write']))
            ->post('/admin/devices/'.$device->id.'/force-delete', ['admin_password' => 'password123'])->assertRedirect();

        $this->assertSame('cancelled', $own->fresh()->status);
        $this->assertSame('queued', $shared->fresh()->status); // still waiting for PC-2
        $this->assertSame(1, JobRun::query()->where('job_id', $shared->id)->count());
    }

    public function test_runs_of_deleted_devices_are_cancelled_and_the_job_rolled_up(): void
    {
        $job = $this->job([[(string) Str::uuid(), 'pending']]);

        $counts = app(JobHousekeeping::class)->sweep();

        $this->assertSame(1, $counts['device_gone']);
        $run = JobRun::query()->where('job_id', $job->id)->first();
        $this->assertSame('cancelled', $run->status);
        $this->assertStringContainsString('device was deleted', $run->last_error);
        $this->assertNotNull($run->finished_at);
        $this->assertSame('cancelled', $job->fresh()->status);
    }

    public function test_runs_not_picked_up_before_the_job_expired_are_expired(): void
    {
        $device = $this->device();
        $expired = $this->job([[$device->id, 'pending']], ['expires_at' => now()->subMinute()]);
        $live = $this->job([[$device->id, 'pending']], ['expires_at' => now()->addHour()]);

        app(JobHousekeeping::class)->sweep();

        $this->assertSame('expired', JobRun::query()->where('job_id', $expired->id)->value('status'));
        $this->assertSame('expired', $expired->fresh()->status);
        $this->assertSame('pending', JobRun::query()->where('job_id', $live->id)->value('status'));
        $this->assertSame('queued', $live->fresh()->status);
    }

    public function test_a_device_that_never_answers_has_its_run_expired_after_the_stale_window(): void
    {
        $device = $this->device();
        $stale = $this->job([[$device->id, 'running']]);
        JobRun::query()->where('job_id', $stale->id)->update(['started_at' => now()->subHours(25)]);
        $recent = $this->job([[$device->id, 'running']]);
        JobRun::query()->where('job_id', $recent->id)->update(['started_at' => now()->subHours(2)]);

        $counts = app(JobHousekeeping::class)->sweep();

        $this->assertSame(1, $counts['stale_running']);
        $this->assertSame('expired', JobRun::query()->where('job_id', $stale->id)->value('status'));
        $this->assertSame('running', JobRun::query()->where('job_id', $recent->id)->value('status'));
    }

    public function test_protection_commands_are_left_to_their_own_housekeeping(): void
    {
        $device = $this->device();
        $job = $this->job([[$device->id, 'pending']], ['expires_at' => now()->subMinute()]);
        DB::table('protection_commands')->insert([
            'id' => (string) Str::uuid(), 'device_id' => $device->id, 'action' => 'freeze', 'job_type' => 'protection_freeze',
            'status' => 'queued', 'job_id' => $job->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        app(JobHousekeeping::class)->sweep();

        $this->assertSame('pending', JobRun::query()->where('job_id', $job->id)->value('status'));
    }

    public function test_waiting_runs_of_a_cancelled_job_are_closed(): void
    {
        $device = $this->device();
        $job = $this->job([[$device->id, 'pending']], ['status' => 'cancelled']);

        $counts = app(JobHousekeeping::class)->sweep();

        $this->assertSame(1, $counts['job_closed']);
        $this->assertSame('cancelled', JobRun::query()->where('job_id', $job->id)->value('status'));
    }

    public function test_old_jobs_without_runs_are_cancelled_but_new_or_approval_jobs_are_not(): void
    {
        $orphan = $this->job([]);
        $fresh = $this->job([]);
        $approval = $this->job([], ['status' => 'pending_approval']);
        DB::table('jobs')->whereIn('id', [$orphan->id, $approval->id])->update(['created_at' => now()->subHours(2)]);

        $counts = app(JobHousekeeping::class)->sweep();

        $this->assertSame(1, $counts['orphan_jobs']);
        $this->assertSame('cancelled', $orphan->fresh()->status);
        $this->assertSame('queued', $fresh->fresh()->status);
        $this->assertSame('pending_approval', $approval->fresh()->status);
    }

    public function test_the_jobs_page_does_not_reopen_a_closed_job(): void
    {
        $device = $this->device();
        $closed = $this->job([], ['status' => 'cancelled']);
        $allCancelled = $this->job([[$device->id, 'cancelled']], ['status' => 'cancelled']);

        $this->actingAs($this->admin(['jobs.read']))->get('/admin/jobs')->assertOk();

        $this->assertSame('cancelled', $closed->fresh()->status);
        $this->assertSame('cancelled', $allCancelled->fresh()->status);
    }

    public function test_roll_up_of_finished_runs(): void
    {
        $this->assertSame('queued', JobHousekeeping::rollUp(['success', 'pending']));
        $this->assertSame('failed', JobHousekeeping::rollUp(['failed', 'cancelled']));
        $this->assertSame('success', JobHousekeeping::rollUp(['success', 'success']));
        $this->assertSame('expired', JobHousekeeping::rollUp(['success', 'expired']));
        $this->assertSame('cancelled', JobHousekeeping::rollUp(['cancelled', 'canceled']));
    }

    public function test_the_command_is_scheduled_and_reports_what_it_closed(): void
    {
        $this->artisan('dms:jobs:housekeeping')->expectsOutputToContain('Closed 0 run(s)')->assertSuccessful();
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($e) => $e->command);
        $this->assertTrue($events->contains(fn ($c) => str_contains((string) $c, 'dms:jobs:housekeeping')));
    }
}
