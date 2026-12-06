<?php

namespace Tests\Feature\GroupPolicy;

use App\Models\Device;
use App\Models\GroupPolicy\GpoChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\FakeLdapAdapter;
use Tests\Support\FakeSambaToolRunner;
use Tests\Support\GroupPolicyFixtures;
use Tests\TestCase;

/** The Organisation page: the OU tree, the PCs and GPOs of the selected OU, and the changes made from it. */
class OrganisationPageTest extends TestCase
{
    use CreatesProtectionFixtures;
    use GroupPolicyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGroupPolicy();
        // A faculty OU with a lab inside it, and a PC that sits in no OU yet.
        FakeLdapAdapter::$entries['ous'][] = FakeLdapAdapter::entry('OU=Faculty,'.self::BASE, ['ou' => 'Faculty']);
        FakeLdapAdapter::$entries['ous'][] = FakeLdapAdapter::entry('OU=Robotics Lab,OU=Faculty,'.self::BASE, ['ou' => 'Robotics Lab', 'gPOptions' => '1']);
        FakeLdapAdapter::$entries['computers'][] = FakeLdapAdapter::entry('CN=NEW-PC09,CN=Computers,'.self::BASE, ['cn' => 'NEW-PC09']);
        FakeLdapAdapter::$entries['computers'][] = FakeLdapAdapter::entry('CN=ROBO-PC01,OU=Robotics Lab,OU=Faculty,'.self::BASE, ['cn' => 'ROBO-PC01']);
        $this->sambaConnection();
        $this->actingAs($this->makeSuperAdmin());
    }

    private function page(string $ou = ''): \Illuminate\Testing\TestResponse
    {
        return $this->get(route('admin.gpo.containers', $ou !== '' ? ['ou' => $ou] : []))->assertOk();
    }

    public function test_the_tree_shows_every_ou_with_its_pcs_and_the_domain_is_selected_first(): void
    {
        $this->page()
            ->assertSee('data-ou-node', false)
            ->assertSeeInOrder(['dmslab.example', 'Domain Controllers', 'Faculty', 'Robotics Lab', 'Lab'])
            ->assertSee('data-gpo-container="'.self::BASE.'"', false)
            ->assertSee('Computers in no OU')
            ->assertSee('Organisation');
    }

    public function test_an_ou_shows_its_pcs_with_their_dms_state_and_the_gpos_that_reach_it_in_precedence_order(): void
    {
        Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'lab-pc01', 'os_name' => 'Windows 11 Education', 'agent_version' => '1.8.2', 'status' => 'online', 'last_seen_at' => now()]);

        $this->page('OU=Lab,'.self::BASE)
            ->assertSee('data-gpo-container="OU=Lab,'.self::BASE.'"', false)
            ->assertSee('data-ou-pc="LAB-PC01"', false)->assertSee('Online')
            // The enforced Lab link comes first, the domain's Default Domain Policy after it.
            ->assertSeeInOrder(['data-gpo-effective', 'Students - Lab lockdown', 'linked here', 'Default Domain Policy', 'from'], false)
            // PCs from elsewhere can be added; domain controllers never.
            ->assertSee('value="NEW-PC09"', false)->assertSee('value="ROBO-PC01"', false);

        // Robotics Lab blocks inheritance: only enforced links from above reach it.
        $this->page('OU=Robotics Lab,OU=Faculty,'.self::BASE)
            ->assertSee('Blocks inheritance')->assertSee('No GPO reaches this OU.')
            ->assertSeeInOrder(['dmslab.example', 'Faculty', 'Robotics Lab']);

        $this->page('unplaced')->assertSee('data-gpo-unplaced', false)->assertSee('data-ou-pc="NEW-PC09"', false)->assertSee('Not managed by DMS');
    }

    public function test_an_unknown_ou_falls_back_to_the_domain(): void
    {
        $this->page('OU=Ghost,'.self::BASE)->assertSee('data-gpo-container="'.self::BASE.'"', false);
    }

    public function test_ous_are_renamed_and_moved_with_their_contents_and_protected_ones_refused(): void
    {
        $this->post(route('admin.gpo.containers.ou.rename'), ['dn' => 'OU=Lab,'.self::BASE, 'name' => 'Lab A'])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.gpo.containers', ['ou' => 'OU=Lab A,'.self::BASE]));
        $call = FakeSambaToolRunner::$calls[0];
        $this->assertSame([['ou'], 'rename', ['OU=Lab,'.self::BASE, 'OU=Lab A,'.self::BASE]], [$call['prefix'], $call['sub'], $call['positionals']]);

        FakeSambaToolRunner::$calls = [];
        $this->post(route('admin.gpo.containers.ou.rename'), ['dn' => 'OU=Domain Controllers,'.self::BASE, 'name' => 'DCs'])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.containers.ou.rename'), ['dn' => 'OU=Lab,'.self::BASE, 'name' => 'Faculty'])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.containers.ou.rename'), ['dn' => 'OU=Lab,'.self::BASE, 'name' => 'Bad;Name'])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.containers.ou.rename'), ['dn' => self::BASE, 'name' => 'X'])->assertSessionHasErrors('gpo');

        // Never into itself, into its own OUs or into the Domain Controllers OU.
        $this->post(route('admin.gpo.containers.ou.move'), ['dn' => 'OU=Faculty,'.self::BASE, 'parent_dn' => 'OU=Robotics Lab,OU=Faculty,'.self::BASE])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.containers.ou.move'), ['dn' => 'OU=Lab,'.self::BASE, 'parent_dn' => 'OU=Domain Controllers,'.self::BASE])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.containers.ou.move'), ['dn' => 'OU=Lab,'.self::BASE, 'parent_dn' => self::BASE])->assertSessionHasErrors('gpo');
        $this->assertSame([], FakeSambaToolRunner::$calls);

        $this->post(route('admin.gpo.containers.ou.move'), ['dn' => 'OU=Lab,'.self::BASE, 'parent_dn' => 'OU=Faculty,'.self::BASE])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.gpo.containers', ['ou' => 'OU=Lab,OU=Faculty,'.self::BASE]));
        $this->assertSame(['move', ['OU=Lab,'.self::BASE, 'OU=Faculty,'.self::BASE]], [FakeSambaToolRunner::$calls[0]['sub'], FakeSambaToolRunner::$calls[0]['positionals']]);
        $this->assertSame(['ou_rename', 'ou_move'], GpoChange::query()->where('status', 'succeeded')->orderBy('created_at')->pluck('action')->all());
    }

    public function test_several_ous_are_created_from_an_indented_list_keeping_existing_ones(): void
    {
        $names = "Faculty (OU)\n    - Lab 1\n\tLab 2\nStaff\n";
        $this->post(route('admin.gpo.containers.ou.many'), ['parent_dn' => self::BASE, 'names' => $names])->assertSessionHasNoErrors()->assertSessionHas('status', '3 OU(s) created, 1 already existed.');
        $this->assertSame(
            [['OU=Lab 1,OU=Faculty,'.self::BASE], ['OU=Lab 2,OU=Faculty,'.self::BASE], ['OU=Staff,'.self::BASE]],
            array_map(fn ($c) => $c['positionals'], FakeSambaToolRunner::$calls),
        );

        $this->post(route('admin.gpo.containers.ou.many'), ['parent_dn' => self::BASE, 'names' => str_repeat("Lab\n", 41)])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.containers.ou.many'), ['parent_dn' => self::BASE, 'names' => "Good\nBad;Name"])->assertSessionHasErrors('gpo');
    }

    public function test_several_pcs_are_added_at_once_and_a_new_gpo_is_linked_straight_away(): void
    {
        $this->post(route('admin.gpo.containers.computers.move'), ['computers' => ['NEW-PC09', 'ROBO-PC01'], 'target_dn' => 'OU=Lab,'.self::BASE])
            ->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame([['NEW-PC09', 'OU=Lab,'.self::BASE], ['ROBO-PC01', 'OU=Lab,'.self::BASE]], array_map(fn ($c) => $c['positionals'], FakeSambaToolRunner::$calls));
        $this->post(route('admin.gpo.containers.computers.move'), ['computers' => array_fill(0, 26, 'NEW-PC09'), 'target_dn' => 'OU=Lab,'.self::BASE])->assertSessionHasErrors('computers');

        FakeSambaToolRunner::$calls = [];
        $guid = '{AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE}';
        FakeSambaToolRunner::$stdout['create'] = "GPO 'Lab settings' created as $guid\n";
        FakeLdapAdapter::$entries['gpos'][] = FakeLdapAdapter::entry($this->gpoDn($guid), ['cn' => $guid, 'displayName' => 'Lab settings', 'flags' => '0', 'versionNumber' => '0']);
        $this->post(route('admin.gpo.containers.gpos.store'), ['dn' => 'OU=Faculty,'.self::BASE, 'name' => 'Lab settings'])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.gpo.show', trim($guid, '{}')));
        $this->assertSame(['create', 'setlink'], FakeSambaToolRunner::subs());
        $this->assertSame(['OU=Faculty,'.self::BASE, $guid], FakeSambaToolRunner::$calls[1]['positionals']);

        // The whole domain needs the confirmation.
        $this->post(route('admin.gpo.containers.gpos.store'), ['dn' => self::BASE, 'name' => 'Lab settings'])->assertRedirect(route('admin.gpo.show', trim($guid, '{}')))->assertSessionHasErrors('gpo');
    }

    public function test_viewers_see_the_tree_but_no_forms(): void
    {
        $this->actingAs($this->makeUser(['gpo.view']));
        $this->page('OU=Lab,'.self::BASE)->assertSee('data-ou-node', false)
            ->assertDontSee('data-gpo-ou-rename', false)->assertDontSee('data-gpo-computer-move', false)->assertDontSee('data-gpo-ou-create', false);
        $this->post(route('admin.gpo.containers.ou.rename'), ['dn' => 'OU=Lab,'.self::BASE, 'name' => 'X'])->assertForbidden();
        $this->post(route('admin.gpo.containers.ou.many'), ['parent_dn' => self::BASE, 'names' => 'X'])->assertForbidden();
    }
}
