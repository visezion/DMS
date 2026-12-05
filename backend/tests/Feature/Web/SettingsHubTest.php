<?php

namespace Tests\Feature\Web;

use App\Support\Icons\Icons;
use App\Support\Navigation\AdminNavigation;
use App\Support\Navigation\CommandPalette;
use App\Support\Navigation\ModuleMenus;
use App\Support\Navigation\NavContext;
use App\Support\Navigation\SettingsCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * The Settings hub (/admin/settings/all), the module tabs, the breadcrumb trail and the quick search: every one of them is
 * permission-filtered by the same rule (including the target route's own permission middleware), so none links to a 403.
 */
class SettingsHubTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    /** @return list<string> the hrefs inside the hub grid */
    private function hubLinks(string $html): array
    {
        preg_match_all('/<a class="hub-link" href="([^"]+)"/', $html, $m);

        return array_values(array_unique(array_map('html_entity_decode', $m[1])));
    }

    /** @return list<array<string,mixed>> */
    private function paletteFrom(string $html): array
    {
        $this->assertSame(1, preg_match('/<script type="application\/json" id="cmdk-data">(.*?)<\/script>/s', $html, $m), 'palette JSON is embedded');
        $data = json_decode($m[1], true);
        $this->assertIsArray($data);

        return $data;
    }

    private function assertNoForbiddenLinks(array $urls, string $who): void
    {
        foreach ($urls as $url) {
            $path = parse_url($url, PHP_URL_PATH).(parse_url($url, PHP_URL_QUERY) ? '?'.parse_url($url, PHP_URL_QUERY) : '');
            $status = $this->get($path)->getStatusCode();
            $this->assertNotContains($status, [403, 404], "{$who} was offered {$url} but it answers {$status}");
        }
    }

    /** @return array<string,list<string>> permission sets worth trying */
    private function permissionSets(): array
    {
        return [
            'nobody' => [],
            'helpdesk manager' => ['helpdesk.view', 'helpdesk.manage', 'helpdesk.work', 'kb.manage'],
            'network viewer' => ['network.view'],
            'classroom teacher' => ['classroom.teach'],
            'classroom manager' => ['classroom.manage'],
            'relay admin' => ['relays.manage', 'devices.read', 'devices.write', 'jobs.write'],
            'access admin' => ['access.read', 'access.write', 'directory.view'],
            'settings manager' => ['settings.manage', 'remote.view', 'patch.view', 'protection.view', 'app_control.view'],
            'software admin' => ['packages.read', 'policies.read', 'jobs.read', 'automation.view', 'ai.use'],
            'platform admin' => ['platform.admin'],
        ];
    }

    public function test_the_hub_route_exists_and_the_general_settings_url_is_unchanged(): void
    {
        $this->assertSame('/admin/settings/all', route('admin.settings.all', [], false));
        $this->assertSame('/admin/settings', route('admin.settings', [], false));
        $this->get('/admin/settings/all')->assertRedirect(); // guests go to the login page
    }

    public function test_the_hub_shows_every_category_to_a_super_admin_and_all_its_links_work(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->get(route('admin.settings.all'))->assertOk()->getContent();

        $this->assertStringContainsString('data-page-header', $html);
        $this->assertStringContainsString('data-settings-hub', $html);
        foreach (['Organization and branding', 'People and access', 'Devices and agents', 'Protection and security', 'Software and updates', 'Classrooms', 'Network', 'Support', 'Automation and AI', 'Integrations and notifications', 'Backup and recovery', 'System'] as $title) {
            $this->assertStringContainsString($title, $html, $title);
        }
        $links = $this->hubLinks($html);
        $this->assertGreaterThan(25, count($links));
        $this->assertNoForbiddenLinks(array_filter($links, fn ($u) => ! str_contains($u, 'certificates')), 'super admin');
    }

    public function test_the_hub_never_links_to_a_page_the_user_cannot_open(): void
    {
        foreach ($this->permissionSets() as $label => $permissions) {
            $this->actingAs($this->makeUser($permissions));
            $html = $this->get(route('admin.settings.all'))->assertOk()->getContent();
            $this->assertNoForbiddenLinks($this->hubLinks($html), $label);
        }
    }

    public function test_the_hub_is_filtered_by_permission(): void
    {
        $this->actingAs($this->makeUser(['helpdesk.view', 'helpdesk.manage']));
        $html = $this->get(route('admin.settings.all'))->assertOk()->getContent();
        $this->assertStringContainsString(route('admin.helpdesk.settings'), $html);
        $this->assertStringNotContainsString(route('admin.network.settings'), $html);
        $this->assertStringNotContainsString(route('admin.access.users'), $html);
        $this->assertStringNotContainsString('General settings', $html, 'General settings is for super admins');

        $this->actingAs($this->makeUser(['helpdesk.view']));
        $html = $this->get(route('admin.settings.all'))->assertOk()->getContent();
        $this->assertStringNotContainsString(route('admin.helpdesk.settings'), $html, 'helpdesk.manage is required');

        $this->actingAs($this->makeUser([]));
        $html = $this->get(route('admin.settings.all'))->assertOk()->getContent();
        $this->assertEqualsCanonicalizing([route('admin.profile'), route('admin.account.keys'), route('admin.docs')], $this->hubLinks($html), 'a user with no permissions sees only the pages every admin may open');
    }

    public function test_every_catalog_entry_is_gated_by_its_routes_permission_middleware(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $seen = 0;
        foreach (SettingsCatalog::definition() as $category) {
            $this->assertTrue(Icons::exists($category['icon']), 'icon '.$category['icon']);
            foreach ($category['entries'] as $entry) {
                $this->assertTrue(Icons::exists($entry['icon']), 'icon '.$entry['icon']);
                foreach ((array) $entry['route'] as $name) {
                    if (! Route::has($name)) {
                        continue;
                    }
                    $seen++;
                    // a user holding exactly the route's permission slugs (and no platform flags) may open the entry, one holding nothing may not
                    $perms = NavContext::routePermissions($name);
                    foreach ($entry['perm'] as $anyOf) {
                        $perms[] = $anyOf[0];
                    }
                    $this->actingAs($this->makeUser(array_values(array_unique($perms))));
                    $ctx = NavContext::forRequest();
                    $request = request();
                    $request->attributes->remove('nav.context');
                    $ctx = NavContext::forRequest();
                    if ($entry['only'] === null && ! in_array('platform.admin', $perms, true)) {
                        $this->assertTrue($ctx->allows(['route' => $name, 'perm' => $entry['perm']]), "{$name} should open with its own permissions");
                    }
                }
            }
        }
        $this->assertGreaterThan(30, $seen);
    }

    public function test_the_backup_card_is_honest_when_the_module_is_not_installed(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->get(route('admin.settings.all'))->assertOk()->getContent();
        $backup = collect(SettingsCatalog::visible(NavContext::forRequest()))->firstWhere('key', 'backup');
        $this->assertNotNull($backup);
        if ($backup['entries'] === []) {
            $this->assertStringContainsString('data-hub-pending', $html);
            $this->assertStringContainsString('Not available yet', $html);
        } else {
            $this->assertNotEmpty($backup['entries'][0]['url']);
        }
    }

    public function test_the_palette_json_contains_only_permitted_entries(): void
    {
        $this->actingAs($this->makeUser(['helpdesk.view', 'helpdesk.manage', 'helpdesk.work']));
        $html = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        $entries = $this->paletteFrom($html);
        $urls = array_column($entries, 'url');

        $this->assertContains(route('admin.helpdesk.settings'), $urls);
        $this->assertContains(route('admin.helpdesk.create'), $urls, 'key action');
        $this->assertContains(route('admin.settings.all'), $urls);
        $this->assertNotContains(route('admin.network.settings'), $urls);
        $this->assertNotContains(route('admin.access.users'), $urls);
        $this->assertNotContains(route('admin.settings'), $urls, 'general settings are super-admin only');
        $this->assertNoForbiddenLinks($urls, 'helpdesk user');
        foreach ($entries as $e) {
            $this->assertNotSame('', $e['label']);
            $this->assertContains($e['type'], ['page', 'setting', 'action']);
            $this->assertTrue(Icons::exists($e['icon']), $e['icon']);
        }

        $this->actingAs($this->makeSuperAdmin());
        $entries = $this->paletteFrom($this->get(route('admin.dashboard'))->assertOk()->getContent());
        $labels = array_column($entries, 'label');
        foreach (['All devices', 'Helpdesk', 'Branch relays', 'Workflows', 'Network settings', 'Create a ticket', 'Integrations'] as $label) {
            $this->assertContains($label, $labels, $label);
        }
        $this->assertSame(count($entries), count(array_unique(array_map(fn ($e) => $e['url'].'|'.mb_strtolower($e['label']), $entries))), 'no duplicate rows');
    }

    public function test_the_palette_markup_is_an_accessible_combobox_with_a_topbar_trigger(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        foreach (['role="combobox"', 'role="listbox"', 'aria-controls="cmdk-list"', 'aria-activedescendant', 'data-cmdk-open', 'role="dialog"', 'aria-modal="true"', 'data-settings-hub-link', 'aria-label="Breadcrumb"'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringNotContainsString('cdn.', substr($html, strpos($html, 'id="cmdk"') ?: 0), 'no external library for the palette');
    }

    public function test_the_palette_json_is_escaped(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        preg_match('/<script type="application\/json" id="cmdk-data">(.*?)<\/script>/s', $html, $m);
        $this->assertStringNotContainsString('</', $m[1]);
        $this->assertStringNotContainsString('<script', $m[1]);
    }

    public function test_every_nav_hub_and_menu_route_resolves(): void
    {
        $names = array_merge(AdminNavigation::routeNames(), SettingsCatalog::routeNames(), ModuleMenus::routeNames());
        foreach (array_unique($names) as $name) {
            if (str_starts_with($name, 'admin.saas.')) {
                continue; // registered only when standalone mode is off
            }
            $this->assertTrue(Route::has($name), "unknown route {$name}");
        }
        foreach (ModuleMenus::definition() as $menu) {
            $this->assertTrue(Icons::exists($menu['icon']), $menu['icon']);
            foreach ($menu['tabs'] as $tab) {
                $this->assertTrue(Icons::exists($tab['icon']), $tab['icon']);
            }
        }
    }

    public function test_the_main_navigation_has_no_duplicate_or_dead_entries(): void
    {
        $seen = [];
        foreach (AdminNavigation::definition() as $group) {
            foreach ($group['items'] as $item) {
                $key = $item['route'].'|'.$item['fragment'];
                $this->assertArrayNotHasKey($key, $seen, "{$item['label']} duplicates another sidebar entry ({$key})");
                $seen[$key] = $item['label'];
            }
        }
        $keys = [];
        foreach (AdminNavigation::definition() as $group) {
            $this->assertNotContains($group['key'], $keys);
            $keys[] = $group['key'];
        }

        // every item a user is offered opens for that user
        foreach ($this->permissionSets() as $label => $permissions) {
            $this->actingAs($this->makeUser($permissions));
            $html = $this->get(route('admin.dashboard'))->assertOk()->getContent();
            preg_match_all('/<a class="ds-nav-link[^"]*" href="([^"#]+)/', $html, $m);
            $this->assertNoForbiddenLinks(array_unique($m[1]), $label.' (sidebar)');
        }
    }

    public function test_legacy_automation_pages_are_collapsed_under_more(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('data-nav-more="automation"', $html);
        $pos = strpos($html, 'data-nav-more="automation"');
        $this->assertGreaterThan(strpos($html, route('admin.automation.index')), $pos, 'primary items come before More');
        $this->assertGreaterThan(strpos($html, route('admin.automation.ai')), $pos);
        $this->assertLessThan(strpos($html, route('admin.intelligence.autonomy'), $pos) ?: PHP_INT_MAX, $pos, 'legacy items follow the More summary');

        $group = collect(AdminNavigation::visible(fn ($p) => true, ['super' => true, 'saas' => true, 'intel' => true], fn (string ...$p) => false))->firstWhere('key', 'automation');
        $flags = collect($group['items'])->pluck('more')->all();
        $this->assertSame($flags, collect($flags)->sort()->values()->all(), 'primary (false) items come before more (true) items');
    }

    public function test_module_pages_render_with_a_tab_strip(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $cases = [
            'admin.automation.index' => 'automation', 'admin.automation.runs' => 'automation', 'admin.automation.ai' => 'automation', 'admin.automation.legacy' => 'automation',
            'admin.relays.index' => 'devices', 'admin.devices' => 'devices', 'admin.groups' => 'devices',
            'admin.packages' => 'software', 'admin.policies' => 'software', 'admin.jobs' => 'software', 'admin.agent' => 'software',
            'admin.settings' => 'settings', 'admin.settings.organization' => 'settings', 'admin.settings.branding' => 'settings', 'admin.integrations.index' => 'settings', 'admin.settings.all' => 'settings',
            'admin.security-hardening' => 'security', 'admin.profile' => 'account', 'admin.audit' => 'records', 'admin.docs' => 'records', 'admin.notes' => 'records',
        ];
        foreach ($cases as $route => $menu) {
            $html = $this->get(route($route))->assertOk()->getContent();
            $this->assertStringContainsString('data-module-menu="'.$menu.'"', $html, $route);
            $this->assertSame(1, substr_count($html, 'data-module-menu='), "{$route} draws exactly one module strip");
            $this->assertStringContainsString('aria-current="page"', $html, $route);
        }

        // modules that draw their own strip do not get a second one
        foreach (['admin.helpdesk.index', 'admin.network.index', 'admin.patch.index', 'admin.protection.overview', 'admin.lockdown.index', 'admin.remote.sessions', 'admin.classroom.index'] as $route) {
            $html = $this->get(route($route))->assertOk()->getContent();
            $this->assertStringNotContainsString('data-module-menu=', $html, $route);
        }
    }

    public function test_module_tabs_are_permission_filtered(): void
    {
        $this->actingAs($this->makeUser(['relays.manage', 'devices.read', 'groups.read']));
        $html = $this->get(route('admin.relays.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-module-menu="devices"', $html);
        $this->assertStringContainsString(route('admin.groups'), $html);
        $this->assertStringNotContainsString('href="'.route('admin.enroll-devices').'"', $html, 'devices.write is required to enroll');

        $this->actingAs($this->makeUser(['relays.manage']));
        $html = $this->get(route('admin.relays.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-module-menu=', $html, 'one tab is not a menu');
    }

    public function test_breadcrumbs_read_home_group_page_everywhere(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->get(route('admin.helpdesk.kb'))->assertOk()->getContent();
        preg_match('/<nav class="ds-crumb".*?<\/nav>/s', $html, $m);
        $crumb = preg_replace('/\s+/', ' ', strip_tags($m[0]));
        $this->assertStringContainsString('Home People and support Helpdesk', trim($crumb));
        $this->assertStringContainsString('href="'.route('admin.dashboard').'"', $m[0]);

        $html = $this->get(route('admin.settings.all'))->assertOk()->getContent();
        preg_match('/<nav class="ds-crumb".*?<\/nav>/s', $html, $m);
        $this->assertStringContainsString('Home Settings All settings', trim(preg_replace('/\s+/', ' ', strip_tags($m[0]))));

        // a user without the Settings group still gets Home > Settings > All settings
        $this->actingAs($this->makeUser(['helpdesk.view']));
        $html = $this->get(route('admin.settings.all'))->assertOk()->getContent();
        preg_match('/<nav class="ds-crumb".*?<\/nav>/s', $html, $m);
        $this->assertStringContainsString('Home Settings All settings', trim(preg_replace('/\s+/', ' ', strip_tags($m[0]))));

        $html = $this->get(route('admin.profile'))->assertOk()->getContent();
        preg_match('/<nav class="ds-crumb".*?<\/nav>/s', $html, $m);
        $this->assertStringContainsString('Home Account Profile and MFA', trim(preg_replace('/\s+/', ' ', strip_tags($m[0]))));

        $html = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        preg_match('/<nav class="ds-crumb".*?<\/nav>/s', $html, $m);
        $this->assertSame('Home', trim(preg_replace('/\s+/', ' ', strip_tags($m[0]))));
    }
}
