<?php

namespace Tests\Feature\Protection\Web;

use App\Models\AuditLog;
use App\Models\MaintenanceExecution;
use App\Models\MaintenanceSchedule;
use App\Models\ProtectionBlackoutPeriod;
use App\Models\User;
use App\Services\Protection\ProtectionTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

class ProtectionWebSchedulesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = $this->makeUser(['protection.view', 'protection.manage']);
        $this->actingAs($this->manager);
        $this->travelTo(CarbonImmutable::parse('2026-11-27T10:00:00Z', 'UTC')->setTimezone((string) config('app.timezone')));
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function form(string $groupId, array $overrides = []): array
    {
        return array_merge([
            'name' => 'Friday evening refresh',
            'description' => 'Weekly software refresh',
            'target_type' => 'group',
            'target_group_id' => $groupId,
            'recurrence_type' => 'weekly',
            'recurrence_interval' => '1',
            'weekdays' => ['5'],
            'start_date' => '2026-11-27',
            'local_start_time' => '19:00',
            'timezone' => 'Europe/Nicosia',
            'duration_minutes' => '120',
            'task_inventory' => '1',
            'restart_delay_seconds' => '90',
            'notify_title' => 'Maintenance tonight',
            'notify_message' => 'This computer restarts for maintenance.',
            'max_concurrency' => '5',
            'enabled' => '1',
        ], $overrides);
    }

    public function test_a_schedule_is_created_from_the_form_with_typed_values_and_never_requests_user_locking(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $group = $this->makeGroup([$device->id], 'Lab 1');

        $response = $this->post(route('admin.protection.schedules.store'), $this->form($group->id));

        $schedule = MaintenanceSchedule::query()->firstOrFail();
        $response->assertRedirect(route('admin.protection.schedules.show', $schedule->id))->assertSessionHasNoErrors();
        $this->assertSame('Friday evening refresh', $schedule->name);
        $this->assertSame('group', $schedule->target_type);
        $this->assertSame($group->id, $schedule->target_id);
        $this->assertSame([5], $schedule->weekdays);
        $this->assertSame(120, $schedule->duration_minutes);
        $this->assertSame(90, $schedule->restart_delay_seconds);
        $this->assertSame(5, $schedule->max_concurrency);
        $this->assertSame([['type' => 'inventory', 'continue_on_error' => false]], $schedule->tasks);
        $this->assertFalse($schedule->lock_users, 'the engine refuses lock_users in this build');
        $this->assertFalse($schedule->require_no_users);
        $this->assertTrue($schedule->enabled);
        $this->assertSame(['title' => 'Maintenance tonight', 'message' => 'This computer restarts for maintenance.'], $schedule->notify);
        // Friday 2026-11-27 19:00 in Nicosia (EET, UTC+2) = 17:00Z, still ahead of 10:00Z.
        $this->assertSame('2026-11-27T17:00:00Z', ProtectionTime::iso($schedule->next_run_at));
        $this->assertTrue(AuditLog::query()->where('action', 'protection.schedule.create')->where('entity_id', $schedule->id)->exists());

        $this->get(route('admin.protection.schedules.show', $schedule->id))->assertOk()->assertSee('Friday evening refresh')->assertSee('Every week on Fri at 19:00 (Europe/Nicosia)')->assertSee('Refresh the software inventory');
    }

    public function test_a_schedule_can_target_one_device_by_hostname(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');

        $this->post(route('admin.protection.schedules.store'), $this->form('', ['target_type' => 'device', 'target_device' => 'lab-pc-001']))->assertSessionHasNoErrors();
        $this->assertSame($device->id, MaintenanceSchedule::query()->firstOrFail()->target_id);

        $this->from(route('admin.protection.schedules.create'))->post(route('admin.protection.schedules.store'), $this->form('', ['target_type' => 'device', 'target_device' => 'NO-SUCH-PC']))->assertRedirect(route('admin.protection.schedules.create'));
        $this->assertArrayHasKey('target_device', session('protection_error')['errors']);
        $this->assertSame(1, MaintenanceSchedule::query()->count());
    }

    public function test_invalid_schedules_are_refused_with_the_service_messages_and_the_form_values_are_kept(): void
    {
        $group = $this->makeGroup([$this->deviceWithState('LAB-PC-001')->id]);

        $cases = [
            'once in the past' => [['recurrence_type' => 'once', 'recurrence_interval' => '1', 'start_date' => '2026-01-01'], 'start_date'],
            'weekly without a weekday' => [['weekdays' => []], 'weekdays'],
            'unknown time zone' => [['timezone' => 'Mars/Olympus'], 'timezone'],
            'too short a window' => [['duration_minutes' => '5'], 'duration_minutes'],
            'no task' => [['task_inventory' => null], 'tasks'],
            'unapproved script' => [['task_inventory' => null, 'task_script' => 'Write-Host hello'], 'tasks.0.script'],
            'concurrency out of range' => [['max_concurrency' => '1000'], 'max_concurrency'],
            'text instead of a number' => [['duration_minutes' => 'two hours'], 'duration_minutes'],
        ];

        foreach ($cases as $label => [$overrides, $field]) {
            $response = $this->from(route('admin.protection.schedules.create'))->post(route('admin.protection.schedules.store'), $this->form($group->id, $overrides));
            $response->assertRedirect(route('admin.protection.schedules.create'));
            $this->assertArrayHasKey($field, session('protection_error')['errors'], $label);
            $this->assertSame('Friday evening refresh', session()->getOldInput('name'), $label.': the typed values come back');
        }
        $this->assertSame(0, MaintenanceSchedule::query()->count());

        // The failure is rendered on the form page.
        $this->withSession(['protection_error' => ['message' => 'The given data was invalid.', 'code' => 'validation_failed', 'errors' => ['duration_minutes' => ['Enter a duration between 15 and 1440 minutes.']], 'details' => []]])
            ->get(route('admin.protection.schedules.create'))->assertOk()->assertSee('data-protection-error', false)->assertSee('Enter a duration between 15 and 1440 minutes.');
    }

    public function test_a_refused_schedule_shows_each_error_under_its_field_in_the_words_of_the_labels(): void
    {
        $group = $this->makeGroup([$this->deviceWithState('LAB-PC-001')->id]);

        $this->from(route('admin.protection.schedules.create'))
            ->post(route('admin.protection.schedules.store'), $this->form($group->id, ['recurrence_interval' => '60', 'duration_minutes' => '5']))
            ->assertRedirect(route('admin.protection.schedules.create'));

        $html = $this->get(route('admin.protection.schedules.create'))->assertOk()->getContent();
        $this->assertStringContainsString('Every N must be a whole number from 1 to 52 for a weekly schedule.', $html);
        $this->assertStringNotContainsString('recurrence_interval must', $html);
        $this->assertMatchesRegularExpression('#<input id="sf-interval"[^>]*>\s*<p class="pr-error">Every N must be#', $html);
        $this->assertMatchesRegularExpression('#<input id="sf-duration"[^>]*>\s*<p class="pr-error">Window length must be between 15 and 1440 minutes\.#', $html);
        // The summary at the top stays.
        $this->assertStringContainsString('data-protection-error', $html);
    }

    public function test_a_refused_blackout_shows_its_errors_inline_on_the_form_that_was_submitted(): void
    {
        $this->from(route('admin.protection.schedules', ['tab' => 'blackouts']))
            ->post(route('admin.protection.blackouts.store'), ['name' => 'Exams', 'starts_at' => '2026-12-10T10:00', 'ends_at' => '2026-12-10T09:00', 'timezone' => 'Europe/Nicosia', 'target_type' => 'all', 'enabled' => '1'])
            ->assertRedirect();

        $html = $this->get(route('admin.protection.schedules', ['tab' => 'blackouts']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<input id="bn-ends"[^>]*>\s*<p class="pr-error">The end must be after the start\.#', $html);
    }

    public function test_the_schedule_pages_offer_cancel_and_delete(): void
    {
        $group = $this->makeGroup([$this->deviceWithState('LAB-PC-001')->id]);
        $this->post(route('admin.protection.schedules.store'), $this->form($group->id))->assertSessionHasNoErrors();
        $schedule = MaintenanceSchedule::query()->firstOrFail();

        $edit = $this->get(route('admin.protection.schedules.edit', ['scheduleId' => $schedule->id]))->assertOk()->getContent();
        $this->assertStringContainsString('data-form-cancel', $edit);

        $show = $this->get(route('admin.protection.schedules.show', ['scheduleId' => $schedule->id]))->assertOk()->getContent();
        $this->assertStringContainsString('data-schedule-delete', $show);
        $this->assertStringContainsString("onsubmit=\"return confirm('Delete this schedule?", $show);
    }

    public function test_a_script_task_is_accepted_once_its_hash_is_approved(): void
    {
        $group = $this->makeGroup([$this->deviceWithState('LAB-PC-001')->id]);
        $script = 'Get-Date';
        \App\Models\ControlPlaneSetting::query()->updateOrCreate(['key' => 'scripts.allowed_sha256'], ['value' => ['value' => [hash('sha256', $script)]]]);

        $this->post(route('admin.protection.schedules.store'), $this->form($group->id, ['task_inventory' => null, 'task_script' => $script, 'task_script_timeout' => '120', 'task_script_run_as' => 'elevated']))->assertSessionHasNoErrors();

        $task = MaintenanceSchedule::query()->firstOrFail()->tasks[0];
        $this->assertSame('script', $task['type']);
        $this->assertSame(120, $task['timeout_seconds']);
        $this->assertSame('elevated', $task['run_as']);
    }

    public function test_the_preview_lists_the_next_windows_without_saving(): void
    {
        $group = $this->makeGroup([$this->deviceWithState('LAB-PC-001')->id]);

        $response = $this->from(route('admin.protection.schedules.create'))->post(route('admin.protection.schedules.preview'), $this->form($group->id));

        $response->assertRedirect(route('admin.protection.schedules.create'));
        $rows = session('protection_preview');
        $this->assertCount(5, $rows);
        $this->assertSame('2026-11-27T17:00:00Z', $rows[0]['starts_at']);
        $this->assertSame('2026-11-27T19:00:00Z', $rows[0]['ends_at']);
        $this->assertSame(0, MaintenanceSchedule::query()->count());

        $this->withSession(['protection_preview' => $rows])->get(route('admin.protection.schedules.create'))->assertOk()->assertSee('data-schedule-preview', false)->assertSee('The next 5 windows');
    }

    public function test_the_preview_also_works_from_the_edit_form_which_spoofs_put(): void
    {
        $group = $this->makeGroup([$this->deviceWithState('LAB-PC-001')->id]);
        $schedule = $this->makeSchedule($group->id);

        $this->from(route('admin.protection.schedules.edit', $schedule->id))->put(route('admin.protection.schedules.preview'), $this->form($group->id))
            ->assertRedirect(route('admin.protection.schedules.edit', $schedule->id));
        $this->assertCount(5, session('protection_preview'));
    }

    public function test_the_edit_form_is_filled_from_the_schedule_and_saving_changes_it(): void
    {
        $group = $this->makeGroup([$this->deviceWithState('LAB-PC-001')->id], 'Lab 1');
        $schedule = $this->makeSchedule($group->id, $this->manager->id);

        $this->get(route('admin.protection.schedules.edit', $schedule->id))->assertOk()
            ->assertSee('value="Friday refresh"', false)
            ->assertSee('value="19:00"', false)
            ->assertSee('value="Europe/Nicosia"', false);

        $this->put(route('admin.protection.schedules.update', $schedule->id), $this->form($group->id, ['name' => 'Saturday morning', 'weekdays' => ['6'], 'local_start_time' => '07:30', 'duration_minutes' => '180']))->assertRedirect(route('admin.protection.schedules.show', $schedule->id))->assertSessionHasNoErrors();

        $schedule->refresh();
        $this->assertSame('Saturday morning', $schedule->name);
        $this->assertSame([6], $schedule->weekdays);
        $this->assertSame('07:30', $schedule->local_start_time);
        $this->assertSame(180, $schedule->duration_minutes);
        $this->assertFalse($schedule->lock_users);
        $this->assertTrue(AuditLog::query()->where('action', 'protection.schedule.update')->exists());
    }

    public function test_a_schedule_can_be_paused_enabled_and_deleted_and_history_survives_deletion(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $group = $this->makeGroup([$device->id]);
        $schedule = $this->makeSchedule($group->id);
        $execution = MaintenanceExecution::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => null, 'schedule_id' => $schedule->id, 'device_id' => $device->id, 'maintenance_id' => (string) Str::uuid(),
            'window_start' => now()->subDay(), 'window_end' => now()->subDay()->addHours(2), 'status' => 'completed', 'phase' => 'completed',
        ]);

        $this->from(route('admin.protection.schedules'))->post(route('admin.protection.schedules.toggle', $schedule->id))->assertRedirect(route('admin.protection.schedules'));
        $this->assertFalse($schedule->refresh()->enabled);
        $this->assertNull($schedule->next_run_at);
        $this->get(route('admin.protection.schedules'))->assertOk()->assertSee('paused')->assertSee('Enable');

        $this->post(route('admin.protection.schedules.toggle', $schedule->id));
        $this->assertTrue($schedule->refresh()->enabled);
        $this->assertNotNull($schedule->next_run_at);

        $this->delete(route('admin.protection.schedules.destroy', $schedule->id))->assertRedirect(route('admin.protection.schedules'));
        $this->assertSame(0, MaintenanceSchedule::query()->count());
        $this->assertSame(1, MaintenanceExecution::query()->whereKey($execution->id)->count(), 'the run history is kept');
        $this->assertTrue(AuditLog::query()->where('action', 'protection.schedule.delete')->exists());
    }

    public function test_a_finished_one_time_schedule_can_be_enabled_but_the_list_says_it_has_no_further_run(): void
    {
        $group = $this->makeGroup([$this->deviceWithState('LAB-PC-001')->id]);
        $schedule = $this->makeSchedule($group->id, null, ['recurrence_type' => 'once', 'weekdays' => null, 'start_date' => '2026-12-05', 'local_start_time' => '10:00']);
        $schedule->forceFill(['enabled' => false, 'start_date' => '2026-01-01', 'next_run_at' => null])->save();

        $this->from(route('admin.protection.schedules'))->post(route('admin.protection.schedules.toggle', $schedule->id))->assertRedirect(route('admin.protection.schedules'));

        // The service lets it be enabled (editing a schedule that ran its course is allowed) but it has nothing left to run.
        $this->assertTrue($schedule->refresh()->enabled);
        $this->assertNull($schedule->next_run_at);
        $this->get(route('admin.protection.schedules'))->assertOk()->assertSee('no further run');
    }

    public function test_the_list_flags_a_schedule_whose_window_the_scheduler_did_not_open(): void
    {
        $group = $this->makeGroup([$this->deviceWithState('LAB-PC-001')->id]);
        $schedule = $this->makeSchedule($group->id);
        $schedule->forceFill(['next_run_at' => now()->subHour()])->save();

        $this->get(route('admin.protection.schedules'))->assertOk()->assertSee('overdue: is the scheduler running?')->assertSee('data-scheduler-notice', false)->assertSee('php artisan schedule:run');
        $this->get(route('admin.protection.schedules.show', $schedule->id))->assertOk()->assertSee('overdue: is the scheduler running?');
    }

    public function test_the_run_history_lists_executions_with_the_reason_a_run_was_skipped(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $group = $this->makeGroup([$device->id]);
        $schedule = $this->makeSchedule($group->id);
        foreach ([['completed', null], ['skipped', 'blackout'], ['failed', 'dispatch_failed']] as $i => [$status, $outcome]) {
            MaintenanceExecution::query()->create([
                'id' => (string) Str::uuid(), 'schedule_id' => $schedule->id, 'device_id' => $device->id, 'maintenance_id' => (string) Str::uuid(),
                'window_start' => now()->subDays($i + 1), 'window_end' => now()->subDays($i + 1)->addHours(2), 'status' => $status, 'outcome' => $outcome,
            ]);
        }

        $page = $this->get(route('admin.protection.schedules', ['tab' => 'history']))->assertOk()->assertSee('Blocked by a blackout period.')->assertSee('LAB-PC-001')->getContent();
        $this->assertSame(3, substr_count($page, 'data-execution-row='));

        $filtered = $this->get(route('admin.protection.schedules', ['tab' => 'history', 'status' => 'skipped']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($filtered, 'data-execution-row='));
        $this->get(route('admin.protection.schedules.show', ['scheduleId' => $schedule->id, 'status' => 'failed']))->assertOk()->assertSee('The server could not dispatch the maintenance command.');
    }

    public function test_history_and_lists_show_real_empty_states(): void
    {
        $this->get(route('admin.protection.schedules'))->assertOk()->assertSee('No maintenance schedule exists yet')->assertSee('data-empty-state', false);
        $this->get(route('admin.protection.schedules', ['tab' => 'history']))->assertOk()->assertSee('No maintenance run recorded');
        $this->get(route('admin.protection.schedules', ['tab' => 'blackouts']))->assertOk()->assertSee('No blackout period exists');
    }

    public function test_blackout_periods_are_created_in_the_chosen_time_zone_edited_and_deleted(): void
    {
        $group = $this->makeGroup([$this->deviceWithState('LAB-PC-001')->id], 'Lab 1');

        $this->post(route('admin.protection.blackouts.store'), [
            'name' => 'Exam week', 'starts_at' => '2026-12-07T08:00', 'ends_at' => '2026-12-11T18:00', 'timezone' => 'Europe/Nicosia',
            'target_type' => 'group', 'target_group_id' => $group->id, 'reason' => 'Final exams', 'enabled' => '1',
        ])->assertRedirect(route('admin.protection.schedules', ['tab' => 'blackouts']))->assertSessionHasNoErrors();

        $blackout = ProtectionBlackoutPeriod::query()->firstOrFail();
        $this->assertSame('Exam week', $blackout->name);
        $this->assertSame('2026-12-07T06:00:00Z', ProtectionTime::iso($blackout->starts_at), '08:00 in Nicosia is 06:00Z');
        $this->assertSame('2026-12-11T16:00:00Z', ProtectionTime::iso($blackout->ends_at));
        $this->assertSame($group->id, $blackout->target_id);
        $this->assertTrue($blackout->enabled);
        $this->assertTrue(AuditLog::query()->where('action', 'protection.blackout.create')->exists());

        $this->get(route('admin.protection.schedules', ['tab' => 'blackouts']))->assertOk()->assertSee('Exam week')->assertSee('Final exams')->assertSee($group->name);

        $this->put(route('admin.protection.blackouts.update', $blackout->id), [
            'name' => 'Exam week (extended)', 'starts_at' => '2026-12-07T08:00', 'ends_at' => '2026-12-12T18:00', 'timezone' => 'Europe/Nicosia', 'target_type' => 'all', 'reason' => '', 'enabled' => null,
        ])->assertSessionHasNoErrors();
        $blackout->refresh();
        $this->assertSame('Exam week (extended)', $blackout->name);
        $this->assertSame('all', $blackout->target_type);
        $this->assertFalse($blackout->enabled);

        $this->delete(route('admin.protection.blackouts.destroy', $blackout->id))->assertRedirect(route('admin.protection.schedules', ['tab' => 'blackouts']));
        $this->assertSame(0, ProtectionBlackoutPeriod::query()->count());
    }

    public function test_an_active_blackout_is_marked_and_invalid_ones_are_refused(): void
    {
        $this->post(route('admin.protection.blackouts.store'), [
            'name' => 'Right now', 'starts_at' => now()->subHour()->format('Y-m-d\TH:i'), 'ends_at' => now()->addHour()->format('Y-m-d\TH:i'),
            'timezone' => (string) config('app.timezone'), 'target_type' => 'all', 'enabled' => '1',
        ])->assertSessionHasNoErrors();
        $this->get(route('admin.protection.schedules', ['tab' => 'blackouts']))->assertOk()->assertSee('active now');
        $this->get(route('admin.protection.schedules', ['tab' => 'blackouts', 'active' => '0']))->assertOk()->assertSee('No blackout matches this filter');

        $this->from(route('admin.protection.schedules', ['tab' => 'blackouts']))->post(route('admin.protection.blackouts.store'), [
            'name' => 'Backwards', 'starts_at' => '2026-12-10T10:00', 'ends_at' => '2026-12-09T10:00', 'timezone' => 'Europe/Nicosia', 'target_type' => 'all', 'enabled' => '1',
        ])->assertRedirect(route('admin.protection.schedules', ['tab' => 'blackouts']));
        $this->assertArrayHasKey('ends_at', session('protection_error')['errors']);

        // An unknown time zone is refused, not stored as UTC (GUI test).
        $this->from(route('admin.protection.schedules', ['tab' => 'blackouts']))->post(route('admin.protection.blackouts.store'), [
            'name' => 'Bad zone', 'starts_at' => '2026-12-20T10:00', 'ends_at' => '2026-12-21T10:00', 'timezone' => 'Bad/Zone', 'target_type' => 'all', 'enabled' => '1',
        ])->assertRedirect(route('admin.protection.schedules', ['tab' => 'blackouts']));
        $this->assertArrayHasKey('timezone', session('protection_error')['errors']);
        $this->assertSame(1, ProtectionBlackoutPeriod::query()->count());
    }

    public function test_viewers_see_the_schedules_but_none_of_the_controls_and_cannot_change_anything(): void
    {
        $group = $this->makeGroup([$this->deviceWithState('LAB-PC-001')->id]);
        $schedule = $this->makeSchedule($group->id);

        $this->actingAs($this->makeUser(['protection.view']));
        $html = $this->get(route('admin.protection.schedules'))->assertOk()->assertSee('Friday refresh')->getContent();
        $this->assertStringNotContainsString('Create schedule', $html);
        $this->assertStringNotContainsString('>Pause<', $html);
        $this->assertStringNotContainsString('>Delete<', $html);
        $this->get(route('admin.protection.schedules', ['tab' => 'blackouts']))->assertOk()->assertDontSee('Add a blackout period');
        $this->get(route('admin.protection.schedules', ['tab' => 'now']))->assertOk()->assertSee('needs the protection.manage permission');

        $this->post(route('admin.protection.schedules.store'), $this->form($group->id))->assertForbidden();
        $this->put(route('admin.protection.schedules.update', $schedule->id), $this->form($group->id))->assertForbidden();
        $this->post(route('admin.protection.schedules.toggle', $schedule->id))->assertForbidden();
        $this->delete(route('admin.protection.schedules.destroy', $schedule->id))->assertForbidden();
        $this->post(route('admin.protection.blackouts.store'), ['name' => 'x'])->assertForbidden();
        $this->assertSame(1, MaintenanceSchedule::query()->count());
    }

    public function test_the_run_maintenance_now_tab_starts_the_review_with_the_chosen_targets(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $group = $this->makeGroup([$device->id], 'Lab 1');

        $this->get(route('admin.protection.schedules', ['tab' => 'now']))->assertOk()->assertSee('Continue to tasks and review')->assertSee('name="op" value="maintenance_now"', false);

        $response = $this->post(route('admin.protection.actions.start'), ['op' => 'maintenance_now', 'scope' => 'group', 'group_id' => $group->id]);
        $response->assertRedirect();
        $this->assertStringContainsString('/admin/protection/actions/review/', (string) $response->headers->get('Location'));
    }
}
