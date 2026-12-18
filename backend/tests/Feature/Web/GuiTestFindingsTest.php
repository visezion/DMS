<?php

namespace Tests\Feature\Web;

use App\Models\ApprovalRequest;
use App\Models\DmsJob;
use App\Models\Network\NetworkSwitch;
use App\Models\PackageModel;
use App\Models\Policy;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Findings of the GUI test of every page in a sandbox (2026-12-08). */
class GuiTestFindingsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    public function test_a_duplicate_package_or_policy_slug_is_a_validation_message_not_a_database_error(): void
    {
        $this->actingAs($this->makeUser(['packages.read', 'packages.write', 'policies.read', 'policies.write']));
        PackageModel::query()->create(['id' => (string) Str::uuid(), 'name' => '7-Zip', 'slug' => '7-zip', 'package_type' => 'winget']);
        Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Enforce Firewall', 'slug' => 'security-firewall-enforce', 'category' => 'security/network', 'priority' => 50]);

        $this->post(route('admin.packages.create'), ['name' => '7-Zip again', 'slug' => '7-zip', 'package_type' => 'winget'])->assertSessionHasErrors('slug');
        $this->post(route('admin.packages.create'), ['name' => 'Bad', 'slug' => 'Bad Slug!', 'package_type' => 'msi'])->assertSessionHasErrors('slug');
        $this->post(route('admin.policies.create'), ['name' => 'Enforce Firewall', 'slug' => 'security-firewall-enforce', 'category' => 'security/network'])->assertSessionHasErrors('slug');
        $this->assertSame(1, PackageModel::query()->count());
        $this->assertSame(1, Policy::query()->count());

        // Editing a policy without changing its slug still works.
        $policy = Policy::query()->firstOrFail();
        $this->patch(route('admin.policies.update', $policy->id), ['name' => 'Firewall on', 'slug' => 'security-firewall-enforce', 'category' => 'security/network'])->assertSessionHasNoErrors();
    }

    public function test_the_jobs_page_refuses_a_payload_the_agent_cannot_use_and_asks_the_password_for_agent_jobs(): void
    {
        $this->actingAs($this->makeUser(['jobs.read', 'jobs.write']));
        $device = $this->makeDevice();
        $job = fn (string $type, array $payload, array $extra = []) => $this->post(route('admin.jobs.create'), [
            'job_type' => $type, 'target_type' => 'device', 'target_id' => $device->id, 'payload_json' => json_encode($payload),
        ] + $extra);

        $job('install_msi', ['command' => 'whoami'])->assertSessionHasErrors('payload_json');
        $job('install_archive', ['download_url' => 'https://dms.example/a.zip'])->assertSessionHasErrors('payload_json');
        $job('install_package', ['winget_id' => '7zip.7zip'])->assertSessionHasNoErrors();

        $job('uninstall_agent', [])->assertSessionHasErrors('confirm_password');
        $job('uninstall_agent', [], ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $job('uninstall_agent', [], ['confirm_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame(['install_package', 'uninstall_agent'], DmsJob::query()->orderBy('created_at')->pluck('job_type')->all());
    }

    public function test_the_jobs_status_filter_covers_every_page(): void
    {
        $this->actingAs($this->makeUser(['jobs.read', 'jobs.write']));
        $device = $this->makeDevice();
        foreach (range(1, 25) as $i) {
            DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'reconcile_software_inventory', 'status' => 'queued', 'priority' => 100, 'payload' => [], 'target_type' => 'device', 'target_id' => $device->id, 'created_at' => now()->addSeconds($i)]);
        }
        $old = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'create_snapshot', 'status' => 'cancelled', 'priority' => 100, 'payload' => [], 'target_type' => 'device', 'target_id' => $device->id, 'created_at' => now()->subDay()]);

        $this->get(route('admin.jobs'))->assertOk()->assertDontSee($old->id);
        $this->get(route('admin.jobs', ['status' => 'cancelled']))->assertOk()->assertSee($old->id);
    }

    public function test_wrong_custom_attribute_lines_are_refused_and_keep_the_saved_details(): void
    {
        $this->actingAs($this->makeUser(['directory.view', 'directory.manage']));
        $person = app(\App\Services\Identity\DirectoryService::class)->createUser(['username' => 'anna', 'custom_attributes' => ['room' => '12']]);

        $this->post(route('admin.directory.users.update', $person->id), ['username' => 'anna', 'custom_attributes' => 'not json {{'])->assertSessionHasErrors('custom_attributes');
        $this->assertSame(['room' => '12'], $person->refresh()->custom_attributes);

        $this->post(route('admin.directory.users.update', $person->id), ['username' => 'anna', 'custom_attributes' => "room = 14\n\ncost-centre = 4711"])->assertSessionHasNoErrors();
        $this->assertSame(['room' => '14', 'cost-centre' => '4711'], $person->refresh()->custom_attributes);
    }

    public function test_invalid_allowed_script_hashes_are_refused_instead_of_dropped(): void
    {
        $this->actingAs($this->makeUser(['jobs.write']));
        $valid = str_repeat('a', 64);
        \App\Models\ControlPlaneSetting::query()->updateOrCreate(['key' => 'scripts.allowed_sha256'], ['value' => ['value' => [$valid]]]);

        $this->post(route('admin.ops.update'), ['max_retries' => 3, 'base_backoff_seconds' => 30, 'allowed_script_hashes' => $valid."\nnothex"])->assertSessionHasErrors('allowed_script_hashes');
        $this->assertSame([$valid], \App\Models\ControlPlaneSetting::query()->where('key', 'scripts.allowed_sha256')->value('value')['value']);
    }

    public function test_an_asset_needs_a_name_model_or_serial_and_a_warranty_after_the_purchase(): void
    {
        $this->actingAs($this->makeUser(['assets.view', 'assets.manage']));

        $this->post(route('admin.assets.register.store'), [])->assertSessionHasErrors('name');
        $this->post(route('admin.assets.register.store'), ['name' => 'Beamer', 'purchase_date' => '2026-05-01', 'warranty_end' => '2026-01-01'])->assertSessionHasErrors('warranty_end');
        $this->post(route('admin.assets.register.store'), ['serial_number' => 'SN-1'])->assertSessionHasNoErrors();
    }

    public function test_a_risk_mapping_with_maximum_below_minimum_is_refused(): void
    {
        $this->actingAs($this->makeUser(['autonomous.manage', 'autonomous.view']));
        $base = ['name' => 'High risk', 'trigger_type' => 'risk_score', 'candidate_actions' => ['require_manual_investigation']];

        $this->post(route('admin.intelligence.autonomous.mappings.store'), $base + ['minimum_risk_score' => 20, 'maximum_risk_score' => 10])->assertSessionHasErrors('maximum_risk_score');
        $this->post(route('admin.intelligence.autonomous.mappings.store'), $base + ['maximum_risk_score' => 10])->assertSessionDoesntHaveErrors('maximum_risk_score');
    }

    public function test_the_audit_log_can_be_filtered_and_shows_names(): void
    {
        $user = $this->makeUser(['audit.read']);
        $this->actingAs($user);
        app(\App\Services\AuditLogger::class)->log('policy.create.web', 'policy', 'p1', null, [], $user->id);
        app(\App\Services\AuditLogger::class)->log('package.create.web', 'package', 'k1', null, [], $user->id);

        $this->get(route('admin.audit', ['action' => 'policy.']))->assertOk()->assertSee('policy.create.web')->assertDontSee('package.create.web')->assertSee($user->name);
        $this->get(route('admin.audit', ['action' => 'nothing-like-this']))->assertOk()->assertSee('No audit event matches this filter');
        $this->get(route('admin.audit', ['page' => 999]))->assertOk()->assertSee('This page is past the end of the list');
    }

    public function test_a_signed_in_admin_opening_the_login_page_goes_to_the_dashboard(): void
    {
        $this->actingAs($this->makeUser(['devices.read']));

        $this->get(route('admin.login'))->assertRedirect(route('admin.dashboard'));
    }

    public function test_the_header_shows_the_same_security_score_as_the_hardening_page(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        $this->actingAs($this->makeSuperAdmin());
        $score = app(\App\Services\Security\HardeningControls::class)->score();

        $this->get(route('admin.audit'))->assertOk()->assertSee('Security score '.$score.'%');
    }

    public function test_the_hardware_page_shows_the_same_online_state_as_the_other_pages(): void
    {
        // Re-test: the page reads devices as plain rows, and calling the model method there was a 500.
        $this->actingAs($this->makeUser(['devices.read']));
        $this->makeDevice(['hostname' => 'HW-ONLINE', 'status' => 'online', 'last_seen_at' => now()]);
        $this->makeDevice(['hostname' => 'HW-STALE', 'status' => 'online', 'last_seen_at' => now()->subDay()]);

        $page = $this->get(route('admin.assets.hardware'))->assertOk()->assertSee('HW-ONLINE')->assertSee('HW-STALE');
        $this->assertSame('offline', \App\Models\Device::presenceOf('online', now()->subDay()->toDateTimeString()));
        $this->assertSame('online', \App\Models\Device::presenceOf('online', now()));
        $this->assertSame('quarantined', \App\Models\Device::presenceOf('quarantined', now()));
    }

    public function test_removing_a_switch_from_its_own_page_returns_to_the_list(): void
    {
        $this->actingAs($this->makeUser(['network.view', 'network.manage']));
        $switch = NetworkSwitch::query()->create(['name' => 'sw1', 'address' => '192.168.10.2']);

        $this->from(route('admin.network.switches.show', $switch->id))
            ->post(route('admin.network.switches.delete', $switch->id))
            ->assertRedirect(route('admin.network.switches'))
            ->assertSessionHas('status', 'Switch removed.');
    }

    public function test_the_approvals_page_sends_own_flow_requests_to_their_page_instead_of_offering_buttons_that_fail(): void
    {
        $this->actingAs($this->makeUser(['remediation.approve']));
        $own = ApprovalRequest::query()->create(['id' => (string) Str::uuid(), 'request_type' => 'change_request', 'request_ref_id' => (string) Str::uuid(), 'risk_level' => 'low', 'reason' => 'Change TKT-00004: new printer', 'status' => 'pending']);
        $generic = ApprovalRequest::query()->create(['id' => (string) Str::uuid(), 'request_type' => 'generic_check', 'request_ref_id' => (string) Str::uuid(), 'risk_level' => 'low', 'reason' => 'Generic', 'status' => 'pending']);

        $page = $this->get(route('admin.intelligence.approvals'))->assertOk();
        $page->assertSee('Decide on the change ticket')->assertSee('Change TKT-00004: new printer');
        // The page carries a classic table and a Modern deck, so check per request instead of counting over the whole HTML.
        $this->assertSame(0, substr_count($page->getContent(), '/intelligence/approvals/'.$own->id.'/approve'), 'an own-flow request offers no Approve');
        $this->assertGreaterThan(0, substr_count($page->getContent(), '/intelligence/approvals/'.$generic->id.'/approve'), 'the generic request offers Approve');
    }
}
