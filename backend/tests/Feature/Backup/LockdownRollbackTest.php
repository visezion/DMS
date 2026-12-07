<?php

namespace Tests\Feature\Backup;

use App\Models\Backup\ConfigVersion;
use App\Models\Lockdown\LockdownApproval;
use App\Models\Lockdown\LockdownRevision;
use App\Services\Lockdown\LockdownActor;
use App\Services\Lockdown\LockdownPolicyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesLockdownFixtures;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Rolling an application-control policy back goes through LockdownPolicyService::restoreConfig, and asks for the admin's own password first. */
class LockdownRollbackTest extends TestCase
{
    use CreatesLockdownFixtures;
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_an_audit_configuration_is_restored_as_a_new_revision_and_recorded(): void
    {
        $alice = $this->lockdownUser(['app_control.view', 'config.history.rollback', 'policies.write']);
        [$policy] = $this->auditPolicyOnGroup($alice, 1);
        $service = app(LockdownPolicyService::class);
        $service->allowApp($policy, ['kind' => 'path', 'path' => 'D:\\Tools', 'name' => 'Tools'], $alice, LockdownActor::HUMAN);

        $versions = ConfigVersion::query()->where('entity_id', $policy->id)->orderBy('version')->get();
        $this->assertSame('lockdown', $versions->last()->entity_type);
        $before = $versions->first(fn ($v) => ($v->snapshot['rules'][0]['rule_type'] ?? '') === 'app_control' && ! in_array('D:\\Tools', (array) ($v->snapshot['rules'][0]['config']['allow_paths'] ?? []), true));
        $this->assertNotNull($before, 'a snapshot from before the change exists');
        $revisions = LockdownRevision::query()->where('policy_id', $policy->id)->count();

        $url = route('admin.config-history.rollback', ['id' => $before->id]);
        $this->actingAs($alice)->post($url, ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame($revisions, LockdownRevision::query()->where('policy_id', $policy->id)->count());
        $this->actingAs($alice)->post($url, ['confirm_password' => 'password'])->assertSessionHas('status');

        $this->assertSame($revisions + 1, LockdownRevision::query()->where('policy_id', $policy->id)->count());
        $this->assertNotContains('D:\\Tools', (array) ($service->current($policy)['config']['allow_paths'] ?? []));
        $this->assertSame('config_rollback', LockdownRevision::query()->where('policy_id', $policy->id)->orderByDesc('created_at')->orderByDesc('revision')->first()->change_kind);
        $this->assertDatabaseHas('audit_logs', ['action' => 'config.rollback']);
    }

    public function test_a_configuration_that_enforces_is_applied_at_once_with_the_right_password_and_not_with_a_wrong_one(): void
    {
        $alice = $this->lockdownUser(['app_control.view', 'app_control.enforce', 'config.history.rollback', 'policies.write']);
        [$policy] = $this->auditPolicyOnGroup($alice, 1);
        $service = app(LockdownPolicyService::class);
        $config = $service->current($policy)['config'];
        $enforcing = ['rules' => [['order_index' => 0, 'rule_type' => 'app_control', 'enforce' => true, 'config' => ['mode' => 'enforce'] + $config]]];
        $version = ConfigVersion::query()->create(['entity_type' => 'lockdown', 'entity_id' => $policy->id, 'label' => 'x', 'version' => 99, 'snapshot' => $enforcing, 'snapshot_sha256' => str_repeat('b', 64), 'source' => 'change', 'tenant_id' => $policy->tenant_id]);

        $url = route('admin.config-history.rollback', ['id' => $version->id]);
        $this->actingAs($alice)->post($url, ['confirm_password' => 'nope'])->assertSessionHasErrors('confirm_password');
        $this->assertSame('audit', $service->current($policy)['config']['mode'] ?? 'audit');
        $this->assertSame(0, LockdownApproval::query()->where('policy_id', $policy->id)->count());

        $this->actingAs($alice)->post($url, ['confirm_password' => 'password'])->assertSessionHas('status');

        $config = $service->current($policy)['config'];
        $this->assertSame('enforce', $config['mode']);
        $this->assertSame($alice->email, $config['approval']['approved_by']);
        $this->assertSame(0, LockdownApproval::query()->where('policy_id', $policy->id)->where('status', 'pending')->count());
        $this->assertSame(1, LockdownApproval::query()->where('policy_id', $policy->id)->where('status', 'approved')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'config.rollback.lockdown.confirmed']);
    }
}
