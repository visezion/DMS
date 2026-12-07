<?php

namespace Tests\Feature\Lockdown;

use App\Models\DmsJob;
use App\Models\Lockdown\LockdownApproval;
use App\Models\Lockdown\LockdownRevision;
use App\Services\Lockdown\LockdownActor;
use App\Services\Lockdown\LockdownFleetView;
use App\Services\Lockdown\LockdownPolicyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesLockdownFixtures;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * "Approve these apps": the fleet list of would-be-blocked apps, and the Allow action that adds a supplemental allow rule.
 */
class LockdownAllowAppTest extends TestCase
{
    use CreatesLockdownFixtures;
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private const HASH = 'ABABABABABABABABABABABABABABABABABABABABABABABABABABABABABABABAB';

    public function test_the_fleet_list_groups_apps_across_pcs_most_pcs_first(): void
    {
        $alice = $this->lockdownUser();
        [, $devices] = $this->auditPolicyOnGroup($alice, 3);
        foreach ($devices as $device) {
            $this->storeReport($device);
        }
        // The games folder is only on one PC.
        $this->storeReport($devices[0], ['events' => ['top' => [
            ['file' => 'C:\\Program Files\\ChemLab\\labtool.exe', 'sha256_authenticode' => self::HASH, 'process' => 'explorer.exe', 'would_block' => 9, 'blocked' => 0, 'last_seen_utc' => now()->toIso8601String(), 'dms_component' => false],
            ['file' => 'C:\\Games\\fun.exe', 'sha256_authenticode' => null, 'process' => null, 'would_block' => 5, 'blocked' => 0, 'last_seen_utc' => now()->toIso8601String(), 'dms_component' => false],
        ]]]);

        $apps = app(LockdownFleetView::class)->topApps();

        $this->assertSame('labtool.exe', $apps[0]['name']);
        $this->assertSame(3, $apps[0]['device_count']);
        $this->assertSame(27, $apps[0]['would_block']);
        $this->assertTrue($apps[0]['can_allow_hash']);
        $this->assertSame('C:\\Program Files\\ChemLab\\*', $apps[0]['folder_rule']);
        $this->assertSame('fun.exe', $apps[1]['name']);
        $this->assertFalse($apps[1]['can_allow_hash'], 'no fingerprint, no allow-by-hash');
    }

    public function test_allowing_by_hash_in_audit_publishes_a_new_revision_and_removes_the_app_from_the_list(): void
    {
        $alice = $this->lockdownUser();
        [$policy, $devices] = $this->auditPolicyOnGroup($alice, 2);
        foreach ($devices as $d) {
            $this->storeReport($d);
        }
        $this->actingAs($alice);

        $this->post(route('admin.lockdown.apps.allow'), ['policy_id' => $policy->id, 'kind' => 'hash', 'sha256' => self::HASH, 'name' => 'labtool.exe'])
            ->assertRedirect()->assertSessionHas('status');

        $config = app(LockdownPolicyService::class)->current($policy)['config'];
        $this->assertSame(2, $config['revision']);
        $this->assertSame([['name' => 'labtool.exe', 'sha256' => self::HASH]], $config['allow_hashes']);
        $this->assertSame('audit', $config['mode']);
        $this->assertSame(2, LockdownRevision::query()->where('policy_id', $policy->id)->count());
        $this->assertSame('allow_app', LockdownRevision::query()->where('policy_id', $policy->id)->where('revision', 2)->value('change_kind'));

        // The new version was queued for the group (rule JSON matches the contract).
        $job = DmsJob::query()->where('job_type', 'apply_policy')->get()->last(fn ($j) => ($j->payload['rules'][0]['config']['revision'] ?? 0) === 2);
        $this->assertSame(self::HASH, $job->payload['rules'][0]['config']['allow_hashes'][0]['sha256']);

        $names = array_column(app(LockdownFleetView::class)->topApps(), 'name');
        $this->assertNotContains('labtool.exe', $names);
        $this->assertContains('fun.exe', $names);

        // Allowing it again is a no-op.
        $this->post(route('admin.lockdown.apps.allow'), ['policy_id' => $policy->id, 'kind' => 'hash', 'sha256' => self::HASH, 'name' => 'labtool.exe'])->assertSessionHas('status', 'That app is already allowed.');
        $this->assertSame(2, app(LockdownPolicyService::class)->current($policy)['config']['revision']);
    }

    public function test_allowing_a_folder_validates_the_path_like_the_agent(): void
    {
        $alice = $this->lockdownUser();
        [$policy] = $this->auditPolicyOnGroup($alice, 1);
        $this->actingAs($alice);

        $this->post(route('admin.lockdown.apps.allow'), ['policy_id' => $policy->id, 'kind' => 'path', 'path' => 'C:\\Users\\Student\\Downloads\\*'])
            ->assertSessionHas('lockdown_error');
        $this->post(route('admin.lockdown.apps.allow'), ['policy_id' => $policy->id, 'kind' => 'path', 'path' => 'C:\\Program Files\\*'])
            ->assertSessionHas('lockdown_error');
        $this->assertSame([], app(LockdownPolicyService::class)->current($policy)['config']['allow_paths'] ?? []);

        $this->post(route('admin.lockdown.apps.allow'), ['policy_id' => $policy->id, 'kind' => 'path', 'path' => 'C:\\Program Files\\ChemLab\\*'])
            ->assertSessionHas('status');
        $this->assertSame(['C:\\Program Files\\ChemLab\\*'], app(LockdownPolicyService::class)->current($policy)['config']['allow_paths']);
    }

    public function test_a_hash_must_be_a_real_fingerprint(): void
    {
        $alice = $this->lockdownUser();
        [$policy] = $this->auditPolicyOnGroup($alice, 1);
        $this->actingAs($alice);

        $this->post(route('admin.lockdown.apps.allow'), ['policy_id' => $policy->id, 'kind' => 'hash', 'sha256' => 'short', 'name' => 'x'])
            ->assertSessionHas('lockdown_error.code', 'no_hash');
    }

    public function test_allowing_an_app_while_enforcing_needs_the_enforce_permission_and_the_admins_own_password(): void
    {
        $alice = $this->lockdownUser();
        $bob = $this->lockdownUser();
        [$policy, $devices] = $this->auditPolicyOnGroup($alice, 1);
        $this->storeReport($devices[0]);
        $service = app(LockdownPolicyService::class);
        $service->decide($service->requestEnforce($policy, $alice, LockdownActor::HUMAN), $bob, LockdownActor::HUMAN, true);
        $this->assertSame('enforce', $service->current($policy)['config']['mode']);
        $before = $service->current($policy)['version']->id;

        // Audit-only permission: refused by the route logic.
        $auditor = $this->lockdownUser(['app_control.view', 'app_control.audit']);
        $this->actingAs($auditor)->post(route('admin.lockdown.apps.allow'), ['policy_id' => $policy->id, 'kind' => 'hash', 'sha256' => self::HASH, 'name' => 'labtool.exe'])->assertForbidden();

        // Wrong or missing password: refused and nothing changes.
        $payload = ['policy_id' => $policy->id, 'kind' => 'hash', 'sha256' => self::HASH, 'name' => 'labtool.exe'];
        $this->actingAs($alice)->post(route('admin.lockdown.apps.allow'), $payload + ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->actingAs($alice)->post(route('admin.lockdown.apps.allow'), $payload)->assertSessionHasErrors('confirm_password');
        $this->assertSame($before, $service->current($policy)['version']->id);
        $this->assertSame(0, LockdownApproval::query()->where('kind', 'supplemental_change')->count());

        // Right password: published at once, approval decided in the admin's own name.
        $this->actingAs($alice)->post(route('admin.lockdown.apps.allow'), $payload + ['confirm_password' => 'password'])->assertSessionHas('status');
        $this->assertNotSame($before, $service->current($policy)['version']->id);
        $approval = LockdownApproval::query()->where('kind', 'supplemental_change')->firstOrFail();
        $this->assertSame('approved', $approval->status);
        $this->assertSame($alice->id, $approval->approved_by);
        $this->assertSame($alice->email, $service->current($policy)['config']['approval']['approved_by']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'lockdown.allow_app.confirmed']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'lockdown.allow_app.denied']);

        $config = $service->current($policy)['config'];
        $this->assertSame('enforce', $config['mode']);
        $this->assertSame(self::HASH, $config['allow_hashes'][0]['sha256']);
        $this->assertSame($approval->display_id, $config['approval']['approval_id']);
        // Base content did not change: no new audit is demanded of the PCs.
        $this->assertSame(1, app(\App\Services\Lockdown\EnforceReadiness::class)->baseRevision($policy->id, $config));
    }

    public function test_dms_components_cannot_be_allowed_from_the_list(): void
    {
        $alice = $this->lockdownUser();
        [, $devices] = $this->auditPolicyOnGroup($alice, 1);
        $this->storeReport($devices[0], ['events' => ['dms_component_would_block' => 1, 'top' => [
            ['file' => 'C:\\Program Files\\DMS Agent\\Dms.Agent.exe', 'sha256_authenticode' => self::HASH, 'process' => null, 'would_block' => 2, 'blocked' => 0, 'last_seen_utc' => now()->toIso8601String(), 'dms_component' => true],
        ]]]);

        $app = app(LockdownFleetView::class)->topApps()[0];
        $this->assertTrue($app['dms_component']);
        $this->assertFalse($app['can_allow_hash']);
        $this->assertFalse($app['can_allow_folder']);
    }
}
