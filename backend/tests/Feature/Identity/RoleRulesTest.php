<?php

namespace Tests\Feature\Identity;

use App\Integrations\Connectors\Ldap\LdapAdapter;
use App\Models\AuditLog;
use App\Models\ConnectorInstance;
use App\Models\ControlPlaneSetting;
use App\Models\Identity\DirectoryAdAccount;
use App\Models\Identity\DirectoryAdGroup;
use App\Models\Identity\DirectoryAdGroupMember;
use App\Models\Identity\DirectoryUser;
use App\Models\Identity\IdentityRoleRule;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Identity\DirectoryService;
use App\Services\Identity\Lifecycle\AdAccountDirectory;
use App\Services\Identity\Lifecycle\AdAccountLifecycleService;
use App\Services\Identity\Lifecycle\LifecycleSettings;
use App\Services\Identity\Logon\LogonSettings;
use App\Services\Identity\Roles\RoleRuleException;
use App\Services\Identity\Roles\RoleRuleService;
use App\Services\Identity\Sync\LdapSyncService;
use App\Services\Integrations\ConnectorManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FakeAdAccountDirectory as AD;
use Tests\Support\FakeLdapAdapter;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Role rules: OU and DMS security groups per role in Samba AD, applied by the account lifecycle. */
class RoleRulesTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private const MANAGED = 'OU=DMS Users,DC=dmslab,DC=example';
    private const GROUPS = 'OU=DMS Groups,'.self::MANAGED;

    private ConnectorInstance $ldap;
    private ConnectorInstance $samba;

    protected function setUp(): void
    {
        parent::setUp();
        AD::reset();
        FakeLdapAdapter::reset();
        $this->app->bind(LdapAdapter::class, FakeLdapAdapter::class);
        $this->app->bind(AdAccountDirectory::class, AD::class);
        $m = app(ConnectorManager::class);
        $this->ldap = $m->create('ldap', 'OpenLDAP', [
            'host' => 'ldap.example.org', 'encryption' => 'ldaps', 'base_dn' => 'dc=example,dc=org', 'bind_dn' => 'cn=search,dc=example,dc=org',
            'bind_password' => 'search-pass-4242', 'attr_username' => 'uid',
        ]);
        $this->samba = $m->create('samba_ad', 'Samba AD', [
            'hosts' => 'dc1.dmslab.example', 'bind_dn' => 'CN=dms-signin,OU=DMS Service Accounts,DC=dmslab,DC=example', 'bind_password' => 'reset-pass-9191',
            'base_dn' => 'DC=dmslab,DC=example', 'managed_ou' => self::MANAGED, 'realm' => 'dmslab.example', 'netbios_domain' => 'dmslab',
        ]);
        $this->samba->forceFill(['enabled' => true])->save();
        app(LogonSettings::class)->set(['ldap_connector_id' => $this->ldap->id, 'samba_connector_id' => $this->samba->id]);
        ControlPlaneSetting::query()->updateOrCreate(['key' => 'directory.sync.last.'.$this->ldap->id], ['value' => ['value' => [
            'finished_at' => now()->subMinutes(5)->toIso8601String(), 'aborted' => null,
        ]]]);
        app(LifecycleSettings::class)->set(['mode' => 'enforce']);
    }

    private function person(string $username, array $attrs = [], string $state = 'active'): DirectoryUser
    {
        return DirectoryUser::query()->create([
            'username' => $username, 'display_name' => ucfirst($username), 'state' => $state, 'source' => LdapSyncService::sourceFor($this->ldap),
            'external_id' => 'uuid-'.$username, 'custom_attributes' => $attrs ?: null,
        ]);
    }

    private function rules(): RoleRuleService
    {
        return app(RoleRuleService::class);
    }

    private function rule(array $over = [], ?int $actor = null): IdentityRoleRule
    {
        return $this->rules()->create($over + [
            'name' => 'Students', 'priority' => 100, 'enabled' => true, 'match' => 'all',
            'conditions' => [['attribute' => 'attr.eduPersonAffiliation', 'op' => 'has', 'value' => 'student']],
            'target_ou' => 'Students', 'ad_groups' => 'DMS Students',
        ], $actor);
    }

    private function lifecycle(bool $preview = false, bool $force = false): array
    {
        return app(AdAccountLifecycleService::class)->run(preview: $preview, force: $force);
    }

    private function inGroup(string $sam, string $group): bool
    {
        $account = AD::find($sam);

        return in_array(strtolower($account->dn), AD::membersOf('CN='.$group.','.self::GROUPS), true);
    }

    private function operator(array $permissions): User
    {
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'slug' => 'op-'.Str::random(6), 'name' => 'Operator']);
        $role->permissions()->sync(array_map(fn ($s) => (string) Permission::query()->firstOrCreate(['slug' => $s], ['name' => $s])->id, $permissions));
        $user = User::factory()->create();
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    public function test_validation_refuses_built_in_groups_bad_ous_and_attribute_only_privilege(): void
    {
        $bad = [
            [['ad_groups' => 'Domain Admins'], 'built-in'],
            [['ad_groups' => 'administrators'], 'built-in'],
            [['target_ou' => 'Students,DC=evil'], 'OU names'],
            [['target_ou' => 'a/b/c/d/e/f'], 'levels deep'],
            [['target_ou' => '', 'ad_groups' => ''], 'does nothing'],
            [['conditions' => []], 'at least one condition'],
            [['conditions' => [['attribute' => 'password', 'op' => 'equals', 'value' => 'x']]], 'Conditions can use'],
            [['ad_groups' => 'Lab Admins'], 'administrator rights'],
            [['privileged' => true, 'ad_groups' => 'Lab Helpers'], 'administrator rights'],
        ];
        foreach ($bad as [$over, $message]) {
            try {
                $this->rule($over);
                $this->fail('accepted: '.json_encode($over));
            } catch (RoleRuleException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
        $this->assertSame(0, IdentityRoleRule::query()->count());

        // A privileged rule must name a directory group; then it is saved but not in effect yet.
        $r = $this->rule(['name' => 'Lab admins', 'ad_groups' => 'Lab Admins', 'target_ou' => '', 'conditions' => [['attribute' => 'group', 'op' => 'equals', 'value' => 'it-staff']]]);
        $this->assertTrue($r->privileged);
        $this->assertSame('needs_request', $this->rules()->state($r)['status']);
        // A normal rule cannot reuse its group.
        $this->expectException(RoleRuleException::class);
        $this->rule(['name' => 'Sneaky', 'ad_groups' => 'lab admins', 'target_ou' => '']);
    }

    public function test_preview_then_enforce_places_people_in_role_ous_and_groups(): void
    {
        $dir = app(DirectoryService::class);
        $ann = $this->person('ann', ['edupersonaffiliation' => 'member, student']);
        $leo = $this->person('leo', ['edupersonaffiliation' => 'member, faculty']);
        $sam = $this->person('sam');
        $lecturers = $dir->createGroup('lecturers', 'static', null, null, null, null, LdapSyncService::sourceFor($this->ldap));
        $staff = $dir->createGroup('staff', 'static', null, null, null, null, LdapSyncService::sourceFor($this->ldap));
        $dir->addMember($staff, 'group', $lecturers->id, null, LdapSyncService::sourceFor($this->ldap));
        $dir->addMember($lecturers, 'user', $leo->id, null, LdapSyncService::sourceFor($this->ldap));
        $this->rule();
        $this->rule(['name' => 'Staff', 'priority' => 50, 'conditions' => [['attribute' => 'group', 'op' => 'equals', 'value' => 'staff']], 'target_ou' => 'Staff/Lecturers', 'ad_groups' => 'DMS Staff, DMS Printing']);
        $this->rule(['name' => 'Everyone prints', 'priority' => 200, 'conditions' => [['attribute' => 'username', 'op' => 'in', 'value' => 'ann,leo']], 'target_ou' => '', 'ad_groups' => 'DMS Printing']);
        foreach (['ann', 'leo', 'sam'] as $u) {
            AD::add($u, self::MANAGED);
        }

        $preview = $this->lifecycle(preview: true);
        $this->assertNull($preview['aborted']);
        $this->assertSame(3, $preview['role_rules']);
        $this->assertSame(2, $preview['planned']['place']);
        $this->assertSame(4, $preview['planned']['group_add']); // ann: Students, Printing; leo: Staff, Printing
        $this->assertSame(3, $preview['planned']['group_create']);
        $this->assertSame('CN=ann,'.self::MANAGED, AD::find('ann')->dn, 'preview changes nothing');
        $this->assertSame([], AD::$groups);

        $report = $this->lifecycle();
        $this->assertNull($report['aborted']);
        $this->assertNull($report['placement_aborted']);
        $this->assertSame(2, $report['done']['placed']);
        $this->assertSame(3, $report['done']['groups_created']);
        $this->assertSame(4, $report['done']['group_added']);
        $this->assertSame('CN=ann,OU=Students,'.self::MANAGED, AD::find('ann')->dn);
        $this->assertSame('CN=leo,OU=Lecturers,OU=Staff,'.self::MANAGED, AD::find('leo')->dn);
        $this->assertSame('CN=sam,'.self::MANAGED, AD::find('sam')->dn, 'no rule: stays in the managed OU');
        $this->assertContains(['ensureOu', 'OU=Staff,'.self::MANAGED], AD::$calls);
        $this->assertContains(['ensureOu', 'OU=Lecturers,OU=Staff,'.self::MANAGED], AD::$calls);
        $this->assertTrue($this->inGroup('ann', 'DMS Students'));
        $this->assertTrue($this->inGroup('ann', 'DMS Printing'));
        $this->assertTrue($this->inGroup('leo', 'DMS Staff'));
        $this->assertFalse($this->inGroup('sam', 'DMS Printing'));
        $this->assertSame(4, DirectoryAdGroupMember::query()->count());
        $this->assertSame('OU=Students,'.self::MANAGED, DirectoryAdAccount::query()->where('sam_account_name', 'ann')->value('placed_ou_dn'));
        $this->assertTrue(AuditLog::query()->where('action', 'identity.ad_account.placed')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'identity.ad_group.member_added')->exists());

        $again = $this->lifecycle();
        $this->assertSame(0, $again['done']['placed'] + $again['done']['group_added'] + $again['done']['group_removed'] + $again['done']['groups_created']);
    }

    public function test_role_change_moves_and_regroups_but_keeps_members_added_by_hand(): void
    {
        $ann = $this->person('ann', ['edupersonaffiliation' => 'student']);
        $this->rule();
        $this->rule(['name' => 'Faculty', 'conditions' => [['attribute' => 'attr.eduPersonAffiliation', 'op' => 'has', 'value' => 'faculty']], 'target_ou' => 'Faculty', 'ad_groups' => 'DMS Faculty']);
        AD::add('ann', self::MANAGED);
        AD::add('bob', self::MANAGED, false, null); // not a DMS person
        $this->lifecycle();
        $this->assertTrue($this->inGroup('ann', 'DMS Students'));
        // Someone adds bob to the DMS group by hand.
        AD::$groups[strtolower('CN=DMS Students,'.self::GROUPS)]['members'][strtolower(AD::find('bob')->dn)] = AD::find('bob')->dn;

        $ann->forceFill(['custom_attributes' => ['edupersonaffiliation' => 'faculty']])->save();
        $report = $this->lifecycle();
        $this->assertSame(1, $report['done']['placed']);
        $this->assertSame(1, $report['done']['group_removed']);
        $this->assertSame('CN=ann,OU=Faculty,'.self::MANAGED, AD::find('ann')->dn);
        $this->assertFalse($this->inGroup('ann', 'DMS Students'));
        $this->assertTrue($this->inGroup('ann', 'DMS Faculty'));
        $this->assertTrue($this->inGroup('bob', 'DMS Students'), 'a member added by hand stays');
    }

    public function test_accounts_moved_elsewhere_by_hand_disabled_people_and_quarantine_are_left_alone(): void
    {
        $this->person('ann', ['edupersonaffiliation' => 'student']);
        $this->person('cem', ['edupersonaffiliation' => 'student'], 'disabled');
        $this->rule();
        AD::add('ann', 'OU=Special,'.self::MANAGED);
        AD::add('cem', self::MANAGED);

        $report = $this->lifecycle();
        $this->assertSame('CN=ann,OU=Special,'.self::MANAGED, AD::find('ann')->dn);
        $this->assertSame(1, $report['accounts']['placed_elsewhere']);
        $this->assertTrue($this->inGroup('ann', 'DMS Students'), 'groups still follow the rules');
        $this->assertTrue(AD::find('cem')->disabled());
        $this->assertSame('CN=cem,'.self::MANAGED, AD::find('cem')->dn, 'disabled: not placed');
    }

    public function test_deleting_a_rule_moves_people_back_and_removes_its_memberships(): void
    {
        $this->person('ann', ['edupersonaffiliation' => 'student']);
        $rule = $this->rule();
        AD::add('ann', self::MANAGED);
        $this->lifecycle();
        $this->assertSame('CN=ann,OU=Students,'.self::MANAGED, AD::find('ann')->dn);

        $this->rules()->delete($rule, null);
        $report = $this->lifecycle();
        $this->assertSame(1, $report['done']['placed']);
        $this->assertSame(1, $report['done']['group_removed']);
        $this->assertSame('CN=ann,'.self::MANAGED, AD::find('ann')->dn);
        $this->assertFalse($this->inGroup('ann', 'DMS Students'));
        $this->assertNull(DirectoryAdAccount::query()->where('sam_account_name', 'ann')->value('placed_ou_dn'));
        $this->assertSame(1, DirectoryAdGroup::query()->count(), 'the group itself is never deleted');
    }

    public function test_privileged_rule_needs_the_admins_password_and_any_edit_needs_a_new_one(): void
    {
        $dir = app(DirectoryService::class);
        $it = $dir->createGroup('it-staff', 'static', null, null, null, null, LdapSyncService::sourceFor($this->ldap));
        $ivy = $this->person('ivy');
        $dir->addMember($it, 'user', $ivy->id, null, LdapSyncService::sourceFor($this->ldap));
        AD::add('ivy', self::MANAGED);
        $admin = $this->grantSuperAdmin(User::factory()->create());

        $form = ['name' => 'Lab admins', 'priority' => 100, 'enabled' => 1, 'match' => 'all', 'cond_attribute' => ['group'], 'cond_op' => ['equals'], 'cond_value' => ['it-staff'],
            'target_ou' => '', 'ad_groups' => 'Lab Admins', 'privileged' => 1];

        // wrong or missing password: the rule is not even saved
        $this->actingAs($admin)->post(route('admin.identity.logon.roles.store'), $form + ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->actingAs($admin)->post(route('admin.identity.logon.roles.store'), $form)->assertSessionHasErrors('confirm_password');
        $this->assertSame(0, IdentityRoleRule::query()->count());
        $this->assertTrue(AuditLog::query()->where('action', 'identity.role_rule.save.denied')->exists());

        // right password: saved and in effect at once, no second person
        $this->actingAs($admin)->post(route('admin.identity.logon.roles.store'), $form + ['confirm_password' => 'password'])->assertRedirect()->assertSessionHasNoErrors();
        $rule = IdentityRoleRule::query()->firstOrFail();
        $this->assertSame('active', $this->rules()->state($rule)['status']);
        $this->assertTrue(AuditLog::query()->where('action', 'identity.role_rule.save.confirmed')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'identity.role_rule.approved')->exists());

        $this->lifecycle();
        $this->assertTrue($this->inGroup('ivy', 'Lab Admins'));
        $this->assertTrue(DirectoryAdGroup::query()->where('name', 'Lab Admins')->value('privileged'));

        // An edit of who matches needs a new password; without it nothing changes.
        $edit = ['cond_value' => ['it-staff,helpdesk'], 'cond_op' => ['in']] + $form;
        $this->actingAs($admin)->post(route('admin.identity.logon.roles.update', $rule), $edit + ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame('active', $this->rules()->state($rule->fresh())['status']);
        $this->assertSame('equals', $rule->fresh()->conditions['conditions'][0]['op']);

        // The service level edit (no password) takes the rule out of effect again until it is confirmed.
        $this->rules()->update($rule->fresh(), ['name' => 'Lab admins', 'priority' => 100, 'enabled' => true, 'match' => 'all', 'conditions' => [['attribute' => 'group', 'op' => 'in', 'value' => 'it-staff,helpdesk']], 'target_ou' => '', 'ad_groups' => 'Lab Admins'], $admin->id);
        $this->assertSame('needs_request', $this->rules()->state($rule->fresh())['status']);
        $this->lifecycle();
        $this->assertFalse($this->inGroup('ivy', 'Lab Admins'));

        // Confirm with the password (the requester approves their own rule) and it is back in effect.
        $this->actingAs($admin)->post(route('admin.identity.logon.roles.request', $rule), ['reason' => 'IT staff run the lab PCs'])->assertSessionHasErrors('confirm_password');
        $this->assertSame('needs_request', $this->rules()->state($rule->fresh())['status']);
        $this->actingAs($admin)->post(route('admin.identity.logon.roles.request', $rule), ['reason' => 'IT staff run the lab PCs', 'confirm_password' => 'password'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('active', $this->rules()->state($rule->fresh())['status']);
        $this->lifecycle();
        $this->assertTrue($this->inGroup('ivy', 'Lab Admins'));

        // An edit through the page with the password is confirmed in the same step.
        $this->actingAs($admin)->post(route('admin.identity.logon.roles.update', $rule), ['cond_op' => ['equals'], 'cond_value' => ['helpdesk']] + $form + ['confirm_password' => 'password'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('active', $this->rules()->state($rule->fresh())['status']);
    }

    public function test_a_privileged_rule_that_was_already_pending_is_decided_with_a_password_by_its_requester(): void
    {
        $admin = $this->grantSuperAdmin(User::factory()->create());
        $rule = $this->rule(['name' => 'Lab admins', 'target_ou' => '', 'ad_groups' => 'Lab Admins', 'privileged' => true, 'conditions' => [['attribute' => 'username', 'op' => 'in', 'value' => 'ivy']]], $admin->id);
        $this->assertSame('needs_request', $this->rules()->state($rule)['status']);
        $this->rules()->requestApproval($rule, $admin, 'asked before the change');
        $this->assertSame('pending', $this->rules()->state($rule)['status']);

        $url = route('admin.identity.logon.roles.decide', $rule);
        $this->actingAs($admin)->post($url, ['decision' => 'approve', 'reason' => 'looks fine to me'])->assertSessionHasErrors('confirm_password');
        $this->actingAs($admin)->post($url, ['decision' => 'approve', 'reason' => 'looks fine to me', 'confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame('pending', $this->rules()->state($rule->fresh())['status']);
        $this->actingAs($admin)->post($url, ['decision' => 'approve', 'reason' => 'looks fine to me', 'confirm_password' => 'password'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('active', $this->rules()->state($rule->fresh())['status']);
    }

    public function test_placement_has_its_own_safety_limit_and_leavers_are_still_disabled(): void
    {
        app(LifecycleSettings::class)->set(['mode' => 'enforce', 'max_changes_per_run' => 2, 'max_percent_per_run' => 1]);
        for ($i = 1; $i <= 6; $i++) {
            $this->person('s'.$i, ['edupersonaffiliation' => 'student']);
            AD::add('s'.$i, self::MANAGED);
        }
        $this->person('gone', [], 'disabled');
        AD::add('gone', self::MANAGED);
        $this->rule();

        $report = $this->lifecycle();
        $this->assertNull($report['aborted']);
        $this->assertNotNull($report['placement_aborted']);
        $this->assertTrue(AD::find('gone')->disabled(), 'the leaver is disabled anyway');
        $this->assertSame('CN=s1,'.self::MANAGED, AD::find('s1')->dn);

        $forced = $this->lifecycle(force: true);
        $this->assertNull($forced['placement_aborted']);
        $this->assertSame(6, $forced['done']['placed']);
    }

    public function test_a_failing_change_is_reported_and_a_failing_group_read_never_holds_back_leavers(): void
    {
        $this->person('ann', ['edupersonaffiliation' => 'student']);
        $this->person('bea', ['edupersonaffiliation' => 'student']);
        $this->person('gone', [], 'disabled');
        $this->rule();
        AD::add('ann', self::MANAGED);
        AD::add('bea', self::MANAGED);
        AD::add('gone', self::MANAGED);
        AD::$failFor = ['bea'];

        $report = $this->lifecycle();
        $this->assertSame(1, $report['done']['placed']);
        $this->assertGreaterThanOrEqual(1, $report['done']['failed']);
        $failed = collect($report['changes'])->where('kind', 'failed')->where('sam', 'bea')->values();
        $this->assertNotEmpty($failed, 'failed placement lines reach the report');
        $this->assertStringContainsString('Insufficient access rights', $failed[0]['error']);
        $this->assertNotNull(DirectoryAdAccount::query()->where('sam_account_name', 'bea')->value('last_error'));

        AD::$failFor = [];
        AD::$failGroups = 'Operations error';
        $this->person('left', [], 'disabled');
        AD::add('left', self::MANAGED);
        $report = $this->lifecycle();
        $this->assertNull($report['aborted']);
        $this->assertStringContainsString('Operations error', (string) $report['placement_aborted']);
        $this->assertTrue(AD::find('left')->disabled(), 'the leaver is disabled even though role rules could not be checked');
    }

    public function test_groups_ou_must_be_inside_the_managed_ou(): void
    {
        $m = app(ConnectorManager::class);
        $m->update($this->samba->fresh(), 'Samba AD', array_merge((array) $this->samba->fresh()->config, ['groups_ou' => 'CN=Builtin,DC=dmslab,DC=example']), null);
        $this->person('ann', ['edupersonaffiliation' => 'student']);
        $this->rule();
        $report = $this->lifecycle();
        $this->assertStringContainsString('inside the managed OU', (string) $report['aborted']);
    }

    public function test_page_lists_tests_saves_and_deletes_rules_with_permissions(): void
    {
        $admin = $this->grantSuperAdmin(User::factory()->create());
        $viewer = $this->operator(['identity.logon.view']);
        $this->person('ann', ['edupersonaffiliation' => 'student']);

        $this->actingAs($admin)->post(route('admin.identity.logon.roles.store'), [
            'name' => 'Students', 'priority' => 10, 'enabled' => 1, 'match' => 'all',
            'cond_attribute' => ['attr.eduPersonAffiliation', ''], 'cond_op' => ['has', 'equals'], 'cond_value' => ['student', ''],
            'exc_attribute' => ['username'], 'exc_op' => ['equals'], 'exc_value' => ['guest'],
            'target_ou' => 'Students', 'ad_groups' => 'DMS Students',
        ])->assertRedirect(route('admin.identity.logon.roles'))->assertSessionHasNoErrors();
        $rule = IdentityRoleRule::query()->firstOrFail();
        $this->assertSame([['attribute' => 'username', 'op' => 'equals', 'value' => 'guest']], $rule->exceptions);

        $this->actingAs($admin)->get(route('admin.identity.logon.roles', ['test' => 'ann']))->assertOk()
            ->assertSee('data-role-test', false)->assertSee('DMS Students')->assertSee('Students');
        $this->actingAs($admin)->post(route('admin.identity.logon.roles.store'), ['name' => 'Bad', 'cond_attribute' => ['title'], 'cond_op' => ['equals'], 'cond_value' => ['x'], 'ad_groups' => 'Domain Admins'])
            ->assertSessionHasErrors('rule');

        $this->actingAs($viewer)->get(route('admin.identity.logon.roles'))->assertOk()->assertDontSee('data-role-rule-form', false);
        $this->actingAs($viewer)->post(route('admin.identity.logon.roles.store'), ['name' => 'X'])->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.identity.logon.roles.destroy', $rule))->assertForbidden();

        $this->actingAs($admin)->post(route('admin.identity.logon.roles.destroy', $rule))->assertRedirect();
        $this->assertSame(0, IdentityRoleRule::query()->count());
        $this->assertTrue(AuditLog::query()->where('action', 'identity.role_rule.deleted')->exists());
    }

    public function test_the_page_and_the_lifecycle_report_are_fully_turkish(): void
    {
        $dir = app(DirectoryService::class);
        $it = $dir->createGroup('it-staff', 'static', null, null, null, null, LdapSyncService::sourceFor($this->ldap));
        $ann = $this->person('ann', ['edupersonaffiliation' => 'student']);
        $dir->addMember($it, 'user', $ann->id, null, LdapSyncService::sourceFor($this->ldap));
        $this->person('bea', ['edupersonaffiliation' => 'student']);
        $author = $this->grantSuperAdmin(User::factory()->create());
        $this->rule(['exceptions' => [['attribute' => 'username', 'op' => 'equals', 'value' => 'guest']]], $author->id);
        $pending = $this->rule(['name' => 'Lab admins', 'target_ou' => '', 'ad_groups' => 'Lab Admins', 'conditions' => [['attribute' => 'group', 'op' => 'equals', 'value' => 'it-staff']]], $author->id);
        $this->rules()->requestApproval($pending, $author, 'IT staff run the lab PCs');
        $this->rule(['name' => 'Needs request', 'target_ou' => '', 'ad_groups' => 'Root Helpers', 'conditions' => [['attribute' => 'username', 'op' => 'in', 'value' => 'ann']], 'enabled' => false], $author->id);
        AD::add('ann', self::MANAGED);
        AD::add('bea', 'OU=Special,'.self::MANAGED);
        $this->lifecycle(preview: true);
        $this->lifecycle();
        $this->actingAs($this->grantSuperAdmin(User::factory()->create(['name' => 'DMS'])));
        $ignore = ['DMS', 'OpenLDAP', 'AD', 'OU'];

        foreach ([[], ['test' => 'ann'], ['test' => 'nobody'], ['edit' => $pending->id]] as $query) {
            $html = (string) $this->get(route('admin.identity.logon.roles', $query))->assertOk()->getContent();
            $this->assertSame([], app(\App\Support\UiTextLocalizer::class)->untranslated($html, 'tr', $ignore), 'roles '.json_encode($query));
        }
        $html = (string) $this->get(route('admin.identity.logon.lifecycle'))->assertOk()->getContent();
        $this->assertSame([], app(\App\Support\UiTextLocalizer::class)->untranslated($html, 'tr', $ignore), 'lifecycle');
    }

    public function test_a_manager_without_the_approve_permission_saves_a_privileged_rule_but_it_stays_out_of_effect(): void
    {
        $manager = $this->operator(['identity.logon.view', 'identity.logon.manage']);
        $manager->forceFill(['password' => \Illuminate\Support\Facades\Hash::make('password')])->save();
        $form = ['name' => 'Lab admins', 'priority' => 100, 'enabled' => 1, 'match' => 'all', 'cond_attribute' => ['group'], 'cond_op' => ['equals'], 'cond_value' => ['it-staff'],
            'target_ou' => '', 'ad_groups' => 'Lab Admins', 'privileged' => 1];

        $this->actingAs($manager)->post(route('admin.identity.logon.roles.store'), $form + ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame(0, IdentityRoleRule::query()->count());

        $this->actingAs($manager)->post(route('admin.identity.logon.roles.store'), $form + ['confirm_password' => 'password'])->assertRedirect()->assertSessionHasNoErrors();
        $rule = IdentityRoleRule::query()->firstOrFail();
        $this->assertSame('needs_request', $this->rules()->state($rule)['status']);
        try {
            $this->rules()->approveNow($rule, $manager);
            $this->fail('approved without the permission');
        } catch (\App\Services\Identity\Roles\RoleRuleException) {
        }

        // asking leaves it pending; an approver confirms with their password and it takes effect
        $this->actingAs($manager)->post(route('admin.identity.logon.roles.request', $rule), ['reason' => 'IT staff run the lab', 'confirm_password' => 'password'])->assertRedirect();
        $this->assertSame('pending', $this->rules()->state($rule->fresh())['status']);
        $approver = $this->grantSuperAdmin(User::factory()->create());
        $this->actingAs($approver)->post(route('admin.identity.logon.roles.decide', $rule), ['decision' => 'approve', 'reason' => 'checked it', 'confirm_password' => 'password'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('active', $this->rules()->state($rule->fresh())['status']);
    }
}
