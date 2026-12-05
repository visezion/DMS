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

/** Rolling an application-control policy back goes through LockdownPolicyService::restoreConfig, so the enforce approval rule still holds. */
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

        $this->actingAs($alice)->post(route('admin.config-history.rollback', ['id' => $before->id]))->assertSessionHas('status');

        $this->assertSame($revisions + 1, LockdownRevision::query()->where('policy_id', $policy->id)->count());
        $this->assertNotContains('D:\\Tools', (array) ($service->current($policy)['config']['allow_paths'] ?? []));
        $this->assertSame('config_rollback', LockdownRevision::query()->where('policy_id', $policy->id)->orderByDesc('created_at')->orderByDesc('revision')->first()->change_kind);
        $this->assertDatabaseHas('audit_logs', ['action' => 'config.rollback']);
    }

    public function test_a_configuration_that_enforces_needs_a_second_person_and_is_not_applied(): void
    {
        $alice = $this->lockdownUser(['app_control.view', 'config.history.rollback', 'policies.write']);
        [$policy] = $this->auditPolicyOnGroup($alice, 1);
        $service = app(LockdownPolicyService::class);
        $config = $service->current($policy)['config'];
        $enforcing = ['rules' => [['order_index' => 0, 'rule_type' => 'app_control', 'enforce' => true, 'config' => ['mode' => 'enforce'] + $config]]];
        $version = ConfigVersion::query()->create(['entity_type' => 'lockdown', 'entity_id' => $policy->id, 'label' => 'x', 'version' => 99, 'snapshot' => $enforcing, 'snapshot_sha256' => str_repeat('b', 64), 'source' => 'change', 'tenant_id' => $policy->tenant_id]);

        $this->actingAs($alice)->post(route('admin.config-history.rollback', ['id' => $version->id]))->assertSessionHas('status');

        $this->assertSame('audit', $service->current($policy)['config']['mode'] ?? 'audit');
        $this->assertSame(1, LockdownApproval::query()->where('policy_id', $policy->id)->where('status', 'pending')->count());
    }
}
