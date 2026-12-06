<?php

namespace Tests\Feature\GroupPolicy;

use App\Models\AuditLog;
use App\Models\GroupPolicy\GpoChange;
use App\Models\GroupPolicy\GpoSettingsCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\FakeGpoLdapWriter;
use Tests\Support\FakeLdapAdapter;
use Tests\Support\FakeSambaToolRunner;
use Tests\Support\GroupPolicyFixtures;
use Tests\TestCase;

/** Changes to GPOs and links: the right samba-tool / LDAP calls, history and audit, and the safety rails. */
class GpoManagementTest extends TestCase
{
    use CreatesProtectionFixtures;
    use GroupPolicyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGroupPolicy();
        $this->sambaConnection();
        $this->actingAs($this->makeSuperAdmin());
    }

    private function lab(): string
    {
        return trim(self::LAB_GPO, '{}');
    }

    public function test_the_list_and_containers_show_the_directory(): void
    {
        $this->get(route('admin.gpo.index'))->assertOk()
            ->assertSee('Default Domain Policy')->assertSee('Students - Lab lockdown')->assertSee('Built in')
            ->assertSee('data-gpo-create', false);
        $this->get(route('admin.gpo.containers'))->assertOk()
            ->assertSee('dmslab.example')->assertSee('OU=Lab,'.self::BASE)->assertSee('Enforced');
        $this->get(route('admin.gpo.show', $this->lab()).'?tab=links')->assertOk()->assertSee('data-gpo-link="OU=Lab,'.self::BASE.'"', false);
        $this->get(route('admin.gpo.show', trim(self::DDP, '{}')))->assertOk()->assertSee('data-gpo-protected', false)->assertSee('security settings');
    }

    public function test_create_runs_samba_tool_records_history_and_audit(): void
    {
        FakeSambaToolRunner::$stdout['create'] = "GPO 'Exam mode' created as {AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE}\n";
        $this->post(route('admin.gpo.store'), ['name' => 'Exam mode'])->assertRedirect(route('admin.gpo.show', 'AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE'));

        $call = FakeSambaToolRunner::$calls[0];
        $this->assertSame('create', $call['sub']);
        $this->assertSame(['Exam mode'], $call['positionals']);
        $this->assertSame(['host' => 'dc1.dmslab.example', 'user' => 'dms-gpo', 'realm' => 'dmslab.example', 'netbios' => 'DMSLAB'], $call['target']);
        $change = GpoChange::query()->sole();
        $this->assertSame(['create', 'succeeded', '{AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE}'], [$change->action, $change->status, $change->gpo_guid]);
        $this->assertTrue(AuditLog::query()->where('action', 'gpo.create')->exists());
    }

    public function test_a_failed_create_removes_the_incomplete_gpo_it_left(): void
    {
        // Samba made the directory object, then failed on SYSVOL permissions: the half GPO appears without a name.
        FakeSambaToolRunner::$fail['create'] = 'samba-tool gpo create failed: Access Denied';
        $half = '{EA2695E7-A236-4EF6-A3DD-81CB60402A74}';
        $this->app->instance(\App\Services\GroupPolicy\GpoDirectoryReader::class, new class(app(\App\Services\GroupPolicy\GroupPolicyAvailability::class), app(\App\Integrations\Connectors\Ldap\LdapAdapter::class), $half, $this) extends \App\Services\GroupPolicy\GpoDirectoryReader {
            private int $reads = 0;

            public function __construct($a, $l, private string $half, private $test)
            {
                parent::__construct($a, $l);
            }

            public function gpos(bool $fresh = false): array
            {
                $gpos = parent::gpos($fresh);
                if (++$this->reads > 1) {
                    $gpos[] = new \App\Services\GroupPolicy\GpoRecord($this->half, 'CN='.$this->half, $this->half, 0, 0, null, null, '', '');
                }

                return $gpos;
            }
        });
        $this->post(route('admin.gpo.store'), ['name' => 'Exam mode'])->assertSessionHasErrors('gpo');
        $this->assertSame(['create', 'del'], FakeSambaToolRunner::subs());
        $this->assertSame([$half], FakeSambaToolRunner::$calls[1]['positionals']);
        $this->assertStringContainsString('removed the incomplete GPO '.$half, (string) GpoChange::query()->sole()->error);
    }

    public function test_an_incomplete_gpo_that_samba_tool_cannot_find_is_removed_from_the_directory(): void
    {
        $half = '{EA2695E7-A236-4EF6-A3DD-81CB60402A74}';
        FakeLdapAdapter::$entries['gpos'][] = FakeLdapAdapter::entry($this->gpoDn($half), ['cn' => $half, 'flags' => '0', 'versionNumber' => '0']);
        FakeSambaToolRunner::$fail['del'] = "samba-tool gpo del failed: ERROR: GPO '{$half}' does not exist";
        FakeSambaToolRunner::$fail['backup'] = 'samba-tool gpo backup failed';
        $this->post(route('admin.gpo.destroy', trim($half, '{}')), ['confirm_name' => $half])->assertRedirect(route('admin.gpo.index'));
        $this->assertSame(['dn' => $this->gpoDn($half), 'attribute' => '(delete)', 'old' => null, 'new' => null], FakeGpoLdapWriter::$writes[0]);

        // A named GPO that samba-tool fails to delete is never removed behind its back.
        FakeSambaToolRunner::$calls = [];
        $this->post(route('admin.gpo.destroy', $this->lab()), ['confirm_name' => 'Students - Lab lockdown'])->assertSessionHasErrors('gpo');
        $this->assertCount(1, FakeGpoLdapWriter::$writes);
    }

    public function test_names_are_checked_before_anything_runs(): void
    {
        $this->post(route('admin.gpo.store'), ['name' => '--content=/etc/passwd'])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.store'), ['name' => "bad\nname"])->assertSessionHasErrors('gpo');
        $this->assertSame([], FakeSambaToolRunner::$calls);
    }

    public function test_rename_and_status_use_compare_and_swap_ldap_writes(): void
    {
        $this->post(route('admin.gpo.rename', $this->lab()), ['name' => 'Students - Exam'])->assertRedirect();
        $this->post(route('admin.gpo.status', $this->lab()), ['computer' => '1', 'user' => '0'])->assertRedirect();

        $this->assertSame([
            ['dn' => $this->gpoDn(self::LAB_GPO), 'attribute' => 'displayName', 'old' => 'Students - Lab lockdown', 'new' => 'Students - Exam'],
            ['dn' => $this->gpoDn(self::LAB_GPO), 'attribute' => 'flags', 'old' => '0', 'new' => '1'],
        ], FakeGpoLdapWriter::$writes);
        $this->assertSame(['rename', 'status'], GpoChange::query()->orderBy('created_at')->pluck('action')->all());
    }

    public function test_built_in_gpos_are_never_changed(): void
    {
        $ddp = trim(self::DDP, '{}');
        $this->post(route('admin.gpo.rename', $ddp), ['name' => 'X'])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.status', $ddp), ['computer' => '0', 'user' => '0'])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.destroy', $ddp), ['confirm_name' => 'Default Domain Policy'])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.settings', $ddp), ['base_version' => 0, 'catalog' => ['user_disable_cmd' => '1']])->assertSessionHasErrors('gpo');
        $this->assertSame([], FakeGpoLdapWriter::$writes);
        $this->assertSame([], FakeSambaToolRunner::$calls);
    }

    public function test_delete_needs_the_exact_name_and_takes_a_backup_first(): void
    {
        $this->post(route('admin.gpo.destroy', $this->lab()), ['confirm_name' => 'students - lab lockdown'])->assertSessionHasErrors('gpo');
        $this->assertSame([], FakeSambaToolRunner::$calls);

        $this->post(route('admin.gpo.destroy', $this->lab()), ['confirm_name' => 'Students - Lab lockdown'])->assertRedirect(route('admin.gpo.index'));
        $this->assertSame(['backup', 'del'], FakeSambaToolRunner::subs());
        $this->assertSame([self::LAB_GPO], FakeSambaToolRunner::$calls[1]['positionals']);
        $this->assertNotNull(GpoChange::query()->where('action', 'delete')->value('backup_path'));
    }

    public function test_link_update_order_and_unlink(): void
    {
        $lab = 'OU=Lab,'.self::BASE;
        // A new link goes through samba-tool setlink with the flags.
        $this->post(route('admin.gpo.links.store'), ['dn' => 'OU=Lab,'.self::BASE, 'guid' => self::DCP, 'enforced' => '1'])->assertRedirect();
        $this->assertSame(['setlink', ['--enforce'], [$lab, self::DCP]], [FakeSambaToolRunner::$calls[0]['sub'], FakeSambaToolRunner::$calls[0]['options'], FakeSambaToolRunner::$calls[0]['positionals']]);

        // Changing an existing link rewrites gPLink with the exact old value (keeps the order).
        $this->post(route('admin.gpo.links.update'), ['dn' => $lab, 'guid' => self::LAB_GPO, 'disabled' => '1'])->assertRedirect();
        $write = FakeGpoLdapWriter::$writes[0];
        $this->assertSame(['gPLink', '[LDAP://cn='.self::LAB_GPO.',cn=policies,cn=system,'.self::BASE.';2]', '[LDAP://cn='.self::LAB_GPO.',cn=policies,cn=system,'.self::BASE.';1]'], [$write['attribute'], $write['old'], $write['new']]);

        $this->post(route('admin.gpo.links.destroy'), ['dn' => $lab, 'guid' => self::LAB_GPO])->assertRedirect();
        $this->assertSame('dellink', FakeSambaToolRunner::$calls[1]['sub']);
    }

    public function test_link_order_moves_swap_entries(): void
    {
        $lab = 'OU=Lab,'.self::BASE;
        FakeLdapAdapter::$entries['ous'][1]['gplink'] = ['[LDAP://cn='.self::DCP.',cn=policies,cn=system,'.self::BASE.';0][LDAP://cn='.self::LAB_GPO.',cn=policies,cn=system,'.self::BASE.';0]'];
        // The last entry is order 1 (LAB_GPO); move it down.
        $this->post(route('admin.gpo.links.move'), ['dn' => $lab, 'guid' => self::LAB_GPO, 'direction' => 'down'])->assertRedirect();
        $this->assertSame('[LDAP://cn='.self::LAB_GPO.',cn=policies,cn=system,'.self::BASE.';0][LDAP://cn='.self::DCP.',cn=policies,cn=system,'.self::BASE.';0]', FakeGpoLdapWriter::$writes[0]['new']);
    }

    public function test_the_domain_root_and_domain_controllers_need_a_confirmation(): void
    {
        $this->post(route('admin.gpo.links.store'), ['dn' => self::BASE, 'guid' => self::LAB_GPO])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.links.store'), ['dn' => 'OU=Domain Controllers,'.self::BASE, 'guid' => self::LAB_GPO])->assertSessionHasErrors('gpo');
        $this->assertSame([], FakeSambaToolRunner::$calls);
        $this->post(route('admin.gpo.links.store'), ['dn' => self::BASE, 'guid' => self::LAB_GPO, 'confirm_sensitive' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('setlink', FakeSambaToolRunner::$calls[0]['sub']);
    }

    public function test_containers_outside_the_directory_are_refused(): void
    {
        $this->post(route('admin.gpo.links.store'), ['dn' => 'OU=Ghost,'.self::BASE, 'guid' => self::LAB_GPO])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.links.store'), ['dn' => 'OU=Lab,DC=evil,DC=org', 'guid' => self::LAB_GPO])->assertSessionHasErrors('gpo');
        $this->assertSame([], FakeSambaToolRunner::$calls);
    }

    public function test_inheritance_block_and_the_dc_ou_rule(): void
    {
        $this->post(route('admin.gpo.containers.inheritance'), ['dn' => 'OU=Lab,'.self::BASE, 'block' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(['setinheritance', ['OU=Lab,'.self::BASE, 'block']], [FakeSambaToolRunner::$calls[0]['sub'], FakeSambaToolRunner::$calls[0]['positionals']]);
        $this->post(route('admin.gpo.containers.inheritance'), ['dn' => 'OU=Domain Controllers,'.self::BASE, 'block' => '1'])->assertSessionHasErrors('gpo');
    }

    public function test_a_failed_change_is_recorded_without_the_password(): void
    {
        FakeSambaToolRunner::$fail['setlink'] = 'samba-tool gpo setlink failed: bind as dms-gpo with '.self::GPO_PASSWORD.' refused';
        $this->post(route('admin.gpo.links.store'), ['dn' => 'OU=Lab,'.self::BASE, 'guid' => self::DCP])->assertSessionHasErrors('gpo');
        $change = GpoChange::query()->sole();
        $this->assertSame('failed', $change->status);
        $this->assertStringNotContainsString(self::GPO_PASSWORD, (string) $change->error);
        $this->assertStringNotContainsString(self::GPO_PASSWORD, json_encode(AuditLog::query()->get()->toArray()));
    }

    public function test_copy_makes_an_unlinked_gpo_with_the_registry_settings(): void
    {
        $copy = '{AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE}';
        FakeSambaToolRunner::$stdout['create'] = "GPO 'Lab copy' created as {$copy}\n";
        FakeLdapAdapter::$entries['gpos'][] = FakeLdapAdapter::entry($this->gpoDn($copy), ['cn' => $copy, 'displayName' => 'Lab copy', 'flags' => '0', 'versionNumber' => '0', 'whenChanged' => '20261204120000.0Z', 'whenCreated' => '20261204120000.0Z']);
        FakeSambaToolRunner::$settings[self::LAB_GPO] = [
            'USER|software\\policies\\microsoft\\windows\\system|disablecmd' => ['keyname' => 'Software\\Policies\\Microsoft\\Windows\\System', 'valuename' => 'DisableCMD', 'class' => 'USER', 'type' => 'REG_DWORD', 'data' => 1],
            'MACHINE|software\\policies\\lab|wallpaper' => ['keyname' => 'Software\\Policies\\Lab', 'valuename' => 'Wallpaper', 'class' => 'MACHINE', 'type' => 'REG_SZ', 'data' => 'lab.jpg'],
        ];

        $this->post(route('admin.gpo.copy', $this->lab()), ['name' => 'Lab copy'])
            ->assertRedirect(route('admin.gpo.show', trim($copy, '{}')))->assertSessionHas('status');

        $this->assertCount(2, FakeSambaToolRunner::$settings[$copy]);
        $this->assertContains('create', FakeSambaToolRunner::subs());
        $this->assertContains('load', FakeSambaToolRunner::subs());
        $this->assertSame(['create', 'settings'], GpoChange::query()->orderBy('created_at')->pluck('action')->all());
        $this->get(route('admin.gpo.show', [$this->lab(), 'tab' => 'status']))->assertOk()->assertSee('data-gpo-copy', false);
    }

    public function test_settings_are_read_then_saved_as_a_diff_without_replace(): void
    {
        FakeSambaToolRunner::$settings[self::LAB_GPO] = [
            'USER|software\\policies\\microsoft\\windows\\system|disablecmd' => ['keyname' => 'Software\\Policies\\Microsoft\\Windows\\System', 'valuename' => 'DisableCMD', 'class' => 'USER', 'type' => 'REG_DWORD', 'data' => 1],
            'MACHINE|software\\x|keep' => ['keyname' => 'Software\\X', 'valuename' => 'Keep', 'class' => 'MACHINE', 'type' => 'REG_BINARY', 'data' => [1, 2]],
            'MACHINE|software\\policies\\old|gone' => ['keyname' => 'Software\\Policies\\Old', 'valuename' => 'Gone', 'class' => 'MACHINE', 'type' => 'REG_SZ', 'data' => 'x'],
        ];
        $this->post(route('admin.gpo.settings.read', $this->lab()))->assertRedirect();
        $this->assertSame(65537, GpoSettingsCache::query()->value('version_number'));
        $this->get(route('admin.gpo.show', $this->lab()))->assertOk()->assertSee('data-gpo-settings-form', false)->assertSee('Kept as is');
        FakeSambaToolRunner::$calls = [];

        // DisableCMD 1 -> 2, Task Manager added, "Gone" dropped (not sent), the binary value is untouched.
        $this->post(route('admin.gpo.settings', $this->lab()), [
            'base_version' => 65537,
            'catalog' => ['user_disable_cmd' => '2', 'user_disable_taskmgr' => '1'],
            'advanced' => [['class' => 'MACHINE', 'keyname' => 'HKLM\\Software\\Policies\\Microsoft\\Windows\\OneDrive', 'valuename' => 'DisableFileSyncNGSC', 'type' => 'REG_DWORD', 'data' => '1']],
        ])->assertSessionHasNoErrors();

        $subs = FakeSambaToolRunner::subs();
        $this->assertSame(['show', 'show', 'remove', 'load', 'show'], $subs);
        $remove = collect(FakeSambaToolRunner::$calls)->firstWhere('sub', 'remove')['content'];
        $this->assertSame([['keyname' => 'Software\\Policies\\Old', 'valuename' => 'Gone', 'class' => 'MACHINE']], $remove);
        $load = collect(FakeSambaToolRunner::$calls)->firstWhere('sub', 'load')['content'];
        $this->assertCount(3, $load);
        $this->assertContains(['keyname' => 'Software\\Policies\\Microsoft\\Windows\\System', 'valuename' => 'DisableCMD', 'class' => 'USER', 'type' => 'REG_DWORD', 'data' => 2], $load);
        foreach (FakeSambaToolRunner::$calls as $call) {
            $this->assertNotContains('--replace', $call['options']);
        }
        $this->assertArrayHasKey('MACHINE|software\\x|keep', FakeSambaToolRunner::$settings[self::LAB_GPO]);
    }

    public function test_a_stale_editor_is_refused(): void
    {
        $this->post(route('admin.gpo.settings', $this->lab()), ['base_version' => 3, 'catalog' => ['user_disable_cmd' => '1']])->assertSessionHasErrors('gpo');
        $this->assertSame(0, GpoChange::query()->where('status', 'succeeded')->count());
    }

    public function test_invalid_settings_are_refused_with_a_reason(): void
    {
        $this->post(route('admin.gpo.settings', $this->lab()), ['base_version' => 65537, 'catalog' => ['user_disable_cmd' => '9']])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.settings', $this->lab()), ['base_version' => 65537, 'advanced' => [['class' => 'USER', 'keyname' => 'HKLM\\Software\\Policies\\X', 'valuename' => 'Y', 'type' => 'REG_DWORD', 'data' => '1']]])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.settings', $this->lab()), ['base_version' => 65537, 'advanced' => [['class' => 'MACHINE', 'keyname' => 'Software\\Policies\\X', 'valuename' => '**del.Y', 'type' => 'REG_SZ', 'data' => '']]])->assertSessionHasErrors('gpo');
        $this->assertSame([], FakeSambaToolRunner::$calls);
    }

    public function test_ous_are_created_deleted_and_computers_moved_with_safety_rules(): void
    {
        $this->post(route('admin.gpo.containers.ou.store'), ['parent_dn' => self::BASE, 'name' => 'Lab 2'])->assertSessionHasNoErrors();
        $this->assertSame(['add', ['OU=Lab 2,'.self::BASE], ['ou']], [FakeSambaToolRunner::$calls[0]['sub'], FakeSambaToolRunner::$calls[0]['positionals'], ['ou']]);
        $this->post(route('admin.gpo.containers.ou.store'), ['parent_dn' => self::BASE, 'name' => 'Bad,Name'])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.containers.ou.store'), ['parent_dn' => 'OU=Ghost,'.self::BASE, 'name' => 'X'])->assertSessionHasErrors('gpo');

        // LAB-PC01 sits in OU=Lab: the OU cannot be deleted until it is empty; Domain Controllers never.
        $this->post(route('admin.gpo.containers.ou.destroy'), ['dn' => 'OU=Lab,'.self::BASE])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.containers.ou.destroy'), ['dn' => 'OU=Domain Controllers,'.self::BASE])->assertSessionHasErrors('gpo');

        FakeSambaToolRunner::$calls = [];
        $this->post(route('admin.gpo.containers.computers.move'), ['computer' => 'LAB-PC01', 'target_dn' => 'CN=Computers,'.self::BASE])->assertSessionHasNoErrors();
        $this->assertSame(['move', ['LAB-PC01', 'CN=Computers,'.self::BASE]], [FakeSambaToolRunner::$calls[0]['sub'], FakeSambaToolRunner::$calls[0]['positionals']]);
        $this->assertSame(['ou_create', 'computer_move'], GpoChange::query()->where('status', 'succeeded')->orderBy('created_at')->pluck('action')->all());

        // A domain controller is never moved; unknown computers and the domain root are refused.
        FakeLdapAdapter::$entries['computers'][] = FakeLdapAdapter::entry('CN=DC1,OU=Domain Controllers,'.self::BASE, ['cn' => 'DC1']);
        $this->post(route('admin.gpo.containers.computers.move'), ['computer' => 'DC1', 'target_dn' => 'OU=Lab,'.self::BASE])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.containers.computers.move'), ['computer' => 'NOPE', 'target_dn' => 'OU=Lab,'.self::BASE])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.containers.computers.move'), ['computer' => 'LAB-PC01', 'target_dn' => self::BASE])->assertSessionHasErrors('gpo');
    }

    public function test_viewers_cannot_change_anything(): void
    {
        $this->actingAs($this->makeUser(['gpo.view']));
        $this->post(route('admin.gpo.store'), ['name' => 'X'])->assertForbidden();
        $this->post(route('admin.gpo.links.store'), ['dn' => 'OU=Lab,'.self::BASE, 'guid' => self::LAB_GPO])->assertForbidden();
    }
}
