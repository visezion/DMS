<?php

namespace Tests\Feature\Identity;

use App\Integrations\Connectors\Ldap\LdapAdapter;
use App\Integrations\Connectors\LdapConnector;
use App\Models\ConnectorInstance;
use App\Models\Identity\DirectoryComputer;
use App\Models\Identity\DirectoryGroup;
use App\Models\Identity\DirectoryGroupMember;
use App\Models\Identity\DirectoryUser;
use App\Models\User;
use App\Services\Identity\DirectoryService;
use App\Services\Identity\Sync\LdapSyncService;
use App\Services\Integrations\ConnectorManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeLdapAdapter as F;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

class LdapSyncTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private const BASE = 'DC=example,DC=org';

    protected function setUp(): void
    {
        parent::setUp();
        F::reset();
        $this->app->bind(LdapAdapter::class, F::class);
    }

    private function ldap(array $over = []): ConnectorInstance
    {
        $mgr = app(ConnectorManager::class);
        $i = $mgr->create('ldap', 'Campus AD', $over + [
            'host' => 'dc1.example.org', 'encryption' => 'ldaps', 'base_dn' => self::BASE,
            'bind_dn' => 'CN=reader,OU=Service,'.self::BASE, 'bind_password' => 'reader-pass-9876',
            'sync_groups' => true, 'sync_computers' => true,
        ]);

        return $mgr->setEnabled($i, true);
    }

    private function user(string $sam, array $extra = []): array
    {
        return F::entry("CN={$sam},OU=Lab 1,OU=Campus,".self::BASE, $extra + [
            'sAMAccountName' => $sam, 'displayName' => ucfirst($sam).' Person', 'mail' => "{$sam}@example.org",
            'department' => 'Science', 'objectGUID' => "guid-{$sam}", 'userAccountControl' => '512',
        ]);
    }

    private function script(array $users, array $groups = [], array $computers = []): void
    {
        F::$entries = ['users' => $users, 'groups' => $groups, 'computers' => $computers];
    }

    private function sync(ConnectorInstance $i, bool $dry = false, bool $force = false): array
    {
        return app(LdapSyncService::class)->run($i->fresh(), $dry, $force);
    }

    public function test_first_sync_creates_ous_people_groups_membership_and_computers(): void
    {
        $i = $this->ldap();
        $this->script(
            [$this->user('ann'), $this->user('bob', ['userAccountControl' => '514'])],
            [
                F::entry('CN=Staff,OU=Groups,'.self::BASE, ['cn' => 'Staff', 'objectGUID' => 'g-staff', 'member' => ['CN=ann,OU=Lab 1,OU=Campus,'.self::BASE, 'CN=Teachers,OU=Groups,'.self::BASE, 'CN=gone,'.self::BASE]]),
                F::entry('CN=Teachers,OU=Groups,'.self::BASE, ['cn' => 'Teachers', 'objectGUID' => 'g-teach', 'member' => ['CN=bob,OU=Lab 1,OU=Campus,'.self::BASE]]),
            ],
            [F::entry('CN=LAB1-PC01,OU=Computers,'.self::BASE, ['cn' => 'LAB1-PC01', 'dNSHostName' => 'lab1-pc01.example.org', 'operatingSystem' => 'Windows 11', 'objectGUID' => 'c1'])],
        );
        $r = $this->sync($i);

        $this->assertNull($r['aborted']);
        $this->assertSame(2, $r['users']['create']);
        $this->assertSame(1, $r['users']['create'] - 1);
        $source = 'ldap:'.$i->id;
        $ann = DirectoryUser::query()->where('username', 'ann')->first();
        $this->assertSame($source, $ann->source);
        $this->assertSame('active', $ann->state);
        $this->assertSame('disabled', DirectoryUser::query()->where('username', 'bob')->first()->state);
        $this->assertSame('/Campus/Lab 1', \App\Models\Identity\DirectoryOu::query()->find($ann->ou_id)->path);
        $this->assertSame(1, DirectoryComputer::query()->count());
        $this->assertSame(1, $r['memberships']['unresolved']);

        // nesting resolved: bob is in Teachers, Teachers is in Staff
        $staff = DirectoryGroup::query()->where('name', 'Staff')->first();
        $this->assertEqualsCanonicalizing([$ann->id, DirectoryUser::query()->where('username', 'bob')->first()->id], app(DirectoryService::class)->effectiveUserIds($staff->id));
        $this->assertSame($source, DirectoryGroupMember::query()->where('group_id', $staff->id)->first()->source);

        // second run: nothing to do
        $r2 = $this->sync($i);
        $this->assertSame(0, $r2['users']['create'] + $r2['users']['update'] + $r2['groups']['create'] + $r2['memberships']['added']);
        $this->assertSame(2, $r2['users']['unchanged']);
    }

    public function test_updates_and_re_enable_flow_from_source(): void
    {
        $i = $this->ldap();
        $this->script([$this->user('ann', ['userAccountControl' => '514'])]);
        $this->sync($i);
        $ann = DirectoryUser::query()->where('username', 'ann')->first();
        $this->assertSame('disabled', $ann->state);

        $this->script([$this->user('ann', ['department' => 'Maths', 'title' => 'Head'])]);
        $r = $this->sync($i);
        $ann->refresh();
        $this->assertSame('active', $ann->state);
        $this->assertNull($ann->disabled_at);
        $this->assertSame('Maths', $ann->department);
        $this->assertSame('Head', $ann->title);
        $this->assertSame(1, $r['users']['enable']);
    }

    public function test_dry_run_changes_nothing_but_reports_exactly(): void
    {
        $i = $this->ldap();
        $this->script([$this->user('ann'), $this->user('bob')], [F::entry('CN=Staff,'.self::BASE, ['cn' => 'Staff', 'objectGUID' => 'gs', 'member' => ['CN=ann,OU=Lab 1,OU=Campus,'.self::BASE]])]);
        $preview = $this->sync($i, true);
        $this->assertTrue($preview['dry_run']);
        $this->assertSame(2, $preview['users']['create']);
        $this->assertContains('Add person ann', $preview['changes']);
        $this->assertSame(0, DirectoryUser::query()->count());
        $this->assertSame(0, DirectoryGroup::query()->count());
        $this->assertSame(0, \App\Models\Identity\DirectoryOu::query()->count());

        $real = $this->sync($i);
        $this->assertSame($preview['users']['create'], $real['users']['create']);
        $this->assertSame(2, DirectoryUser::query()->count());
    }

    public function test_missing_objects_are_deprovisioned_after_n_syncs_and_restored_when_seen(): void
    {
        $i = $this->ldap(['missing_syncs' => 3]);
        $people = [];
        foreach (range(1, 12) as $n) {
            $people[] = $this->user('u'.$n);
        }
        $this->script($people);
        $this->sync($i);

        $this->script(array_slice($people, 1)); // u1 disappears
        $this->sync($i);
        $this->sync($i);
        $u1 = DirectoryUser::query()->where('username', 'u1')->first();
        $this->assertSame('active', $u1->state);
        $this->assertSame(2, $u1->missing_syncs);

        $r = $this->sync($i); // third miss
        $this->assertSame(1, $r['users']['deprovision']);
        $this->assertSame('disabled', $u1->fresh()->state);
        $this->assertNotNull($u1->fresh()->disabled_at);

        $this->script($people); // back
        $r = $this->sync($i);
        $this->assertSame('active', $u1->fresh()->state);
        $this->assertSame(0, $u1->fresh()->missing_syncs);
    }

    public function test_delete_missing_option_marks_deleted(): void
    {
        $i = $this->ldap(['missing_syncs' => 1, 'delete_missing' => true]);
        $people = array_map(fn ($n) => $this->user('p'.$n), range(1, 12));
        $this->script($people);
        $this->sync($i);
        $this->script(array_slice($people, 1));
        $this->sync($i);
        $this->assertSame('deleted', DirectoryUser::query()->where('username', 'p1')->first()->state);
    }

    public function test_safety_brake_refuses_empty_read_and_mass_deprovisioning(): void
    {
        $i = $this->ldap(['missing_syncs' => 1]);
        $people = array_map(fn ($n) => $this->user('q'.$n), range(1, 20));
        $this->script($people);
        $this->sync($i);

        $this->script([]);
        $r = $this->sync($i);
        $this->assertNotNull($r['aborted']);
        $this->assertSame(20, DirectoryUser::query()->where('state', 'active')->count());

        $this->script(array_slice($people, 0, 5)); // 15 of 20 would be disabled
        $r = $this->sync($i);
        $this->assertStringContainsString('at once', (string) $r['aborted']);
        $this->assertSame(20, DirectoryUser::query()->where('state', 'active')->count());

        $r = $this->sync($i, false, true); // forced
        $this->assertNull($r['aborted']);
        $this->assertSame(5, DirectoryUser::query()->where('state', 'active')->count());
    }

    public function test_name_clash_with_local_person_is_a_conflict_not_a_takeover(): void
    {
        app(DirectoryService::class)->createUser(['username' => 'ann', 'department' => 'Local']);
        $i = $this->ldap();
        $this->script([$this->user('ann')]);
        $r = $this->sync($i);
        $this->assertSame(1, $r['users']['conflict']);
        $ann = DirectoryUser::query()->where('username', 'ann')->first();
        $this->assertSame('local', $ann->source);
        $this->assertSame('Local', $ann->department);
    }

    public function test_transport_security_is_required_by_default(): void
    {
        $i = $this->ldap(['encryption' => 'none']);
        $r = $this->sync($i);
        $this->assertStringContainsString('unencrypted', (string) $r['aborted']);
        $this->assertSame([], F::$opened);

        $lab = app(ConnectorManager::class)->update($i, 'Campus AD', ['host' => 'dc1.example.org', 'encryption' => 'none', 'allow_plaintext' => true, 'base_dn' => self::BASE, 'bind_dn' => 'CN=reader,'.self::BASE, 'sync_groups' => true, 'sync_computers' => true]);
        $this->script([$this->user('lab')]);
        $this->assertNull($this->sync($lab)['aborted']);
        $this->assertSame('none', F::$opened[0]['encryption']);

        // and the secure defaults reach the adapter
        F::reset();
        $this->script([$this->user('x')]);
        $secure = $this->ldap();
        $this->sync($secure);
        $this->assertSame('ldaps', F::$opened[0]['encryption']);
        $this->assertTrue(F::$opened[0]['tls_verify']);
        $this->assertSame(636, F::$opened[0]['port']);
        $this->assertSame('reader-pass-9876', F::$opened[0]['bind_password']);
    }

    public function test_health_check_and_bind_failure_message_never_leaks_the_password(): void
    {
        $i = $this->ldap();
        $h = app(ConnectorManager::class)->checkHealth($i);
        $this->assertTrue($h->ok);

        F::$failOpen = 'The directory refused the bind account: invalid credentials reader-pass-9876';
        $r = $this->sync($i);
        $this->assertStringNotContainsString('reader-pass-9876', (string) $r['aborted']);
        $this->assertStringContainsString('refused', (string) $r['aborted']);
        $this->assertFalse(app(ConnectorManager::class)->checkHealth($i->fresh())->ok);
    }

    public function test_filters_must_be_single_balanced_expressions(): void
    {
        $this->assertTrue(LdapConnector::validFilter('(&(objectClass=user)(objectCategory=person))'));
        $this->assertTrue(LdapConnector::validFilter('(cn=a\\29b)'));
        $this->assertFalse(LdapConnector::validFilter('(objectClass=user)(cn=*)'));
        $this->assertFalse(LdapConnector::validFilter('objectClass=user'));
        $this->assertFalse(LdapConnector::validFilter('(objectClass=user'));
        $this->assertFalse(LdapConnector::validFilter(')(cn=*'));

        $i = $this->ldap(['user_filter' => '(objectClass=user)(cn=*)']);
        $this->assertStringContainsString('balanced', (string) $this->sync($i)['aborted']);
    }

    public function test_dn_to_ou_path(): void
    {
        $this->assertSame('/Campus/Lab 1', LdapConnector::ouPath('CN=Ann,OU=Lab 1,OU=Campus,DC=example,DC=org', 'DC=example,DC=org'));
        $this->assertSame('', LdapConnector::ouPath('CN=Ann,DC=example,DC=org', 'DC=example,DC=org'));
        $this->assertSame('/Staff', LdapConnector::ouPath('CN=Smith\\, Ann,OU=Staff,DC=example,DC=org', 'DC=example,DC=org'));
    }

    public function test_sourced_objects_are_read_only_in_the_console_and_sync_report_is_stored(): void
    {
        $i = $this->ldap();
        $this->script([$this->user('ann')]);
        $this->sync($i);
        $admin = $this->grantSuperAdmin(User::factory()->create());
        $ann = DirectoryUser::query()->where('username', 'ann')->first();

        $this->actingAs($admin)->get('/admin/directory/users/'.$ann->id)->assertOk()->assertSee('read-only here', false);
        $this->actingAs($admin)->post('/admin/directory/users/'.$ann->id.'/state', ['state' => 'disabled'])->assertSessionHasErrors('directory');
        $this->assertSame('active', $ann->fresh()->state);

        $this->actingAs($admin)->get('/admin/directory/sources')->assertOk()->assertSee('Campus AD')->assertSee('Last sync');
        $this->actingAs($admin)->post('/admin/directory/sources/'.$i->id.'/sync', ['mode' => 'preview'])->assertRedirect();
        $this->actingAs($admin)->post('/admin/directory/sources/'.$i->id.'/sync', ['mode' => 'run'])->assertRedirect();
        $this->assertNotNull(app(LdapSyncService::class)->lastReport($i));
    }

    public function test_console_command_runs_the_sync(): void
    {
        $this->ldap();
        $this->script([$this->user('cmd')]);
        $this->artisan('dms:directory:sync')->assertSuccessful();
        $this->assertSame(1, DirectoryUser::query()->where('username', 'cmd')->count());
        $this->artisan('dms:identity:run-due')->assertSuccessful();
    }

    private function openldap(array $over = []): ConnectorInstance
    {
        return $this->ldap($over + [
            'user_filter' => '(objectClass=inetOrgPerson)', 'group_filter' => '(|(objectClass=groupOfNames)(objectClass=groupOfUniqueNames)(objectClass=posixGroup))',
            'attr_username' => 'uid', 'attr_id' => 'entryUUID', 'attr_disabled' => 'nsAccountLock',
            'attr_group_member' => 'member, uniqueMember, memberUid', 'attr_expires' => 'shadowExpire',
            'extra_attributes' => 'eduPersonAffiliation, employeeType, userPassword, sambaNTPassword',
        ]);
    }

    private function person(string $uid, array $extra = []): array
    {
        return F::entry("uid={$uid},ou=People,".self::BASE, $extra + ['uid' => $uid, 'cn' => ucfirst($uid), 'entryUUID' => "u-{$uid}"]);
    }

    public function test_openldap_group_types_member_unique_member_member_uid_and_primary_gid(): void
    {
        $i = $this->openldap();
        $this->script(
            [$this->person('ann', ['gidNumber' => '5000']), $this->person('bob'), $this->person('cem', ['gidNumber' => '5000'])],
            [
                F::entry('cn=lecturers,ou=Groups,'.self::BASE, ['cn' => 'lecturers', 'entryUUID' => 'g1', 'uniqueMember' => ['uid=ann,ou=People,'.self::BASE."#'0101'B", 'uid=bob,ou=People,'.self::BASE]]),
                F::entry('cn=students,ou=Groups,'.self::BASE, ['cn' => 'students', 'entryUUID' => 'g2', 'memberUid' => ['cem', 'Bob', 'nobody'], 'gidNumber' => '6000']),
                F::entry('cn=staff,ou=Groups,'.self::BASE, ['cn' => 'staff', 'entryUUID' => 'g3', 'gidNumber' => '5000', 'member' => ['cn=lecturers,ou=Groups,'.self::BASE]]),
            ],
        );
        $r = $this->sync($i);
        $this->assertNull($r['aborted']);
        $id = fn (string $u) => DirectoryUser::query()->where('username', $u)->value('id');
        $dir = app(DirectoryService::class);
        $group = fn (string $n) => DirectoryGroup::query()->where('name', $n)->value('id');

        $this->assertEqualsCanonicalizing([$id('ann'), $id('bob')], $dir->effectiveUserIds($group('lecturers')));
        $this->assertEqualsCanonicalizing([$id('cem'), $id('bob')], $dir->effectiveUserIds($group('students')));
        // primary gidNumber 5000 (ann, cem) plus the nested lecturers group (ann, bob)
        $this->assertEqualsCanonicalizing([$id('ann'), $id('bob'), $id('cem')], $dir->effectiveUserIds($group('staff')));
        $this->assertSame(1, $r['memberships']['unresolved']); // memberUid "nobody"

        $r2 = $this->sync($i);
        $this->assertSame(0, $r2['memberships']['added'] + $r2['memberships']['removed']);
    }

    public function test_ppolicy_administrator_lock_disables_but_temporary_lockout_does_not(): void
    {
        $i = $this->openldap();
        $this->script([
            $this->person('ann', ['pwdAccountLockedTime' => '000001010000Z']),
            $this->person('bob', ['pwdAccountLockedTime' => '20261206101500Z']),
            $this->person('cem'),
        ]);
        $this->sync($i);
        $ann = DirectoryUser::query()->where('username', 'ann')->first();
        $bob = DirectoryUser::query()->where('username', 'bob')->first();
        $this->assertSame('disabled', $ann->state);
        $this->assertSame('locked', $ann->custom_attributes['dms.lock']);
        $this->assertSame('locked', $ann->custom_attributes['dms.disabled_reason']);
        $this->assertSame('active', $bob->state);
        $this->assertSame('lockout', $bob->custom_attributes['dms.lock']);

        // the administrator unlocks ann: she comes back and the lock keys go away
        $this->script([$this->person('ann'), $this->person('bob'), $this->person('cem')]);
        $r = $this->sync($i);
        $ann->refresh();
        $this->assertSame('active', $ann->state);
        $this->assertNull($ann->custom_attributes);
        $this->assertSame(1, $r['users']['enable']);
    }

    public function test_expired_accounts_are_disabled_and_future_expiry_is_recorded(): void
    {
        $i = $this->openldap();
        $past = intdiv(time(), 86400) - 2;
        $future = intdiv(time(), 86400) + 30;
        $this->script([
            $this->person('ann', ['shadowExpire' => (string) $past]),
            $this->person('bob', ['shadowExpire' => (string) $future]),
            $this->person('cem', ['shadowExpire' => '-1']),
        ]);
        $this->sync($i);
        $ann = DirectoryUser::query()->where('username', 'ann')->first();
        $bob = DirectoryUser::query()->where('username', 'bob')->first();
        $this->assertSame('disabled', $ann->state);
        $this->assertSame('expired', $ann->custom_attributes['dms.disabled_reason']);
        $this->assertSame('active', $bob->state);
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', $future * 86400), $bob->custom_attributes['dms.expires_at']);
        $this->assertSame('active', DirectoryUser::query()->where('username', 'cem')->value('state'));
    }

    public function test_extra_attributes_are_copied_without_password_attributes_and_drive_rules(): void
    {
        $i = $this->openldap();
        $this->script([
            $this->person('ann', ['eduPersonAffiliation' => ['member', 'student'], 'employeeType' => 'undergraduate', 'userPassword' => '{SSHA}secret', 'sambaNTPassword' => 'ABCDEF']),
            $this->person('bob', ['eduPersonAffiliation' => ['member', 'faculty']]),
        ]);
        $this->sync($i);
        $ann = DirectoryUser::query()->where('username', 'ann')->first();
        $this->assertSame(['edupersonaffiliation' => 'member, student', 'employeetype' => 'undergraduate'], $ann->custom_attributes);
        $this->assertStringNotContainsString('SSHA', json_encode(DirectoryUser::query()->get()->toArray()));

        $dir = app(DirectoryService::class);
        $g = $dir->createGroup('Students', 'dynamic', $dir->validateRule(['conditions' => [['attribute' => 'attr.eduPersonAffiliation', 'op' => 'has', 'value' => 'student']]]));
        $dir->refreshDynamicGroup($g);
        $this->assertSame([$ann->id], $dir->effectiveUserIds($g->id));
    }

    public function test_attribute_helpers(): void
    {
        $this->assertNull(LdapConnector::expiryTime('0', 'accountExpires'));
        $this->assertNull(LdapConnector::expiryTime('9223372036854775807', 'accountExpires'));
        $this->assertSame(1767225600, LdapConnector::expiryTime('134116992000000000', 'accountExpires')); // 2026-01-01
        $this->assertSame(1767225600, LdapConnector::expiryTime('20454', 'shadowExpire'));
        $this->assertSame(1767225600, LdapConnector::expiryTime('20260101000000Z', 'pwdEndTime'));
        $this->assertSame(1767222000, LdapConnector::expiryTime('20260101000000+0100', 'x'));
        $this->assertNull(LdapConnector::expiryTime('garbage', 'x'));
        $this->assertSame('none', LdapConnector::lockState(null));
        $this->assertSame(['member', 'uniquemember'], LdapConnector::memberAttributes('member, uniqueMember'));
        $this->assertSame(['member'], LdapConnector::memberAttributes(''));
        $this->assertSame(['employeetype'], LdapConnector::extraAttributes('employeeType userPassword unicodePwd krbPrincipalKey sambaNTPassword'));
        [$dns, $names] = LdapConnector::splitMembers(['uniquemember' => ["uid=a,dc=x#'01'B"], 'memberuid' => ['B']], ['uniquemember', 'memberuid']);
        $this->assertSame(['uid=a,dc=x'], $dns);
        $this->assertSame(['b'], $names);
    }
}
