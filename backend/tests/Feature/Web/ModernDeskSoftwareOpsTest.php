<?php

namespace Tests\Feature\Web;

use App\Models\AgentRelease;
use App\Models\ControlPlaneSetting;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Patch\PatchDeviceScan;
use App\Models\Patch\PatchRing;
use App\Models\Patch\PatchRun;
use App\Models\Patch\PatchRunDevice;
use App\Models\Patch\PatchUpdate;
use App\Services\Patch\PatchResultIngestor;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Software and updates > operations apps: Jobs, Job detail, Updates (overview, list, rings, runs, run, PC) and Agent delivery. */
class ModernDeskSoftwareOpsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function page(string $url, string $locale = 'en'): string
    {
        return (string) $this->withSession(['locale' => $locale])->get($url)->assertOk()->getContent();
    }

    /** @return list<string> */
    private function untranslated(string $url): array
    {
        return array_values(app(UiTextLocalizer::class)->untranslated($this->page($url, 'en'), 'tr'));
    }

    private function job(string $type = 'install_package', string $status = 'completed', ?Device $device = null): DmsJob
    {
        $device ??= $this->makeDevice();

        return DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => $type, 'status' => $status, 'priority' => 120,
            'target_type' => 'device', 'target_id' => $device->id, 'payload' => ['winget_id' => 'Vendor.App']]);
    }

    public function test_jobs_is_a_run_timeline_with_the_dispatch_sheet_and_the_same_forms(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $job = $this->job();
        $this->job('run_command', 'failed');

        $html = $this->page(route('admin.jobs'));

        $this->assertStringContainsString('mu-only ops-app ops-jobs', $html);
        $this->assertSame(2, preg_match_all('/<li class="ops-job"/', $html));
        $this->assertStringContainsString('href="'.route('admin.jobs.show', $job->id).'"', $html);
        // Re-run keeps its route, CSRF token and confirmation.
        $this->assertStringContainsString('action="'.route('admin.jobs.rerun', $job->id).'"', $html);
        $this->assertStringContainsString("confirm('Re-run this job with the same payload and target?')", $html);
        // The two Archive and clear forms keep their confirmations.
        $this->assertStringContainsString("confirm('Store snapshot and clear completed jobs?')", $html);
        $this->assertStringContainsString('name="scope" value="all"', $html);
        // The dispatch sheet is the classic Queue New Job form: same route, same fields, same password boxes.
        $this->assertStringContainsString('data-ops-compose', $html);
        $this->assertStringContainsString('action="'.route('admin.jobs.create').'"', $html);
        foreach (['job_type', 'target_type', 'target_id', 'priority', 'stagger_seconds', 'payload_json', 'run_as', 'timeout_seconds', 'approval_reason'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html, $field);
        }
        $this->assertStringContainsString('name="confirm_password"', $html);
        // The status filter is a set of links and the classic pieces stay underneath, hidden in this view.
        $this->assertStringContainsString('href="'.route('admin.jobs', ['status' => 'failed']).'"', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-ops-classic] { display: none !important; }', $html);
        $this->assertStringContainsString('id="jobs-table-body"', $html);
        $this->assertStringContainsString('id="ops-jobs-q"', $html);
    }

    public function test_jobs_empty_state_and_filter(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = $this->page(route('admin.jobs'));
        $this->assertStringContainsString('No jobs have been queued yet.', $html);
        $this->assertStringContainsString('data-ops-compose-open', $html);

        $this->job('install_msi', 'failed');
        $html = $this->page(route('admin.jobs', ['status' => 'pending']));
        $this->assertStringContainsString('No jobs match this filter.', $html);
        $this->assertStringContainsString('class="is-on"', $html);
    }

    public function test_job_detail_is_one_object_view_with_an_action_dock(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice(['hostname' => 'OPS-PC-1']);
        $job = $this->job('install_package', 'failed', $device);
        $run = JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'failed',
            'attempt_count' => 1, 'last_error' => 'boom', 'result_payload' => ['error' => 'boom']]);

        $html = $this->page(route('admin.jobs.show', $job->id));

        $this->assertStringContainsString('mu-only ops-app ops-jd', $html);
        $this->assertStringContainsString('data-mu-desk="ops-job-detail"', $html);
        $this->assertStringContainsString('class="ops-dock mu-lg"', $html);
        $this->assertStringContainsString('action="'.route('admin.jobs.rerun', $job->id).'"', $html);
        $this->assertStringContainsString('href="#run-'.$run->id.'"', $html);
        $this->assertStringContainsString('id="run-'.$run->id.'"', $html);
        // The run log keeps its own re-run form and failure details.
        $this->assertStringContainsString('action="'.route('admin.job-runs.rerun', $run->id).'"', $html);
        $this->assertStringContainsString('Failure Diagnostics', $html);
    }

    public function test_a_privileged_command_keeps_its_password_confirmed_decision_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice();
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'run_command', 'status' => \App\Services\Jobs\PrivilegedJobApproval::STATUS, 'priority' => 100,
            'target_type' => 'device', 'target_id' => $device->id, 'payload' => ['script' => 'Get-Date']]);

        $html = $this->page(route('admin.jobs.show', $job->id));

        $this->assertStringContainsString('data-job-decide', $html);
        $this->assertStringContainsString('action="'.route('admin.jobs.approval.decide', $job->id).'"', $html);
        $this->assertStringContainsString('name="confirm_password"', $html);
        $this->assertStringContainsString('name="decision" value="reject"', $html);
    }

    public function test_updates_overview_is_a_readiness_board_that_keeps_the_classic_counts(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice(['hostname' => 'OPS-PC-2']);
        app(PatchResultIngestor::class)->ingestScan($device, ['pending' => [['update_id' => 'u1', 'kb' => ['KB1'], 'title' => 'Update KB1', 'classification' => 'security', 'severity' => 'critical', 'size_bytes' => 100, 'reboot_behavior' => 'can_request', 'release_date' => now()->subDays(3)->toIso8601String()]], 'reboot_required' => false, 'frozen_session' => false, 'protection_state' => 'unprotected', 'history' => []]);

        $html = $this->page(route('admin.patch.index'));

        $this->assertStringContainsString('data-mu-desk="ops-patch-index"', $html);
        $this->assertStringContainsString('class="ops-gauge"', $html);
        $this->assertStringContainsString('Critical updates are missing', $html);
        $this->assertStringContainsString('href="'.route('admin.patch.devices.show', ['deviceId' => $device->id]).'"', $html);
        $this->assertStringContainsString('data-count="critical"', $html);
        $this->assertStringContainsString('data-ops-patchbar', $html);
        foreach (['admin.patch.index', 'admin.patch.updates', 'admin.patch.rings', 'admin.patch.runs'] as $route) {
            $this->assertStringContainsString('href="'.route($route).'"', $html);
        }
    }

    public function test_the_updates_list_keeps_approve_and_decline_on_each_update(): void
    {
        $user = $this->makeUser(['patch.view', 'patch.approve']);
        $this->actingAs($user);
        $device = $this->makeDevice();
        app(PatchResultIngestor::class)->ingestScan($device, ['pending' => [['update_id' => 'a', 'kb' => ['KB777'], 'title' => 'Update KB777', 'classification' => 'security', 'severity' => 'important', 'size_bytes' => 100, 'reboot_behavior' => 'can_request', 'release_date' => now()->subDays(3)->toIso8601String()]], 'reboot_required' => false, 'frozen_session' => false, 'protection_state' => 'unprotected', 'history' => []]);
        $update = PatchUpdate::query()->firstOrFail();

        $html = $this->page(route('admin.patch.updates'));

        $this->assertStringContainsString('data-ops-triage', $html);
        $this->assertStringContainsString('data-sev="important"', $html);
        $this->assertStringContainsString('class="mu-only ops-spine"', $html);
        $this->assertStringContainsString('action="'.route('admin.patch.updates.decide', ['updateId' => $update->id]).'"', $html);
        $this->assertStringContainsString('name="ring_id"', $html);
        $this->assertStringContainsString('name="decision" value="approved"', $html);
        $this->assertStringContainsString('name="decision" value="declined"', $html);
    }

    public function test_rings_are_concentric_and_every_ring_keeps_its_form_and_delete_confirmation(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $pilot = PatchRing::query()->create(['id' => (string) Str::uuid(), 'name' => 'Pilot', 'kind' => 'pilot', 'sort_order' => 1, 'requires_approval' => true]);
        $broad = PatchRing::query()->create(['id' => (string) Str::uuid(), 'name' => 'Everyone', 'kind' => 'broad', 'sort_order' => 2, 'requires_approval' => false]);

        $html = $this->page(route('admin.patch.rings'));

        $this->assertStringContainsString('data-mu-desk="ops-rings"', $html);
        $this->assertSame(2, substr_count($html, 'class="ops-orbit__arc'));
        $this->assertStringContainsString('data-ops-ring-go="'.$pilot->id.'"', $html);
        $this->assertStringContainsString('data-ring-id="'.$broad->id.'"', $html);
        $this->assertStringContainsString('action="'.route('admin.patch.rings.update', ['ringId' => $pilot->id]).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.patch.rings.store').'"', $html);
        $this->assertStringContainsString("confirm('Delete this ring?')", $html);
        foreach (['name', 'kind', 'device_group_id', 'quality_deferral_days', 'feature_deferral_days', 'requires_approval', 'pause_updates', 'auto_enabled'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html, $field);
        }
    }

    public function test_patch_runs_schedule_sheet_keeps_the_password_confirmation_and_runs_are_lanes(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $run = PatchRun::query()->create(['id' => (string) Str::uuid(), 'name' => 'Pilot run', 'status' => 'awaiting_approval', 'window_start' => now()->addHour(), 'window_end' => now()->addHours(3), 'touches_protected' => true]);

        $html = $this->page(route('admin.patch.runs'));

        $this->assertStringContainsString('data-mu-desk="ops-patch-runs"', $html);
        $this->assertStringContainsString('data-ops-compose', $html);
        $this->assertStringContainsString('action="'.route('admin.patch.runs.store').'"', $html);
        $this->assertStringContainsString('name="confirm_password"', $html);
        $this->assertStringContainsString('data-state="awaiting_approval"', $html);
        $this->assertStringContainsString('href="'.route('admin.patch.runs.show', ['runId' => $run->id]).'"', $html);
    }

    public function test_a_patch_run_shows_a_pipeline_per_pc_and_keeps_approve_reject_cancel(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice(['hostname' => 'OPS-PC-3']);
        $run = PatchRun::query()->create(['id' => (string) Str::uuid(), 'name' => 'Held run', 'status' => 'awaiting_approval', 'window_start' => now()->addHour(), 'window_end' => now()->addHours(3), 'touches_protected' => true]);
        PatchRunDevice::query()->create(['id' => (string) Str::uuid(), 'run_id' => $run->id, 'device_id' => $device->id, 'protected' => true, 'state' => 'attention']);

        $html = $this->page(route('admin.patch.runs.show', ['runId' => $run->id]));

        $this->assertStringContainsString('data-mu-desk="ops-patch-run"', $html);
        $this->assertSame(9, substr_count($html, '<i class="is-done"></i>') + substr_count($html, '<i class="is-now"></i>') + substr_count($html, '<i class=""></i>'));
        $this->assertStringContainsString('action="'.route('admin.patch.runs.approve', ['runId' => $run->id]).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.patch.runs.reject', ['runId' => $run->id]).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.patch.runs.cancel', ['runId' => $run->id]).'"', $html);
        $this->assertStringContainsString('name="confirm_password"', $html);
        $this->assertStringContainsString('data-attention-actions', $html);
    }

    public function test_the_pc_update_card_keeps_the_scan_button(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice(['hostname' => 'OPS-PC-4']);
        PatchDeviceScan::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'scanned_at' => now(), 'missing_total' => 2, 'missing_critical' => 1, 'missing_important' => 1]);

        $html = $this->page(route('admin.patch.devices.show', ['deviceId' => $device->id]));

        $this->assertStringContainsString('data-mu-desk="ops-patch-device"', $html);
        $this->assertStringContainsString('action="'.route('admin.patch.devices.scan', ['deviceId' => $device->id]).'"', $html);
        $this->assertStringContainsString('Missing critical updates', $html);
    }

    public function test_agent_delivery_is_a_release_shelf_with_activate_and_delete_forms(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $active = AgentRelease::query()->create(['id' => (string) Str::uuid(), 'version' => '1.15.12', 'platform' => 'windows-x64', 'file_name' => 'agent-1.15.12.zip', 'storage_path' => 'a/1', 'size_bytes' => 48000000, 'sha256' => str_repeat('a', 64), 'is_active' => true, 'signed_thumbprint' => 'ABCDEF']);
        $other = AgentRelease::query()->create(['id' => (string) Str::uuid(), 'version' => '1.15.11', 'platform' => 'windows-x64', 'file_name' => 'agent-1.15.11.zip', 'storage_path' => 'a/2', 'size_bytes' => 47000000, 'sha256' => str_repeat('b', 64), 'is_active' => false]);

        $html = $this->page(route('admin.agent'));

        $this->assertStringContainsString('data-mu-desk="ops-agent"', $html);
        $this->assertStringContainsString('data-ops-active', $html);
        $this->assertStringContainsString('data-release="'.$active->id.'"', $html);
        $this->assertStringContainsString('data-release="'.$other->id.'"', $html);
        // Only the inactive release can be made active or deleted, with the same routes and the same confirmation.
        $this->assertStringContainsString('action="'.route('admin.agent.releases.activate', $other->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.agent.releases.delete', $other->id).'"', $html);
        $this->assertStringNotContainsString('action="'.route('admin.agent.releases.activate', $active->id).'"', $html);
        $this->assertStringContainsString("confirm('Delete this release permanently?')", $html);
        // The classic workbench (tabs and forms) stays and the shelf buttons press its tabs.
        $this->assertStringContainsString('data-agent-tab="build"', $html);
        $this->assertStringContainsString('data-ops-tab="deploy"', $html);
        $this->assertStringContainsString('action="'.route('admin.agent.push-update').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.agent.releases.autobuild').'"', $html);
    }

    public function test_every_page_is_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice(['hostname' => 'OPS-PC-5']);
        $job = $this->job('install_package', 'failed', $device);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'failed', 'attempt_count' => 1, 'last_error' => 'E7']);
        $run = PatchRun::query()->create(['id' => (string) Str::uuid(), 'name' => 'R2D2', 'status' => 'running', 'window_start' => now(), 'window_end' => now()->addHours(2)]);
        PatchRunDevice::query()->create(['id' => (string) Str::uuid(), 'run_id' => $run->id, 'device_id' => $device->id, 'state' => 'installing']);
        PatchRing::query()->create(['id' => (string) Str::uuid(), 'name' => 'Pilot', 'kind' => 'pilot', 'sort_order' => 1, 'requires_approval' => true]);
        PatchDeviceScan::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'scanned_at' => now(), 'missing_total' => 1, 'missing_critical' => 1]);
        AgentRelease::query()->create(['id' => (string) Str::uuid(), 'version' => '1.15.12', 'platform' => 'windows-x64', 'file_name' => 'agent.zip', 'storage_path' => 'a/1', 'size_bytes' => 48000000, 'sha256' => str_repeat('a', 64), 'is_active' => true]);

        $this->job('run_command', 'awaiting_approval', $device);
        $this->job('install_exe', 'running', $device);
        $this->job('install_msi', 'pending', $device);
        ControlPlaneSetting::query()->updateOrCreate(['key' => 'jobs.kill_switch'], ['value' => ['value' => true]]);
        $missing = [];
        $tr = $this->page(route('admin.jobs'), 'tr');
        $this->assertStringContainsString('Görevler', $tr);
        foreach ([
            route('admin.jobs'), route('admin.jobs', ['status' => 'failed']), route('admin.jobs.show', $job->id),
            route('admin.patch.index'), route('admin.patch.updates'), route('admin.patch.rings'), route('admin.patch.runs'),
            route('admin.patch.runs.show', ['runId' => $run->id]), route('admin.patch.devices.show', ['deviceId' => $device->id]), route('admin.agent'),
        ] as $url) {
            $missing = array_merge($missing, $this->untranslated($url));
        }
        $this->assertSame([], array_values(array_unique($missing)));
    }
}
