<?php

namespace Tests\Feature\Protection;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\MaintenanceSchedule;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Models\ProtectionEngineRelease;
use App\Models\ProtectionEvent;
use App\Services\Protection\ProtectionSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class ProtectionReadApiTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    /** @var array<string,string> */
    private array $headers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->headers = $this->bearer($this->makeUser(['protection.view']));
    }

    /**
     * @param  array<string,mixed>  $state  device_protection_states columns
     */
    private function deviceWithState(string $hostname, array $state = [], array $device = []): Device
    {
        $model = $this->makeDevice(array_merge(['hostname' => $hostname, 'last_seen_at' => now()->subMinute()], $device));
        DeviceProtectionState::query()->create(array_merge([
            'id' => (string) Str::uuid(),
            'device_id' => $model->id,
            'tenant_id' => $model->tenant_id,
            'engine_installed' => true,
            'engine_reachable' => true,
            'engine_version' => '0.1.0',
            'active_provider' => 'uwf',
            'protection_capable' => true,
            'requested_mode' => 'frozen',
            'effective_state' => 'protected',
            'display_status' => 'protected',
            'restart_required' => false,
            'overlay_status' => 'normal',
            'overlay_used_mb' => 300,
            'overlay_max_mb' => 4096,
            'reported_at' => now()->subMinute(),
        ], $state));

        return $model;
    }

    /**
     * A small fleet covering every display status.
     *
     * @return array<string,Device>
     */
    private function fleet(): array
    {
        return [
            'protected' => $this->deviceWithState('PC-PROTECTED'),
            'protected2' => $this->deviceWithState('PC-PROTECTED-2', ['engine_version' => '0.2.0', 'overlay_used_mb' => 3700, 'overlay_status' => 'critical']),
            'unprotected' => $this->deviceWithState('PC-THAWED', ['effective_state' => 'unprotected', 'display_status' => 'unprotected', 'requested_mode' => 'thawed']),
            'maintenance' => $this->deviceWithState('PC-MAINT', ['effective_state' => 'maintenance', 'display_status' => 'maintenance', 'maintenance_phase' => 'executing']),
            'pending' => $this->deviceWithState('PC-RESTART', ['restart_required' => true, 'display_status' => 'pending_restart']),
            'error' => $this->deviceWithState('PC-ERROR', ['effective_state' => 'error', 'display_status' => 'error', 'overlay_status' => 'warning']),
            'unsupported' => $this->deviceWithState('PC-PRO', ['effective_state' => 'unsupported', 'display_status' => 'unsupported', 'protection_capable' => false, 'engine_installed' => false, 'engine_version' => null, 'active_provider' => null, 'overlay_status' => null, 'overlay_used_mb' => null, 'overlay_max_mb' => null]),
            'offline' => $this->deviceWithState('PC-OFFLINE', [], ['last_seen_at' => now()->subHours(3)]),
            'unknown' => $this->makeDevice(['hostname' => 'PC-NEW', 'last_seen_at' => now()]),
        ];
    }

    // ------------------------------------------------------------------------------------------------
    // Access control
    // ------------------------------------------------------------------------------------------------

    public function test_read_endpoints_require_authentication_and_the_view_permission(): void
    {
        $device = $this->makeDevice();
        $endpoints = [
            '/api/v1/protection/overview', '/api/v1/protection/reports/summary', '/api/v1/protection/devices', "/api/v1/protection/devices/{$device->id}",
            '/api/v1/protection/groups', '/api/v1/protection/volumes', '/api/v1/protection/volumes/totals', '/api/v1/protection/persistent-spaces',
            '/api/v1/protection/events', '/api/v1/protection/events/types', '/api/v1/protection/events/trend', '/api/v1/protection/policies',
            '/api/v1/protection/commands', '/api/v1/protection/commands/catalog', '/api/v1/protection/schedules', '/api/v1/protection/maintenance-executions',
            '/api/v1/protection/blackouts', '/api/v1/protection/releases', '/api/v1/protection/settings', '/api/v1/protection/recovery/coverage',
        ];

        $noPermission = $this->bearer($this->makeUser(['devices.read', 'jobs.write', 'protection.operate']));
        foreach ($endpoints as $url) {
            $this->getJson($url)->assertStatus(401);
            $this->getJson($url, $noPermission)->assertStatus(403);
            $this->getJson($url, $this->headers)->assertOk();
        }
    }

    public function test_every_protection_permission_other_than_view_does_not_grant_read_access_and_super_admin_has_everything(): void
    {
        foreach (['protection.operate', 'protection.manage', 'protection.recovery', 'protection.releases'] as $permission) {
            $this->getJson('/api/v1/protection/overview', $this->bearer($this->makeUser([$permission])))->assertStatus(403);
        }

        $this->getJson('/api/v1/protection/overview', $this->bearer($this->makeSuperAdmin()))->assertOk();
    }

    public function test_inactive_users_are_refused(): void
    {
        $user = $this->makeUser(['protection.view']);
        $user->forceFill(['is_active' => false])->save();

        $this->getJson('/api/v1/protection/overview', $this->bearer($user))->assertStatus(403);
    }

    // ------------------------------------------------------------------------------------------------
    // Overview
    // ------------------------------------------------------------------------------------------------

    public function test_overview_counts_every_device_in_exactly_one_status(): void
    {
        $this->fleet();
        $this->makeDevice(['hostname' => 'NEVER-SEEN', 'last_seen_at' => null, 'status' => 'pending']);

        $response = $this->getJson('/api/v1/protection/overview', $this->headers)->assertOk();
        $metrics = $response->json('metrics');

        $this->assertSame(10, $metrics['total_enrolled']);
        $this->assertSame(2, $metrics['protected']);
        $this->assertSame(1, $metrics['unprotected']);
        $this->assertSame(1, $metrics['maintenance']);
        $this->assertSame(1, $metrics['pending_restart']);
        $this->assertSame(1, $metrics['error']);
        $this->assertSame(1, $metrics['unsupported']);
        $this->assertSame(2, $metrics['offline'], 'a stale device and one that was never seen');
        $this->assertSame(1, $metrics['unknown'], 'a device that never reported');
        $this->assertSame(10, array_sum($metrics['by_status']), 'every device is in exactly one status bucket');
        $this->assertSame(2, $metrics['overlay_warnings'], 'one critical and one warning overlay');
        $this->assertSame(7, $metrics['protection_capable'], 'capable = a provider could protect it and it is not unsupported');
        $this->assertSame(7, $metrics['engine_installed']);
    }

    public function test_overview_reports_engine_versions_upcoming_schedules_and_recent_events(): void
    {
        $fleet = $this->fleet();
        ProtectionEngineRelease::query()->create([
            'id' => (string) Str::uuid(), 'version' => '0.2.0', 'channel' => 'stable', 'platform' => 'windows-x64', 'file_name' => 'a.msi',
            'artifact_path' => 'protection-engine-releases/a.msi', 'size_bytes' => 10, 'sha256' => str_repeat('c', 64), 'status' => 'active', 'activated_at' => now(),
        ]);
        MaintenanceSchedule::query()->create([
            'id' => (string) Str::uuid(), 'name' => 'Later', 'target_type' => 'all', 'recurrence_type' => 'daily', 'start_date' => '2026-11-01', 'local_start_time' => '02:00',
            'timezone' => 'UTC', 'duration_minutes' => 60, 'tasks' => [['type' => 'inventory']], 'enabled' => true, 'next_run_at' => now()->addDays(2),
        ]);
        MaintenanceSchedule::query()->create([
            'id' => (string) Str::uuid(), 'name' => 'Sooner', 'target_type' => 'device', 'target_id' => $fleet['protected']->id, 'recurrence_type' => 'daily', 'start_date' => '2026-11-01',
            'local_start_time' => '02:00', 'timezone' => 'UTC', 'duration_minutes' => 60, 'tasks' => [['type' => 'inventory']], 'enabled' => true, 'next_run_at' => now()->addHour(),
        ]);
        MaintenanceSchedule::query()->create([
            'id' => (string) Str::uuid(), 'name' => 'Paused', 'target_type' => 'all', 'recurrence_type' => 'daily', 'start_date' => '2026-11-01', 'local_start_time' => '02:00',
            'timezone' => 'UTC', 'duration_minutes' => 60, 'tasks' => [['type' => 'inventory']], 'enabled' => false, 'next_run_at' => now()->addMinutes(5),
        ]);
        ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $fleet['error']->id, 'type' => 'effective_state_changed', 'severity' => 'critical', 'source' => 'server', 'message' => 'went wrong', 'occurred_at' => now()]);

        $data = $this->getJson('/api/v1/protection/overview', $this->headers)->assertOk()->json();

        $versions = collect($data['engine_versions']['versions'])->pluck('count', 'version')->all();
        $this->assertSame(['0.2.0' => 1, '0.1.0' => 6], $versions);
        $this->assertSame('0.2.0', array_key_first($versions), 'newest version first');
        $this->assertSame(1, $data['engine_versions']['not_installed']);
        $this->assertSame(1, $data['engine_versions']['never_reported']);
        $this->assertSame('0.2.0', $data['engine_versions']['active_release']['version']);
        $this->assertSame(6, $data['engine_versions']['outdated'], 'installed devices not on the active release');

        $this->assertSame(['Sooner', 'Later'], array_column($data['upcoming_schedules'], 'name'), 'enabled schedules by next run, paused ones excluded');
        $this->assertSame('PC-PROTECTED', $data['upcoming_schedules'][0]['target']['name']);
        $this->assertSame('All devices', $data['upcoming_schedules'][1]['target']['name']);

        $this->assertSame('PC-ERROR', $data['recent_events'][0]['hostname']);
        $this->assertSame('critical', $data['recent_events'][0]['severity']);
    }

    public function test_the_overview_of_an_empty_installation_is_all_zeros_not_an_error(): void
    {
        $data = $this->getJson('/api/v1/protection/overview', $this->headers)->assertOk()->json();

        $this->assertSame(0, $data['metrics']['total_enrolled']);
        $this->assertSame([], $data['engine_versions']['versions']);
        $this->assertSame([], $data['upcoming_schedules']);
        $this->assertSame([], $data['recent_events']);
    }

    // ------------------------------------------------------------------------------------------------
    // Device list
    // ------------------------------------------------------------------------------------------------

    public function test_the_device_list_computes_offline_at_query_time_from_last_seen(): void
    {
        $fleet = $this->fleet();

        $rows = collect($this->getJson('/api/v1/protection/devices?per_page=100', $this->headers)->assertOk()->json('data'))->keyBy('hostname');

        $this->assertSame('protected', $rows['PC-PROTECTED']['display_status']);
        $this->assertSame('offline', $rows['PC-OFFLINE']['display_status'], 'stored status is protected, but the device has not been seen for 3 hours');
        $this->assertSame('protected', $rows['PC-OFFLINE']['last_reported_display_status']);
        $this->assertSame('unknown', $rows['PC-NEW']['display_status']);
        $this->assertSame('Offline', $rows['PC-OFFLINE']['display_label']);
        $this->assertSame('pending_restart', $rows['PC-RESTART']['display_status']);

        // The threshold is a setting: a longer threshold brings the device back online.
        app(ProtectionSettings::class)->update(['offline_after_minutes' => 600], null);
        $rows = collect($this->getJson('/api/v1/protection/devices?per_page=100', $this->headers)->json('data'))->keyBy('hostname');
        $this->assertSame('protected', $rows['PC-OFFLINE']['display_status']);

        // ... and a short one pushes a device that checked in 5 minutes ago offline.
        $fleet['protected']->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();
        app(ProtectionSettings::class)->update(['offline_after_minutes' => 2], null);
        $rows = collect($this->getJson('/api/v1/protection/devices?per_page=100', $this->headers)->json('data'))->keyBy('hostname');
        $this->assertSame('offline', $rows['PC-PROTECTED']['display_status']);
    }

    public function test_the_device_list_filters_by_status_group_search_provider_and_more(): void
    {
        $fleet = $this->fleet();
        $group = $this->makeGroup([$fleet['protected']->id, $fleet['unprotected']->id], 'Lab 1');
        $get = fn (string $query) => collect($this->getJson('/api/v1/protection/devices?per_page=100&'.$query, $this->headers)->assertOk()->json('data'))->pluck('hostname')->sort()->values()->all();

        $this->assertSame(['PC-OFFLINE'], $get('status=offline'), 'a stale device is offline even though its stored status is protected');
        $this->assertSame(['PC-PROTECTED', 'PC-PROTECTED-2'], $get('status=protected'));
        $this->assertSame(['PC-MAINT', 'PC-OFFLINE', 'PC-THAWED'], $get('status=maintenance,unprotected,offline'));
        $this->assertSame(['PC-NEW'], $get('status=unknown'));
        $this->assertSame(['PC-PROTECTED', 'PC-THAWED'], $get('group_id='.$group->id));
        $this->assertSame(['PC-THAWED'], $get('group_id='.$group->id.'&status=unprotected'));
        $this->assertSame(['PC-PRO'], $get('search=PC-PRO&status=unsupported'));
        $this->assertSame(['PC-ERROR', 'PC-MAINT', 'PC-NEW', 'PC-OFFLINE', 'PC-PRO', 'PC-PROTECTED', 'PC-PROTECTED-2', 'PC-RESTART', 'PC-THAWED'], $get('search=pc-'), 'case-insensitive substring');
        $this->assertSame(['PC-PROTECTED', 'PC-PROTECTED-2'], $get('search=PC-PROTECTED'));
        $this->assertSame([$fleet['error']->hostname], $get('search='.$fleet['error']->id), 'exact id search');
        $this->assertSame([], $get('search=%25'), 'wildcards are escaped, not interpreted');
        $this->assertSame(['PC-PRO'], $get('provider=none&engine_installed=0'));
        $this->assertSame(['PC-PROTECTED-2'], $get('engine_version=0.2.0'));
        $this->assertSame(['PC-RESTART'], $get('restart_required=1'));
        $this->assertSame(['PC-RESTART'], $get('restart_required=true'), 'query strings may spell booleans as true/false');
        $this->assertSame(['PC-PRO'], $get('provider=none&engine_installed=FALSE'));
        $this->assertSame(['PC-ERROR'], $get('overlay_status=warning'));
        $this->assertSame(['PC-PROTECTED-2'], $get('overlay_status=critical'));
        $this->assertSame(['PC-THAWED'], $get('requested_mode=thawed'));
        $this->assertSame(['PC-ERROR', 'PC-MAINT', 'PC-OFFLINE', 'PC-PROTECTED', 'PC-PROTECTED-2', 'PC-RESTART', 'PC-THAWED'], $get('capable=1'));
    }

    public function test_the_device_list_sorts_and_paginates(): void
    {
        $this->fleet();

        $first = $this->getJson('/api/v1/protection/devices?per_page=4&sort=hostname&direction=asc', $this->headers)->assertOk();
        $this->assertSame(['PC-ERROR', 'PC-MAINT', 'PC-NEW', 'PC-OFFLINE'], array_column($first->json('data'), 'hostname'));
        $this->assertSame(['current_page' => 1, 'per_page' => 4, 'total' => 9, 'last_page' => 3, 'from' => 1, 'to' => 4], collect($first->json('meta'))->only(['current_page', 'per_page', 'total', 'last_page', 'from', 'to'])->all());

        $third = $this->getJson('/api/v1/protection/devices?per_page=4&page=3&sort=hostname&direction=asc', $this->headers)->assertOk();
        $this->assertSame(['PC-THAWED'], array_column($third->json('data'), 'hostname'));
        $this->assertSame(9, $third->json('meta.to'));

        $desc = $this->getJson('/api/v1/protection/devices?per_page=2&sort=hostname&direction=desc', $this->headers)->json('data');
        $this->assertSame(['PC-THAWED', 'PC-RESTART'], array_column($desc, 'hostname'));

        $byStatus = array_column($this->getJson('/api/v1/protection/devices?per_page=100&sort=display_status&direction=asc', $this->headers)->json('data'), 'display_status');
        $sorted = $byStatus;
        sort($sorted);
        $this->assertSame($sorted, $byStatus, 'sorted by the effective display status, offline included');

        $versions = array_values(array_filter(array_map(fn ($row) => $row['engine']['version'], $this->getJson('/api/v1/protection/devices?per_page=100&sort=engine_version&direction=desc', $this->headers)->json('data'))));
        $expected = $versions;
        rsort($expected);
        $this->assertSame($expected, $versions, 'engine versions in descending order');
        $this->assertSame('0.2.0', $versions[0]);
    }

    public function test_the_device_list_exposes_status_counts_for_the_status_tabs(): void
    {
        $this->fleet();

        $meta = $this->getJson('/api/v1/protection/devices?status=protected', $this->headers)->assertOk()->json('meta');

        $this->assertSame(2, $meta['total']);
        $this->assertSame(2, $meta['status_counts']['protected'], 'counts are not narrowed by the status filter itself');
        $this->assertSame(1, $meta['status_counts']['offline']);
        $this->assertSame(9, array_sum($meta['status_counts']));
    }

    public function test_invalid_list_parameters_are_rejected_with_the_error_envelope(): void
    {
        $this->fleet();

        foreach ([
            'status=banana', 'status=protected,banana', 'per_page=500', 'per_page=0', 'page=0', 'sort=password', 'direction=sideways',
            'group_id=not-a-uuid', 'provider=skynet', 'overlay_status=huge', 'restart_required=maybe',
        ] as $query) {
            $response = $this->getJson('/api/v1/protection/devices?'.$query, $this->headers);
            $response->assertStatus(422);
            $response->assertJsonPath('code', 'validation_failed');
            $response->assertJsonStructure(['message', 'code', 'errors']);
        }
    }

    public function test_the_device_list_never_exposes_recovery_material(): void
    {
        $device = $this->deviceWithState('PC-KEY', ['recovery_key_id' => 'key-xyz', 'recovery_secret_encrypted' => 'ENCRYPTED-BLOB-DO-NOT-LEAK']);

        $body = $this->getJson('/api/v1/protection/devices?per_page=100', $this->headers)->assertOk()->getContent();

        $this->assertStringNotContainsString('ENCRYPTED-BLOB-DO-NOT-LEAK', $body);
        $this->assertTrue(collect(json_decode($body, true)['data'])->firstWhere('hostname', 'PC-KEY')['recovery_key_available']);
        $this->assertStringNotContainsString('key-xyz', $body, 'the list only says whether a key exists');
        $this->assertNotNull($device);
    }

    // ------------------------------------------------------------------------------------------------
    // Device detail
    // ------------------------------------------------------------------------------------------------

    public function test_device_detail_returns_state_groups_events_commands_and_maintenance(): void
    {
        $device = $this->deviceWithState('PC-DETAIL', [
            'volumes' => [['volume' => 'C:', 'protected_current' => true, 'protected_next' => true, 'filesystem' => 'NTFS', 'size_bytes' => 100, 'free_bytes' => 40]],
            'overlay' => ['type' => 'disk', 'status' => 'normal', 'used_mb' => 300, 'max_size_mb' => 4096],
            'recovery_key_id' => 'key-detail', 'recovery_secret_encrypted' => 'SECRET-BLOB',
            'persistent_spaces' => [['id' => 'p1', 'label' => 'Data', 'drive_letter' => 'P:', 'size_mb' => 2048, 'hidden' => false, 'status' => 'attached']],
        ]);
        $group = $this->makeGroup([$device->id], 'Library');
        ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => 'first_report', 'severity' => 'info', 'source' => 'server', 'occurred_at' => now()]);

        $response = $this->getJson("/api/v1/protection/devices/{$device->id}", $this->headers)->assertOk();
        $data = $response->json();

        $this->assertSame('PC-DETAIL', $data['device']['hostname']);
        $this->assertTrue($data['device']['online']);
        $this->assertSame('protected', $data['protection']['display_status']);
        $this->assertSame('C:', $data['protection']['volumes'][0]['volume']);
        $this->assertSame('P:', $data['protection']['persistent_spaces'][0]['drive_letter']);
        $this->assertSame(['available' => true, 'key_id' => 'key-detail', 'received_at' => null], $data['protection']['recovery_key']);
        $this->assertSame([['id' => $group->id, 'name' => $group->name]], $data['groups']);
        $this->assertSame('first_report', $data['events'][0]['type']);
        $this->assertStringNotContainsString('SECRET-BLOB', $response->getContent());
        $this->assertArrayNotHasKey('recovery_secret_encrypted', $data['protection']);
    }

    public function test_device_detail_for_a_device_that_never_reported_and_for_unknown_devices(): void
    {
        $device = $this->makeDevice(['hostname' => 'PC-SILENT']);

        $data = $this->getJson("/api/v1/protection/devices/{$device->id}", $this->headers)->assertOk()->json();
        $this->assertFalse($data['protection']['reported']);
        $this->assertSame('unknown', $data['protection']['display_status']);

        $this->getJson('/api/v1/protection/devices/'.Str::uuid(), $this->headers)->assertStatus(404)->assertJsonPath('code', 'not_found');
    }

    public function test_device_detail_shows_a_stale_device_as_offline_but_keeps_its_last_report(): void
    {
        $device = $this->deviceWithState('PC-GONE', [], ['last_seen_at' => now()->subDays(2)]);

        $data = $this->getJson("/api/v1/protection/devices/{$device->id}", $this->headers)->json();

        $this->assertFalse($data['device']['online']);
        $this->assertSame('offline', $data['protection']['display_status']);
        $this->assertSame('protected', $data['protection']['last_reported_display_status']);
        $this->assertSame('protected', $data['protection']['effective_state']);
    }

    // ------------------------------------------------------------------------------------------------
    // Groups, volumes, persistent storage
    // ------------------------------------------------------------------------------------------------

    public function test_group_summaries_count_members_per_status_with_an_ungrouped_bucket(): void
    {
        $fleet = $this->fleet();
        $lab = $this->makeGroup([$fleet['protected']->id, $fleet['protected2']->id, $fleet['unprotected']->id, $fleet['offline']->id], 'Lab');
        $empty = $this->makeGroup([], 'Empty');

        $data = collect($this->getJson('/api/v1/protection/groups', $this->headers)->assertOk()->json('data'))->keyBy('name');

        $this->assertSame(4, $data[$lab->name]['device_count']);
        $this->assertSame(2, $data[$lab->name]['by_status']['protected']);
        $this->assertSame(1, $data[$lab->name]['by_status']['unprotected']);
        $this->assertSame(1, $data[$lab->name]['by_status']['offline']);
        $this->assertEquals(50.0, $data[$lab->name]['protected_percent']);
        $this->assertSame(0, $data[$empty->name]['device_count']);
        $this->assertNull($data[$empty->name]['protected_percent']);
        $this->assertSame(5, $data['Ungrouped devices']['device_count']);
        $this->assertNull($data['Ungrouped devices']['group_id']);

        $this->assertSame(['Lab'], collect($this->getJson('/api/v1/protection/groups?search=lab', $this->headers)->json('data'))->pluck('name')->map(fn ($n) => Str::before($n, ' '))->all());

        $members = $this->getJson("/api/v1/protection/groups/{$lab->id}/devices?per_page=2", $this->headers)->assertOk();
        $this->assertSame(4, $members->json('meta.total'));
        $this->getJson('/api/v1/protection/groups/'.Str::uuid().'/devices', $this->headers)->assertStatus(404);
    }

    public function test_volumes_and_persistent_spaces_are_flattened_across_the_fleet(): void
    {
        $a = $this->deviceWithState('PC-A', [
            'volumes' => [
                ['volume' => 'C:', 'protected_current' => true, 'protected_next' => true, 'filesystem' => 'NTFS', 'size_bytes' => 1000, 'free_bytes' => 250],
                ['volume' => 'D:', 'protected_current' => false, 'protected_next' => true, 'filesystem' => 'NTFS', 'size_bytes' => 2000, 'free_bytes' => 1000],
            ],
            'persistent_spaces' => [['id' => 'p1', 'label' => 'Student data', 'drive_letter' => 'P:', 'size_mb' => 2048, 'hidden' => false, 'status' => 'attached']],
        ]);
        $this->deviceWithState('PC-B', [
            'volumes' => [['volume' => 'C:', 'protected_current' => false, 'protected_next' => false, 'filesystem' => 'NTFS', 'size_bytes' => 500, 'free_bytes' => 100]],
            'persistent_spaces' => [['id' => 'p2', 'label' => 'Archive', 'drive_letter' => 'Q:', 'size_mb' => 1024, 'hidden' => true, 'status' => 'missing']],
        ]);

        $all = $this->getJson('/api/v1/protection/volumes', $this->headers)->assertOk();
        $this->assertSame(3, $all->json('meta.total'));
        $rows = collect($all->json('data'));
        $this->assertSame(['PC-A:C:', 'PC-A:D:', 'PC-B:C:'], $rows->map(fn ($r) => $r['hostname'].':'.$r['volume'])->all());
        $this->assertEquals(25.0, $rows[0]['free_percent']);
        $this->assertTrue($rows[1]['convergence_pending'], 'protected_current differs from protected_next');
        $this->assertFalse($rows[0]['convergence_pending']);

        $this->assertSame(2, $this->getJson('/api/v1/protection/volumes?volume=C:', $this->headers)->json('meta.total'));
        $this->assertSame(1, $this->getJson('/api/v1/protection/volumes?protected_current=0&volume=C:', $this->headers)->json('meta.total'));
        $this->assertSame(1, $this->getJson('/api/v1/protection/volumes?search=PC-B', $this->headers)->json('meta.total'));
        $this->getJson('/api/v1/protection/volumes?volume=CC', $this->headers)->assertStatus(422);

        $totals = $this->getJson('/api/v1/protection/volumes/totals', $this->headers)->assertOk()->json();
        $this->assertSame(['volumes' => 3, 'protected_current' => 1, 'unprotected_current' => 2, 'convergence_pending' => 1, 'devices' => 2], $totals);

        $spaces = $this->getJson('/api/v1/protection/persistent-spaces', $this->headers)->assertOk();
        $this->assertSame(2, $spaces->json('meta.total'));
        $this->assertSame(['Archive', 'Student data'], collect($spaces->json('data'))->pluck('label')->sort()->values()->all());
        $this->assertSame(['Archive'], collect($this->getJson('/api/v1/protection/persistent-spaces?status=missing', $this->headers)->json('data'))->pluck('label')->all());
        $this->assertSame(['Student data'], collect($this->getJson('/api/v1/protection/persistent-spaces?search=student', $this->headers)->json('data'))->pluck('label')->all(), 'search matches labels, not only host names');
        $this->assertNotNull($a);
    }

    // ------------------------------------------------------------------------------------------------
    // Events
    // ------------------------------------------------------------------------------------------------

    public function test_events_are_paginated_filterable_and_ordered_newest_first(): void
    {
        $device = $this->makeDevice(['hostname' => 'PC-EV']);
        $other = $this->makeDevice(['hostname' => 'PC-OTHER']);
        $group = $this->makeGroup([$device->id]);
        $make = fn (Device $d, string $type, string $severity, string $source, string $when, ?string $message = null) => ProtectionEvent::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $d->id, 'type' => $type, 'severity' => $severity, 'source' => $source, 'message' => $message, 'occurred_at' => $when,
        ]);
        $make($device, 'overlay_warning', 'warning', 'engine', '2026-11-20 10:00:00', 'Overlay at 80%');
        $make($device, 'maintenance_deadline_enforced', 'critical', 'engine', '2026-11-21 10:00:00');
        $make($device, 'effective_state_changed', 'info', 'server', '2026-11-22 10:00:00', 'Effective protection state changed from protected to unprotected.');
        $make($other, 'engine_removed', 'warning', 'server', '2026-11-23 10:00:00');

        $all = $this->getJson('/api/v1/protection/events', $this->headers)->assertOk();
        $this->assertSame(4, $all->json('meta.total'));
        $this->assertSame(['engine_removed', 'effective_state_changed', 'maintenance_deadline_enforced', 'overlay_warning'], array_column($all->json('data'), 'type'));
        $this->assertSame('PC-OTHER', $all->json('data.0.hostname'));

        $get = fn (string $query) => array_column($this->getJson('/api/v1/protection/events?'.$query, $this->headers)->assertOk()->json('data'), 'type');
        $this->assertSame(['overlay_warning', 'maintenance_deadline_enforced', 'effective_state_changed'], $get('device_id='.$device->id.'&order=asc'));
        $this->assertSame(['effective_state_changed', 'maintenance_deadline_enforced', 'overlay_warning'], $get('group_id='.$group->id));
        $this->assertSame(['maintenance_deadline_enforced'], $get('severity=critical'));
        $this->assertSame(['engine_removed', 'overlay_warning'], $get('severity=warning'));
        $this->assertSame(['maintenance_deadline_enforced', 'overlay_warning'], $get('source=engine'));
        $this->assertSame(['engine_removed', 'effective_state_changed'], $get('source=server'));
        $this->assertSame(['engine_removed', 'overlay_warning'], $get('type=overlay_warning,engine_removed'));
        $this->assertSame(['effective_state_changed', 'maintenance_deadline_enforced'], $get('from=2026-11-21T00:00:00Z&to=2026-11-22T23:59:59Z'));
        $this->assertSame(['overlay_warning'], $get('search=80%25'), 'search text with % is matched literally');
        $this->assertSame(['effective_state_changed'], $get('search=changed from protected'));

        $page = $this->getJson('/api/v1/protection/events?per_page=2&page=2', $this->headers)->assertOk();
        $this->assertSame(['maintenance_deadline_enforced', 'overlay_warning'], array_column($page->json('data'), 'type'));
        $this->assertSame(2, $page->json('meta.current_page'));
        $this->assertSame(2, $page->json('meta.last_page'));

        $this->getJson('/api/v1/protection/events?severity=catastrophic', $this->headers)->assertStatus(422);
        $this->getJson('/api/v1/protection/events?severity=warning,critical', $this->headers)->assertOk()->assertJsonPath('meta.total', 3);
        $this->getJson('/api/v1/protection/events?source=ghost', $this->headers)->assertStatus(422);
        $this->getJson('/api/v1/protection/events?device_id=nope', $this->headers)->assertStatus(422);
    }

    public function test_event_types_and_trend_support_filter_drop_downs_and_charts(): void
    {
        $device = $this->makeDevice();
        ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => 'custom_engine_event', 'severity' => 'warning', 'source' => 'engine', 'occurred_at' => now()]);
        ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => 'custom_engine_event', 'severity' => 'critical', 'source' => 'engine', 'occurred_at' => now()->subDay()]);

        $types = $this->getJson('/api/v1/protection/events/types', $this->headers)->assertOk()->json();
        $this->assertContains('custom_engine_event', $types['types']);
        $this->assertContains('protection_report_invalid', $types['types'], 'known server types are always offered');
        $this->assertSame(['info', 'warning', 'critical'], $types['severities']);

        $trend = $this->getJson('/api/v1/protection/events/trend?days=3', $this->headers)->assertOk()->json('data');
        $this->assertCount(3, $trend);
        $this->assertSame(1, $trend[2]['warning']);
        $this->assertSame(1, $trend[1]['critical']);
        $this->getJson('/api/v1/protection/events/trend?days=0', $this->headers)->assertStatus(422);
    }

    // ------------------------------------------------------------------------------------------------
    // Policies and reports
    // ------------------------------------------------------------------------------------------------

    public function test_protection_policies_lists_workstation_protection_policies_with_assignments_and_applied_counts(): void
    {
        $device = $this->deviceWithState('PC-POL');
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab protection', 'slug' => 'lab-protection', 'category' => 'education', 'status' => 'active']);
        $other = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Not protection', 'slug' => 'other', 'category' => 'x', 'status' => 'active']);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 2, 'status' => 'active', 'published_at' => now()]);
        PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => 0, 'rule_type' => 'workstation_protection', 'enforce' => true, 'rule_config' => [
            'provider' => 'uwf', 'volumes' => [['volume' => 'C:', 'protect' => true]], 'overlay' => ['type' => 'disk', 'max_size_mb' => 4096], 'file_exclusions' => ['D:\\a', 'D:\\b'], 'initial_mode' => 'frozen',
        ]]);
        $otherVersion = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $other->id, 'version_number' => 1, 'status' => 'active']);
        PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $otherVersion->id, 'order_index' => 0, 'rule_type' => 'time', 'rule_config' => ['timezone' => 'UTC'], 'enforce' => true]);
        $group = $this->makeGroup([$device->id, $this->makeDevice()->id], 'Lab');
        DB::table('policy_assignments')->insert(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'target_type' => 'group', 'target_id' => $group->id, 'created_at' => now(), 'updated_at' => now()]);
        DeviceProtectionState::query()->where('device_id', $device->id)->update(['desired_config' => json_encode(['policy_version_id' => $version->id, 'status' => 'success', 'config_sha256' => 'x'])]);

        $data = $this->getJson('/api/v1/protection/policies', $this->headers)->assertOk()->json('data');

        $this->assertCount(1, $data, 'only workstation_protection policies');
        $this->assertSame('Lab protection', $data[0]['name']);
        $version = $data[0]['versions'][0];
        $this->assertSame(2, $version['version_number']);
        $this->assertSame(['C:'], $version['summary']['protected_volumes']);
        $this->assertSame(2, $version['summary']['file_exclusions']);
        $this->assertSame($group->name, $version['assignments'][0]['target_name']);
        $this->assertSame(2, $version['assigned_device_count']);
        $this->assertSame(1, $version['applied_device_count']);
        $this->assertSame([], $this->getJson('/api/v1/protection/policies?search=zzz', $this->headers)->json('data'));
    }

    public function test_policy_config_validation_endpoint_returns_the_normalised_config_or_the_errors(): void
    {
        $manage = $this->bearer($this->makeUser(['protection.manage']));

        $ok = $this->postJson('/api/v1/protection/policies/validate', ['config' => ['volumes' => [['volume' => 'c:']], 'file_exclusions' => ['D:\\Data', 'd:\\data']]], $manage);
        $ok->assertOk()->assertJsonPath('valid', true);
        $ok->assertJsonPath('config.volumes.0.volume', 'C:');
        $ok->assertJsonPath('config.file_exclusions', ['D:\\Data']);

        $bad = $this->postJson('/api/v1/protection/policies/validate', ['config' => ['file_exclusions' => ['C:\\Windows\\System32']]], $manage);
        $bad->assertStatus(422)->assertJsonPath('valid', false);
        $this->assertSame('exclusion_denied', $bad->json('errors.0.code'));

        $this->postJson('/api/v1/protection/policies/validate', ['config' => 'nope'], $manage)->assertStatus(422);
        $this->postJson('/api/v1/protection/policies/validate', ['config' => []], $this->headers)->assertStatus(403);
    }

    public function test_the_report_summary_aggregates_statuses_commands_maintenance_and_attention_lists(): void
    {
        $this->fleet();
        $device = $this->makeDevice();
        $command = fn (string $status, ?string $error = null) => \App\Models\ProtectionCommand::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $device->id, 'action' => 'set_mode', 'job_type' => 'protection_set_mode', 'params' => [], 'status' => $status, 'error_code' => $error,
        ]);
        $command('succeeded');
        $command('succeeded');
        $command('failed', 'state_conflict');
        $command('failed', 'state_conflict');
        $command('failed', 'timeout');
        foreach (['completed', 'completed', 'completed', 'failed'] as $status) {
            \App\Models\MaintenanceExecution::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'maintenance_id' => (string) Str::uuid(), 'status' => $status, 'window_start' => now()->subDay(), 'window_end' => now()->subDay()->addHour()]);
        }

        $data = $this->getJson('/api/v1/protection/reports/summary', $this->headers)->assertOk()->json();

        $this->assertSame(2, $data['status_distribution']['protected']);
        $this->assertSame(['completed' => 3, 'failed' => 1], $data['maintenance_outcomes']['by_status']);
        $this->assertEquals(75.0, $data['maintenance_outcomes']['success_rate_percent']);
        $this->assertSame(5, $data['command_outcomes']['total']);
        $this->assertEquals(40.0, $data['command_outcomes']['success_rate_percent']);
        $this->assertSame('state_conflict', $data['command_outcomes']['top_errors'][0]['error_code']);
        $this->assertEquals(['succeeded' => 2, 'failed' => 3], $data['command_outcomes']['by_action']['set_mode']);
        $this->assertSame('PC-PROTECTED-2', $data['top_overlay_usage'][0]['hostname']);
        $this->assertSame(1, $data['devices_needing_attention']['error']);
        $this->assertSame(1, $data['devices_needing_attention']['pending_restart']);
        $this->assertSame(1, $data['devices_needing_attention']['overlay_critical_or_exhausted']);
        $this->assertCount(30, $data['event_trend']);

        $this->getJson('/api/v1/protection/reports/summary?from=garbage', $this->headers)->assertStatus(422);
    }
}
