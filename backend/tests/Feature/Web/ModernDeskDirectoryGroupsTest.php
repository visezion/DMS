<?php

namespace Tests\Feature\Web;

use App\Models\ConnectorInstance;
use App\Services\Identity\DirectoryService;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Directory: groups (folder stacks), group (object view), computers (machine shelf), sources (settings app). */
class ModernDeskDirectoryGroupsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function page(string $name, array $params = [], string $locale = 'en'): string
    {
        return (string) $this->withSession(['locale' => $locale])->get(route($name, $params))->assertOk()->getContent();
    }

    private function noUntranslated(string $html): void
    {
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($html, 'tr')));
    }

    public function test_groups_are_folder_cards_and_the_new_group_sheet_keeps_its_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $svc = app(DirectoryService::class);
        $g = $svc->createGroup('Q1', 'dynamic', ['match' => 'all', 'conditions' => [['attribute' => 'department', 'op' => 'equals', 'value' => 'Science']]]);
        $svc->createGroup('Q2', 'static');

        $html = $this->page('admin.directory.groups.index');
        $this->assertStringContainsString('mu-only mud mud-dg', $html);
        $this->assertStringContainsString('href="'.route('admin.directory.groups.show', $g->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.directory.groups.store').'"', $html);
        foreach (['name="name"', 'name="kind"', 'name="description"', 'name="rule_match"', 'name="rule_attribute[]"', 'name="rule_op[]"', 'name="rule_value[]"', 'name="_token"'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringContainsString('data-dir-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-dir-classic] { display: none !important; }', $html);
        $this->noUntranslated($html);
        $this->assertStringContainsString('Grup ara', $this->page('admin.directory.groups.index', [], 'tr'));
    }

    public function test_group_object_view_keeps_member_remove_add_delete_and_readonly_rules(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $svc = app(DirectoryService::class);
        $g = $svc->createGroup('Q2', 'static');
        $u = $svc->createUser(['username' => 'u1', 'display_name' => 'U 1']);
        $svc->addMember($g, 'user', $u->id);

        $html = $this->page('admin.directory.groups.show', ['id' => $g->id]);
        $this->assertStringContainsString('mu-only mud mud-dgd', $html);
        $this->assertStringContainsString('action="'.route('admin.directory.groups.members.remove', $g->id).'"', $html);
        $this->assertStringContainsString('name="member_type" value="user"', $html);
        $this->assertStringContainsString('action="'.route('admin.directory.groups.members.add', $g->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.directory.groups.delete', $g->id).'"', $html);
        $this->assertStringContainsString("confirm('Delete this group?')", $html);
        $this->assertStringContainsString('action="'.route('admin.directory.groups.update', $g->id).'"', $html);
        $this->noUntranslated($html);
        $this->assertStringContainsString('İç içe gruplar dahil toplam 1 kişi.', $this->page('admin.directory.groups.show', ['id' => $g->id], 'tr'));

        $ro = $svc->createGroup('Q3', 'static', null, null, null, null, 'ldap:abc', 'g1');
        $html = $this->page('admin.directory.groups.show', ['id' => $ro->id]);
        $this->assertStringContainsString('data-readonly-note', $html);
        $this->assertStringNotContainsString('action="'.route('admin.directory.groups.delete', $ro->id).'"', $html);
        $this->assertStringNotContainsString('action="'.route('admin.directory.groups.members.add', $ro->id).'"', $html);
    }

    public function test_computers_shelf_keeps_link_forms(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $c = app(DirectoryService::class)->createComputer('p1');

        $html = $this->page('admin.directory.computers.index');
        $this->assertStringContainsString('mu-only mud mud-dc', $html);
        $this->assertStringContainsString('action="'.route('admin.directory.computers.link', $c->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.directory.computers.auto-link').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.directory.computers.store').'"', $html);
        $this->assertStringContainsString('name="device_id"', $html);
        $this->noUntranslated($html);
        $this->assertStringContainsString('Bağlı cihaz', $this->page('admin.directory.computers.index', [], 'tr'));
    }

    public function test_sources_keep_sync_flows_policy_and_sso_address(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $ldap = ConnectorInstance::query()->withoutGlobalScopes()->create(['id' => (string) Str::uuid(), 'connector' => 'ldap', 'name' => 'C1', 'enabled' => true, 'config' => ['host' => 'ldap.example.org'], 'secrets' => []]);
        ConnectorInstance::query()->withoutGlobalScopes()->create(['id' => (string) Str::uuid(), 'connector' => 'oidc', 'name' => 'C2', 'enabled' => true, 'config' => [], 'secrets' => []]);

        $html = $this->page('admin.directory.sources.index');
        $this->assertStringContainsString('mu-only mud mud-ds', $html);
        $this->assertStringContainsString('data-source="'.$ldap->id.'"', $html);
        $this->assertStringContainsString('action="'.route('admin.directory.sources.sync', $ldap->id).'"', $html);
        $this->assertStringContainsString('name="mode" value="preview"', $html);
        $this->assertStringContainsString('name="mode" value="run"', $html);
        $this->assertStringContainsString('action="'.route('admin.directory.sources.policy').'"', $html);
        foreach (['name="local_login"', 'name="max_minutes"', 'name="rotate_after_reveal_minutes"'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringContainsString('data-sso-callback', $html);
        $this->noUntranslated($html);
        $this->assertStringContainsString('Bu yönlendirme adresini kimlik sağlayıcınıza kaydedin:', $this->page('admin.directory.sources.index', [], 'tr'));
    }
}
