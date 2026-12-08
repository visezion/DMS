<?php

namespace Tests\Feature\GroupPolicy;

use App\Models\DmsJob;
use App\Services\GroupPolicy\GpoCapability;
use App\Services\GroupPolicy\GroupPolicyAvailability;
use App\Services\Integrations\ConnectorManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\FakeSambaToolRunner;
use Tests\Support\GroupPolicyFixtures;
use Tests\TestCase;

/** The module exists only while an enabled Samba AD connection exists; changes need Linux, credentials and samba-tool. */
class GroupPolicyVisibilityTest extends TestCase
{
    use CreatesProtectionFixtures;
    use GroupPolicyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGroupPolicy();
    }

    private function pages(): array
    {
        return [route('admin.gpo.index'), route('admin.gpo.containers'), route('admin.gpo.history'), route('admin.gpo.show', trim(self::LAB_GPO, '{}'))];
    }

    public function test_without_a_samba_connection_every_page_is_404_and_the_menu_has_no_entry(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        foreach ($this->pages() as $url) {
            // The 404 page says what to set up (GUI test: a bare "Page not found").
            $this->get($url)->assertNotFound()->assertSee('Group Policy appears once DMS is connected to your Samba AD domain');
        }
        $this->post(route('admin.gpo.store'), ['name' => 'X'])->assertNotFound();
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-gpo-nav', false);
    }

    public function test_a_disabled_connection_keeps_the_module_hidden(): void
    {
        $this->sambaConnection(enabled: false);
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.gpo.index'))->assertNotFound();
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-gpo-nav', false);
    }

    public function test_an_enabled_connection_shows_the_module_to_viewers_and_refuses_others(): void
    {
        $this->sambaConnection();
        $this->actingAs($this->makeSuperAdmin());
        foreach ($this->pages() as $url) {
            $this->get($url)->assertOk()->assertSee('data-page-header', false);
        }
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('data-gpo-nav', false);

        $this->actingAs($this->makeUser(['devices.read']));
        $this->get(route('admin.gpo.index'))->assertForbidden();
        $this->actingAs($this->makeUser(['gpo.view']));
        $this->get(route('admin.gpo.index'))->assertOk()->assertDontSee('data-gpo-create', false);
    }

    public function test_disabling_the_connection_hides_the_module_again(): void
    {
        $instance = $this->sambaConnection();
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.gpo.index'))->assertOk();
        app(ConnectorManager::class)->setEnabled($instance, false);
        $this->get(route('admin.gpo.index'))->assertNotFound();
    }

    public function test_management_reasons(): void
    {
        $this->sambaConnection(withAdmin: false);
        $this->assertSame(GpoCapability::CREDENTIALS_MISSING, app(GroupPolicyAvailability::class)->management()->reason);

        config(['gpo.os_family' => 'Windows']);
        $this->assertSame(GpoCapability::WINDOWS_SERVER, app(GroupPolicyAvailability::class)->management()->reason);
    }

    public function test_samba_tool_missing_and_available(): void
    {
        $this->sambaConnection();
        FakeSambaToolRunner::$version = null;
        $this->assertSame(GpoCapability::SAMBA_TOOL_MISSING, app(GroupPolicyAvailability::class)->management()->reason);
        FakeSambaToolRunner::$version = 'Version 4.19.5';
        // A failed check is remembered for a minute (an unreachable host must not slow every page); "Check again" forgets it.
        $this->assertFalse(app(GroupPolicyAvailability::class)->management()->available);
        app(GroupPolicyAvailability::class)->forgetChecks();
        $this->assertTrue(app(GroupPolicyAvailability::class)->management()->available);
    }

    public function test_the_ssh_channel_works_from_a_windows_server_and_reports_ssh_problems(): void
    {
        config(['gpo.os_family' => 'Windows']);
        $incomplete = $this->sambaConnection(extra: ['gpo_channel' => 'ssh']);
        $this->assertSame(GpoCapability::SSH_INCOMPLETE, app(GroupPolicyAvailability::class)->management()->reason);
        $incomplete->delete();

        $this->sambaConnection(extra: ['gpo_channel' => 'ssh', 'ssh_user' => 'dms-gpo', 'ssh_host_key_sha256' => 'SHA256:abc', 'ssh_password' => 'ssh-pass-9999']);
        FakeSambaToolRunner::$versionError = 'The SSH host key of dc1 does not match the pinned fingerprint.';
        $capability = app(GroupPolicyAvailability::class)->management();
        $this->assertSame(GpoCapability::SSH_FAILED, $capability->reason);
        $this->assertStringContainsString('does not match the pinned fingerprint', $capability->message);

        FakeSambaToolRunner::$versionError = null;
        app(GroupPolicyAvailability::class)->forgetChecks();
        $this->assertTrue(app(GroupPolicyAvailability::class)->management()->available);
        $target = app(GroupPolicyAvailability::class)->target();
        $this->assertSame(['ssh', 'dc1.dmslab.example', 22, 'dms-gpo'], [$target->channel, $target->sshHost, $target->sshPort, $target->sshUser]);
    }

    public function test_on_a_windows_server_pages_show_the_viewing_only_banner_and_no_write_forms(): void
    {
        $this->sambaConnection();
        config(['gpo.os_family' => 'Windows']);
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.gpo.index'))->assertOk()
            ->assertSee('data-gpo-management-off="windows_server"', false)
            ->assertSee('Students - Lab lockdown')
            ->assertDontSee('data-gpo-create', false);
        $this->post(route('admin.gpo.store'), ['name' => 'New GPO'])->assertRedirect()->assertSessionHasErrors('gpo');
        $this->assertSame([], FakeSambaToolRunner::$calls);
    }

    public function test_an_existing_samba_connection_without_group_policy_fields_stays_configured(): void
    {
        $instance = $this->sambaConnection(enabled: false, withAdmin: false);
        $this->assertTrue(app(ConnectorManager::class)->isConfigured($instance));
    }

    public function test_gpo_jobs_are_closed_to_ai_and_the_generic_job_endpoint(): void
    {
        foreach (['gpo_report', 'gpo_refresh'] as $type) {
            $this->assertSame('gpo_person_only', \App\Domain\Remediation\ProtectionJobGuard::violation($type, [])['code']);
        }
        $this->sambaConnection();
        $user = $this->makeUser(['jobs.write', 'jobs.read', 'devices.write']);
        $device = $this->makeDevice();
        $response = $this->postJson('/api/v1/admin/jobs', ['job_type' => 'gpo_report', 'payload' => ['include_user' => true], 'target_type' => 'device', 'target_id' => $device->id], $this->bearer($user));
        $response->assertStatus(403);
        $this->assertSame('gpo_job_type_reserved', $response->json('code'));
    }

    public function test_the_tick_cancels_waiting_gpo_jobs_while_the_module_is_off(): void
    {
        $device = $this->makeDevice();
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'gpo_report', 'status' => 'queued', 'priority' => 60, 'payload' => [], 'target_type' => 'device', 'target_id' => $device->id]);
        $this->artisan('dms:gpo:tick')->assertSuccessful();
        $this->assertSame('cancelled', $job->fresh()->status);
    }
}
