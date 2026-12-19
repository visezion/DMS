<?php

namespace Tests\Feature\Web;

use App\Models\GroupPolicy\GpoChange;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\FakeSambaToolRunner;
use Tests\Support\GroupPolicyFixtures;
use Tests\TestCase;

/** Modern view, Group Policy: Organization, Domain connection, Settings list, WMI filters and the six sections of one GPO, with the classic forms kept. */
class ModernDeskGroupPolicySectionsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use GroupPolicyFixtures;
    use RefreshDatabase;

    private string $instanceId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGroupPolicy();
        $this->instanceId = $this->sambaConnection()->id;
        $this->actingAs($this->makeSuperAdmin());
    }

    private function page(string $url): string
    {
        return (string) $this->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
    }

    private function lab(): string
    {
        return trim(self::LAB_GPO, '{}');
    }

    public function test_organization_is_a_column_browser_and_keeps_every_form(): void
    {
        $html = $this->page(route('admin.gpo.containers', ['ou' => 'OU=Lab,'.self::BASE]));

        $this->assertStringContainsString('mu-only gl-app gl-colbrowser', $html);
        $this->assertStringContainsString('data-gl-ou-find', $html);
        $this->assertStringContainsString('class="gl-cb__row"', $html);
        $this->assertStringContainsString('data-on', $html);
        foreach (['admin.gpo.containers.ou.store', 'admin.gpo.links.store', 'admin.gpo.containers.gpos.store', 'admin.gpo.containers.ou.many', 'admin.gpo.containers.ou.rename', 'admin.gpo.containers.jobs'] as $route) {
            $this->assertStringContainsString('action="'.route($route).'"', $html, $route);
        }
        // The classic tree stays for the classic view.
        $this->assertStringContainsString('data-ou-search', $html);
    }

    public function test_domain_connection_is_a_status_pane_with_the_setup_form_and_its_confirmations(): void
    {
        $html = $this->page(route('admin.gpo.setup'));

        $this->assertStringContainsString('mu-only gl-app gl-netpane', $html);
        $this->assertStringContainsString('data-gl-facts', $html);
        $this->assertStringContainsString('action="'.route('admin.gpo.setup.run').'"', $html);
        $this->assertStringContainsString('name="admin_password"', $html);
        $this->assertStringContainsString('name="gpo_per_session"', $html);
        $this->assertStringContainsString('role="switch" name="restore_password_rules"', $html);
        // The stored Administrator password can be forgotten only by typing FORGET; the password itself is never in the page.
        $this->assertStringContainsString('action="'.route('admin.gpo.setup.forget').'"', $html);
        $this->assertStringContainsString('name="confirm"', $html);
        $this->assertStringNotContainsString(self::GPO_PASSWORD, $html);
    }

    public function test_settings_list_is_a_searchable_catalog_with_the_own_settings_forms(): void
    {
        $this->post(route('admin.gpo.catalog.store'), ['label' => 'Block the Store', 'class' => 'USER', 'keyname' => 'Software\\Policies\\Microsoft\\WindowsStore', 'valuename' => 'RemoveWindowsStore', 'type' => 'REG_DWORD'])->assertSessionHasNoErrors();
        $html = $this->page(route('admin.gpo.catalog'));

        $this->assertStringContainsString('mu-only gl-app gl-finder', $html);
        $this->assertStringContainsString('data-gl-text="block the store', $html);
        $this->assertStringContainsString('data-gl-class="USER"', $html);
        $this->assertStringContainsString('data-gl-class="MACHINE"', $html);
        $this->assertStringContainsString('action="'.route('admin.gpo.catalog.store').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.gpo.catalog.admx').'"', $html);
        $this->assertStringContainsString("confirm('Remove this setting from the list? GPOs that set it keep the value.')", $html);
        $this->assertStringContainsString('id="gl-catalog-form"', $html);
        $this->assertStringNotContainsString('&amp;quot;', $html);
    }

    public function test_wmi_filters_are_query_cards_and_only_an_unused_one_can_be_deleted(): void
    {
        $this->post(route('admin.gpo.wmi.store'), ['name' => 'Windows 11 only', 'description' => 'Lab PCs', 'query' => ["SELECT * FROM Win32_OperatingSystem WHERE Version LIKE '10.0.2%'", ''], 'namespace' => ['root\\CIMv2', '']])->assertSessionHasNoErrors();
        $html = $this->page(route('admin.gpo.wmi'));

        $this->assertStringContainsString('mu-only gl-app gl-library', $html);
        $this->assertStringContainsString('class="gl-qcard mu-lg', $html);
        $this->assertStringContainsString('Win32_OperatingSystem', $html);
        $this->assertStringContainsString('action="'.route('admin.gpo.wmi.store').'"', $html);
        $this->assertStringContainsString("confirm('Delete this WMI filter?')", $html);
        $this->assertStringContainsString('data-gl-state="unused"', $html);
        $this->assertStringNotContainsString('&amp;quot;', $html);
    }

    public function test_the_six_object_sections_each_have_their_own_layout_and_keep_their_forms(): void
    {
        FakeSambaToolRunner::$settings[self::LAB_GPO] = [
            'USER|software\\policies\\microsoft\\windows\\system|disablecmd' => ['keyname' => 'Software\\Policies\\Microsoft\\Windows\\System', 'valuename' => 'DisableCMD', 'class' => 'USER', 'type' => 'REG_DWORD', 'data' => 1],
        ];
        $this->post(route('admin.gpo.settings.read', $this->lab()))->assertRedirect();
        $base = route('admin.gpo.show', $this->lab());

        $settings = $this->page($base.'?tab=settings');
        $this->assertStringContainsString('mu-only gl-app gl-setnav', $settings);
        $this->assertStringContainsString('data-gpo-settings-form', $settings);
        $this->assertStringContainsString('name="base_version"', $settings);
        $this->assertStringContainsString('gl-applybar', $settings);
        $this->assertStringContainsString('data-gl-class="USER"', $settings);

        $links = $this->page($base.'?tab=links');
        $this->assertStringContainsString('mu-only gl-app gl-linkmap', $links);
        $this->assertStringContainsString('action="'.route('admin.gpo.links.update').'"', $links);
        $this->assertStringContainsString('action="'.route('admin.gpo.links.move').'"', $links);
        $this->assertStringContainsString('action="'.route('admin.gpo.links.destroy').'"', $links);
        $this->assertStringContainsString("confirm('Remove this link? PCs in that container stop applying the GPO at their next refresh.')", $links);
        $this->assertStringContainsString('data-gpo-link-form', $links);

        $status = $this->page($base.'?tab=status');
        $this->assertStringContainsString('mu-only gl-app gl-panel', $status);
        $this->assertStringContainsString('action="'.route('admin.gpo.status', $this->lab()).'"', $status);
        $this->assertStringContainsString('name="computer" value="0"', $status);
        $this->assertStringContainsString('name="confirm_name"', $status);
        $this->assertStringContainsString('action="'.route('admin.gpo.rename', $this->lab()).'"', $status);
        $this->assertStringContainsString('action="'.route('admin.gpo.copy', $this->lab()).'"', $status);

        $filtering = $this->page($base.'?tab=filtering');
        $this->assertStringContainsString('mu-only gl-app gl-audience', $filtering);
        $this->assertStringContainsString('data-gl-groups', $filtering);
        $this->assertStringContainsString('action="'.route('admin.gpo.security-filter', $this->lab()).'"', $filtering);
        $this->assertStringContainsString('action="'.route('admin.gpo.wmi-link', $this->lab()).'"', $filtering);

        GpoChange::query()->create(['connector_instance_id' => $this->instanceId, 'target_type' => 'gpo', 'gpo_guid' => self::LAB_GPO, 'gpo_name' => 'Students - Lab lockdown', 'action' => 'rename', 'status' => 'failed', 'actor_user_id' => null, 'before' => ['name' => 'A'], 'after' => ['name' => 'B'], 'error' => 'refused']);
        $history = $this->page($base.'?tab=history');
        $this->assertStringContainsString('mu-only gl-app gl-ledger', $history);
        $this->assertStringContainsString('data-gl-st="failed"', $history);
        $this->assertStringContainsString('A → B', $history);

        $pcs = $this->page($base.'?tab=pcs');
        $this->assertStringContainsString('mu-only gl-app gl-fleet', $pcs);
    }

    public function test_every_page_is_translated(): void
    {
        FakeSambaToolRunner::$settings[self::LAB_GPO] = [
            'USER|software\\policies\\microsoft\\windows\\system|disablecmd' => ['keyname' => 'Software\\Policies\\Microsoft\\Windows\\System', 'valuename' => 'DisableCMD', 'class' => 'USER', 'type' => 'REG_DWORD', 'data' => 1],
        ];
        $this->post(route('admin.gpo.settings.read', $this->lab()))->assertRedirect();
        $this->post(route('admin.gpo.catalog.store'), ['label' => 'Block the Store', 'class' => 'USER', 'keyname' => 'Software\\Policies\\Microsoft\\WindowsStore', 'valuename' => 'RemoveWindowsStore', 'type' => 'REG_DWORD']);
        $this->post(route('admin.gpo.wmi.store'), ['name' => 'Windows 11 only', 'description' => 'Lab PCs', 'query' => ['SELECT * FROM Win32_Battery'], 'namespace' => ['root\\CIMv2']]);
        GpoChange::query()->create(['connector_instance_id' => $this->instanceId, 'target_type' => 'gpo', 'gpo_guid' => self::LAB_GPO, 'gpo_name' => 'Students - Lab lockdown', 'action' => 'settings', 'status' => 'failed', 'actor_user_id' => null, 'error' => 'boom', 'after' => ['loaded' => 2, 'removed' => 1]]);
        $base = route('admin.gpo.show', $this->lab());
        $urls = [route('admin.gpo.containers'), route('admin.gpo.containers', ['ou' => 'OU=Lab,'.self::BASE]), route('admin.gpo.setup'), route('admin.gpo.catalog'), route('admin.gpo.wmi')];
        foreach (['settings', 'links', 'status', 'filtering', 'history', 'pcs'] as $tab) {
            $urls[] = $base.'?tab='.$tab;
        }
        $missing = [];
        foreach ($urls as $url) {
            $en = $this->page($url);
            $missing[$url] = array_values(array_filter(app(UiTextLocalizer::class)->untranslated($en, 'tr', ['labtool', 'exe', 'chemlab', 'program', 'files', 'students', 'users', 'lab', 'lockdown', 'default', 'domain', 'controllers', 'policy', 'fun', 'games', 'boom', 'samba-tool', 'version', 'ubuntu', 'samba-tool', 'version', 'ubuntu', 'dms-gpo', 'dms-signin', 'dms-sync', 'windows', 'store', 'block', 'only', 'the']), fn ($t) => ! preg_match('/Lab 1|LAB-PC/', $t)));
        }
        $this->assertSame([], array_filter($missing));
    }
}
