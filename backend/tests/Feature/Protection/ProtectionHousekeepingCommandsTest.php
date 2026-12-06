<?php

namespace Tests\Feature\Protection;

use App\Models\AuditLog;
use App\Models\MaintenanceExecution;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEvent;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionCommandService;
use App\Services\Protection\ProtectionEventRecorder;
use App\Services\Protection\ProtectionSettings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class ProtectionHousekeepingCommandsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function event(string $deviceId, string $type, Carbon $at): ProtectionEvent
    {
        return app(ProtectionEventRecorder::class)->record($deviceId, $type, 'info', 'x', null, CarbonImmutable::instance($at));
    }

    private function execution(string $deviceId, string $status, Carbon $windowEnd): MaintenanceExecution
    {
        return MaintenanceExecution::query()->create([
            'id' => (string) Str::orderedUuid(), 'device_id' => $deviceId, 'maintenance_id' => (string) Str::uuid(),
            'window_start' => $windowEnd->copy()->subHours(2), 'window_end' => $windowEnd, 'status' => $status,
        ]);
    }

    public function test_prune_deletes_old_events_and_finished_executions_by_the_default_retention(): void
    {
        $device = $this->makeDevice();
        $old = $this->event($device->id, 'old_event', now()->subDays(400));
        $recent = $this->event($device->id, 'recent_event', now()->subDays(10));
        $oldDone = $this->execution($device->id, MaintenanceExecution::STATUS_COMPLETED, now()->subDays(400));
        $oldFailed = $this->execution($device->id, MaintenanceExecution::STATUS_FAILED, now()->subDays(399));
        $oldStillActive = $this->execution($device->id, MaintenanceExecution::STATUS_RUNNING, now()->subDays(400));
        $recentDone = $this->execution($device->id, MaintenanceExecution::STATUS_COMPLETED, now()->subDays(10));
        $audit = AuditLog::query()->count();

        $this->artisan('dms:protection:prune-events')
            ->expectsOutputToContain('Pruned 1 protection event(s) and 2 maintenance execution(s) older than 365 days.')
            ->assertExitCode(0);

        $this->assertNull(ProtectionEvent::query()->find($old->id));
        $this->assertNotNull(ProtectionEvent::query()->find($recent->id));
        $this->assertNull(MaintenanceExecution::query()->find($oldDone->id));
        $this->assertNull(MaintenanceExecution::query()->find($oldFailed->id));
        $this->assertNotNull(MaintenanceExecution::query()->find($oldStillActive->id), 'an execution that never finished is not history and is kept');
        $this->assertNotNull(MaintenanceExecution::query()->find($recentDone->id));
        $this->assertSame($audit, AuditLog::query()->count(), 'audit logs are never pruned');
    }

    public function test_the_retention_comes_from_the_setting_and_can_be_overridden_per_run(): void
    {
        $device = $this->makeDevice();
        app(ProtectionSettings::class)->update(['event_retention_days' => 30], null);
        $this->event($device->id, 'older_than_setting', now()->subDays(45));
        $inside = $this->event($device->id, 'inside_setting', now()->subDays(20));

        $this->artisan('dms:protection:prune-events')->expectsOutputToContain('older than 30 days')->assertExitCode(0);
        $this->assertSame([$inside->id], ProtectionEvent::query()->pluck('id')->all(), 'only the event beyond the configured 30 days went');

        $this->artisan('dms:protection:prune-events', ['--days' => 7])->expectsOutputToContain('older than 7 days')->assertExitCode(0);
        $this->assertSame(0, ProtectionEvent::query()->count(), 'the 20 day old event is beyond a 7 day override');
    }

    public function test_pruning_never_touches_command_history(): void
    {
        $device = $this->makeDevice();
        $result = app(ProtectionCommandService::class)->submit(new CommandSubmission(action: 'status', deviceIds: [$device->id]));
        ProtectionCommand::query()->whereKey($result->commands[0]->id)->update(['created_at' => now()->subDays(900), 'updated_at' => now()->subDays(900)]);

        $this->artisan('dms:protection:prune-events', ['--days' => 1])->assertExitCode(0);

        $this->assertSame(1, ProtectionCommand::query()->count());
    }

    public function test_the_scheduler_runs_the_maintenance_tick_every_minute_and_prunes_daily(): void
    {
        Artisan::call('schedule:list');
        $lines = array_map(fn (string $line) => preg_replace('/\s+/', ' ', trim($line)), explode("\n", Artisan::output()));

        $tick = collect($lines)->first(fn (string $l) => str_contains($l, 'dms:protection:dispatch-maintenance'));
        $prune = collect($lines)->first(fn (string $l) => str_contains($l, 'dms:protection:prune-events'));

        $this->assertNotNull($tick, 'the maintenance tick is registered with the scheduler');
        $this->assertStringContainsString('* * * * *', $tick, 'every minute');
        $this->assertNotNull($prune, 'event pruning is registered with the scheduler');
        $this->assertStringContainsString('15 3 * * *', $prune, 'daily at 03:15');
    }
}
