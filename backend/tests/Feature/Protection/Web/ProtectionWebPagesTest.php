<?php

namespace Tests\Feature\Protection\Web;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\MaintenanceExecution;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEvent;
use App\Models\User;
use App\Services\Protection\ProtectionStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

/**
 * What the pages show: real numbers from real records, honest statuses, filters, paging, empty states.
 */
class ProtectionWebPagesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->viewer = $this->makeUser(['protection.view']);
        $this->actingAs($this->viewer);
    }

    /**
     * One device in every display status (nine devices).
     *
     * @return array<string,Device>
     */
    private function fleet(): array
    {
        return [
            'protected' => $this->deviceWithState('PC-PROTECTED-1'),
            'protected2' => $this->deviceWithState('PC-PROTECTED-2', ['engine_version' => '0.2.0']),
            'unprotected' => $this->deviceWithState('PC-THAWED', ['effective_state' => 'unprotected', 'display_status' => 'unprotected', 'requested_mode' => 'thawed']),
            'maintenance' => $this->deviceWithState('PC-MAINT', ['effective_state' => 'maintenance', 'display_status' => 'maintenance', 'maintenance_phase' => 'executing']),
            'pending' => $this->deviceWithState('PC-RESTART', ['restart_required' => true, 'display_status' => 'pending_restart']),
            'error' => $this->deviceWithState('PC-ERROR', ['effective_state' => 'error', 'display_status' => 'error', 'overlay_status' => 'warning']),
            'unsupported' => $this->deviceWithState('PC-PRO', ['effective_state' => 'unsupported', 'display_status' => 'unsupported', 'protection_capable' => false, 'engine_installed' => false, 'engine_version' => null, 'active_provider' => null, 'overlay_status' => null, 'overlay_used_mb' => null, 'overlay_max_mb' => null, 'volumes' => null, 'overlay' => null]),
            'offline' => $this->deviceWithState('PC-OFFLINE', [], ['last_seen_at' => now()->subHours(3)]),
            'unknown' => $this->makeDevice(['hostname' => 'PC-NEW', 'last_seen_at' => now()]),
        ];
    }

    private function rowOf(string $html, Device $device): string
    {
        $this->assertSame(1, preg_match('/<tr data-device-row="'.$device->id.'">.*?<\/tr>/s', $html, $match), 'no row for '.$device->hostname);

        return $match[0];
    }

    private function statusOfRow(string $html, Device $device): string
    {
        $this->assertSame(1, preg_match('/data-status="([a-z_]+)"/', $this->rowOf($html, $device), $match));

        return $match[1];
    }

    // ------------------------------------------------------------------------------------------------
    // Honest status
    // ------------------------------------------------------------------------------------------------

    public function test_every_device_shows_exactly_the_status_the_server_derived_and_only_the_eight_known_ones(): void
    {
        $fleet = $this->fleet();

        $html = $this->get(route('admin.protection.devices'))->assertOk()->getContent();

        $expected = ['protected' => 'protected', 'protected2' => 'protected', 'unprotected' => 'unprotected', 'maintenance' => 'maintenance', 'pending' => 'pending_restart', 'error' => 'error', 'unsupported' => 'unsupported', 'offline' => 'offline', 'unknown' => 'unknown'];
        foreach ($expected as $key => $status) {
            $this->assertSame($status, $this->statusOfRow($html, $fleet[$key]), $fleet[$key]->hostname);
        }

        preg_match_all('/data-status="([^"]*)"/', $html, $all);
        $this->assertEqualsCanonicalizing(array_keys(array_flip($all[1])), array_keys(array_flip($all[1])));
        foreach (array_unique($all[1]) as $status) {
            $this->assertContains($status, ProtectionStatus::DISPLAY_STATUSES);
        }
        foreach (ProtectionStatus::DISPLAY_LABELS as $status => $label) {
            $this->assertStringContainsString('data-status="'.$status.'"', $html);
            $this->assertMatchesRegularExpression('/data-status="'.$status.'"[^>]*>.*?'.preg_quote($label, '/').'<\/span>/s', $html);
        }
    }

    public function test_an_offline_device_is_never_shown_as_protected_whatever_it_last_reported(): void
    {
        $offline = $this->deviceWithState('PC-OFFLINE', ['effective_state' => 'protected', 'display_status' => 'protected', 'requested_mode' => 'frozen'], ['last_seen_at' => now()->subDay()]);

        $list = $this->get(route('admin.protection.devices'))->assertOk()->getContent();
        $this->assertSame('offline', $this->statusOfRow($list, $offline));
        $this->assertStringNotContainsString('data-status="protected"', $list);

        $detail = $this->get(route('admin.protection.devices.show', $offline->id))->assertOk()->assertSee('not checked in within the offline threshold', false)->getContent();
        $this->assertStringNotContainsString('data-status="protected"', $detail);
        $this->assertStringContainsString('data-status="offline"', $detail);
        $this->assertStringContainsString('not confirmed now', $detail, 'the volume values are marked as last-report values');

        $volumes = $this->get(route('admin.protection.volumes'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-status="protected"', $volumes);
        $this->assertStringContainsString('last report', $volumes);

        $overview = $this->get(route('admin.protection.overview'))->getContent();
        $this->assertSame(0, $this->overviewCount($overview, 'protected'));
        $this->assertSame(1, $this->overviewCount($overview, 'offline'));
    }

    public function test_a_device_that_never_reported_is_unknown_and_a_requested_mode_alone_never_makes_it_protected(): void
    {
        $never = $this->makeDevice(['hostname' => 'PC-NEW']);
        // A state row that carries a "frozen" request but no report yet.
        $requested = $this->makeDevice(['hostname' => 'PC-REQUESTED']);
        DeviceProtectionState::query()->create(['id' => (string) Str::uuid(), 'device_id' => $requested->id, 'requested_mode' => 'frozen', 'effective_state' => 'protected', 'display_status' => 'protected', 'reported_at' => null]);

        $html = $this->get(route('admin.protection.devices'))->assertOk()->getContent();

        $this->assertSame('unknown', $this->statusOfRow($html, $never));
        $this->assertSame('unknown', $this->statusOfRow($html, $requested));
        $this->get(route('admin.protection.devices.show', $never->id))->assertOk()->assertSee('No protection report yet')->assertSee('No protection report has ever been received');
    }

    public function test_protection_status_is_never_derived_from_legacy_uwf_policy_compliance(): void
    {
        $device = $this->makeDevice(['hostname' => 'PC-NEW']);
        DB::table('compliance_results')->insert([
            'id' => (string) Str::uuid(), 'compliance_check_id' => (string) Str::uuid(), 'device_id' => $device->id, 'status' => 'compliant',
            'details' => json_encode(['rule' => 'uwf', 'protected' => true]), 'checked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::enableQueryLog();
        $list = $this->get(route('admin.protection.devices'))->assertOk()->getContent();
        $this->get(route('admin.protection.devices.show', $device->id))->assertOk();
        $this->get(route('admin.protection.overview'))->assertOk();
        $this->get(route('admin.protection.reports'))->assertOk();
        $this->get(route('admin.protection.groups'))->assertOk();
        $sql = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();

        $this->assertSame('unknown', $this->statusOfRow($list, $device));
        $this->assertStringNotContainsString('compliance_results', $sql);
        $this->assertStringNotContainsString('compliance_checks', $sql);
    }

    private function overviewCount(string $html, string $status): int
    {
        $this->assertSame(1, preg_match('/data-status-row="'.$status.'".*?font-semibold text-slate-900">\s*(\d+)/s', $html, $match), $status);

        return (int) $match[1];
    }

    // ------------------------------------------------------------------------------------------------
    // Overview
    // ------------------------------------------------------------------------------------------------

    public function test_the_overview_counts_every_device_in_exactly_one_status_with_real_numbers(): void
    {
        $this->fleet();

        $html = $this->get(route('admin.protection.overview'))->assertOk()->getContent();

        $this->assertSame(2, $this->overviewCount($html, 'protected'));
        foreach (['unprotected', 'maintenance', 'pending_restart', 'offline', 'unsupported', 'error', 'unknown'] as $status) {
            $this->assertSame(1, $this->overviewCount($html, $status), $status);
        }
        $total = array_sum(array_map(fn ($status) => $this->overviewCount($html, $status), ProtectionStatus::DISPLAY_STATUSES));
        $this->assertSame(9, $total);
        $this->assertSame(9, Device::query()->count());
        $this->assertMatchesRegularExpression('/Enrolled devices<\/p>\s*<p[^>]*>9</', $html);
        $this->assertMatchesRegularExpression('/Overlay warnings<\/p>\s*<p[^>]*>1</', $html, 'only the device in error has a warning-state overlay');
        $this->assertStringContainsString('Differ from active', $html);
    }

    public function test_the_overview_has_real_empty_states_and_zero_counts_on_a_fresh_install(): void
    {
        $html = $this->get(route('admin.protection.overview'))->assertOk()
            ->assertSee('No devices are enrolled yet')
            ->assertSee('No engine is reported as installed')
            ->assertSee('No maintenance is scheduled')
            ->assertSee('No engine release is active')
            ->assertSee('No commands have been sent yet')
            ->assertSee('No protection events yet')
            ->getContent();

        $this->assertMatchesRegularExpression('/Enrolled devices<\/p>\s*<p[^>]*>0</', $html);
        $this->assertStringNotContainsString('data-status-row', $html, 'no status rows without devices');
    }

    public function test_the_overview_lists_upcoming_maintenance_recent_events_commands_and_active_releases(): void
    {
        $device = $this->deviceWithState('LAB-PC-001', ['engine_version' => '0.2.0']);
        $group = $this->makeGroup([$device->id], 'Lab 1');
        $schedule = $this->makeSchedule($group->id);
        $release = $this->makeRelease(['status' => 'active', 'activated_at' => now()]);
        $this->makeBatch([$device->id]);
        ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => 'overlay_warning', 'severity' => 'warning', 'source' => 'engine', 'message' => 'Overlay at 80 percent', 'occurred_at' => now(), 'received_at' => now()]);

        $this->get(route('admin.protection.overview'))->assertOk()
            ->assertSee($schedule->name)
            ->assertSee('Overlay at 80 percent')
            ->assertSee('overlay_warning')
            ->assertSee('Status refresh')
            ->assertSee($release->version)
            ->assertSee('1 device on this version')
            ->assertSee('Active release: ');
    }

    // ------------------------------------------------------------------------------------------------
    // Protected Devices
    // ------------------------------------------------------------------------------------------------

    public function test_the_status_tabs_show_the_count_of_each_status_and_filter_the_list(): void
    {
        $fleet = $this->fleet();

        $html = $this->get(route('admin.protection.devices'))->assertOk()->getContent();
        foreach (ProtectionStatus::DISPLAY_STATUSES as $status) {
            $this->assertMatchesRegularExpression('/data-status-tab="'.$status.'">[^<]+<span class="text-slate-500">'.($status === 'protected' ? 2 : 1).'<\/span>/', $html, $status);
        }

        $filtered = $this->get(route('admin.protection.devices', ['status' => 'offline']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($filtered, 'data-device-row='));
        $this->assertSame('offline', $this->statusOfRow($filtered, $fleet['offline']));
        // The counts of the tabs ignore the status filter itself, so the tabs stay usable.
        $this->assertMatchesRegularExpression('/data-status-tab="protected">[^<]+<span class="text-slate-500">2<\/span>/', $filtered);

        $several = $this->get(route('admin.protection.devices', ['status' => 'protected,error']))->assertOk()->getContent();
        $this->assertSame(3, substr_count($several, 'data-device-row='));
    }

    public function test_search_provider_group_engine_and_overlay_filters_narrow_the_list(): void
    {
        $fleet = $this->fleet();
        $group = $this->makeGroup([$fleet['protected']->id, $fleet['error']->id], 'Lab 1');

        $count = fn (array $query) => substr_count($this->get(route('admin.protection.devices', $query))->assertOk()->getContent(), 'data-device-row=');

        $this->assertSame(1, $count(['search' => 'PC-THAWED']));
        $this->assertSame(1, $count(['search' => 'pc-thawed']), 'search ignores case');
        $this->assertSame(2, $count(['group_id' => $group->id]));
        $this->assertSame(1, $count(['engine_version' => '0.2.0']));
        $this->assertSame(1, $count(['overlay_status' => 'warning']));
        $this->assertSame(1, $count(['requested_mode' => 'thawed']));
        $this->assertSame(1, $count(['restart_required' => 1]));
        $this->assertSame(1, $count(['engine_installed' => 0]), 'only the unsupported device has no engine');
        $this->assertSame(2, $count(['provider' => 'none']), 'no active provider: the unsupported device and the one that never reported');
        // Garbage in a filter is dropped, not trusted and not an error.
        $this->assertSame(9, $count(['status' => 'bogus', 'provider' => 'bogus', 'group_id' => 'not-a-uuid', 'overlay_status' => 'bogus']));
    }

    public function test_the_list_sorts_both_ways_and_pages_at_25(): void
    {
        foreach (range(1, 30) as $i) {
            $this->deviceWithState('LAB-PC-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT));
        }

        $first = $this->get(route('admin.protection.devices'))->assertOk()->getContent();
        $this->assertSame(25, substr_count($first, 'data-device-row='));
        $this->assertStringContainsString('Showing 1-25 of 30', $first);
        $this->assertStringContainsString('LAB-PC-001', $first);
        $this->assertStringNotContainsString('LAB-PC-030', $first);
        $this->assertStringContainsString('page=2', $first);

        $second = $this->get(route('admin.protection.devices', ['page' => 2]))->assertOk()->getContent();
        $this->assertSame(5, substr_count($second, 'data-device-row='));
        $this->assertStringContainsString('LAB-PC-030', $second);

        $desc = $this->get(route('admin.protection.devices', ['sort' => 'hostname', 'direction' => 'desc']))->assertOk()->getContent();
        $this->assertLessThan(strpos($desc, 'LAB-PC-029'), strpos($desc, 'LAB-PC-030'));
        $this->assertStringContainsString('LAB-PC-030', $desc);
        $this->assertStringContainsString('direction=asc', $desc, 'the sorted column offers the opposite direction');

        // Filters survive paging.
        $filtered = $this->get(route('admin.protection.devices', ['search' => 'LAB-PC']))->assertOk()->getContent();
        $this->assertStringContainsString('search=LAB-PC', $filtered);
        $this->assertMatchesRegularExpression('/page=2[^"]*search=LAB-PC|search=LAB-PC[^"]*page=2/', $filtered);
    }

    public function test_the_device_list_does_not_run_more_queries_for_more_devices(): void
    {
        $this->deviceWithState('LAB-PC-000');
        $this->get(route('admin.protection.devices'))->assertOk(); // warms the layout caches

        $measure = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('admin.protection.devices'))->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $few = $measure();
        foreach (range(1, 24) as $i) {
            $this->deviceWithState('LAB-PC-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT));
        }
        $many = $measure();

        $this->assertSame($few, $many, 'the number of queries must not grow with the number of rows (no N+1)');
    }

    public function test_the_device_list_is_empty_with_an_explanation_and_when_filtered_away(): void
    {
        $this->get(route('admin.protection.devices'))->assertOk()->assertSee('No devices are enrolled yet')->assertDontSee('data-action-bar', false);

        $this->deviceWithState('LAB-PC-001');
        $this->get(route('admin.protection.devices', ['search' => 'nothing-like-this']))->assertOk()->assertSee('No device matches these filters');
    }

    // ------------------------------------------------------------------------------------------------
    // Device detail
    // ------------------------------------------------------------------------------------------------

    public function test_the_detail_page_shows_the_whole_report_of_one_device(): void
    {
        $device = $this->deviceWithState('LAB-PC-001', [
            'requested_mode' => 'thawed_restarts', 'thaw_restarts_remaining' => 2, 'effective_state' => 'unprotected', 'display_status' => 'unprotected',
            'volumes' => [['volume' => 'C:', 'protected_current' => false, 'protected_next' => true, 'filesystem' => 'NTFS', 'size_bytes' => 255000000000, 'free_bytes' => 90000000000]],
            'errors' => [['code' => 'state_not_durable', 'message' => 'Engine state is not excluded yet.', 'severity' => 'critical']],
            'compatibility' => ['os_caption' => 'Microsoft Windows 11 Enterprise', 'edition_id' => 'Enterprise', 'secure_boot' => true, 'bitlocker' => ['C:' => 'on']],
            'exclusions' => ['files' => ['C:\\ProgramData\\DMS\\Freeze\\state'], 'registry' => []],
            'maintenance' => ['id' => (string) Str::uuid(), 'phase' => 'executing', 'tasks_total' => 3, 'tasks_completed' => 1, 'last_error' => null],
        ]);
        $group = $this->makeGroup([$device->id], 'Lab 1');

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('LAB-PC-001')
            ->assertSee('Thawed for restarts (2 left)')
            ->assertSee('state_not_durable')
            ->assertSee('Engine state is not excluded yet.')
            ->assertSee('data-report-errors', false)
            ->assertSee('Microsoft Windows 11 Enterprise')
            ->assertSee('Off')
            ->assertSee('changes at restart')
            ->assertSee('A maintenance session is reported')
            ->assertSee('tasks 1/3')
            ->assertSee($group->name)
            ->assertSee('C:\\ProgramData\\DMS\\Freeze\\state', false);
    }

    public function test_the_detail_page_names_the_schedule_of_each_maintenance_run(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $schedule = $this->makeSchedule($this->makeGroup([$device->id], 'Lab 1')->id, null, ['name' => 'Friday evening refresh']);
        MaintenanceExecution::query()->create(['id' => (string) Str::uuid(), 'schedule_id' => $schedule->id, 'device_id' => $device->id, 'maintenance_id' => (string) Str::uuid(), 'window_start' => now()->subDay(), 'window_end' => now()->subDay()->addHours(2), 'status' => 'completed']);
        MaintenanceExecution::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'maintenance_id' => (string) Str::uuid(), 'window_start' => now()->subDays(2), 'window_end' => now()->subDays(2)->addHour(), 'status' => 'completed']);

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('>Friday evening refresh</a>', false)
            ->assertDontSee('>Schedule</a>', false)
            ->assertSee('started by an operator');
    }

    public function test_the_detail_page_of_an_unknown_device_is_a_404(): void
    {
        $this->get(route('admin.protection.devices.show', (string) Str::uuid()))->assertNotFound();
        $this->get(route('admin.protection.devices.show', 'not-a-uuid'))->assertNotFound();
        $this->get(route('admin.protection.groups.show', (string) Str::uuid()))->assertNotFound();
        $this->get(route('admin.protection.schedules.show', (string) Str::uuid()))->assertNotFound();
    }

    public function test_the_command_history_of_a_device_is_paginated_and_shows_results(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        foreach (range(1, 17) as $i) {
            ProtectionCommand::query()->create([
                'id' => (string) Str::orderedUuid(), 'batch_id' => (string) Str::uuid(), 'device_id' => $device->id, 'action' => 'status', 'job_type' => 'protection_status',
                'params' => [], 'origin' => 'human', 'requested_by' => $this->viewer->id, 'status' => $i === 1 ? 'failed' : 'succeeded', 'error_code' => $i === 1 ? 'engine_unavailable' : null,
                'request_hash' => hash('sha256', (string) $i), 'created_at' => now()->subMinutes($i), 'updated_at' => now()->subMinutes($i),
            ]);
        }

        $first = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->getContent();
        $this->assertSame(15, substr_count($first, 'data-command-row='));
        $this->assertStringContainsString('commands_page=2', $first);
        $this->assertStringContainsString('engine_unavailable', $first);
        $this->assertStringContainsString('The engine service did not answer on the device.', $first);
        $this->assertStringContainsString('Protection Test User', $first, 'the requester is named');

        $second = $this->get(route('admin.protection.devices.show', ['deviceId' => $device->id, 'commands_page' => 2]))->assertOk()->getContent();
        $this->assertSame(2, substr_count($second, 'data-command-row='));
    }

    // ------------------------------------------------------------------------------------------------
    // Groups
    // ------------------------------------------------------------------------------------------------

    public function test_the_groups_page_shows_the_status_breakdown_per_group_and_the_ungrouped_devices(): void
    {
        $fleet = $this->fleet();
        $group = $this->makeGroup([$fleet['protected']->id, $fleet['protected2']->id, $fleet['offline']->id], 'Lab 1');

        $html = $this->get(route('admin.protection.groups'))->assertOk()
            ->assertSee($group->name)
            ->assertSee('3 devices')
            ->assertSee('66.7%')
            ->assertSee('Ungrouped devices')
            ->assertSee('6 devices')
            ->getContent();

        $this->assertStringContainsString('data-group-row="'.$group->id.'"', $html);
        $this->assertStringContainsString('data-group-row="ungrouped"', $html);
        $this->assertStringContainsString(route('admin.protection.groups.show', $group->id), $html);

        $this->get(route('admin.protection.groups', ['search' => 'nothing']))->assertOk()->assertSee('No group matches that search');
    }

    public function test_the_groups_page_has_an_empty_state_and_the_member_page_lists_only_the_members(): void
    {
        $this->get(route('admin.protection.groups'))->assertOk()->assertSee('Every device belongs to at least one group.');

        $fleet = $this->fleet();
        $group = $this->makeGroup([$fleet['protected']->id, $fleet['error']->id], 'Lab 1');

        $html = $this->get(route('admin.protection.groups.show', $group->id))->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'data-device-row='));
        $this->assertStringContainsString('PC-PROTECTED-1', $html);
        $this->assertStringNotContainsString('PC-THAWED', $html);

        $empty = $this->makeGroup([], 'Empty group');
        $this->get(route('admin.protection.groups.show', $empty->id))->assertOk()->assertSee('This group has no devices');
    }

    // ------------------------------------------------------------------------------------------------
    // Policies
    // ------------------------------------------------------------------------------------------------

    private function protectionPolicy(string $name = 'Lab protection'): array
    {
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)), 'category' => 'education/non_persistent', 'status' => 'active']);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 3, 'status' => 'active', 'published_at' => now()]);
        PolicyRule::query()->create([
            'id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => 0, 'rule_type' => 'workstation_protection', 'enforce' => true,
            'rule_config' => ['provider' => 'auto', 'volumes' => [['volume' => 'C:', 'protect' => true]], 'overlay' => ['type' => 'disk', 'max_size_mb' => 4096, 'warning_threshold_mb' => 3072, 'critical_threshold_mb' => 3584], 'exclusion_presets' => ['dms_agent_state'], 'initial_mode' => 'frozen', 'disable_fast_startup' => true],
        ]);

        return [$policy, $version];
    }

    public function test_the_policies_page_lists_only_protection_policies_with_their_summary_and_assignments(): void
    {
        [$policy, $version] = $this->protectionPolicy();
        Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Ordinary firewall policy', 'slug' => 'fw', 'category' => 'security', 'status' => 'active']);
        $device = $this->deviceWithState('LAB-PC-001');
        $group = $this->makeGroup([$device->id], 'Lab 1');
        DB::table('policy_assignments')->insert(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'target_type' => 'group', 'target_id' => $group->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->get(route('admin.protection.policies'))->assertOk()
            ->assertSee('Lab protection')
            ->assertSee('Version 3')
            ->assertSee('provider auto')
            ->assertSee('protects C:')
            ->assertSee('disk overlay 4.0 GB')
            ->assertSee('presets dms_agent_state')
            ->assertSee('initial mode frozen')
            ->assertSee('fast startup disabled')
            ->assertSee('group: '.$group->name)
            ->assertSee('1 device assigned')
            ->assertDontSee('Ordinary firewall policy');
    }

    public function test_the_policies_page_links_to_the_existing_policy_pages_only_when_the_user_may_open_them(): void
    {
        [$policy] = $this->protectionPolicy();

        $this->get(route('admin.protection.policies'))->assertOk()->assertDontSee(route('admin.policies.show', $policy->id), false)->assertDontSee('Open Policies');

        $this->actingAs($this->makeUser(['protection.view', 'policies.read']));
        $this->get(route('admin.protection.policies'))->assertOk()->assertSee(route('admin.policies.show', $policy->id), false)->assertSee('Open Policies')->assertDontSee('pr-btn pr-btn-secondary">Policy Catalog', false);

        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.protection.policies'))->assertOk()->assertSee('pr-btn pr-btn-secondary">Policy Catalog', false)->assertSee('workstation_protection_baseline');
    }

    public function test_the_policies_page_without_protection_policies_explains_how_to_create_one(): void
    {
        $this->get(route('admin.protection.policies'))->assertOk()->assertSee('No protection policy exists yet')->assertSee('workstation_protection_baseline');
    }

    public function test_a_configuration_can_be_checked_without_saving_it(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.manage']));

        $this->post(route('admin.protection.policies.validate'), ['config' => json_encode(['provider' => 'auto', 'volumes' => [['volume' => 'c:', 'protect' => true]], 'file_exclusions' => ['C:\\Data\\cache', 'c:\\data\\CACHE']])])
            ->assertRedirect(route('admin.protection.policies'));
        $result = session('protection_validation');
        $this->assertTrue($result['valid']);
        $this->assertStringContainsString('"volume": "C:"', $result['normalized']);
        $this->assertSame(1, substr_count($result['normalized'], 'cache'), 'the duplicate exclusion is removed');

        $this->withSession(['protection_validation' => $result])->get(route('admin.protection.policies'))->assertOk()->assertSee('The configuration is valid.')->assertSee('data-validation-result="valid"', false);

        $this->post(route('admin.protection.policies.validate'), ['config' => json_encode(['volumes' => [['volume' => 'C:']], 'file_exclusions' => ['C:\\Windows\\System32']])]);
        $result = session('protection_validation');
        $this->assertFalse($result['valid']);
        $this->assertSame('exclusion_denied', $result['errors'][0]['code']);
        $this->withSession(['protection_validation' => $result])->get(route('admin.protection.policies'))->assertOk()->assertSee('The configuration is not valid.')->assertSee('exclusion_denied')->assertSee('file_exclusions.0');

        $this->post(route('admin.protection.policies.validate'), ['config' => '{not json']);
        $this->assertSame('invalid_json', session('protection_validation')['errors'][0]['code']);
        $this->post(route('admin.protection.policies.validate'), ['config' => ''])->assertSessionHasErrors('config');
        $this->assertSame(0, Policy::query()->count(), 'nothing was saved');
    }

    public function test_checking_a_configuration_needs_the_manage_permission(): void
    {
        $this->post(route('admin.protection.policies.validate'), ['config' => '{}'])->assertForbidden();
        $this->get(route('admin.protection.policies'))->assertOk()->assertDontSee('Check a configuration');
    }

    // ------------------------------------------------------------------------------------------------
    // Volumes and persistent storage
    // ------------------------------------------------------------------------------------------------

    public function test_the_volume_page_shows_totals_and_rows_from_the_reports(): void
    {
        $a = $this->deviceWithState('LAB-PC-001');
        $b = $this->deviceWithState('LAB-PC-002', ['volumes' => [
            ['volume' => 'C:', 'protected_current' => false, 'protected_next' => true, 'filesystem' => 'NTFS', 'size_bytes' => 100000000000, 'free_bytes' => 5000000000],
            ['volume' => 'D:', 'protected_current' => false, 'protected_next' => false, 'filesystem' => 'NTFS', 'size_bytes' => 500000000000, 'free_bytes' => 250000000000],
        ]]);

        $html = $this->get(route('admin.protection.volumes'))->assertOk()->getContent();

        $this->assertSame(3, substr_count($html, 'data-volume-row='));
        $this->assertMatchesRegularExpression('/Volumes reported<\/p>\s*<p[^>]*>3</', $html);
        $this->assertMatchesRegularExpression('/On in this session<\/p>\s*<p[^>]*>1</', $html);
        $this->assertMatchesRegularExpression('/Off in this session<\/p>\s*<p[^>]*>2</', $html);
        $this->assertMatchesRegularExpression('/Change at next restart<\/p>\s*<p[^>]*>1</', $html);
        $this->assertStringContainsString('changes at restart', $html);
        $this->assertStringContainsString('4.7 GB free of 93.1 GB', $html);

        $this->assertSame(1, substr_count($this->get(route('admin.protection.volumes', ['volume' => 'D:']))->getContent(), 'data-volume-row='));
        $this->assertSame(1, substr_count($this->get(route('admin.protection.volumes', ['protected_current' => '1']))->getContent(), 'data-volume-row='));
        $this->assertSame(1, substr_count($this->get(route('admin.protection.volumes', ['search' => 'LAB-PC-001']))->getContent(), 'data-volume-row='));
        $this->assertNotNull($a);
    }

    public function test_the_volume_page_offers_the_change_form_only_to_managers_and_has_an_empty_state(): void
    {
        $this->get(route('admin.protection.volumes'))->assertOk()->assertSee('No device has reported volumes yet');

        $this->deviceWithState('LAB-PC-001');
        $html = $this->get(route('admin.protection.volumes'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Change a volume on the selected devices', $html);
        $this->assertSame(0, substr_count($html, '<input type="checkbox" name="device_ids[]"'));

        $this->actingAs($this->makeUser(['protection.view', 'protection.manage']));
        $html = $this->get(route('admin.protection.volumes'))->assertOk()->assertSee('Change a volume on the selected devices')->getContent();
        $this->assertSame(1, substr_count($html, '<input type="checkbox" name="device_ids[]"'));
        $this->assertStringContainsString('name="op" value="configure_volume"', $html);
    }

    public function test_the_persistent_storage_page_states_the_engine_limit_and_lists_reported_spaces(): void
    {
        $this->get(route('admin.protection.storage'))->assertOk()
            ->assertSee('data-persistent-notice', false)
            ->assertSee('does not support persistent spaces')
            ->assertSee('provider_unavailable')
            ->assertSee('No device reports a persistent space');

        $this->deviceWithState('LAB-PC-001', ['persistent_spaces' => [
            ['id' => 'ps-1', 'label' => 'Student files', 'drive_letter' => 'P:', 'size_mb' => 2048, 'hidden' => false, 'status' => 'attached'],
            ['id' => 'ps-2', 'label' => 'Scratch', 'drive_letter' => 'S:', 'size_mb' => 512, 'hidden' => true, 'status' => 'missing'],
        ]]);

        $html = $this->get(route('admin.protection.storage'))->assertOk()->assertSee('Student files')->assertSee('2.0 GB')->assertSee('Scratch')->getContent();
        $this->assertStringContainsString('does not support persistent spaces', $html);
        $this->get(route('admin.protection.storage', ['space_status' => 'missing']))->assertOk()->assertSee('Scratch')->assertDontSee('Student files');
        $this->get(route('admin.protection.storage', ['search' => 'student']))->assertOk()->assertSee('Student files')->assertDontSee('Scratch');
    }

    // ------------------------------------------------------------------------------------------------
    // Events and reports
    // ------------------------------------------------------------------------------------------------

    private function event(Device $device, string $type, string $severity, string $source = 'engine', ?string $message = null, $at = null): ProtectionEvent
    {
        return ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => $type, 'severity' => $severity, 'source' => $source, 'message' => $message, 'details' => ['k' => 'v'], 'occurred_at' => $at ?? now(), 'received_at' => now()]);
    }

    public function test_the_events_page_filters_by_severity_type_source_device_and_text(): void
    {
        $a = $this->deviceWithState('LAB-PC-001');
        $b = $this->deviceWithState('LAB-PC-002');
        $this->event($a, 'overlay_warning', 'warning', 'engine', 'Overlay at 80 percent');
        $this->event($a, 'state_corrupt', 'critical', 'engine', 'State file damaged');
        $this->event($b, 'first_report', 'info', 'server', 'First report received');

        $count = fn (array $query) => substr_count($this->get(route('admin.protection.events', $query))->assertOk()->getContent(), 'data-event-row=');

        $this->assertSame(3, $count([]));
        $this->assertSame(1, $count(['severity' => 'critical']));
        $this->assertSame(1, $count(['type' => 'first_report']));
        $this->assertSame(1, $count(['source' => 'server']));
        $this->assertSame(2, $count(['device_id' => $a->id]));
        $this->assertSame(1, $count(['search' => 'damaged']));
        $this->assertSame(3, $count(['severity' => 'bogus']), 'an unknown severity is dropped');
        $this->assertSame(3, $count(['from' => now()->format('Y-m-d'), 'to' => now()->format('Y-m-d')]), 'the range is inclusive on both days');
        $this->assertSame(0, $count(['to' => now()->subDays(2)->format('Y-m-d')]));

        $this->get(route('admin.protection.events', ['device_id' => $a->id]))->assertSee('Only events of')->assertSee('LAB-PC-001');
    }

    public function test_the_events_page_orders_and_pages_by_50_and_has_an_empty_state(): void
    {
        $this->get(route('admin.protection.events'))->assertOk()->assertSee('No protection event has been recorded yet');

        $device = $this->deviceWithState('LAB-PC-001');
        foreach (range(1, 55) as $i) {
            $this->event($device, 'mode_applied', 'info', 'engine', 'Event '.str_pad((string) $i, 2, '0', STR_PAD_LEFT), now()->subMinutes(60 - $i));
        }

        $first = $this->get(route('admin.protection.events'))->assertOk()->getContent();
        $this->assertSame(50, substr_count($first, 'data-event-row='));
        $this->assertStringContainsString('Event 55', $first, 'newest first');
        $this->assertSame(5, substr_count($this->get(route('admin.protection.events', ['page' => 2]))->getContent(), 'data-event-row='));
        $oldest = $this->get(route('admin.protection.events', ['order' => 'asc']))->getContent();
        $this->assertStringContainsString('Event 01', $oldest);
        $this->assertStringNotContainsString('Event 55', $oldest);
    }

    public function test_the_reports_page_summarises_the_range_with_real_numbers(): void
    {
        $fleet = $this->fleet();
        $device = $fleet['protected'];
        $group = $this->makeGroup([$device->id]);
        $schedule = $this->makeSchedule($group->id);
        foreach (['completed', 'completed', 'failed'] as $i => $status) {
            MaintenanceExecution::query()->create(['id' => (string) Str::uuid(), 'schedule_id' => $schedule->id, 'device_id' => $device->id, 'maintenance_id' => (string) Str::uuid(), 'window_start' => now()->subDays($i + 1), 'window_end' => now()->subDays($i + 1)->addHours(2), 'status' => $status]);
        }
        foreach ([['status', 'succeeded', null], ['status', 'failed', 'engine_unavailable'], ['set_mode', 'succeeded', null]] as $i => [$action, $status, $error]) {
            ProtectionCommand::query()->create(['id' => (string) Str::orderedUuid(), 'batch_id' => (string) Str::uuid(), 'device_id' => $device->id, 'action' => $action, 'job_type' => 'x', 'params' => [], 'origin' => 'human', 'status' => $status, 'error_code' => $error, 'request_hash' => hash('sha256', (string) $i)]);
        }
        $this->event($device, 'state_corrupt', 'critical');

        $html = $this->get(route('admin.protection.reports'))->assertOk()->getContent();

        $this->assertStringContainsString('3 runs', $html);
        $this->assertStringContainsString('66.7%', $html, 'two of three finished runs completed');
        $this->assertStringContainsString('3 commands', $html);
        $this->assertStringContainsString('success rate <strong>66.7%</strong>', $html);
        $this->assertStringContainsString('engine_unavailable', $html);
        $this->assertMatchesRegularExpression('/In error<\/p>\s*<p[^>]*>1</', $html);
        $this->assertMatchesRegularExpression('/Critical events, 24 h<\/p>\s*<p[^>]*>1</', $html);
        $this->assertStringContainsString('Fullest overlays', $html);
        $this->assertStringContainsString(now()->subDays(29)->format('Y-m-d'), $html, 'the default range is the last 30 days');
    }

    public function test_the_reports_range_is_inclusive_and_an_invalid_range_falls_back_to_the_default(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $old = now()->subDays(40);
        ProtectionCommand::query()->create(['id' => (string) Str::orderedUuid(), 'batch_id' => (string) Str::uuid(), 'device_id' => $device->id, 'action' => 'status', 'job_type' => 'x', 'params' => [], 'origin' => 'human', 'status' => 'succeeded', 'request_hash' => 'a', 'created_at' => $old, 'updated_at' => $old]);

        $this->get(route('admin.protection.reports'))->assertOk()->assertSee('No command was created in this range');
        $this->get(route('admin.protection.reports', ['from' => $old->format('Y-m-d'), 'to' => $old->format('Y-m-d')]))->assertOk()->assertSee('1 commands')->assertDontSee('No command was created in this range');
        $this->get(route('admin.protection.reports', ['from' => 'yesterday', 'to' => '31/12/2026']))->assertOk()->assertSee('That date range was not valid');
    }

    public function test_the_event_trend_can_end_on_a_chosen_day_and_ignores_later_events(): void
    {
        // Regression: dailyTrend() always ended today, so a report for an older range showed the wrong days.
        $device = $this->deviceWithState('LAB-PC-001');
        $this->event($device, 'overlay_critical', 'critical', 'engine', null, now()->subDays(10)->setTime(12, 0));
        $this->event($device, 'overlay_warning', 'warning', 'engine', null, now()->subDays(11)->setTime(8, 0));
        $this->event($device, 'mode_changed', 'info', 'engine', null, now()->setTime(1, 0));

        $events = app(\App\Services\Protection\Queries\ProtectionEventQuery::class);

        $window = $events->dailyTrend(3, now()->subDays(10));
        $this->assertSame([now()->subDays(12)->format('Y-m-d'), now()->subDays(11)->format('Y-m-d'), now()->subDays(10)->format('Y-m-d')], array_column($window, 'date'));
        $this->assertSame([0, 1, 0], array_column($window, 'warning'));
        $this->assertSame([0, 0, 1], array_column($window, 'critical'));
        $this->assertSame(0, array_sum(array_column($window, 'info')), 'an event after the last day is not counted');

        $default = $events->dailyTrend(14);
        $this->assertCount(14, $default);
        $this->assertSame(now()->format('Y-m-d'), $default[13]['date'], 'without an end day the trend still ends today');
        $this->assertSame(1, $default[13]['info']);
    }

    public function test_the_report_event_trend_follows_the_selected_range(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $from = now()->subDays(20);
        $to = now()->subDays(18);
        $this->event($device, 'overlay_warning', 'warning', 'engine', null, $from->copy()->setTime(9, 0));
        $this->event($device, 'overlay_critical', 'critical', 'engine', null, $to->copy()->setTime(23, 30));
        $this->event($device, 'mode_changed', 'info', 'engine', null, now()->setTime(1, 0));

        $summary = app(\App\Services\Protection\Queries\ProtectionReportQuery::class)->summary($from->format('Y-m-d'), $to->format('Y-m-d'));

        $this->assertSame([$from->format('Y-m-d'), now()->subDays(19)->format('Y-m-d'), $to->format('Y-m-d')], array_column($summary['event_trend'], 'date'));
        $this->assertSame([1, 0, 0], array_column($summary['event_trend'], 'warning'));
        $this->assertSame([0, 0, 1], array_column($summary['event_trend'], 'critical'));
        $this->assertSame(0, array_sum(array_column($summary['event_trend'], 'info')));
    }

    public function test_the_reports_page_has_empty_states(): void
    {
        $this->get(route('admin.protection.reports'))->assertOk()
            ->assertSee('No devices are enrolled')
            ->assertSee('No maintenance ran in this range')
            ->assertSee('No command was created in this range')
            ->assertSee('No device reports overlay usage');
    }

    // ------------------------------------------------------------------------------------------------
    // Layout and responsiveness
    // ------------------------------------------------------------------------------------------------

    public function test_every_table_sits_in_a_horizontally_scrolling_container_so_phones_do_not_overflow(): void
    {
        $fleet = $this->fleet();
        $group = $this->makeGroup([$fleet['protected']->id], 'Lab 1');
        $this->makeSchedule($group->id);
        $this->makeRelease();
        $this->event($fleet['protected'], 'first_report', 'info');
        $batch = $this->makeBatch([$fleet['protected']->id]);

        $urls = [
            route('admin.protection.overview'), route('admin.protection.devices'), route('admin.protection.devices.show', $fleet['protected']->id),
            route('admin.protection.groups.show', $group->id), route('admin.protection.volumes'), route('admin.protection.events'),
            route('admin.protection.schedules'), route('admin.protection.reports'), route('admin.protection.batches.show', $batch),
        ];
        foreach ($urls as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $tables = substr_count($html, '<table class="pr-table');
            $wrapped = preg_match_all('/overflow-x-auto[^>]*>\s*<table class="pr-table/', $html);
            $this->assertSame($tables, $wrapped, $url.': every table needs an overflow-x-auto wrapper');
            $this->assertStringContainsString('name="viewport"', $html);
        }
    }

    public function test_the_page_title_and_heading_use_the_workstation_protection_name(): void
    {
        $this->get(route('admin.protection.devices'))->assertOk()
            ->assertSee('<title>Protected Devices - Workstation Protection</title>', false)
            ->assertSee('Workstation Protection');
        $this->get(route('admin.protection.releases'))->assertOk()->assertSee('<title>Engine &amp; Driver Releases - Workstation Protection</title>', false);
    }
}
