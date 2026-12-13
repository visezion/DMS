<?php

namespace Tests\Feature\Web;

use App\Models\Assets\Asset;
use App\Services\Assets\AssetCsv;
use App\Support\IntegrationErrorText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Browser-test round 8: values kept after a failed submit, inline errors, labels page, import preview, error pages, tabs. */
class GuiRound8IdentityAssetsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_failed_grant_keeps_the_typed_values_and_names_the_field_as_the_form_does(): void
    {
        $admin = $this->makeSuperAdmin();
        $device = $this->makeDevice(['hostname' => 'LAB-KEEP']);
        $this->actingAs($admin);

        $this->from(route('admin.directory.access.index'))->post(route('admin.directory.access.request'), [
            'device_id' => $device->id, 'account' => 'alice', 'minutes' => 9999, 'reason' => 'Install a printer driver', 'confirm_password' => 'password',
        ])->assertRedirect(route('admin.directory.access.index'))->assertSessionHasErrors('minutes');

        $page = $this->get(route('admin.directory.access.index'));
        $page->assertSee('value="alice"', false)->assertSee('value="9999"', false)->assertSee('value="Install a printer driver"', false);
        $page->assertSee('data-field-error', false);
        $page->assertDontSee('value="password"', false);

        $this->from(route('admin.directory.access.index'))->post(route('admin.directory.access.request'), ['minutes' => 60, 'reason' => 'x', 'confirm_password' => 'password'])
            ->assertSessionHasErrors(['device_id' => 'The Computer field is required.']);
    }

    public function test_failed_laps_enrol_keeps_the_account_name(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice();

        $this->from(route('admin.directory.laps.index'))->post(route('admin.directory.laps.enroll'), ['device_id' => $device->id, 'account_name' => 'dmsadmin', 'interval_hours' => 'abc'])
            ->assertSessionHasErrors('interval_hours');
        $this->get(route('admin.directory.laps.index'))->assertSee('value="dmsadmin"', false)->assertSee('data-field-error', false);
    }

    public function test_group_name_has_one_message_and_rule_attributes_have_friendly_labels(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $message = 'The group name is required, at most 190 characters, and cannot contain "/".';

        $this->post(route('admin.directory.groups.store'), ['name' => '', 'kind' => 'static'])->assertSessionHasErrors(['name' => $message]);
        $this->post(route('admin.directory.groups.store'), ['name' => 'a/b', 'kind' => 'static'])->assertSessionHasErrors(['name' => $message]);

        $html = $this->get(route('admin.directory.groups.index'))->getContent();
        $this->assertStringContainsString('<option value="employee_id">Employee ID</option>', $html);
        $this->assertStringContainsString('<option value="email">E-mail</option>', $html);
    }

    public function test_person_page_highlights_the_people_tab(): void
    {
        $admin = $this->makeSuperAdmin();
        $person = \App\Models\Identity\DirectoryUser::query()->create(['id' => (string) Str::uuid(), 'username' => 'bob', 'display_name' => 'Bob', 'source' => 'local', 'state' => 'suspended']);
        $html = $this->actingAs($admin)->get(route('admin.directory.users.show', $person->id))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/class="ds-tab is-active"[^>]*>\s*<span>People<\/span>/', $html);
        $this->assertStringContainsString('Make active', $html);
    }

    public function test_subnet_with_bad_network_and_bad_vlan_reports_both(): void
    {
        $this->actingAs($this->makeUser(['network.view', 'network.manage']));

        $this->post('/admin/network/subnets', ['cidr' => 'nonsense', 'vlan_id' => 9999])->assertSessionHasErrors(['cidr', 'vlan_id']);
    }

    public function test_switch_address_error_is_inline_and_settings_is_linked(): void
    {
        $this->actingAs($this->makeUser(['network.view', 'network.manage']));

        $this->from('/admin/network/switches')->post('/admin/network/switches', ['name' => 'sw', 'address' => '127.0.0.1'])->assertSessionHasErrors('address');
        $html = $this->get('/admin/network/switches')->getContent();
        $this->assertStringContainsString('data-field-error', $html);
        $this->assertStringContainsString('href="'.route('admin.network.settings').'">Settings</a>', $html);
    }

    public function test_labels_page_has_a_toolbar_and_hides_retired_and_bogus_ids(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin);
        $live = Asset::query()->create(['id' => (string) Str::uuid(), 'asset_tag' => 'LIVE-1', 'name' => 'Live PC', 'kind' => 'computer', 'status' => 'deployed']);
        $old = Asset::query()->create(['id' => (string) Str::uuid(), 'asset_tag' => 'OLD-1', 'name' => 'Old PC', 'kind' => 'computer', 'status' => 'retired']);

        $all = $this->get(route('admin.assets.register.labels'))->assertOk();
        $all->assertSee('Back to register')->assertSee('window.print()', false)->assertSee('LIVE-1')->assertDontSee('OLD-1');

        $this->get(route('admin.assets.register.labels', ['ids' => [$old->id]]))->assertSee('OLD-1');
        $none = $this->get(route('admin.assets.register.labels', ['ids' => ['not-a-uuid']]))->assertOk();
        $none->assertSee('No matching assets')->assertDontSee('LIVE-1');
        $this->get(route('admin.assets.register.labels', ['status' => 'retired']))->assertSee('OLD-1');
        $this->get(route('admin.assets.register.labels', ['size' => 'huge']))->assertSee('width: 62mm', false);
        $this->get(route('admin.assets.register.labels', ['size' => 'large']))->assertSee('width: 90mm', false);
    }

    public function test_import_preview_shows_changes_and_every_bad_value_of_a_row(): void
    {
        $manager = $this->makeUser(['assets.view', 'assets.manage']);
        Asset::query()->create(['id' => (string) Str::uuid(), 'asset_tag' => 'IMP-1', 'name' => 'Old name', 'kind' => 'computer', 'status' => 'in_stock', 'purchase_cost' => '100.00']);

        $parsed = app(AssetCsv::class)->parse("asset_tag,name,kind,purchase_cost\nIMP-1,New name,computer,100\nIMP-2,Two,spaceship,lots\n");
        $this->assertSame(['name' => ['Old name', 'New name']], $parsed['rows'][0]['__changes']);
        $this->assertSame(["Line 3: unknown kind 'spaceship'.", 'Line 3: purchase_cost is not a number.'], $parsed['errors']);

        $file = UploadedFile::fake()->createWithContent('a.csv', "asset_tag,name\nIMP-1,Renamed\n");
        $this->actingAs($manager)->post(route('admin.assets.register.import.preview'), ['file' => $file])
            ->assertOk()->assertSee('data-import-changes', false)->assertSee('Old name')->assertSee('Renamed');
    }

    public function test_ldap_unreachable_and_refused_get_different_plain_messages(): void
    {
        $unreachable = IntegrationErrorText::explain("Could not reach the directory server dc1.example.org:636 (Can't contact LDAP server). Check the address.");
        $refused = IntegrationErrorText::explain('The directory refused the bind account: Invalid credentials');

        $this->assertStringContainsString('could not be reached', $unreachable['plain']);
        $this->assertStringContainsString('refused the bind account', $refused['plain']);
        $this->assertNotSame($unreachable['plain'], $refused['plain']);
    }

    public function test_error_pages_follow_the_dashboard_theme(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->get('/admin/this-page-does-not-exist')->assertNotFound()->getContent();

        $this->assertStringContainsString('dms-theme-preference', $html);
        $this->assertStringContainsString('html[data-theme="dark"]', $html);
    }

    public function test_users_page_has_one_set_of_tiles_a_plural_and_a_short_placeholder(): void
    {
        $admin = $this->makeSuperAdmin();
        $html = $this->actingAs($admin)->get(route('admin.access.users'))->assertOk()->getContent();

        $this->assertStringNotContainsString('class="ds-stats"', $html);
        $this->assertStringContainsString('Showing</span> 1 <span>user</span>', $html);
        $this->assertStringContainsString('placeholder="12+ characters"', $html);
    }

    public function test_tabs_scroll_with_a_hint(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->get(route('admin.directory.index'))->getContent();

        $this->assertStringContainsString('data-ds-tabs', $html);
        $this->assertStringContainsString('has-more-end', $html);
    }

    public function test_branding_and_organization_errors_show_under_the_field(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $this->from(route('admin.settings.branding'))->post(route('admin.settings.branding.update'), ['primary_color' => 'red'])->assertSessionHasErrors('primary_color');
        $this->get(route('admin.settings.branding'))->assertSee('data-field-error', false)->assertSee('Name, logo and colors');
        $this->actingAs($this->makeUser(['platform.admin', 'settings.manage']));
        $r = $this->from(route('admin.settings.organization'))->post(route('admin.settings.organization.update'), ['preset_gateway' => 'x']);
        $r->assertSessionHasErrors('preset_gateway');
        $this->get(route('admin.settings.organization'))->assertSee('data-field-error', false);
    }
}
