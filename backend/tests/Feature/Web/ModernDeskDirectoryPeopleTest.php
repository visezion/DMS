<?php

namespace Tests\Feature\Web;

use App\Models\Identity\DirectoryUser;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Directory: overview, people list, person card and CSV import with their own layouts, classic page kept underneath. */
class ModernDeskDirectoryPeopleTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function person(string $username, string $state = 'active', string $source = 'local'): DirectoryUser
    {
        return DirectoryUser::query()->create(['id' => (string) Str::uuid(), 'username' => $username, 'display_name' => ucfirst($username).' Test', 'source' => $source, 'state' => $state, 'department' => 'Science']);
    }

    private function page(string $route, array $params = [], string $locale = 'en'): string
    {
        return (string) $this->withSession(['locale' => $locale])->get(route($route, $params))->assertOk()->getContent();
    }

    public function test_overview_is_a_contacts_home_with_live_counts_and_the_classic_page_underneath(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->person('alice');
        $this->person('bob', 'suspended');

        $html = $this->page('admin.directory.index');
        $this->assertStringContainsString('mu-only mud mud-home', $html);
        foreach (['users', 'groups', 'computers', 'laps', 'access'] as $tile) {
            $this->assertStringContainsString('data-mud-tile="'.$tile.'"', $html, $tile);
        }
        $this->assertStringContainsString('href="'.route('admin.directory.groups.index').'"', $html);
        $this->assertStringContainsString('href="'.route('admin.account.keys').'"', $html);
        $this->assertStringContainsString('data-dir-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-dir-classic] { display: none !important; }', $html);
    }

    public function test_people_list_groups_contacts_by_letter_and_keeps_every_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $a = $this->person('alice');
        $this->person('bob', 'suspended');

        $html = $this->page('admin.directory.users.index');
        $this->assertStringContainsString('mu-only mud mud-contacts', $html);
        $this->assertStringContainsString('<p class="mud-letter" translate="no">A</p>', $html);
        $this->assertStringContainsString('<p class="mud-letter" translate="no">B</p>', $html);
        $this->assertStringContainsString('href="'.route('admin.directory.users.show', $a->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.directory.users.store').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.directory.ous.store').'"', $html);
        $this->assertStringContainsString('href="'.route('admin.directory.users.export').'"', $html);
        $this->assertStringContainsString('name="_token"', $html);
        $this->assertStringContainsString('name="username"', $html);

        // The search keeps its filters, and the segmented status links keep the query.
        $f = $this->page('admin.directory.users.index', ['q' => 'ali', 'state' => 'active']);
        $this->assertStringContainsString('alice', $f);
        $this->assertStringNotContainsString('<p class="mud-letter" translate="no">B</p>', $f);
        $this->assertStringContainsString('name="state" value="active"', $f);
    }

    public function test_empty_people_list_shows_the_empty_state(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->page('admin.directory.users.index', ['q' => 'nobodyatall']);
        $this->assertStringContainsString('No people found.', $html);
    }

    public function test_person_card_keeps_the_update_and_state_forms_and_read_only_note(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $local = $this->person('carol');
        $html = $this->page('admin.directory.users.show', ['id' => $local->id]);
        $this->assertStringContainsString('mu-only mud mud-card', $html);
        $this->assertStringContainsString('action="'.route('admin.directory.users.update', $local->id).'"', $html);
        $this->assertGreaterThanOrEqual(3, substr_count($html, 'action="'.route('admin.directory.users.state', $local->id).'"'));
        $this->assertStringContainsString('name="state" value="suspended"', $html);
        $this->assertStringContainsString("onsubmit=\"return confirm('Mark this person as deleted?')\"", $html);
        $this->assertStringContainsString('name="custom_attributes"', $html);

        $remote = $this->person('dave', 'active', 'ldap');
        $ro = $this->page('admin.directory.users.show', ['id' => $remote->id]);
        $this->assertStringContainsString('mud-note', $ro);
        $this->assertStringNotContainsString('name="custom_attributes"', substr($ro, 0, strpos($ro, 'data-dir-classic') ?: null));
    }

    public function test_import_is_three_steps_with_the_same_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->page('admin.directory.users.import');
        $this->assertStringContainsString('mu-only mud mud-wizard', $html);
        $this->assertStringContainsString('action="'.route('admin.directory.users.import.run').'"', $html);
        $this->assertStringContainsString('enctype="multipart/form-data"', $html);
        $this->assertStringContainsString('name="mode" value="preview"', $html);
        $this->assertStringContainsString('name="mode" value="apply"', $html);
        $this->assertStringContainsString('name="file"', $html);
        $this->assertStringContainsString('name="csv"', $html);

        $res = (string) $this->post(route('admin.directory.users.import.run'), ['mode' => 'preview', 'csv' => "username,department\nzed,Art"])->assertOk()->getContent();
        $this->assertStringContainsString('data-import-result', $res);
        $this->assertStringContainsString('mud-result__nums', $res);
    }

    public function test_the_pages_are_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->person('alice');
        $p = $this->person('erin');
        $pages = [['admin.directory.index', []], ['admin.directory.users.index', []], ['admin.directory.users.show', ['id' => $p->id]], ['admin.directory.users.import', []]];
        foreach ($pages as [$route, $params]) {
            $en = $this->page($route, $params);
            // The person's own name is data (the classic page header shows it without translate="no").
            $left = array_values(array_diff(app(UiTextLocalizer::class)->untranslated($en, 'tr'), ['erin', 'Erin Test']));
            $this->assertSame([], $left, $route);
        }
        $this->assertStringContainsString('Kişiler', $this->page('admin.directory.users.index', [], 'tr'));
    }
}
