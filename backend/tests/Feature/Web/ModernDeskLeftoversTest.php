<?php

namespace Tests\Feature\Web;

use App\Models\Remote\RemoteSession;
use App\Services\Automation\WorkflowService;
use App\Services\Automation\WorkflowTemplates;
use App\Services\Protection\Maintenance\MaintenanceScheduleService;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Modern view, the last pages that had no layout of their own: the AI helpers console, the legacy shelf, the workflow editor and one workflow,
 * the schedule form, the schedule card and the drive bay, the network settings split view and the remote support note. Each page keeps its
 * forms, routes and field names and has no untranslated text.
 */
class ModernDeskLeftoversTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function en(string $url): string
    {
        return (string) $this->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
    }

    /** Every visible English text of the page has a Turkish entry. */
    private function assertTurkishComplete(string $url): void
    {
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($this->en($url), 'tr', ['gbit', 'mbit'])), $url);
    }

    /** The words this page's modern block adds have a Turkish entry (the rest of the page is checked by its own tests). */
    private function assertTurkishFor(string $url, array $strings): void
    {
        $untranslated = app(UiTextLocalizer::class)->untranslated($this->en($url), 'tr', ['gbit', 'mbit']);
        $this->assertSame([], array_values(array_intersect($strings, $untranslated)), $url);
    }

    public function test_the_ai_page_is_a_console_with_the_same_forms(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = $this->en(route('admin.automation.ai'));

        $this->assertStringContainsString('data-mu-desk="automation-ai"', $html);
        $this->assertStringContainsString('data-al-pick', $html);
        $this->assertStringContainsString('data-al-forms', $html);
        foreach (['summarise-device', 'explain-patch-run', 'explain-run', 'ticket-reply', 'suggest-workflow'] as $feature) {
            $this->assertStringContainsString('action="'.route('admin.automation.ai.run', $feature).'"', $html);
            $this->assertStringContainsString('data-pick="'.$feature.'"', $html);
        }
        $this->assertStringContainsString('name="goal"', $html);
        $this->assertStringContainsString('data-ai-status', $html);
        $this->assertTurkishComplete(route('admin.automation.ai'));
    }

    public function test_the_legacy_page_is_tiles_and_a_shelf(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = $this->en(route('admin.automation.legacy'));

        $this->assertStringContainsString('data-mu-desk="automation-legacy"', $html);
        $this->assertStringContainsString('class="al-tile al-glass" href="'.route('admin.intelligence.health').'"', $html);
        $this->assertStringContainsString('href="'.route('admin.intelligence.autonomous.simulate').'"', $html);
        $this->assertStringContainsString('data-legacy-links', $html); // the classic list stays underneath
        $this->assertTurkishComplete(route('admin.automation.legacy'));
    }

    public function test_the_workflow_editor_draws_the_flow_and_keeps_the_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = $this->en(route('admin.automation.workflows.create'));

        $this->assertStringContainsString('data-mu-desk="automation-editor"', $html);
        $this->assertStringContainsString('data-al-flow', $html);
        $this->assertStringContainsString('data-source="[data-workflow-definition]"', $html);
        $this->assertStringContainsString('action="'.route('admin.automation.workflows.store').'"', $html);
        $this->assertStringContainsString('name="definition"', $html);
        $this->assertStringContainsString('name="template"', $html);
        $this->assertStringContainsString('data-action-reference', $html);
        $this->assertStringContainsString('data-al-action="notify"', $html);
        $this->assertTurkishComplete(route('admin.automation.workflows.create'));
    }

    public function test_one_workflow_is_a_recipe_with_its_forms_and_runs(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin);
        $svc = app(WorkflowService::class);
        $wf = $svc->createDraft(WorkflowTemplates::definition('protected_maintenance'), $admin, 'template', 'protected_maintenance');
        $svc->start($wf, 'manual', null, [], $admin, true);

        $url = route('admin.automation.workflows.show', $wf->id);
        $html = $this->en($url);

        $this->assertStringContainsString('data-mu-desk="automation-workflow"', $html);
        $this->assertStringContainsString('data-al-flow', $html);
        $this->assertStringContainsString('data-source="textarea[name=definition]"', $html);
        $this->assertStringContainsString('action="'.route('admin.automation.workflows.publish', $wf->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.automation.workflows.dry-run', $wf->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.automation.workflows.update', $wf->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.automation.workflows.archive', $wf->id).'"', $html);
        $this->assertStringContainsString('data-target-preview', $html);
        $this->assertStringContainsString('data-workflow-runs-mu', $html);
        $this->assertStringContainsString('data-workflow-runs', $html); // the classic card stays underneath
        $this->assertTurkishComplete($url);
    }

    public function test_the_schedule_form_has_a_window_planner_and_every_field(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = $this->en(route('admin.protection.schedules.create'));

        $this->assertStringContainsString('data-ps-view', $html);
        $this->assertStringContainsString('data-ps-cal', $html);
        $this->assertStringContainsString('action="'.route('admin.protection.schedules.store').'"', $html);
        $this->assertStringContainsString('formaction="'.route('admin.protection.schedules.preview').'"', $html);
        foreach (['name', 'description', 'enabled', 'target_type', 'target_group_id', 'target_device', 'recurrence_type', 'recurrence_interval', 'start_date', 'end_date', 'local_start_time', 'timezone', 'duration_minutes', 'day_of_month', 'weekdays[]', 'restart_delay_seconds', 'max_concurrency', 'require_no_users', 'notify_title', 'notify_message', 'task_script', 'task_inventory', 'task_continue_on_error'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html, $field);
        }
        $this->assertTurkishComplete(route('admin.protection.schedules.create'));
    }

    public function test_the_schedule_card_and_edit_form_render_for_a_saved_schedule(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin);
        $schedule = app(MaintenanceScheduleService::class)->create([
            'name' => 'Weekend refresh', 'description' => null, 'enabled' => true, 'target_type' => 'all', 'target_id' => null, 'recurrence_type' => 'weekly', 'recurrence_interval' => 1,
            'weekdays' => [6, 7], 'day_of_month' => null, 'start_date' => now()->addDay()->format('Y-m-d'), 'end_date' => null, 'local_start_time' => '23:30', 'timezone' => 'Europe/Nicosia',
            'duration_minutes' => 180, 'tasks' => [['type' => 'inventory', 'continue_on_error' => false]], 'require_no_users' => true, 'lock_users' => false, 'on_failure' => 'refreeze',
            'restart_delay_seconds' => 60, 'notify' => null, 'max_concurrency' => 5,
        ], $admin->id);

        $show = $this->en(route('admin.protection.schedules.show', ['scheduleId' => $schedule->id]));
        $this->assertStringContainsString('data-mu-desk="protection-schedule"', $show);
        $this->assertStringContainsString('psd-dial', $show);
        $this->assertStringContainsString('action="'.route('admin.protection.schedules.toggle', ['scheduleId' => $schedule->id]).'"', $show);
        $this->assertStringContainsString('data-schedule-delete', $show);
        $this->assertStringContainsString('name="status"', $show);
        $this->assertTurkishFor(route('admin.protection.schedules.show', ['scheduleId' => $schedule->id]), ['When', 'window', 'Target', 'Last run', 'Tasks', 'Options', 'restart delay', 'devices at once', 'Lock users', 'not requested', 'only when nobody is signed in']);

        $edit = $this->en(route('admin.protection.schedules.edit', ['scheduleId' => $schedule->id]));
        $this->assertStringContainsString('data-ps-view', $edit);
        $this->assertStringContainsString('action="'.route('admin.protection.schedules.update', ['scheduleId' => $schedule->id]).'"', $edit);
        $this->assertStringContainsString('value="Weekend refresh"', $edit);
        $this->assertTurkishFor(route('admin.protection.schedules.edit', ['scheduleId' => $schedule->id]), ['Maintenance window', 'First windows', 'Previous month', 'Next month', 'No window opens with these settings yet.']);
    }

    public function test_the_drive_bay_keeps_the_filters_and_the_bulk_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = $this->en(route('admin.protection.volumes'));

        $this->assertStringContainsString('data-vol-bay', $html);
        $this->assertStringContainsString('data-vol-filter', $html);
        $this->assertStringContainsString('data-mu-desk="protection-admin"', $html);
        foreach (['search', 'volume', 'status', 'group_id', 'protected_current', 'protected_next', 'overlay_status', 'driver_state'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html, $field);
        }
        $this->assertTurkishComplete(route('admin.protection.volumes'));
    }

    public function test_the_network_settings_are_a_split_view_with_the_same_forms(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = $this->en(route('admin.network.settings'));

        $this->assertStringContainsString('data-nts-menu', $html);
        foreach (['snmp', 'oui', 'integrations'] as $pane) {
            $this->assertStringContainsString('data-nts-pane="'.$pane.'"', $html);
            $this->assertStringContainsString('data-nts-pick="'.$pane.'"', $html);
        }
        $this->assertStringContainsString('action="'.route('admin.network.credentials.store').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.network.oui.import').'"', $html);
        foreach (['name', 'version', 'community', 'user', 'auth_protocol', 'auth_secret', 'priv_protocol', 'priv_secret', 'context'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html, $field);
        }
        $this->assertTurkishComplete(route('admin.network.settings'));
    }

    public function test_the_remote_note_is_collapsible_and_the_info_alert_is_hidden_in_modern(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice(['hostname' => 'LAB1-PC01']);
        $session = RemoteSession::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'provider' => 'GUACAMOLE', 'method' => 'RDP', 'reason' => 'FIX', 'policy_mode' => 'consent_required', 'unattended' => false, 'consent_result' => 'pending', 'status' => 'awaiting_approval', 'max_minutes' => 60]);

        $html = $this->en(route('admin.remote.sessions.show', ['id' => $session->id]));

        $this->assertStringContainsString('data-mu-remote-note', $html);
        $this->assertStringContainsString('<div data-rm-info>', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-rm-info] { display: none !important; }', $html);
        $this->assertStringContainsString('action="'.route('admin.remote.sessions.approve', ['id' => $session->id]).'"', $html);
        $this->assertTurkishComplete(route('admin.remote.sessions.show', ['id' => $session->id]));
    }
}
