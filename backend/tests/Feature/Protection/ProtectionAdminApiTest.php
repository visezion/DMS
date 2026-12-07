<?php

namespace Tests\Feature\Protection;

use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\ControlPlaneSetting;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\MaintenanceExecution;
use App\Models\MaintenanceSchedule;
use App\Models\ProtectionBlackoutPeriod;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEngineRelease;
use App\Models\ProtectionRecoveryOperation;
use App\Services\Protection\LocalPasswordService;
use App\Services\Protection\ProtectionTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class ProtectionAdminApiTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function manager(): array
    {
        return $this->bearer($this->makeUser(['protection.manage', 'protection.view']));
    }

    // ------------------------------------------------------------------------------------------------
    // Maintenance schedules
    // ------------------------------------------------------------------------------------------------

    /**
     * @return array<string,mixed>
     */
    private function scheduleBody(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Weekly lab patching',
            'target_type' => 'device',
            'target_id' => $this->makeDevice()->id,
            'recurrence_type' => 'weekly',
            'weekdays' => [3],
            'start_date' => '2026-11-01',
            'local_start_time' => '23:30',
            'timezone' => 'Europe/Nicosia',
            'duration_minutes' => 180,
            'tasks' => [['type' => 'inventory']],
            'max_concurrency' => 5,
        ], $overrides);
    }

    public function test_schedules_can_be_created_listed_shown_updated_and_deleted(): void
    {
        $headers = $this->manager();

        $created = $this->postJson('/api/v1/protection/schedules', $this->scheduleBody(), $headers);
        $created->assertStatus(201);
        $created->assertJsonPath('name', 'Weekly lab patching');
        $created->assertJsonPath('recurrence.type', 'weekly');
        $created->assertJsonPath('recurrence.weekdays', [3]);
        $created->assertJsonPath('timezone', 'Europe/Nicosia');
        $created->assertJsonPath('on_failure', 'refreeze');
        $created->assertJsonPath('max_concurrency', 5);
        $this->assertNotEmpty($created->json('target.name'), 'the response names the target like list and show do');
        $this->assertNotNull($created->json('next_run_at'));
        $id = $created->json('id');

        $list = $this->getJson('/api/v1/protection/schedules', $headers)->assertOk();
        $this->assertSame(1, $list->json('meta.total'));
        $this->assertNotEmpty($list->json('data.0.target.name'));

        $show = $this->getJson("/api/v1/protection/schedules/{$id}", $headers)->assertOk();
        $show->assertJsonPath('id', $id)->assertJsonPath('execution_summary', []);

        $updated = $this->putJson("/api/v1/protection/schedules/{$id}", ['name' => 'Renamed', 'weekdays' => [1, 5], 'enabled' => false], $headers);
        $updated->assertOk()->assertJsonPath('name', 'Renamed')->assertJsonPath('recurrence.weekdays', [1, 5])->assertJsonPath('enabled', false)->assertJsonPath('next_run_at', null);
        $this->assertSame($created->json('target.name'), $updated->json('target.name'));

        $this->getJson('/api/v1/protection/schedules?enabled=1', $headers)->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/protection/schedules?enabled=0', $headers)->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/protection/schedules?search=renam', $headers)->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/protection/schedules?target_type=group', $headers)->assertJsonPath('meta.total', 0);

        $this->deleteJson("/api/v1/protection/schedules/{$id}", [], $headers)->assertOk()->assertJsonPath('deleted', true);
        $this->getJson("/api/v1/protection/schedules/{$id}", $headers)->assertStatus(404);
        $this->assertSame(0, MaintenanceSchedule::query()->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'protection.schedule.create')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'protection.schedule.delete')->count());
    }

    public function test_schedule_validation_errors_use_the_error_envelope(): void
    {
        $response = $this->postJson('/api/v1/protection/schedules', $this->scheduleBody(['timezone' => 'Mars/Base', 'duration_minutes' => 3, 'weekdays' => [9]]), $this->manager());

        $response->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        $response->assertJsonStructure(['message', 'code', 'errors' => ['timezone', 'duration_minutes', 'weekdays']]);
        $this->assertSame(0, MaintenanceSchedule::query()->count());

        $this->putJson('/api/v1/protection/schedules/'.Str::uuid(), ['name' => 'x'], $this->manager())->assertStatus(404);
    }

    public function test_schedule_endpoints_require_the_manage_permission(): void
    {
        $viewer = $this->bearer($this->makeUser(['protection.view']));
        $schedule = app(\App\Services\Protection\Maintenance\MaintenanceScheduleService::class)->create($this->scheduleBody(['start_date' => now()->format('Y-m-d')]), null);

        $this->postJson('/api/v1/protection/schedules', $this->scheduleBody(), $viewer)->assertStatus(403);
        $this->postJson('/api/v1/protection/schedules/preview', $this->scheduleBody(), $viewer)->assertStatus(403);
        $this->putJson("/api/v1/protection/schedules/{$schedule->id}", ['name' => 'x'], $viewer)->assertStatus(403);
        $this->deleteJson("/api/v1/protection/schedules/{$schedule->id}", [], $viewer)->assertStatus(403);
        $this->getJson("/api/v1/protection/schedules/{$schedule->id}", $viewer)->assertOk();
        $this->assertSame(1, MaintenanceSchedule::query()->count());
    }

    public function test_the_preview_endpoint_lists_upcoming_runs_without_saving(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-27T10:00:00Z')->setTimezone((string) config('app.timezone')));

        $response = $this->postJson('/api/v1/protection/schedules/preview', $this->scheduleBody(['timezone' => 'UTC', 'weekdays' => [1], 'local_start_time' => '04:00', 'duration_minutes' => 60, 'count' => 3]), $this->manager());

        $response->assertOk();
        $this->assertSame(['2026-11-30T04:00:00Z', '2026-12-07T04:00:00Z', '2026-12-14T04:00:00Z'], array_column($response->json('data'), 'starts_at'));
        $this->assertSame('2026-11-30T05:00:00Z', $response->json('data.0.ends_at'));
        $this->assertSame(0, MaintenanceSchedule::query()->count());
        $this->postJson('/api/v1/protection/schedules/preview', ['recurrence_type' => 'daily'], $this->manager())->assertStatus(422);
    }

    public function test_executions_are_listed_per_schedule_and_fleet_wide(): void
    {
        $headers = $this->manager();
        $schedule = app(\App\Services\Protection\Maintenance\MaintenanceScheduleService::class)->create($this->scheduleBody(), null);
        $device = $this->makeDevice(['hostname' => 'PC-EXEC']);
        $make = fn (string $status, string $start, ?string $scheduleId) => MaintenanceExecution::query()->create([
            'id' => (string) Str::uuid(), 'schedule_id' => $scheduleId, 'device_id' => $device->id, 'maintenance_id' => (string) Str::uuid(),
            'status' => $status, 'window_start' => $start, 'window_end' => CarbonImmutable::parse($start)->addHours(2), 'outcome' => $status === 'skipped' ? 'blackout' : null,
        ]);
        $make('completed', '2026-11-20 02:00:00', $schedule->id);
        $make('skipped', '2026-11-21 02:00:00', $schedule->id);
        $make('failed', '2026-11-22 02:00:00', null);

        $perSchedule = $this->getJson("/api/v1/protection/schedules/{$schedule->id}/executions", $headers)->assertOk();
        $this->assertSame(2, $perSchedule->json('meta.total'));
        $this->assertSame(['skipped', 'completed'], array_column($perSchedule->json('data'), 'status'));
        $this->assertSame('PC-EXEC', $perSchedule->json('data.0.hostname'));
        $this->assertSame($schedule->name, $perSchedule->json('data.0.schedule_name'));

        $all = $this->getJson('/api/v1/protection/maintenance-executions?status=failed,completed', $headers)->assertOk();
        $this->assertSame(['failed', 'completed'], array_column($all->json('data'), 'status'));
        $this->assertSame(1, $this->getJson('/api/v1/protection/maintenance-executions?device_id='.$device->id.'&from=2026-11-21T12:00:00Z', $headers)->json('meta.total'));
        $this->getJson("/api/v1/protection/schedules/{$schedule->id}", $headers)->assertJsonPath('execution_summary.completed', 1)->assertJsonPath('execution_summary.skipped', 1);
    }

    // ------------------------------------------------------------------------------------------------
    // Blackout periods
    // ------------------------------------------------------------------------------------------------

    public function test_blackout_periods_crud(): void
    {
        $headers = $this->manager();
        $group = $this->makeGroup([$this->makeDevice()->id], 'Exam hall');

        $created = $this->postJson('/api/v1/protection/blackouts', ['name' => 'Finals', 'starts_at' => '2026-12-01T06:00:00Z', 'ends_at' => '2026-12-05T18:00:00Z', 'target_type' => 'group', 'target_id' => $group->id, 'reason' => 'Exams'], $headers);
        $created->assertStatus(201)->assertJsonPath('target.type', 'group')->assertJsonPath('starts_at', '2026-12-01T06:00:00Z')->assertJsonPath('reason', 'Exams');
        $created->assertJsonPath('target.name', $group->name);
        $id = $created->json('id');

        $this->postJson('/api/v1/protection/blackouts', ['name' => 'All', 'starts_at' => '2026-12-10T00:00:00Z', 'ends_at' => '2026-12-11T00:00:00Z'], $headers)->assertStatus(201)->assertJsonPath('target.type', 'all');

        $list = $this->getJson('/api/v1/protection/blackouts', $headers)->assertOk();
        $this->assertSame(['Finals', 'All'], array_column($list->json('data'), 'name'));
        $this->assertSame($group->name, $list->json('data.0.target.name'));
        $this->assertSame('All devices', $list->json('data.1.target.name'));
        $this->getJson('/api/v1/protection/blackouts?from=2026-12-08T00:00:00Z', $headers)->assertJsonPath('meta.total', 1);

        $this->patchJson("/api/v1/protection/blackouts/{$id}", ['ends_at' => '2026-12-06T18:00:00Z', 'enabled' => false], $headers)->assertOk()->assertJsonPath('ends_at', '2026-12-06T18:00:00Z')->assertJsonPath('enabled', false);
        $this->patchJson("/api/v1/protection/blackouts/{$id}", ['ends_at' => '2026-11-01T00:00:00Z'], $headers)->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        $this->deleteJson("/api/v1/protection/blackouts/{$id}", [], $headers)->assertOk();
        $this->assertSame(1, ProtectionBlackoutPeriod::query()->count());
        $this->postJson('/api/v1/protection/blackouts', ['name' => '', 'starts_at' => 'x', 'ends_at' => 'y'], $headers)->assertStatus(422);
        $this->postJson('/api/v1/protection/blackouts', ['name' => 'x', 'starts_at' => '2026-12-01T00:00:00Z', 'ends_at' => '2026-12-02T00:00:00Z'], $this->bearer($this->makeUser(['protection.view'])))->assertStatus(403);
        $this->assertSame(['protection.blackout.create' => 2, 'protection.blackout.update' => 1, 'protection.blackout.delete' => 1], AuditLog::query()->where('action', 'like', 'protection.blackout.%')->get()->countBy('action')->all());
    }

    public function test_the_active_blackout_filter_uses_the_current_time(): void
    {
        $headers = $this->manager();
        $now = CarbonImmutable::now('UTC');
        $service = app(\App\Services\Protection\Maintenance\BlackoutService::class);
        $service->create(['name' => 'Now', 'starts_at' => $now->subHour()->toIso8601String(), 'ends_at' => $now->addHour()->toIso8601String()], null);
        $service->create(['name' => 'Later', 'starts_at' => $now->addDay()->toIso8601String(), 'ends_at' => $now->addDays(2)->toIso8601String()], null);
        $service->create(['name' => 'Past', 'starts_at' => $now->subDays(3)->toIso8601String(), 'ends_at' => $now->subDays(2)->toIso8601String()], null);

        $this->assertSame(['Now'], array_column($this->getJson('/api/v1/protection/blackouts?active=1', $headers)->json('data'), 'name'));
        $this->assertSame(['Past', 'Later'], array_column($this->getJson('/api/v1/protection/blackouts?active=0', $headers)->json('data'), 'name'));
    }

    // ------------------------------------------------------------------------------------------------
    // Engine releases
    // ------------------------------------------------------------------------------------------------

    private function releaser(): array
    {
        return $this->bearer($this->makeUser(['protection.releases', 'protection.view']));
    }

    public function test_a_release_can_be_uploaded_with_a_server_computed_hash_and_size(): void
    {
        Storage::fake('local');
        $headers = $this->releaser();
        $bytes = str_repeat('MSI', 1000);

        $response = $this->post('/api/v1/protection/releases', [
            'version' => '1.2.3', 'channel' => 'stable', 'notes' => 'First public build',
            'artifact' => UploadedFile::fake()->createWithContent('Dms Freeze Setup (1).msi', $bytes),
            // a client-supplied hash must be ignored
            'sha256' => str_repeat('0', 64), 'size_bytes' => 5,
        ], $headers + ['Accept' => 'application/json']);

        $response->assertStatus(201);
        $response->assertJsonPath('version', '1.2.3')->assertJsonPath('status', 'draft')->assertJsonPath('channel', 'stable')->assertJsonPath('platform', 'windows-x64');
        $response->assertJsonPath('sha256', hash('sha256', $bytes))->assertJsonPath('size_bytes', strlen($bytes));
        $this->assertSame('Dms-Freeze-Setup-1-.msi', $response->json('file_name'), 'unsafe characters are removed from the stored name');
        $this->assertArrayNotHasKey('artifact_path', $response->json(), 'the storage path is internal');

        $release = ProtectionEngineRelease::query()->firstOrFail();
        Storage::disk('local')->assertExists($release->artifact_path);
        $this->assertStringStartsWith('protection-engine-releases/', $release->artifact_path);
        $this->assertTrue(AuditLog::query()->where('action', 'protection.release.create')->exists());
    }

    public function test_release_uploads_are_validated(): void
    {
        Storage::fake('local');
        $headers = $this->releaser() + ['Accept' => 'application/json'];
        $file = fn () => UploadedFile::fake()->createWithContent('x.msi', 'bytes');

        foreach ([
            ['version' => 'latest', 'artifact' => $file()],
            ['version' => '1.2', 'artifact' => $file()],
            ['version' => '1.2.3', 'channel' => 'nightly', 'artifact' => $file()],
            ['version' => '1.2.3', 'platform' => 'macos', 'artifact' => $file()],
            ['version' => '1.2.3'],
            ['artifact' => $file()],
        ] as $body) {
            $this->post('/api/v1/protection/releases', $body, $headers)->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        }
        $this->assertSame(0, ProtectionEngineRelease::query()->count());

        $this->post('/api/v1/protection/releases', ['version' => '1.2.3', 'artifact' => $file()], $headers)->assertStatus(201);
        $this->post('/api/v1/protection/releases', ['version' => '1.2.3', 'artifact' => $file()], $headers)->assertStatus(409)->assertJsonPath('code', 'release_exists');
        $this->post('/api/v1/protection/releases', ['version' => '1.2.3', 'channel' => 'beta', 'artifact' => $file()], $headers)->assertStatus(201);
        $this->assertSame(2, ProtectionEngineRelease::query()->count());
    }

    public function test_an_existing_file_can_be_registered_but_only_from_the_release_directory(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('protection-engine-releases/build-77.msi', 'built-by-ci');
        Storage::disk('local')->put('agent-releases/agent.zip', 'agent');
        $headers = $this->releaser();

        $ok = $this->postJson('/api/v1/protection/releases', ['version' => '2.0.0', 'artifact_path' => 'protection-engine-releases/build-77.msi'], $headers);
        $ok->assertStatus(201)->assertJsonPath('sha256', hash('sha256', 'built-by-ci'))->assertJsonPath('size_bytes', 11)->assertJsonPath('file_name', 'build-77.msi');

        foreach (['agent-releases/agent.zip', 'protection-engine-releases/../agent-releases/agent.zip', '/etc/passwd', 'protection-engine-releases/missing.msi', 'protection-engine-releases/.env'] as $path) {
            $this->postJson('/api/v1/protection/releases', ['version' => '2.0.1', 'artifact_path' => $path], $headers)->assertStatus(422)->assertJsonStructure(['errors' => ['artifact_path']]);
        }
        $this->assertSame(1, ProtectionEngineRelease::query()->count());
    }

    public function test_release_lifecycle_activate_retire_update_delete(): void
    {
        Storage::fake('local');
        $headers = $this->releaser();
        $upload = fn (string $version, string $channel = 'stable') => $this->post('/api/v1/protection/releases', ['version' => $version, 'channel' => $channel, 'artifact' => UploadedFile::fake()->createWithContent("$version.msi", "bytes-$version")], $headers + ['Accept' => 'application/json'])->assertStatus(201)->json('id');
        $one = $upload('1.0.0');
        $two = $upload('1.1.0');
        $beta = $upload('2.0.0', 'beta');

        $this->postJson("/api/v1/protection/releases/{$one}/activate", [], $headers)->assertOk()->assertJsonPath('status', 'active');
        $this->postJson("/api/v1/protection/releases/{$beta}/activate", [], $headers)->assertOk();
        $this->postJson("/api/v1/protection/releases/{$two}/activate", [], $headers)->assertOk()->assertJsonPath('status', 'active');
        $this->assertSame('retired', ProtectionEngineRelease::query()->find($one)->status, 'activating a release retires the previous active one of the same channel');
        $this->assertSame('active', ProtectionEngineRelease::query()->find($beta)->status, 'other channels are untouched');

        $this->patchJson("/api/v1/protection/releases/{$two}", ['notes' => 'Fixes overlay report'], $headers)->assertOk()->assertJsonPath('notes', 'Fixes overlay report');
        $this->patchJson("/api/v1/protection/releases/{$two}", ['channel' => 'beta'], $headers)->assertStatus(409)->assertJsonPath('code', 'release_active');
        $this->deleteJson("/api/v1/protection/releases/{$two}", [], $headers)->assertStatus(409)->assertJsonPath('code', 'release_active');

        $this->postJson("/api/v1/protection/releases/{$two}/retire", [], $headers)->assertOk()->assertJsonPath('status', 'retired');
        $release = ProtectionEngineRelease::query()->findOrFail($one);
        $this->deleteJson("/api/v1/protection/releases/{$one}", [], $headers)->assertOk();
        Storage::disk('local')->assertMissing($release->artifact_path);

        $list = $this->getJson('/api/v1/protection/releases?status=active', $headers)->assertOk();
        $this->assertSame([$beta], array_column($list->json('data'), 'id'));
        $this->assertSame(2, $this->getJson('/api/v1/protection/releases', $headers)->json('meta.total'));
        $this->postJson('/api/v1/protection/releases/'.Str::uuid().'/activate', [], $headers)->assertStatus(404);
        $this->assertSame(['create' => 3, 'activate' => 3, 'update' => 1, 'retire' => 1, 'delete' => 1], AuditLog::query()->where('action', 'like', 'protection.release.%')->get()->countBy(fn ($a) => Str::after($a->action, 'protection.release.'))->all());
    }

    public function test_a_release_cannot_be_activated_when_its_artifact_is_missing(): void
    {
        Storage::fake('local');
        $release = ProtectionEngineRelease::query()->create(['id' => (string) Str::uuid(), 'version' => '3.0.0', 'channel' => 'stable', 'platform' => 'windows-x64', 'file_name' => 'x.msi', 'artifact_path' => 'protection-engine-releases/gone.msi', 'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'status' => 'draft']);

        $this->postJson("/api/v1/protection/releases/{$release->id}/activate", [], $this->releaser())->assertStatus(409)->assertJsonPath('code', 'artifact_missing');
        $this->assertSame('draft', $release->fresh()->status);
    }

    public function test_release_endpoints_require_the_releases_permission(): void
    {
        Storage::fake('local');
        $release = ProtectionEngineRelease::query()->create(['id' => (string) Str::uuid(), 'version' => '1.0.0', 'channel' => 'stable', 'platform' => 'windows-x64', 'file_name' => 'x.msi', 'artifact_path' => 'protection-engine-releases/x.msi', 'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'status' => 'draft']);
        $device = $this->makeDevice();

        foreach (['protection.view', 'protection.operate', 'protection.manage', 'protection.recovery'] as $permission) {
            $headers = $this->bearer($this->makeUser([$permission]));
            $this->postJson('/api/v1/protection/releases', ['version' => '9.9.9', 'artifact_path' => 'protection-engine-releases/x.msi'], $headers)->assertStatus(403);
            $this->postJson("/api/v1/protection/releases/{$release->id}/activate", [], $headers)->assertStatus(403);
            $this->postJson("/api/v1/protection/releases/{$release->id}/retire", [], $headers)->assertStatus(403);
            $this->patchJson("/api/v1/protection/releases/{$release->id}", ['notes' => 'x'], $headers)->assertStatus(403);
            $this->deleteJson("/api/v1/protection/releases/{$release->id}", [], $headers)->assertStatus(403);
            $this->postJson("/api/v1/protection/releases/{$release->id}/deploy", ['targets' => ['device_ids' => [$device->id]]], $headers)->assertStatus(403);
        }
        $this->assertSame('draft', $release->fresh()->status);
    }

    public function test_deploying_a_release_creates_install_jobs_with_a_signed_url_hash_and_size(): void
    {
        Storage::fake('local');
        $headers = $this->releaser();
        $bytes = 'ENGINE-INSTALLER-BYTES';
        $upload = $this->post('/api/v1/protection/releases', ['version' => '1.4.0', 'artifact' => UploadedFile::fake()->createWithContent('engine.msi', $bytes)], $headers + ['Accept' => 'application/json'])->assertStatus(201);
        $releaseId = $upload->json('id');
        $upToDate = $this->makeDevice();
        DeviceProtectionState::query()->create(['id' => (string) Str::uuid(), 'device_id' => $upToDate->id, 'engine_installed' => true, 'engine_version' => '1.4.0', 'effective_state' => 'protected', 'display_status' => 'protected', 'reported_at' => now()]);
        $targets = [$this->makeDevice(), $this->makeDevice()];

        $response = $this->postJson("/api/v1/protection/releases/{$releaseId}/deploy", [
            'targets' => ['device_ids' => [$targets[0]->id, $targets[1]->id, $upToDate->id]],
            'public_base_url' => 'https://dms.school.example',
            'expires_in_minutes' => 90,
        ], $headers);

        $response->assertStatus(201);
        $response->assertJsonPath('summary', ['requested' => 3, 'created' => 2, 'duplicates' => 0, 'skipped' => 1]);
        $response->assertJsonPath('skipped.0.code', 'already_current');
        $response->assertJsonPath('release.version', '1.4.0');
        $job = DmsJob::query()->where('job_type', 'protection_engine_install')->firstOrFail();
        $this->assertSame('1.4.0', $job->payload['version']);
        $this->assertSame(hash('sha256', $bytes), $job->payload['sha256']);
        $this->assertSame(strlen($bytes), $job->payload['size_bytes']);
        $this->assertStringStartsWith("https://dms.school.example/api/v1/protection/engine-releases/{$releaseId}/download?", $job->payload['artifact_url']);
        $this->assertStringContainsString('signature=', $job->payload['artifact_url']);
        $this->assertEquals(now()->addMinutes(90)->timestamp, $job->expires_at->timestamp, 2);

        // force reinstalls the same version.
        $forced = $this->postJson("/api/v1/protection/releases/{$releaseId}/deploy", ['targets' => ['device_ids' => [$upToDate->id]], 'force' => true, 'public_base_url' => 'https://dms.school.example'], $headers);
        $forced->assertStatus(201)->assertJsonPath('summary.created', 1);
    }

    public function test_the_signed_artifact_download_works_with_a_valid_signature_only(): void
    {
        Storage::fake('local');
        $headers = $this->releaser();
        $bytes = 'ENGINE-INSTALLER-BYTES-2';
        $releaseId = $this->post('/api/v1/protection/releases', ['version' => '1.5.0', 'artifact' => UploadedFile::fake()->createWithContent('engine.msi', $bytes)], $headers + ['Accept' => 'application/json'])->json('id');
        $device = $this->makeDevice();
        $this->postJson("/api/v1/protection/releases/{$releaseId}/deploy", ['targets' => ['device_ids' => [$device->id]], 'public_base_url' => 'https://dms.school.example'], $headers)->assertStatus(201);
        $url = DmsJob::query()->where('job_type', 'protection_engine_install')->firstOrFail()->payload['artifact_url'];
        $relative = Str::after($url, 'https://dms.school.example');

        // No credentials needed: the signature authorises the download.
        $download = $this->get($relative);
        $download->assertOk();
        $this->assertSame($bytes, $download->streamedContent());
        $this->assertSame(hash('sha256', $bytes), $download->headers->get('X-Content-SHA256'));

        $this->get(preg_replace('/signature=[0-9a-f]{4}/', 'signature=0000', $relative))->assertStatus(403);
        $this->get(Str::before($relative, '?'))->assertStatus(403);
        $this->get("/api/v1/protection/engine-releases/{$releaseId}/download?expires=".(time() + 3600).'&signature='.str_repeat('a', 64))->assertStatus(403);

        $this->travel(5)->hours();
        $this->get($relative)->assertStatus(403);
    }

    public function test_a_retired_release_can_no_longer_be_deployed_or_downloaded(): void
    {
        Storage::fake('local');
        $headers = $this->releaser();
        $releaseId = $this->post('/api/v1/protection/releases', ['version' => '1.6.0', 'artifact' => UploadedFile::fake()->createWithContent('engine.msi', 'bytes')], $headers + ['Accept' => 'application/json'])->json('id');
        $release = ProtectionEngineRelease::query()->findOrFail($releaseId);
        $url = app(\App\Services\Protection\EngineReleaseService::class)->signedArtifactUrl($release, 60, 'https://dms.school.example');
        $this->postJson("/api/v1/protection/releases/{$releaseId}/retire", [], $headers)->assertOk();

        $this->postJson("/api/v1/protection/releases/{$releaseId}/deploy", ['targets' => ['device_ids' => [$this->makeDevice()->id]], 'public_base_url' => 'https://dms.school.example'], $headers)
            ->assertStatus(409)->assertJsonPath('code', 'release_retired');
        $this->get(Str::after($url, 'https://dms.school.example'))->assertStatus(404);
    }

    // ------------------------------------------------------------------------------------------------
    // Recovery codes
    // ------------------------------------------------------------------------------------------------

    private function deviceWithRecoveryKey(): Device
    {
        $device = $this->makeDevice(['hostname' => 'PC-RECOVER']);
        $secret = base64_encode(implode('', array_map('chr', range(0, 31)))); // the contract's test secret
        $this->postCheckin($device, $this->protectionReport(['recovery_key' => ['key_id' => 'key-1', 'secret_b64' => $secret]]))->assertOk();

        return $device;
    }

    private function recoverer(): array
    {
        return $this->bearer($this->makeUser(['protection.recovery', 'protection.view']));
    }

    public function test_the_recovery_endpoint_returns_the_contract_response_code_and_records_an_audit_trail_without_secrets(): void
    {
        $device = $this->deviceWithRecoveryKey();
        $user = $this->makeUser(['protection.recovery']);

        $response = $this->postJson('/api/v1/protection/recovery/response', [
            'device_id' => $device->id, 'challenge' => '123-456-789', 'purpose' => 'thaw_next_restart', 'reason' => 'Student locked out of lab',
        ], $this->bearer($user));

        $response->assertOk();
        $response->assertJsonPath('status', 'issued')->assertJsonPath('code', '2687275063')->assertJsonPath('purpose', 'thaw_next_restart');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $operation = ProtectionRecoveryOperation::query()->firstOrFail();
        $this->assertSame('issued', $operation->status);
        $this->assertSame($device->id, $operation->device_id);
        $this->assertSame('789', $operation->challenge_last3);
        $this->assertSame(64, strlen($operation->challenge_hash));
        $this->assertSame($user->id, (int) $operation->requested_by);
        $this->assertSame('Student locked out of lab', $operation->reason);
        $this->assertNotNull($operation->issued_at);

        // Nothing durable may contain the code, the secret or the full challenge.
        $secret = implode('', array_map('chr', range(0, 31)));
        $dump = json_encode([
            DB::table('protection_recovery_operations')->get(), AuditLog::query()->get()->toArray(), ProtectionCommand::query()->get()->toArray(),
            \App\Models\ProtectionEvent::query()->get()->toArray(), ControlPlaneSetting::query()->get()->toArray(),
        ]);
        foreach (['2687275063', '123456789', '123-456-789', base64_encode($secret)] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $dump);
        }
        $audit = AuditLog::query()->where('action', 'protection.recovery.issued')->firstOrFail();
        $this->assertSame($user->id, (int) $audit->actor_user_id);
        $this->assertSame(['device_id' => $device->id, 'hostname' => 'PC-RECOVER', 'purpose' => 'thaw_next_restart', 'challenge_last3' => '789', 'reason' => 'Student locked out of lab', 'key_id' => 'key-1', 'gated' => false, 'approver_id' => null], $audit->after);
    }

    public function test_the_other_purposes_and_challenge_formats_work_too(): void
    {
        $device = $this->deviceWithRecoveryKey();
        $headers = $this->recoverer();
        $secret = implode('', array_map('chr', range(0, 31)));

        foreach (['unlock_console_60m' => '987654321', 'thaw_next_restart' => '111 222 333'] as $purpose => $challenge) {
            $response = $this->postJson('/api/v1/protection/recovery/response', ['device_id' => $device->id, 'challenge' => $challenge, 'purpose' => $purpose, 'reason' => 'Helpdesk ticket #4411'], $headers);
            $response->assertOk();
            $this->assertSame(\App\Services\Protection\RecoveryCodeService::compute($secret, $challenge, $purpose), $response->json('code'));
        }
    }

    public function test_recovery_requests_are_validated(): void
    {
        $device = $this->deviceWithRecoveryKey();
        $headers = $this->recoverer();
        $valid = ['device_id' => $device->id, 'challenge' => '123456789', 'purpose' => 'thaw_next_restart', 'reason' => 'Because of a ticket'];

        foreach ([
            ['challenge' => '12345'], ['challenge' => '1234567890'], ['challenge' => 'abcdefghi'], ['purpose' => 'open_sesame'], ['reason' => 'no'],
            ['device_id' => 'not-a-uuid'], ['device_id' => null], ['challenge' => null],
        ] as $override) {
            $this->postJson('/api/v1/protection/recovery/response', $override + $valid, $headers)->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        }
        $this->postJson('/api/v1/protection/recovery/response', ['device_id' => (string) Str::uuid()] + $valid, $headers)->assertStatus(404);
        $this->assertSame(0, ProtectionRecoveryOperation::query()->count());
    }

    public function test_recovery_needs_a_stored_key_and_the_recovery_permission(): void
    {
        $keyless = $this->makeDevice();
        $device = $this->deviceWithRecoveryKey();
        $body = fn (Device $d) => ['device_id' => $d->id, 'challenge' => '123456789', 'purpose' => 'thaw_next_restart', 'reason' => 'ticket 1234'];

        $this->postJson('/api/v1/protection/recovery/response', $body($keyless), $this->recoverer())->assertStatus(409)->assertJsonPath('code', 'recovery_key_unavailable');
        foreach (['protection.view', 'protection.operate', 'protection.manage', 'protection.releases'] as $permission) {
            $this->postJson('/api/v1/protection/recovery/response', $body($device), $this->bearer($this->makeUser([$permission])))->assertStatus(403);
            $this->getJson('/api/v1/protection/recovery/operations', $this->bearer($this->makeUser([$permission])))->assertStatus(403);
        }
        $this->postJson('/api/v1/protection/recovery/response', $body($device))->assertStatus(401);
        $this->assertSame(0, ProtectionRecoveryOperation::query()->count());
    }

    public function test_an_unreadable_stored_key_is_reported_clearly(): void
    {
        $device = $this->deviceWithRecoveryKey();
        DeviceProtectionState::query()->where('device_id', $device->id)->update(['recovery_secret_encrypted' => 'garbage-that-cannot-be-decrypted']);

        $this->postJson('/api/v1/protection/recovery/response', ['device_id' => $device->id, 'challenge' => '123456789', 'purpose' => 'thaw_next_restart', 'reason' => 'ticket 1234'], $this->recoverer())
            ->assertStatus(409)->assertJsonPath('code', 'recovery_key_unreadable');
    }

    public function test_codes_are_limited_per_device_per_hour_and_per_user_per_minute(): void
    {
        $device = $this->deviceWithRecoveryKey();
        $headers = $this->bearer($this->makeUser(['protection.recovery', 'protection.manage']));
        $this->putJson('/api/v1/protection/settings', ['recovery_max_codes_per_device_per_hour' => 2], $headers)->assertOk();
        $ask = fn (string $challenge) => $this->postJson('/api/v1/protection/recovery/response', ['device_id' => $device->id, 'challenge' => $challenge, 'purpose' => 'thaw_next_restart', 'reason' => 'ticket 1234'], $headers);

        $ask('100000001')->assertOk();
        $ask('100000002')->assertOk();
        $limited = $ask('100000003');
        $limited->assertStatus(429)->assertJsonPath('code', 'rate_limited');
        $this->assertSame(2, ProtectionRecoveryOperation::query()->where('status', 'issued')->count());

        // After an hour the device may receive codes again.
        $this->travel(61)->minutes();
        $ask('100000004')->assertOk();

        // Independently of the per-device cap, the endpoint itself is throttled per user (10 requests / minute).
        Cache::flush();
        $hammer = $this->bearer($this->makeUser(['protection.recovery']));
        $statuses = [];
        for ($i = 0; $i < 12; $i++) {
            $statuses[] = $this->postJson('/api/v1/protection/recovery/response', ['device_id' => 'invalid'], $hammer)->status();
        }
        $this->assertSame(array_fill(0, 10, 422), array_slice($statuses, 0, 10));
        $this->assertSame([429, 429], array_slice($statuses, 10));
    }

    /** A request left pending by an earlier version (second-person approval), as it sits in a database that was upgraded. */
    private function legacyPendingEmergency(\App\Models\Device $device, \App\Models\User $requester, string $digits): array
    {
        $operation = new ProtectionRecoveryOperation([
            'device_hostname' => $device->hostname, 'purpose' => 'emergency_recovery',
            'challenge_hash' => hash_hmac('sha256', $digits.'|'.$device->id.'|emergency_recovery', (string) config('app.key')),
            'challenge_last3' => substr($digits, -3), 'reason' => 'Lab PC will not boot', 'status' => ProtectionRecoveryOperation::STATUS_PENDING_APPROVAL,
            'expires_at' => now()->addHours(24),
        ]);
        $operation->id = (string) Str::orderedUuid();
        $operation->tenant_id = $device->tenant_id;
        $operation->device_id = $device->id;
        $operation->requested_by = $requester->id;
        $approval = ApprovalRequest::query()->create([
            'id' => (string) Str::orderedUuid(), 'tenant_id' => $device->tenant_id, 'request_type' => 'protection_recovery', 'request_ref_id' => $operation->id,
            'risk_level' => 'critical', 'reason' => 'Emergency recovery code', 'requested_by' => $requester->id, 'required_role' => 'protection.recovery',
            'status' => 'pending', 'expires_at' => now()->addHours(24),
        ]);
        $operation->approval_request_id = $approval->id;
        $operation->save();

        return [$operation, $approval];
    }

    public function test_emergency_recovery_with_the_admins_own_password_issues_the_code_at_once(): void
    {
        $device = $this->deviceWithRecoveryKey();
        $admin = $this->makeUser(['protection.recovery']);
        $body = ['device_id' => $device->id, 'challenge' => '555-444-333', 'purpose' => 'emergency_recovery', 'reason' => 'Lab PC will not boot'];
        $secret = implode('', array_map('chr', range(0, 31)));

        $issued = $this->postJson('/api/v1/protection/recovery/response', $body + ['confirm_password' => 'password'], $this->bearer($admin));

        $issued->assertOk()->assertJsonPath('status', 'issued');
        $this->assertSame(\App\Services\Protection\RecoveryCodeService::compute($secret, '555444333', 'emergency_recovery'), $issued->json('code'));
        $this->assertStringContainsString('no-store', (string) $issued->headers->get('Cache-Control'));
        $this->assertSame(0, ApprovalRequest::query()->where('request_type', 'protection_recovery')->count(), 'no approval is needed any more');
        $this->assertSame(1, ProtectionRecoveryOperation::query()->where('status', 'issued')->count());
        $this->assertTrue(AuditLog::query()->where('action', 'protection.recovery.emergency_recovery.confirmed')->where('actor_user_id', $admin->id)->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'protection.recovery.issued')->where('actor_user_id', $admin->id)->exists());
    }

    public function test_emergency_recovery_without_or_with_a_wrong_password_issues_nothing(): void
    {
        $device = $this->deviceWithRecoveryKey();
        $admin = $this->bearer($this->makeUser(['protection.recovery']));
        $body = ['device_id' => $device->id, 'challenge' => '555-444-333', 'purpose' => 'emergency_recovery', 'reason' => 'Lab PC will not boot'];

        $missing = $this->postJson('/api/v1/protection/recovery/response', $body, $admin);
        $missing->assertStatus(422)->assertJsonStructure(['errors' => ['confirm_password']]);
        $missing->assertJsonMissingPath('code');
        $this->postJson('/api/v1/protection/recovery/response', $body + ['confirm_password' => 'not-my-password'], $admin)->assertStatus(422)->assertJsonMissingPath('code');

        $this->assertSame(0, ProtectionRecoveryOperation::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'protection.recovery.issued')->count());
        $this->assertTrue(AuditLog::query()->where('action', 'protection.recovery.emergency_recovery.denied')->exists());
    }

    public function test_a_legacy_pending_emergency_request_is_approved_with_a_password_and_collected_by_its_requester(): void
    {
        $device = $this->deviceWithRecoveryKey();
        $requester = $this->makeUser(['protection.recovery']);
        [$operation, $approval] = $this->legacyPendingEmergency($device, $requester, '555444333');
        $body = ['device_id' => $device->id, 'challenge' => '555444333', 'purpose' => 'emergency_recovery', 'reason' => 'Lab PC will not boot', 'confirm_password' => 'password'];

        // The generic endpoints refuse, a user without the permission is refused, a wrong password changes nothing.
        $this->postJson("/api/v1/admin/approvals/{$approval->id}/approve", [], $this->bearer($this->makeUser(['remediation.approve'])))->assertStatus(409);
        $this->postJson("/api/v1/protection/approvals/{$approval->id}/approve", ['confirm_password' => 'password'], $this->bearer($this->makeUser(['protection.operate'])))->assertStatus(403);
        $this->postJson("/api/v1/protection/approvals/{$approval->id}/approve", ['confirm_password' => 'wrong'], $this->bearer($requester))->assertStatus(422);
        $this->assertSame('pending', $approval->fresh()->status);

        // The requester may approve their own request.
        $this->postJson("/api/v1/protection/approvals/{$approval->id}/approve", ['note' => 'Verified by phone', 'confirm_password' => 'password'], $this->bearer($requester))
            ->assertOk()->assertJsonPath('operation.status', 'approved')->assertJsonPath('approval.status', 'approved');

        // Repeating the request with the password issues the code for that same operation.
        $issued = $this->postJson('/api/v1/protection/recovery/response', $body, $this->bearer($requester));
        $issued->assertOk()->assertJsonPath('status', 'issued')->assertJsonPath('operation.id', $operation->id);
        $audit = AuditLog::query()->where('action', 'protection.recovery.issued')->firstOrFail();
        $this->assertTrue($audit->after['gated']);
        $this->assertSame($requester->id, $audit->after['approver_id']);
    }

    public function test_a_confirmed_request_completes_a_legacy_pending_operation_of_the_same_requester(): void
    {
        $device = $this->deviceWithRecoveryKey();
        $requester = $this->makeUser(['protection.recovery']);
        [$operation, $approval] = $this->legacyPendingEmergency($device, $requester, '555444333');

        $issued = $this->postJson('/api/v1/protection/recovery/response', ['device_id' => $device->id, 'challenge' => '555444333', 'purpose' => 'emergency_recovery', 'reason' => 'Lab PC will not boot', 'confirm_password' => 'password'], $this->bearer($requester));

        $issued->assertOk()->assertJsonPath('status', 'issued')->assertJsonPath('operation.id', $operation->id);
        $this->assertSame('approved', $approval->fresh()->status);
        $this->assertSame(1, ProtectionRecoveryOperation::query()->count());
    }

    public function test_a_rejected_or_expired_legacy_request_never_yields_a_code_by_itself(): void
    {
        $device = $this->deviceWithRecoveryKey();
        $requester = $this->makeUser(['protection.recovery']);
        [$operation, $approval] = $this->legacyPendingEmergency($device, $requester, '555444333');

        $this->postJson("/api/v1/protection/approvals/{$approval->id}/reject", ['note' => 'No'], $this->bearer($this->makeUser(['protection.recovery'])))->assertOk()->assertJsonPath('operation.status', 'rejected');
        $this->assertSame(0, ProtectionRecoveryOperation::query()->where('status', 'issued')->count());

        [$stale] = $this->legacyPendingEmergency($device, $requester, '111222333');
        $this->travel(2)->days();
        $this->assertGreaterThanOrEqual(1, app(\App\Services\Protection\RecoveryCodeService::class)->expireStale());
        $this->assertSame('expired', $stale->fresh()->status);
        $this->assertSame(0, ProtectionRecoveryOperation::query()->where('status', 'issued')->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'protection.recovery.issued')->count());
    }

    public function test_recovery_operations_and_key_coverage_can_be_listed(): void
    {
        $device = $this->deviceWithRecoveryKey();
        $this->makeDevice();
        $headers = $this->bearer($this->makeUser(['protection.recovery', 'protection.view']));
        $this->postJson('/api/v1/protection/recovery/response', ['device_id' => $device->id, 'challenge' => '123456789', 'purpose' => 'thaw_next_restart', 'reason' => 'ticket 100'], $headers)->assertOk();
        $this->postJson('/api/v1/protection/recovery/response', ['device_id' => $device->id, 'challenge' => '223456789', 'purpose' => 'unlock_console_60m', 'reason' => 'ticket 101'], $headers)->assertOk();

        $list = $this->getJson('/api/v1/protection/recovery/operations', $headers)->assertOk();
        $this->assertSame(2, $list->json('meta.total'));
        $this->assertSame(['unlock_console_60m', 'thaw_next_restart'], array_column($list->json('data'), 'purpose'));
        $this->assertArrayNotHasKey('code', $list->json('data.0'));
        $this->assertArrayNotHasKey('challenge_hash', $list->json('data.0'));
        $this->assertSame(1, $this->getJson('/api/v1/protection/recovery/operations?purpose=thaw_next_restart', $headers)->json('meta.total'));
        $this->assertSame(0, $this->getJson('/api/v1/protection/recovery/operations?status=pending_approval', $headers)->json('meta.total'));
        $this->getJson('/api/v1/protection/recovery/operations?status=unknown', $headers)->assertStatus(422);

        $coverage = $this->getJson('/api/v1/protection/recovery/coverage', $headers)->assertOk()->json();
        $this->assertSame(1, $coverage['devices_with_recovery_key']);
        $this->assertSame(1, $coverage['engines_installed']);
        $this->assertSame(0, $coverage['engines_installed_without_key']);
        $this->assertSame(2, $coverage['issued_last_24h']);
    }

    public function test_a_forgotten_recovery_key_lets_an_unsigned_device_deliver_its_new_key(): void
    {
        $device = $this->deviceWithRecoveryKey();
        $headers = $this->recoverer();
        $newSecret = base64_encode(random_bytes(32));
        $newKey = ['recovery_key' => ['key_id' => 'key-2', 'secret_b64' => $newSecret]];

        // Nothing was refused yet. The engine never sends an acknowledged key again, so forgetting it now would leave the device without one.
        $this->postJson("/api/v1/protection/devices/{$device->id}/recovery-key/forget", ['reason' => 'Clean-up, ticket 511'], $headers)
            ->assertStatus(409)->assertJsonPath('code', 'no_refused_recovery_key');
        $this->assertSame('key-1', DeviceProtectionState::query()->where("device_id", $device->id)->firstOrFail()->recovery_key_id);

        // The engine was reinstalled with its data removed; the device does not sign its requests, so the new key is refused.
        $this->postCheckin($device, $this->protectionReport($newKey + ['state_revision' => 43]))->assertOk()->assertJsonPath('protection_ack.recovery_key_id', null);
        $this->assertSame('key-1', DeviceProtectionState::query()->where("device_id", $device->id)->firstOrFail()->recovery_key_id);

        $this->postJson("/api/v1/protection/devices/{$device->id}/recovery-key/forget", ['reason' => 'no'], $headers)->assertStatus(422);
        $this->postJson("/api/v1/protection/devices/{$device->id}/recovery-key/forget", ['reason' => 'Engine reinstalled, ticket 512'], $this->bearer($this->makeUser(['protection.view'])))->assertStatus(403);
        $this->assertSame('key-1', DeviceProtectionState::query()->where("device_id", $device->id)->firstOrFail()->recovery_key_id);

        $this->postJson("/api/v1/protection/devices/{$device->id}/recovery-key/forget", ['reason' => 'Engine reinstalled, ticket 512'], $headers)
            ->assertOk()->assertJsonPath('status', 'forgotten')->assertJsonPath('forgotten_key_id', 'key-1')->assertJsonPath('refused_key_id', 'key-2');
        $this->assertFalse(DeviceProtectionState::query()->where("device_id", $device->id)->firstOrFail()->hasRecoveryKey());
        $this->assertTrue(\App\Models\ProtectionEvent::query()->where('type', 'recovery_key_forgotten')->exists());
        $this->assertSame('Engine reinstalled, ticket 512', AuditLog::query()->where('action', 'protection.recovery_key.forgotten')->firstOrFail()->after['reason'] ?? null);
        $this->postJson('/api/v1/protection/recovery/response', ['device_id' => $device->id, 'challenge' => '123456789', 'purpose' => 'thaw_next_restart', 'reason' => 'ticket 513'], $headers)
            ->assertStatus(409)->assertJsonPath('code', 'recovery_key_unavailable');

        // The engine still offers its unacknowledged key, and the next report stores it as a first key.
        $this->postCheckin($device, $this->protectionReport($newKey + ['state_revision' => 44]))->assertOk()->assertJsonPath('protection_ack.recovery_key_id', 'key-2');
        $this->assertSame('key-2', DeviceProtectionState::query()->where("device_id", $device->id)->firstOrFail()->recovery_key_id);
        $this->assertSame(
            \App\Services\Protection\RecoveryCodeService::compute(base64_decode($newSecret), '123456789', 'thaw_next_restart'),
            $this->postJson('/api/v1/protection/recovery/response', ['device_id' => $device->id, 'challenge' => '123456789', 'purpose' => 'thaw_next_restart', 'reason' => 'ticket 514'], $headers)->assertOk()->json('code')
        );

        $this->postJson("/api/v1/protection/devices/{$this->makeDevice()->id}/recovery-key/forget", ['reason' => 'Nothing stored here'], $headers)
            ->assertStatus(409)->assertJsonPath('code', 'recovery_key_unavailable');
    }

    // ------------------------------------------------------------------------------------------------
    // Settings and the local console password
    // ------------------------------------------------------------------------------------------------

    public function test_settings_have_sane_defaults_and_can_be_updated_within_bounds(): void
    {
        $headers = $this->manager();

        $defaults = $this->getJson('/api/v1/protection/settings', $headers)->assertOk()->json();
        $this->assertSame(15, $defaults['offline_after_minutes']);
        $this->assertSame(60, $defaults['default_command_expiry_minutes']);
        $this->assertSame(20, $defaults['max_maintenance_concurrency']);
        $this->assertArrayNotHasKey('require_distinct_approver', $defaults);
        $this->assertSame(10, $defaults['recovery_max_codes_per_device_per_hour']);
        $this->assertSame(365, $defaults['event_retention_days']);
        $this->assertNull($defaults['artifact_base_url']);
        $this->assertSame(['configured' => false, 'iterations' => null, 'set_at' => null, 'set_by' => null], $defaults['local_password']);

        $updated = $this->putJson('/api/v1/protection/settings', [
            'offline_after_minutes' => 30, 'default_command_expiry_minutes' => 240, 'max_maintenance_concurrency' => 50,
            'artifact_base_url' => 'https://dms.school.example/',
        ], $headers);
        $updated->assertOk()->assertJsonPath('offline_after_minutes', 30)->assertJsonPath('default_command_expiry_minutes', 240)->assertJsonPath('max_maintenance_concurrency', 50)->assertJsonMissingPath('require_distinct_approver');
        $updated->assertJsonPath('artifact_base_url', 'https://dms.school.example');

        $audit = AuditLog::query()->where('action', 'protection.settings.update')->firstOrFail();
        $this->assertSame(30, $audit->after['offline_after_minutes']);
        $this->assertSame(15, $audit->before['offline_after_minutes']);

        $this->putJson('/api/v1/protection/settings', ['artifact_base_url' => null, 'offline_after_minutes' => 30], $headers)->assertOk()->assertJsonPath('artifact_base_url', null);
        $this->putJson('/api/v1/protection/settings', [], $headers)->assertOk();
        $this->assertSame(2, AuditLog::query()->where('action', 'protection.settings.update')->count(), 'an unchanged update is not audited');
    }

    public function test_settings_reject_out_of_range_values_and_need_the_manage_permission(): void
    {
        foreach ([['offline_after_minutes' => 0], ['offline_after_minutes' => 1441], ['default_command_expiry_minutes' => 4], ['max_maintenance_concurrency' => 0], ['recovery_max_codes_per_device_per_hour' => 101], ['event_retention_days' => 3], ['artifact_base_url' => 'ftp-not-a-url']] as $body) {
            $this->putJson('/api/v1/protection/settings', $body, $this->manager())->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        }

        $viewer = $this->bearer($this->makeUser(['protection.view']));
        $this->putJson('/api/v1/protection/settings', ['offline_after_minutes' => 20], $viewer)->assertStatus(403);
        $this->putJson('/api/v1/protection/settings/local-password', ['password' => 'a-long-password', 'password_confirmation' => 'a-long-password'], $viewer)->assertStatus(403);
        $this->deleteJson('/api/v1/protection/settings/local-password', [], $viewer)->assertStatus(403);
        $this->postJson('/api/v1/protection/settings/local-password/push', ['targets' => ['all' => true]], $viewer)->assertStatus(403);
        $this->assertSame(15, app(\App\Services\Protection\ProtectionSettings::class)->offlineAfterMinutes());
    }

    public function test_the_local_password_is_stored_only_as_a_pbkdf2_hash_and_never_echoed_or_logged(): void
    {
        $headers = $this->manager();
        $plaintext = 'Lab-Console-Pass-2026!';

        $response = $this->putJson('/api/v1/protection/settings/local-password', ['password' => $plaintext, 'password_confirmation' => $plaintext], $headers);

        $response->assertOk();
        $response->assertJsonPath('local_password.configured', true)->assertJsonPath('local_password.iterations', 600000);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $response->json('local_password.set_at'), 'timestamps use the UTC format of the rest of the API');
        $this->assertStringNotContainsString($plaintext, $response->getContent());
        $this->assertStringNotContainsString('pbkdf2', $response->getContent(), 'the hash is not returned either');

        $record = app(\App\Services\Protection\ProtectionSettings::class)->localPasswordRecord();
        $this->assertMatchesRegularExpression('#^pbkdf2-sha256\$600000\$[A-Za-z0-9+/]+={0,2}\$[A-Za-z0-9+/]+={0,2}$#', $record['hash']);
        $this->assertTrue(LocalPasswordService::verify($plaintext, $record['hash']));
        $this->assertFalse(LocalPasswordService::verify('wrong password', $record['hash']));

        $everything = json_encode([DB::table('control_plane_settings')->get(), AuditLog::query()->get()->toArray()]);
        $this->assertStringNotContainsString($plaintext, $everything);
        $audit = AuditLog::query()->where('action', 'protection.local_password.set')->firstOrFail();
        $this->assertSame(['iterations' => 600000], $audit->after);
        $this->assertStringNotContainsString($record['hash'], json_encode(AuditLog::query()->get()->toArray()), 'the hash is not audited');
        $this->assertStringNotContainsString('pbkdf2', json_encode($this->getJson('/api/v1/protection/settings', $headers)->json()));
    }

    public function test_local_password_validation(): void
    {
        $headers = $this->manager();

        foreach ([
            ['password' => 'short', 'password_confirmation' => 'short'],
            ['password' => 'a-long-password', 'password_confirmation' => 'different-password'],
            ['password' => 'a-long-password'],
            ['password' => ' padded-password ', 'password_confirmation' => ' padded-password '],
            ['password' => str_repeat('x', 129), 'password_confirmation' => str_repeat('x', 129)],
            ['password_confirmation' => 'a-long-password'],
        ] as $body) {
            Cache::flush(); // the endpoint is throttled (tested separately); each case must reach validation
            $this->putJson('/api/v1/protection/settings/local-password', $body, $headers)->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        }
        $this->assertNull(app(\App\Services\Protection\ProtectionSettings::class)->localPasswordRecord());
    }

    public function test_the_stored_password_hash_can_be_pushed_to_devices_and_cleared(): void
    {
        $headers = $this->manager();
        $devices = [$this->makeDevice(), $this->makeDevice()];

        $this->postJson('/api/v1/protection/settings/local-password/push', ['targets' => ['device_ids' => [$devices[0]->id]]], $headers)->assertStatus(422)->assertJsonPath('code', 'local_password_not_configured');

        $this->putJson('/api/v1/protection/settings/local-password', ['password' => 'Lab-Console-Pass-2026!', 'password_confirmation' => 'Lab-Console-Pass-2026!'], $headers)->assertOk();
        $hash = app(\App\Services\Protection\ProtectionSettings::class)->localPasswordRecord()['hash'];

        $push = $this->postJson('/api/v1/protection/settings/local-password/push', ['targets' => ['device_ids' => [$devices[0]->id, $devices[1]->id]], 'reason' => 'Term start'], $headers);
        $push->assertStatus(201)->assertJsonPath('summary.created', 2);
        $this->assertEqualsCanonicalizing([$devices[0]->hostname, $devices[1]->hostname], array_column($push->json('commands'), 'hostname'));
        $jobs = DmsJob::query()->where('job_type', 'protection_set_local_password')->get();
        $this->assertCount(2, $jobs);
        foreach ($jobs as $job) {
            $this->assertSame($hash, $job->payload['password_hash']);
            $this->assertSame(['password_hash', 'command_id'], array_keys($job->payload));
        }
        $this->assertStringNotContainsString($hash, $push->getContent(), 'the API response never carries the hash');
        $this->assertStringNotContainsString($hash, json_encode(ProtectionCommand::query()->get()->toArray()), 'neither do command records');

        $this->deleteJson('/api/v1/protection/settings/local-password', [], $headers)->assertOk()->assertJsonPath('local_password.configured', false);
        $this->assertNull(app(\App\Services\Protection\ProtectionSettings::class)->localPasswordRecord());
        $this->assertTrue(AuditLog::query()->where('action', 'protection.local_password.cleared')->exists());
    }

    public function test_the_password_endpoint_is_throttled(): void
    {
        $headers = $this->manager();
        Cache::flush();
        $statuses = [];
        for ($i = 0; $i < 7; $i++) {
            $statuses[] = $this->putJson('/api/v1/protection/settings/local-password', ['password' => 'x'], $headers)->status();
        }

        $this->assertSame([422, 422, 422, 422, 422, 429, 429], $statuses);
    }
}
