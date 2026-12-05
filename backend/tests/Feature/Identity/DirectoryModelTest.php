<?php

namespace Tests\Feature\Identity;

use App\Models\Device;
use App\Models\Identity\DirectoryComputer;
use App\Models\Identity\DirectoryGroup;
use App\Models\Identity\DirectoryOu;
use App\Models\Identity\DirectoryUser;
use App\Models\User;
use App\Services\Identity\DirectoryException;
use App\Services\Identity\DirectoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

class DirectoryModelTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private function svc(): DirectoryService
    {
        return app(DirectoryService::class);
    }

    private function admin(): User
    {
        return $this->grantSuperAdmin(User::factory()->create());
    }

    public function test_ou_tree_paths_and_non_empty_delete_refused(): void
    {
        $campus = $this->svc()->createOu('Campus', null);
        $lab = $this->svc()->createOu('Lab 1', $campus->id);
        $this->assertSame('/Campus/Lab 1', $lab->path);

        $this->svc()->createUser(['username' => 'ann', 'ou_id' => $lab->id]);
        $this->expectException(DirectoryException::class);
        $this->svc()->deleteOu($lab);
    }

    public function test_duplicate_ou_and_slash_in_name_are_refused(): void
    {
        $this->svc()->createOu('Campus', null);
        try {
            $this->svc()->createOu('Campus', null);
            $this->fail('duplicate accepted');
        } catch (DirectoryException) {
        }
        $this->expectException(DirectoryException::class);
        $this->svc()->createOu('a/b', null);
    }

    public function test_user_lifecycle_records_timestamps_and_is_audited(): void
    {
        $u = $this->svc()->createUser(['username' => 'Bob', 'email' => 'bob@example.org', 'department' => 'Science', 'title' => 'Teacher', 'location' => 'B2', 'employee_id' => 'E7']);
        $this->assertSame('bob', $u->username);
        $this->assertSame('active', $u->state);

        $this->svc()->setUserState($u, 'suspended');
        $this->assertNotNull($u->fresh()->suspended_at);
        $this->svc()->setUserState($u, 'disabled');
        $this->assertNotNull($u->fresh()->disabled_at);
        $this->svc()->setUserState($u, 'deleted');
        $this->assertNotNull($u->fresh()->deleted_at);
        $this->svc()->setUserState($u, 'active');
        $fresh = $u->fresh();
        $this->assertNull($fresh->deleted_at);
        $this->assertNull($fresh->disabled_at);
        $this->assertSame(4, \App\Models\AuditLog::query()->where('action', 'directory.user.state')->count());

        // the deleted user name can be reused only while the earlier person is deleted
        $this->svc()->setUserState($u, 'deleted');
        $again = $this->svc()->createUser(['username' => 'bob']);
        $this->assertNotSame($u->id, $again->id);
    }

    public function test_sourced_people_and_groups_are_read_only(): void
    {
        $u = $this->svc()->createUser(['username' => 'carl', 'department' => 'IT'], null, 'ldap:abc', 'guid-1');
        try {
            $this->svc()->updateUser($u, ['username' => 'carl', 'department' => 'Finance']);
            $this->fail('edit of sourced field accepted');
        } catch (DirectoryException $e) {
            $this->assertStringContainsString('read-only', $e->getMessage());
        }
        // the link to a console account is the one thing that may change
        $this->svc()->updateUser($u, ['console_user_id' => 5]);
        $this->assertSame(5, (int) $u->fresh()->console_user_id);

        try {
            $this->svc()->setUserState($u, 'disabled');
            $this->fail('state change of sourced person accepted');
        } catch (DirectoryException) {
        }
        $this->svc()->setUserState($u, 'disabled', null, true); // sync may

        $g = $this->svc()->createGroup('Staff', 'static', null, null, null, null, 'ldap:abc', 'g1');
        $this->expectException(DirectoryException::class);
        $this->svc()->addMember($g, 'user', $u->id);
    }

    public function test_nested_groups_effective_membership_and_cycle_protection(): void
    {
        $a = $this->svc()->createUser(['username' => 'a']);
        $b = $this->svc()->createUser(['username' => 'b']);
        $staff = $this->svc()->createGroup('Staff', 'static');
        $teachers = $this->svc()->createGroup('Teachers', 'static');
        $all = $this->svc()->createGroup('Everyone', 'static');
        $this->svc()->addMember($teachers, 'user', $a->id);
        $this->svc()->addMember($staff, 'user', $b->id);
        $this->svc()->addMember($staff, 'group', $teachers->id);
        $this->svc()->addMember($all, 'group', $staff->id);

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->svc()->effectiveUserIds($all->id));
        $this->assertEqualsCanonicalizing([$teachers->id, $staff->id, $all->id], $this->svc()->groupsOfMember('user', $a->id));

        try {
            $this->svc()->addMember($teachers, 'group', $all->id); // would close a loop
            $this->fail('cycle accepted');
        } catch (DirectoryException $e) {
            $this->assertStringContainsString('contain itself', $e->getMessage());
        }
        $this->expectException(DirectoryException::class);
        $this->svc()->addMember($staff, 'group', $staff->id);
    }

    public function test_dynamic_group_follows_attributes(): void
    {
        $s1 = $this->svc()->createUser(['username' => 's1', 'department' => 'Science']);
        $m1 = $this->svc()->createUser(['username' => 'm1', 'department' => 'Maths']);
        $rule = ['match' => 'all', 'conditions' => [['attribute' => 'department', 'op' => 'equals', 'value' => 'science']]];
        $g = $this->svc()->createGroup('Science staff', 'dynamic', $rule);
        $this->assertEqualsCanonicalizing([$s1->id], $this->svc()->effectiveUserIds($g->id));

        $this->svc()->updateUser($m1, ['username' => 'm1', 'department' => 'Science']);
        $this->assertEqualsCanonicalizing([$s1->id, $m1->id], $this->svc()->effectiveUserIds($g->id));

        $this->svc()->setUserState($s1, 'disabled');
        $this->assertEqualsCanonicalizing([$m1->id], $this->svc()->effectiveUserIds($g->id));

        try {
            $this->svc()->addMember($g, 'user', $s1->id);
            $this->fail('manual member of dynamic group accepted');
        } catch (DirectoryException) {
        }
        $this->expectException(DirectoryException::class);
        $this->svc()->createGroup('Bad', 'dynamic', ['conditions' => [['attribute' => 'password', 'op' => 'equals', 'value' => 'x']]]);
    }

    public function test_dynamic_rule_any_in_and_custom_attribute(): void
    {
        $u = $this->svc()->createUser(['username' => 'k', 'department' => 'Art', 'custom_attributes' => ['cost' => '4711']]);
        $rule = $this->svc()->validateRule(['match' => 'any', 'conditions' => [
            ['attribute' => 'department', 'op' => 'in', 'value' => 'Music, Art'],
            ['attribute' => 'attr.cost', 'op' => 'equals', 'value' => '0000'],
        ]]);
        $this->assertTrue($this->svc()->userMatchesRule($u, $rule));
        $rule['match'] = 'all';
        $this->assertFalse($this->svc()->userMatchesRule($u, $rule));
    }

    public function test_computers_link_to_devices_once(): void
    {
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB1-PC01', 'os_name' => 'Windows 11', 'agent_version' => '1', 'status' => 'online', 'tags' => []]);
        $c = $this->svc()->createComputer('lab1-pc01.example.org');
        $this->assertSame(1, $this->svc()->autoLinkDevices());
        $this->assertSame($device->id, $c->fresh()->device_id);

        $other = $this->svc()->createComputer('SPARE');
        try {
            $this->svc()->linkDevice($other, $device->id);
            $this->fail('one device linked twice');
        } catch (DirectoryException) {
        }
        $this->expectException(DirectoryException::class);
        $this->svc()->linkDevice($other, (string) Str::uuid());
    }

    public function test_csv_import_preview_apply_update_and_errors(): void
    {
        $this->svc()->createUser(['username' => 'old', 'department' => 'X']);
        $this->svc()->createUser(['username' => 'ext'], null, 'ldap:z', 'e1');
        $csv = "username,display_name,email,department,ou,state\nnew1,New One,new1@example.org,Science,/Campus/Lab,active\nold,Old Person,,Maths,,\next,Hijack,,,,\n,Nobody,,,,\nbad,Bad Mail,not-an-email,,,\nnew1,Dup,,,,\n";

        $preview = $this->svc()->importCsv($csv, false);
        $this->assertSame(1, $preview['created']);
        $this->assertSame(1, $preview['updated']);
        $this->assertGreaterThanOrEqual(4, count($preview['errors']));
        $this->assertSame(0, DirectoryUser::query()->where('username', 'new1')->count());

        $applied = $this->svc()->importCsv($csv, true);
        $this->assertSame(1, $applied['created']);
        $this->assertSame('Maths', DirectoryUser::query()->where('username', 'old')->first()->department);
        $this->assertNull(DirectoryUser::query()->where('username', 'ext')->first()->display_name);
        $this->assertNotNull(DirectoryOu::query()->where('path', '/Campus/Lab')->first());
    }

    public function test_csv_requires_username_header_and_export_neutralises_formulas(): void
    {
        try {
            $this->svc()->importCsv("email\na@b.co\n", false);
            $this->fail('missing header accepted');
        } catch (DirectoryException) {
        }
        $this->svc()->createUser(['username' => 'evil', 'display_name' => '=HYPERLINK("http://x","y")', 'title' => '+cmd']);
        $csv = $this->svc()->exportCsv();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'+cmd", $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
    }

    public function test_pages_list_search_detail_edit_import_export(): void
    {
        $admin = $this->admin();
        $this->svc()->createUser(['username' => 'zoe', 'display_name' => 'Zoe Zed', 'department' => 'Science']);
        $this->svc()->createUser(['username' => 'ext1', 'display_name' => 'External One'], null, 'ldap:abc', 'x1');
        $local = DirectoryUser::query()->where('username', 'zoe')->first();
        $ext = DirectoryUser::query()->where('username', 'ext1')->first();

        $this->actingAs($admin)->get('/admin/directory')->assertOk()->assertSee('Directory');
        $this->actingAs($admin)->get('/admin/directory/users?q=zoe')->assertOk()->assertSee('Zoe Zed')->assertDontSee('External One');
        $this->actingAs($admin)->get('/admin/directory/users?source=directory')->assertOk()->assertSee('External One');
        $this->actingAs($admin)->get('/admin/directory/users/'.$local->id)->assertOk()->assertSee('Zoe Zed')->assertDontSee('data-readonly-note', false);
        $this->actingAs($admin)->get('/admin/directory/users/'.$ext->id)->assertOk()->assertSee('read-only here', false);

        $this->actingAs($admin)->post('/admin/directory/users/'.$local->id, ['username' => 'zoe', 'department' => 'Maths'])->assertRedirect();
        $this->assertSame('Maths', $local->fresh()->department);

        $this->actingAs($admin)->post('/admin/directory/users/'.$ext->id, ['username' => 'ext1', 'department' => 'Hack'])->assertSessionHasErrors('directory');
        $this->assertNull($ext->fresh()->department);

        $this->actingAs($admin)->post('/admin/directory/users/'.$local->id.'/state', ['state' => 'disabled'])->assertRedirect();
        $this->assertSame('disabled', $local->fresh()->state);

        $this->actingAs($admin)->post('/admin/directory/users/import', ['csv' => "username,department\nimp1,Art\n", 'mode' => 'preview'])->assertOk()->assertSee('1 to add');
        $this->assertSame(0, DirectoryUser::query()->where('username', 'imp1')->count());
        $this->actingAs($admin)->post('/admin/directory/users/import', ['csv' => "username,department\nimp1,Art\n", 'mode' => 'apply'])->assertOk();
        $this->assertSame(1, DirectoryUser::query()->where('username', 'imp1')->count());

        $export = $this->actingAs($admin)->get('/admin/directory/users/export');
        $export->assertOk();
        $this->assertStringContainsString('imp1', $export->streamedContent());
    }

    public function test_group_and_computer_pages(): void
    {
        $admin = $this->admin();
        $u = $this->svc()->createUser(['username' => 'gm']);
        $this->actingAs($admin)->post('/admin/directory/groups', ['name' => 'Lab staff', 'kind' => 'static'])->assertRedirect();
        $g = DirectoryGroup::query()->where('name', 'Lab staff')->first();
        $this->actingAs($admin)->post('/admin/directory/groups/'.$g->id.'/members', ['member_type' => 'user', 'member_id' => $u->id])->assertRedirect();
        $this->actingAs($admin)->get('/admin/directory/groups/'.$g->id)->assertOk()->assertSee('gm');

        $this->actingAs($admin)->post('/admin/directory/groups', ['name' => 'Sci', 'kind' => 'dynamic', 'rule_match' => 'all', 'rule_attribute' => ['department', ''], 'rule_op' => ['equals', 'equals'], 'rule_value' => ['Science', '']])->assertRedirect();
        $this->assertSame('dynamic', DirectoryGroup::query()->where('name', 'Sci')->first()->kind);

        $this->actingAs($admin)->post('/admin/directory/groups', ['name' => 'Bad', 'kind' => 'dynamic', 'rule_match' => 'all'])->assertSessionHasErrors('directory');

        $this->actingAs($admin)->post('/admin/directory/computers', ['name' => 'PC-9'])->assertRedirect();
        $this->actingAs($admin)->get('/admin/directory/computers?q=pc-9')->assertOk()->assertSee('PC-9');
        $this->assertSame(1, DirectoryComputer::query()->count());
    }

    public function test_pages_need_directory_permissions(): void
    {
        $plain = User::factory()->create();
        $this->actingAs($plain)->get('/admin/directory')->assertForbidden();
        $this->actingAs($plain)->get('/admin/directory/users')->assertForbidden();
        $this->actingAs($plain)->post('/admin/directory/users', ['username' => 'x'])->assertForbidden();

        $viewer = $this->grantTenantPermissions(User::factory()->create(), ['directory.view']);
        $this->actingAs($viewer)->get('/admin/directory/users')->assertOk();
        $this->actingAs($viewer)->post('/admin/directory/users', ['username' => 'x'])->assertForbidden();
        $this->actingAs($viewer)->get('/admin/directory/users/import')->assertForbidden();
    }
}
