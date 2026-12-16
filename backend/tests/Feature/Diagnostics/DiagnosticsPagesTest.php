<?php

namespace Tests\Feature\Diagnostics;

use App\Models\Diagnostics\DeviceDiagnosis;
use App\Models\Health\HealthCheckRun;
use App\Services\Diagnostics\DiagnosticsJobs;
use App\Services\Health\HealthCheckSettings;
use App\Services\Setup\GettingStartedGuide;
use App\Support\Navigation\NavContext;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** The device panel, its routes and permissions, the health check page, the Overview line and the Turkish text of all of them. */
class DiagnosticsPagesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function diagnosis(string $deviceId, array $over = []): DeviceDiagnosis
    {
        return DeviceDiagnosis::query()->create($over + ['device_id' => $deviceId, 'status' => 'received', 'trigger' => 'manual', 'requested_at' => now(), 'received_at' => now(),
            'worst' => 'critical', 'report' => [
                'schema' => 'dms.diagnostics.v1', 'agent' => ['version' => '1.14.0', 'outbox_pending' => 0], 'os' => ['caption' => 'Windows 11', 'build' => '26100'],
                'disks' => [['drive' => 'C:', 'total_bytes' => 100 * 1073741824, 'free_bytes' => 2 * 1073741824]],
                'services' => [['name' => 'Spooler', 'display_name' => 'Print Spooler', 'status' => 'stopped', 'start_type' => 'automatic']],
                'events' => [['log' => 'Application', 'source' => 'SideBySide', 'event_id' => 33, 'level' => 'error', 'count' => 4, 'message' => 'for "C:\\x\\stats.exe" Microsoft.VC90.CRT']],
                'agent_log' => [['at' => now()->toIso8601String(), 'level' => 'error', 'message' => 'check-in failed']], 'network' => ['server_host' => 'dms.example.org', 'dns_ok' => true, 'tcp_ok' => false], 'errors' => [['section' => 'events', 'message' => 'denied']],
            ],
            'findings' => \App\Services\Diagnostics\DiagnosticsRules::findings(
                ['now' => now(), 'last_seen_at' => now()->subDays(2), 'agent_version' => '1.12.0', 'active_agent_version' => '1.14.1', 'pc_note' => DiagnosticsJobs::NOTE_TIMEOUT, 'failed_jobs' => ['total' => 2, 'reasons' => [['reason' => 'E_TIMEOUT', 'count' => 2]]], 'disks' => [], 'pending_reboot' => ['patch'], 'protection' => null, 'app_control' => null, 'printing_used' => true, 'printing' => ['failed' => 1, 'refusal' => '']],
                ['schema' => 'dms.diagnostics.v1', 'agent' => ['outbox_pending' => 50, 'signature_bypass' => true], 'os' => ['pending_reboot' => true, 'pending_reboot_reasons' => ['windows_update']], 'disks' => [['drive' => 'C:', 'total_bytes' => 100 * 1073741824, 'free_bytes' => 2 * 1073741824]],
                    'services' => [['name' => 'Spooler', 'display_name' => 'Print Spooler', 'status' => 'stopped', 'start_type' => 'automatic'], ['name' => 'wuauserv', 'status' => 'stopped', 'start_type' => 'disabled'], ['name' => 'DmsX', 'status' => 'stopped', 'start_type' => 'automatic'], ['name' => 'Dnscache', 'status' => 'stopped', 'start_type' => 'automatic']],
                    'network' => ['dns_ok' => true, 'tcp_ok' => false, 'server_host' => 'dms.example.org'],
                    'events' => [
                        ['log' => 'Application', 'source' => 'SideBySide', 'event_id' => 33, 'level' => 'error', 'count' => 4, 'last_at' => now()->toIso8601String(), 'message' => 'for "C:\\x\\stats.exe" Microsoft.VC90.CRT'],
                        ['log' => 'System', 'source' => 'disk', 'event_id' => 7, 'level' => 'error', 'count' => 2, 'message' => 'bad block'],
                        ['log' => 'System', 'source' => 'Service Control Manager', 'event_id' => 7034, 'level' => 'error', 'count' => 2, 'message' => 'The X service terminated unexpectedly'],
                        ['log' => 'Application', 'source' => 'Application Error', 'event_id' => 1000, 'level' => 'error', 'count' => 2, 'message' => 'Faulting application name: a.exe, version'],
                        ['log' => 'Application', 'source' => 'Application Hang', 'event_id' => 1002, 'level' => 'error', 'count' => 2, 'message' => 'x'],
                        ['log' => 'System', 'source' => 'Microsoft-Windows-Kernel-Power', 'event_id' => 41, 'level' => 'critical', 'count' => 1, 'message' => 'x'],
                        ['log' => 'Application', 'source' => 'Odd', 'event_id' => 9, 'level' => 'error', 'count' => 40, 'message' => 'odd'],
                    ],
                    'agent_log' => [['level' => 'error', 'message' => 'check-in failed']], 'errors' => [['section' => 'events', 'message' => 'denied']]]
            ),
        ]);
    }

    public function test_the_panel_shows_findings_first_then_the_folded_details(): void
    {
        $admin = $this->makeSuperAdmin();
        $device = $this->makeDevice();
        $this->diagnosis($device->id);

        $html = $this->actingAs($admin)->get(route('admin.devices.show', ['deviceId' => $device->id]))->assertOk()
            ->assertSee('data-device-diagnosis', false)->assertSee('data-diagnose-button', false)->assertSee('Why is this PC not working?')->getContent();

        $this->assertStringContainsString('data-finding="event_sidebyside"', $html);
        $this->assertLessThan(strpos($html, 'data-diagnosis-raw'), strpos($html, 'data-diagnosis-findings'), 'findings come before the raw sections');
        foreach (['os', 'services', 'disks', 'events', 'agent_log'] as $section) {
            $this->assertStringContainsString('data-raw="'.$section.'"', $html);
        }
        $this->assertMatchesRegularExpression('/<details[^>]*data-diagnosis-raw/', $html);
        $this->assertStringNotContainsString('<details open', $html);
    }

    public function test_the_panel_waits_and_polls_while_the_pc_has_not_answered(): void
    {
        $admin = $this->makeSuperAdmin();
        $device = $this->makeDevice(['agent_version' => '1.14.1']);
        $diagnosis = app(DiagnosticsJobs::class)->request($device, $admin->id);

        $this->actingAs($admin)->get(route('admin.devices.show', ['deviceId' => $device->id]))->assertOk()
            ->assertSee('data-diagnosis-waiting', false)->assertSee('diagnose\/status', false);

        $this->getJson(route('admin.devices.diagnose.status', ['deviceId' => $device->id]))->assertOk()
            ->assertJson(['id' => $diagnosis->id, 'status' => 'requested', 'waiting' => true]);

        $diagnosis->forceFill(['requested_at' => now()->subMinutes(4)])->save();
        $this->getJson(route('admin.devices.diagnose.status', ['deviceId' => $device->id]))->assertJson(['status' => 'timed_out', 'waiting' => false]);
        $this->get(route('admin.devices.show', ['deviceId' => $device->id]))->assertOk()->assertDontSee('data-diagnosis-waiting', false)->assertSee('data-diagnosis-note', false);
    }

    public function test_the_waiting_check_and_the_request_happen_in_one_transaction_and_a_second_click_asks_once(): void
    {
        $device = $this->makeDevice(['agent_version' => '1.14.1']);
        $admin = $this->makeUser(['devices.read', 'devices.diagnose']);
        $levels = [];
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$levels): void {
            if (str_starts_with(strtolower($q->sql), 'insert into "device_diagnoses"')) {
                $levels[] = \Illuminate\Support\Facades\DB::transactionLevel();
            }
        });

        $this->actingAs($admin)->post(route('admin.devices.diagnose', ['deviceId' => $device->id]))->assertRedirect();
        $this->actingAs($admin)->post(route('admin.devices.diagnose', ['deviceId' => $device->id]))->assertRedirect();

        $this->assertSame(1, DeviceDiagnosis::query()->count());
        $this->assertNotEmpty($levels);
        $this->assertGreaterThanOrEqual(1, min($levels), 'the diagnosis is requested inside the lock');
    }

    public function test_requesting_needs_the_diagnose_permission_and_is_audited(): void
    {
        $device = $this->makeDevice(['agent_version' => '1.14.1']);
        $viewer = $this->makeUser(['devices.read']);

        $this->actingAs($viewer)->post(route('admin.devices.diagnose', ['deviceId' => $device->id]))->assertForbidden();
        $this->assertSame(0, DeviceDiagnosis::query()->count());
        $this->get(route('admin.devices.show', ['deviceId' => $device->id]))->assertOk()->assertSee('data-device-diagnosis', false)->assertDontSee('data-diagnose-button', false);
        $this->getJson(route('admin.devices.diagnose.status', ['deviceId' => $device->id]))->assertOk();

        $nobody = $this->makeUser(['groups.read']);
        $this->actingAs($nobody)->getJson(route('admin.devices.diagnose.status', ['deviceId' => $device->id]))->assertForbidden();
        $this->get(route('admin.devices.show', ['deviceId' => $device->id]))->assertForbidden();

        $doctor = $this->makeUser(['devices.read', 'devices.diagnose']);
        $this->actingAs($doctor)->post(route('admin.devices.diagnose', ['deviceId' => $device->id]))->assertRedirect(route('admin.devices.show', ['deviceId' => $device->id]).'#diagnose');
        $this->assertSame(1, DeviceDiagnosis::query()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'device.diagnose.requested', 'entity_id' => $device->id, 'actor_user_id' => $doctor->id]);

        // A second click while the first one waits does not queue another job.
        $this->post(route('admin.devices.diagnose', ['deviceId' => $device->id]));
        $this->assertSame(1, DeviceDiagnosis::query()->count());
    }

    public function test_an_unknown_pc_is_not_found(): void
    {
        $doctor = $this->makeUser(['devices.read', 'devices.diagnose']);
        $this->actingAs($doctor)->post(route('admin.devices.diagnose', ['deviceId' => (string) Str::uuid()]))->assertNotFound();
        $this->getJson(route('admin.devices.diagnose.status', ['deviceId' => (string) Str::uuid()]))->assertNotFound();
    }

    public function test_the_health_page_needs_settings_manage_everywhere(): void
    {
        $user = $this->makeUser(['devices.read']);
        $this->actingAs($user);
        $this->get(route('admin.health-check'))->assertForbidden();
        $this->post(route('admin.health-check.run'))->assertForbidden();
        $this->post(route('admin.health-check.settings'), ['test_device_id' => ''])->assertForbidden();
        $this->getJson(route('admin.health-check.status'))->assertForbidden();
        $this->assertSame(0, HealthCheckRun::query()->count());
    }

    public function test_the_health_page_chooses_the_test_pc_runs_and_shows_history_and_audits(): void
    {
        $admin = $this->makeSuperAdmin();
        $device = $this->makeDevice(['hostname' => 'TEST-PC-1', 'agent_version' => '1.13.0']);
        $pending = $this->makeDevice(['status' => 'pending', 'hostname' => 'PENDING-PC']);
        $this->actingAs($admin);

        $this->get(route('admin.health-check'))->assertOk()->assertSee('data-health-check-page', false)->assertSee('TEST-PC-1')->assertDontSee('PENDING-PC')->assertSee('No health check has run yet');

        $this->post(route('admin.health-check.settings'), ['test_device_id' => $device->id])->assertRedirect(route('admin.health-check'));
        $this->assertSame($device->id, app(HealthCheckSettings::class)->testDeviceId());
        $this->assertDatabaseHas('audit_logs', ['action' => 'health_check.settings.changed', 'actor_user_id' => $admin->id]);

        $this->post(route('admin.health-check.settings'), ['test_device_id' => 'not-a-uuid'])->assertSessionHasErrors('test_device_id');
        $this->post(route('admin.health-check.settings'), ['test_device_id' => (string) Str::uuid()])->assertSessionHasErrors('test_device_id');
        $this->post(route('admin.health-check.settings'), ['test_device_id' => $pending->id])->assertSessionHasErrors('test_device_id');
        $this->assertSame($device->id, app(HealthCheckSettings::class)->testDeviceId(), 'a refused change keeps the old test PC');

        $this->post(route('admin.health-check.run'))->assertRedirect(route('admin.health-check'));
        $run = HealthCheckRun::query()->first();
        $this->assertSame($admin->id, (int) $run->requested_by);
        $this->get(route('admin.health-check'))->assertOk()->assertSee('data-health-last', false)->assertSee('data-check="database"', false)->assertSee('data-check="pc_answers"', false)->assertSee('data-health-history', false);

        $this->post(route('admin.health-check.settings'), ['test_device_id' => ''])->assertRedirect();
        $this->assertNull(app(HealthCheckSettings::class)->testDeviceId());
    }

    public function test_a_second_run_is_refused_while_one_is_running(): void
    {
        $admin = $this->makeSuperAdmin();
        HealthCheckRun::query()->create(['trigger' => 'manual', 'status' => 'running', 'started_at' => now(), 'results' => [['key' => 'pc_answers', 'label' => 'x', 'status' => 'skip', 'detail' => 'w', 'value' => null, 'scope' => 'pc', 'pending' => true]]]);

        $this->actingAs($admin)->post(route('admin.health-check.run'))->assertRedirect();

        $this->assertSame(1, HealthCheckRun::query()->count());
        $this->getJson(route('admin.health-check.status'))->assertJson(['running' => true]);
    }

    public function test_the_overview_shows_a_problem_or_a_quiet_line(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin);
        // No run yet: no quiet line and no warning; the System health panel says plainly that no check has run.
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-health-line', false)->assertDontSee('The last health check')->assertSee('No health check has run yet');

        $results = [['key' => 'database', 'label' => 'x', 'status' => 'pass', 'detail' => 'ok', 'value' => null, 'scope' => 'server']];
        $run = HealthCheckRun::query()->create(['trigger' => 'daily', 'status' => 'passed', 'started_at' => now()->subHour(), 'finished_at' => now()->subHour(), 'results' => $results]);
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('data-health-line', false)->assertSee('Health check passed')->assertDontSee('The last health check');

        $run->update(['results' => [['key' => 'backups', 'label' => 'x', 'status' => 'warn', 'detail' => 'w', 'value' => null, 'scope' => 'server']], 'status' => 'warning']);
        $this->get(route('admin.dashboard'))->assertSee('The last health check found warnings.')->assertDontSee('data-health-line', false);

        $run->update(['results' => [['key' => 'queue', 'label' => 'x', 'status' => 'fail', 'detail' => 'f', 'value' => null, 'scope' => 'server']], 'status' => 'failed']);
        $this->get(route('admin.dashboard'))->assertSee('The last health check failed.')->assertSee(route('admin.health-check'), false);

        // Somebody who may not open the health check is not told about it.
        $this->actingAs($this->makeUser(['devices.read']))->get(route('admin.dashboard'))->assertOk()->assertDontSee('The last health check');
    }

    public function test_in_a_multi_tenant_install_an_organization_does_not_see_server_checks(): void
    {
        config(['dms.standalone_mode' => false]);
        $results = [['key' => 'queue', 'status' => 'fail', 'scope' => 'server'], ['key' => 'pc_online', 'status' => 'pass', 'scope' => 'pc']];
        $tenantUser = $this->makeUser(['settings.manage'], (string) Str::uuid());
        $operator = $this->makeUser(['settings.manage']);

        $this->assertSame(['pc_online'], array_column(\App\Services\Health\HealthCheckVisibility::visibleResults($results, $tenantUser), 'key'));
        $this->assertCount(2, \App\Services\Health\HealthCheckVisibility::visibleResults($results, $operator));
    }

    public function test_the_getting_started_step_is_done_with_a_test_pc_and_a_passed_run(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin);
        $step = fn () => app(GettingStartedGuide::class)->step($admin, NavContext::forRequest(), 'health_check');

        $this->assertTrue($step()['optional']);
        $this->assertFalse($step()['done']);
        app(HealthCheckSettings::class)->setTestDeviceId((string) $this->makeDevice()->id);
        $this->assertFalse($step()['done']);
        $run = HealthCheckRun::query()->create(['trigger' => 'manual', 'status' => 'failed', 'started_at' => now(), 'results' => []]);
        $this->assertFalse($step()['done']);
        $run->update(['status' => 'passed']);
        $this->assertTrue($step()['done']);
        $this->assertNotNull($step()['target']);
    }

    public function test_the_menu_lists_the_health_check_for_settings_managers_only(): void
    {
        $this->actingAs($this->makeSuperAdmin())->get(route('admin.dashboard'))->assertSee('data-health-nav', false);
        $this->actingAs($this->makeUser(['devices.read']))->get(route('admin.dashboard'))->assertDontSee('data-health-nav', false);
    }

    public function test_every_state_of_the_pages_is_fully_translated_into_turkish(): void
    {
        $admin = $this->makeSuperAdmin();
        $device = $this->makeDevice(['hostname' => 'TEST-PC-1', 'agent_version' => '1.14.1']);
        $this->actingAs($admin);
        $localizer = app(UiTextLocalizer::class);
        $missing = [];
        $check = function (string $url, string $state) use ($localizer, &$missing): void {
            $html = (string) $this->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
            foreach ($localizer->untranslated($html, 'tr', []) as $phrase) {
                $missing[$phrase][] = $state;
            }
        };
        $devicePage = route('admin.devices.show', ['deviceId' => $device->id]);

        $check($devicePage, 'device, no diagnosis');
        $this->diagnosis($device->id);
        $check($devicePage, 'device, full diagnosis');
        DeviceDiagnosis::query()->delete();
        $this->diagnosis($device->id, ['findings' => \App\Services\Diagnostics\DiagnosticsRules::findings(['now' => now(), 'last_seen_at' => now(), 'agent_version' => '1.14.1', 'active_agent_version' => '1.14.1', 'failed_jobs' => ['total' => 0, 'reasons' => []], 'disks' => [], 'pending_reboot' => []], null), 'worst' => 'ok']);
        $check($devicePage, 'device, all good');
        foreach (['1.13.0', null] as $agent) {
            DeviceDiagnosis::query()->delete();
            $device->update(['agent_version' => $agent ?? '1.14.1', 'last_seen_at' => $agent ? now() : now()->subDays(3)]);
            app(DiagnosticsJobs::class)->request($device->refresh(), $admin->id);
            $check($devicePage, 'device, server only '.($agent ?? 'offline'));
        }
        $device->update(['agent_version' => '1.14.1', 'last_seen_at' => now()]);
        DeviceDiagnosis::query()->delete();
        app(DiagnosticsJobs::class)->request($device->refresh(), $admin->id);
        $check($devicePage, 'device, waiting');
        DeviceDiagnosis::query()->update(['requested_at' => now()->subMinutes(5)]);
        $check($devicePage, 'device, timed out');

        $check(route('admin.health-check'), 'health, empty');
        app(HealthCheckSettings::class)->setTestDeviceId($device->id);
        $run = app(\App\Services\Health\HealthCheckRunner::class)->run('manual');
        $check(route('admin.health-check'), 'health, running');
        HealthCheckRun::query()->update(['results' => [
            ['key' => 'a', 'label' => 'The database answers', 'status' => 'pass', 'detail' => 'The database answers.', 'value' => null, 'scope' => 'server'],
            ['key' => 'b', 'label' => 'A recent good backup exists', 'status' => 'warn', 'detail' => 'Scheduled backups are off. Without a backup the server cannot be recovered.', 'value' => null, 'scope' => 'server'],
            ['key' => 'c', 'label' => 'The scheduler is running', 'status' => 'fail', 'detail' => 'The scheduler is not running.', 'value' => null, 'scope' => 'server'],
            ['key' => 'd', 'label' => 'The server disk has free space', 'status' => 'skip', 'detail' => 'The free space of the server disk could not be read.', 'value' => null, 'scope' => 'server'],
        ], 'status' => 'failed', 'finished_at' => now()]);
        $check(route('admin.health-check'), 'health, finished');
        $check(route('admin.dashboard'), 'overview, failed');
        HealthCheckRun::query()->update(['status' => 'passed', 'results' => []]);
        $check(route('admin.dashboard'), 'overview, passed');
        $check(route('admin.getting-started'), 'getting started');

        $this->assertSame([], array_keys($missing));
    }
}
