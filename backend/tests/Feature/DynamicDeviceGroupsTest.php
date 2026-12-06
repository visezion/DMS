<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\Identity\DirectoryComputer;
use App\Models\Identity\DirectoryOu;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Services\Groups\DynamicDeviceGroups;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** F16: OU targeting of DMS policies through dynamic device groups. */
class DynamicDeviceGroupsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private DeviceGroup $group;
    private PolicyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->group = $this->makeGroup([], 'Lab 1 PCs');
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab lockdown', 'slug' => 'lab-'.Str::random(4), 'category' => 'security', 'status' => 'active']);
        $this->version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active']);
        PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $this->version->id, 'order_index' => 0, 'rule_type' => 'registry',
            'rule_config' => ['path' => 'HKLM\\SOFTWARE\\Policies\\Lab', 'name' => 'Locked', 'type' => 'DWORD', 'value' => 1], 'enforce' => true]);
        DB::table('policy_assignments')->insert(['id' => (string) Str::uuid(), 'policy_version_id' => $this->version->id, 'target_type' => 'group', 'target_id' => $this->group->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function ou(string $path): DirectoryOu
    {
        return DirectoryOu::query()->firstOrCreate(['path' => $path], ['name' => basename($path), 'source' => 'ldap:x']);
    }

    private function pc(string $name, ?string $ouPath): Device
    {
        $device = $this->makeDevice(['hostname' => $name]);
        if ($ouPath !== null) {
            DirectoryComputer::query()->create(['name' => $name, 'device_id' => $device->id, 'ou_id' => $this->ou($ouPath)->id, 'state' => 'active', 'source' => 'ldap:x']);
        }

        return $device;
    }

    private function members(): array
    {
        return DB::table('device_group_memberships')->where('device_group_id', $this->group->id)->pluck('device_id')->map(fn ($id) => (string) $id)->sort()->values()->all();
    }

    private function applyJobsFor(Device $device): int
    {
        return DmsJob::query()->where('job_type', 'apply_policy')->where('target_type', 'device')->where('target_id', $device->id)->count();
    }

    public function test_an_ou_rule_brings_the_pcs_of_that_ou_and_below_and_their_policies(): void
    {
        $a = $this->pc('LAB1-PC01', '/Campus/Lab 1');
        $b = $this->pc('LAB1-PC02', '/Campus/Lab 1/Front row');
        $c = $this->pc('LAB10-PC01', '/Campus/Lab 10');
        $d = $this->pc('OFFICE-01', null);

        $this->actingAs($this->makeSuperAdmin())->post(route('admin.groups.dynamic.save', $this->group->id), [
            'mode' => 'dynamic', 'match' => 'all', 'rule_attribute' => ['ou', ''], 'rule_op' => ['within', 'equals'], 'rule_value' => ['/Campus/Lab 1', ''],
        ])->assertSessionHasNoErrors();

        $this->assertSame(collect([$a->id, $b->id])->sort()->values()->all(), $this->members());
        $this->assertSame(1, $this->applyJobsFor($a));
        $this->assertSame(1, $this->applyJobsFor($b));
        $this->assertSame(0, $this->applyJobsFor($c));
        $this->assertSame(0, $this->applyJobsFor($d));
        $this->assertTrue(AuditLog::query()->where('action', 'group.dynamic.rule_saved')->exists());

        // The directory sync moves LAB1-PC02 to another OU: it leaves, and a reconcile is queued for it.
        DirectoryComputer::query()->where('device_id', $b->id)->update(['ou_id' => $this->ou('/Campus/Store')->id]);
        $this->artisan('dms:groups:sync-dynamic')->assertSuccessful();
        $this->assertSame([$a->id], $this->members());
        $this->assertTrue(AuditLog::query()->where('action', 'group.dynamic.synced')->exists());
    }

    public function test_members_of_a_dynamic_group_cannot_be_changed_by_hand(): void
    {
        $a = $this->pc('LAB1-PC01', '/Campus/Lab 1');
        $other = $this->pc('OFFICE-01', null);
        $this->group->forceFill(['dynamic_rule' => ['match' => 'all', 'conditions' => [['attribute' => 'hostname', 'op' => 'starts_with', 'value' => 'LAB1-']]]])->save();
        app(DynamicDeviceGroups::class)->sync($this->group->fresh());
        $admin = $this->makeSuperAdmin();

        $this->actingAs($admin)->post(route('admin.groups.members.add', $this->group->id), ['device_id' => $other->id])->assertSessionHasErrors('group');
        $this->actingAs($admin)->delete(route('admin.groups.members.remove', [$this->group->id, $a->id]))->assertSessionHasErrors('group');
        $this->actingAs($admin)->post(route('admin.groups.bulk-assign'), ['device_group_id' => $this->group->id, 'device_ids' => [$other->id]])->assertSessionHasErrors('group');
        $this->assertSame([$a->id], $this->members());
        $this->actingAs($admin)->get(route('admin.groups.show', $this->group->id))->assertOk()->assertSee('data-group-membership="dynamic"', false)->assertSee('data-dynamic-members-note', false);

        // Back to static: the members stay and can be changed again.
        $this->actingAs($admin)->post(route('admin.groups.dynamic.save', $this->group->id), ['mode' => 'static'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.groups.members.add', $this->group->id), ['device_id' => $other->id])->assertSessionHasNoErrors();
        $this->assertCount(2, $this->members());
    }

    public function test_a_sync_that_would_empty_most_of_a_group_stops_unless_forced(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->pc(sprintf('LAB1-PC%02d', $i), '/Campus/Lab 1');
        }
        $this->group->forceFill(['dynamic_rule' => ['match' => 'all', 'conditions' => [['attribute' => 'ou', 'op' => 'within', 'value' => '/Campus/Lab 1']]]])->save();
        $dynamic = app(DynamicDeviceGroups::class);
        $dynamic->sync($this->group->fresh());
        $this->assertCount(12, $this->members());

        // A broken directory sync loses the OU of most PCs.
        DirectoryComputer::query()->limit(8)->get()->each(fn ($c) => $c->forceFill(['ou_id' => null])->save());
        $r = $dynamic->sync($this->group->fresh());
        $this->assertNotNull($r['aborted']);
        $this->assertCount(12, $this->members());

        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin)->post(route('admin.groups.dynamic.sync', $this->group->id), ['force' => '1', 'confirm' => 'nope'])->assertSessionHasErrors('confirm');
        $this->actingAs($admin)->post(route('admin.groups.dynamic.sync', $this->group->id), ['force' => '1', 'confirm' => 'SYNC'])->assertSessionHasNoErrors();
        $this->assertCount(4, $this->members());
    }

    public function test_rules_are_validated(): void
    {
        $dynamic = app(DynamicDeviceGroups::class);
        foreach ([[], [['attribute' => 'password', 'op' => 'equals', 'value' => 'x']], [['attribute' => 'hostname', 'op' => 'within', 'value' => 'x']], [['attribute' => 'hostname', 'op' => 'equals', 'value' => '']]] as $conditions) {
            try {
                $dynamic->validate(['conditions' => $conditions]);
                $this->fail('accepted '.json_encode($conditions));
            } catch (\RuntimeException) {
                $this->assertTrue(true);
            }
        }
        $this->assertTrue($dynamic->matches(['ou' => '/Campus/Lab 1/Row'], ['conditions' => [['attribute' => 'ou', 'op' => 'within', 'value' => '/campus/lab 1/']]]));
        $this->assertFalse($dynamic->matches(['ou' => '/Campus/Lab 10'], ['conditions' => [['attribute' => 'ou', 'op' => 'within', 'value' => '/Campus/Lab 1']]]));
    }

    public function test_the_group_page_is_fully_turkish(): void
    {
        $this->pc('LAB1-PC01', '/Campus/Lab 1');
        $this->group->forceFill(['dynamic_rule' => ['match' => 'all', 'conditions' => [['attribute' => 'ou', 'op' => 'within', 'value' => '/Campus/Lab 1']]]])->save();
        $html = (string) $this->actingAs($this->makeSuperAdmin())->get(route('admin.groups.show', $this->group->id))->assertOk()->getContent();
        $missing = array_filter(app(\App\Support\UiTextLocalizer::class)->untranslated($html, 'tr', ['DMS', 'OU', 'OS', 'PC']),
            fn ($p) => str_contains($p, 'ynamic') || str_contains($p, 'tatic') || str_contains($p, 'OU') || str_contains($p, 'members') || str_contains($p, 'safety') || str_contains($p, 'Membership') || str_contains($p, 'host name') || str_contains($p, 'one of') || str_contains($p, 'rule'));
        $this->assertSame([], array_values($missing));
    }
}
