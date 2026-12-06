<?php

namespace Tests\Feature;

use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\Identity\DirectoryComputer;
use App\Models\Identity\DirectoryGroup;
use App\Models\Identity\DirectoryGroupMember;
use App\Models\Identity\DirectoryOu;
use App\Models\Identity\DirectoryUser;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Services\Groups\OuTargetGroups;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** DMS policies assigned to an OU (kept dynamic group) and to people (per-user registry rules that follow them). */
class PolicyTargetingTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function version(string $path, string $name = 'NoRun'): PolicyVersion
    {
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'P '.$name, 'slug' => 'p-'.Str::random(5), 'category' => 'security', 'status' => 'active']);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active']);
        PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => 0, 'rule_type' => 'registry',
            'rule_config' => ['path' => $path, 'name' => $name, 'type' => 'DWORD', 'value' => 1], 'enforce' => true]);

        return $version;
    }

    private function assign(PolicyVersion $version, array $fields)
    {
        return $this->actingAs($this->makeSuperAdmin())->post(route('admin.policies.versions.assignments.create', [$version->policy_id, $version->id]), $fields + ['queue_job' => 1]);
    }

    private function ou(string $path): DirectoryOu
    {
        return DirectoryOu::query()->firstOrCreate(['path' => $path], ['name' => basename($path), 'source' => 'ldap:x']);
    }

    public function test_a_policy_assigned_to_an_ou_reaches_its_pcs_through_a_kept_group(): void
    {
        $lab = $this->ou('/Campus/Lab 1');
        $inLab = $this->makeDevice(['hostname' => 'LAB1-PC01']);
        $below = $this->makeDevice(['hostname' => 'LAB1-PC02']);
        $elsewhere = $this->makeDevice(['hostname' => 'OFFICE-01']);
        DirectoryComputer::query()->create(['name' => 'LAB1-PC01', 'device_id' => $inLab->id, 'ou_id' => $lab->id, 'state' => 'active', 'source' => 'ldap:x']);
        DirectoryComputer::query()->create(['name' => 'LAB1-PC02', 'device_id' => $below->id, 'ou_id' => $this->ou('/Campus/Lab 1/Row 2')->id, 'state' => 'active', 'source' => 'ldap:x']);
        DirectoryComputer::query()->create(['name' => 'OFFICE-01', 'device_id' => $elsewhere->id, 'ou_id' => $this->ou('/Campus/Office')->id, 'state' => 'active', 'source' => 'ldap:x']);
        $version = $this->version('HKLM\\SOFTWARE\\Policies\\Lab');

        $this->assign($version, ['target_type' => 'ou', 'target_id' => $lab->id])->assertSessionHasNoErrors();
        $group = DeviceGroup::query()->where('system_kind', OuTargetGroups::KIND)->sole();
        $this->assertEqualsCanonicalizing([$inLab->id, $below->id], DB::table('device_group_memberships')->where('device_group_id', $group->id)->pluck('device_id')->all());
        $this->assertTrue(DB::table('policy_assignments')->where('target_type', 'group')->where('target_id', $group->id)->exists());
        $job = DmsJob::query()->where('job_type', 'apply_policy')->where('target_id', $group->id)->sole();
        $this->assertEqualsCanonicalizing([$inLab->id, $below->id], DB::table('job_runs')->where('job_id', $job->id)->pluck('device_id')->all());

        // A second policy for the same OU uses the same group; its rule cannot be edited by hand.
        $this->assign($this->version('HKLM\\SOFTWARE\\Policies\\Lab', 'Other'), ['target_type' => 'ou', 'target_id' => $lab->id])->assertSessionHasNoErrors();
        $this->assertSame(1, DeviceGroup::query()->where('system_kind', OuTargetGroups::KIND)->count());
        $this->actingAs($this->makeSuperAdmin())->post(route('admin.groups.dynamic.save', $group->id), ['mode' => 'static'])->assertSessionHasErrors('group');
    }

    private function person(string $username, string $state = 'active'): DirectoryUser
    {
        return DirectoryUser::query()->create(['username' => $username, 'state' => $state, 'source' => 'ldap:x']);
    }

    private function studentsWith(DirectoryUser ...$people): DirectoryGroup
    {
        $group = DirectoryGroup::query()->create(['name' => 'students', 'kind' => 'static', 'source' => 'ldap:x']);
        foreach ($people as $p) {
            DirectoryGroupMember::query()->create(['group_id' => $group->id, 'member_type' => 'user', 'member_id' => $p->id, 'source' => 'ldap:x']);
        }

        return $group;
    }

    public function test_only_per_user_registry_versions_can_follow_people(): void
    {
        $group = $this->studentsWith($this->person('student001'));
        $this->assign($this->version('HKLM\\SOFTWARE\\Policies\\Lab'), ['target_type' => 'directory_group', 'target_id' => $group->id])->assertSessionHasErrors('target_type');
        $this->assertSame(0, DB::table('user_policy_assignments')->count());
    }

    public function test_a_policy_for_a_directory_group_is_sent_where_its_people_sign_in(): void
    {
        $student = $this->person('student001');
        $staff = $this->person('staff001');
        $gone = $this->person('student009', 'disabled');
        $group = $this->studentsWith($student, $gone);
        $version = $this->version('HKCU\\Software\\Policies\\Microsoft\\Windows\\System', 'DisableCMD');
        $this->assign($version, ['target_type' => 'directory_group', 'target_id' => $group->id])->assertSessionHasNoErrors();
        $pc = $this->makeDevice(['hostname' => 'LAB1-PC01']);

        // staff001 and the disabled student get nothing; student001 does, on this PC only.
        $this->postJson('/api/v1/device/signed-in-users', ['device_id' => $pc->id, 'accounts' => ['DMSLAB\\staff001', 'DMSLAB\\student009']])->assertOk()->assertJson(['queued' => 0]);
        $this->postJson('/api/v1/device/signed-in-users', ['device_id' => $pc->id, 'accounts' => ['DMSLAB\\staff001', 'DMSLAB\\Student001', 'bad name', 'X\\y\\z']])->assertOk()->assertJson(['queued' => 1]);
        $job = DmsJob::query()->where('job_type', 'apply_policy')->where('target_id', $pc->id)->sole();
        $this->assertSame(['accounts' => ['DMSLAB\\Student001']], $job->payload['user_scope']);
        $listed = collect($this->getJson('/api/v1/device/policies?device_id='.$pc->id)->assertOk()->json('policies'))->pluck('policy_version_id');
        $this->assertContains($version->id, $listed);

        // Same people again: nothing new. Nobody signed in: the PC stops listing it.
        $this->postJson('/api/v1/device/signed-in-users', ['device_id' => $pc->id, 'accounts' => ['DMSLAB\\student001']])->assertOk()->assertJson(['queued' => 0]);
        $this->postJson('/api/v1/device/signed-in-users', ['device_id' => $pc->id, 'accounts' => []])->assertOk()->assertJson(['removed' => 1]);
        $this->assertNotContains($version->id, collect($this->getJson('/api/v1/device/policies?device_id='.$pc->id)->json('policies'))->pluck('policy_version_id'));
    }

    public function test_one_person_by_user_name_and_assigning_while_signed_in_sends_at_once(): void
    {
        $this->person('staff001');
        $pc = $this->makeDevice(['hostname' => 'OFFICE-01']);
        $this->postJson('/api/v1/device/signed-in-users', ['device_id' => $pc->id, 'accounts' => ['DMSLAB\\staff001']])->assertOk();
        $version = $this->version('HKCU\\Software\\Policies\\Lab', 'Wallpaper');

        $this->assign($version, ['target_type' => 'directory_user', 'target_username' => 'nobody'])->assertSessionHasErrors('target_username');
        $this->assign($version, ['target_type' => 'directory_user', 'target_username' => 'STAFF001'])->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Assigned to people. It reaches them on every managed PC they sign in to; sent now to 1 PC(s) where they are signed in.');
        $this->assertSame(1, DmsJob::query()->where('job_type', 'apply_policy')->where('target_id', $pc->id)->count());

        $page = $this->actingAs($this->makeSuperAdmin())->get(route('admin.policies.show', $version->policy_id))->assertOk();
        $page->assertSee('data-user-assignment="directory_user"', false);

        $assignment = DB::table('user_policy_assignments')->sole();
        $this->actingAs($this->makeSuperAdmin())->delete(route('admin.policies.versions.user-assignments.delete', [$version->policy_id, $version->id, $assignment->id]))->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('device_user_policy_deliveries')->count());
    }

    public function test_the_assignment_texts_are_turkish(): void
    {
        $version = $this->version('HKCU\\Software\\Policies\\Lab', 'Wallpaper');
        $this->person('staff001');
        $this->assign($version, ['target_type' => 'directory_user', 'target_username' => 'staff001']);
        $html = (string) $this->actingAs($this->makeSuperAdmin())->get(route('admin.policies.show', $version->policy_id))->assertOk()->getContent();
        $missing = array_filter(app(\App\Support\UiTextLocalizer::class)->untranslated($html, 'tr', ['DMS', 'PC', 'OU', 'HKCU']),
            fn ($p) => str_contains($p, 'OU') || str_contains($p, 'erson') || str_contains($p, 'eople') || str_contains($p, 'user name'));
        $this->assertSame([], array_values($missing));
    }
}
