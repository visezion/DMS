<?php

namespace Tests\Feature\Web;

use App\Support\Icons\Icons;
use App\Support\Navigation\AdminNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * The single navigation definition: what each permission set sees, that no link is dead, that every icon exists, and that
 * every top-level page renders inside the shared layout.
 */
class AdminNavigationTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    /** @return list<string> */
    private function groupLabels(array $visible): array
    {
        return array_values(array_filter(array_map(fn ($g) => $g['label'], $visible)));
    }

    public function test_every_navigation_route_resolves_and_every_icon_exists(): void
    {
        foreach (AdminNavigation::routeNames() as $name) {
            if (str_starts_with($name, 'admin.saas.')) {
                continue; // registered only when standalone mode is off
            }
            $this->assertTrue(Route::has($name), "navigation links to unknown route {$name}");
            $this->assertNotSame('', route($name));
        }

        foreach (AdminNavigation::definition() as $group) {
            $this->assertTrue(Icons::exists($group['icon']), 'missing icon '.$group['icon']);
            foreach ($group['items'] as $item) {
                if ($item['icon_raw'] === null) {
                    $this->assertTrue(Icons::exists($item['icon']), 'missing icon '.$item['icon']);
                }
            }
        }
    }

    public function test_groups_are_filtered_by_permission_flags(): void
    {
        $none = AdminNavigation::visible(fn ($p) => false, [], fn (string ...$p) => false);
        $this->assertSame(['Records and help'], $this->groupLabels($none), 'only ungated items remain');

        $devicesOnly = fn ($p) => (bool) array_intersect((array) $p, ['devices.read']);
        $labels = $this->groupLabels(AdminNavigation::visible($devicesOnly, [], fn (string ...$p) => false));
        $this->assertContains('Devices', $labels);
        $this->assertNotContains('Settings', $labels);
        $this->assertNotContains('Workstation Protection', $labels);

        $all = AdminNavigation::visible(fn ($p) => true, ['super' => true, 'saas' => true, 'intel' => true], fn (string ...$p) => false);
        foreach (['Devices', 'Workstation Protection', 'Software and updates', 'Security', 'Automation', 'People and support', 'Classrooms and network', 'Records and help', 'Settings', 'Platform'] as $label) {
            $this->assertContains($label, $this->groupLabels($all));
        }
    }

    public function test_the_rendered_sidebar_matches_the_permissions_and_has_no_dead_links(): void
    {
        $this->actingAs($this->makeUser(['devices.read', 'helpdesk.view']));
        $html = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('data-nav-group="devices"', $html);
        $this->assertStringContainsString('data-nav-group="people"', $html);
        $this->assertStringNotContainsString('data-nav-group="settings"', $html);
        $this->assertStringNotContainsString('data-nav-group="protection"', $html);
        $this->assertStringNotContainsString('data-nav-group="automation"', $html);
        // The desktop sidebar and the mobile drawer render the same partial.
        $this->assertSame(2, substr_count($html, 'data-nav-group="devices"'));

        $this->actingAs($this->makeSuperAdmin());
        $html = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        foreach (['devices', 'protection', 'software', 'security', 'people', 'rooms', 'records', 'settings'] as $key) {
            $this->assertStringContainsString('data-nav-group="'.$key.'"', $html, $key);
        }

        preg_match_all('/<a class="ds-nav-link[^"]*" href="([^"]+)"/', $html, $m);
        $this->assertNotEmpty($m[1]);
        foreach (array_unique($m[1]) as $href) {
            $path = parse_url($href, PHP_URL_PATH);
            $this->assertStringStartsWith('/admin', (string) $path, $href);
        }
        $this->assertStringNotContainsString('fonts.googleapis', $html);
        $this->assertStringNotContainsString('simpleicons', $html);
    }

    public function test_top_level_pages_render_in_the_shared_layout(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $extra = ['admin.profile', 'admin.catalog', 'admin.policy-categories', 'admin.audit', 'admin.notes',
            'admin.access.users', 'admin.access.roles'];
        $missing = [];
        foreach (array_unique(array_merge(AdminNavigation::routeNames(), $extra)) as $name) {
            if (str_starts_with($name, 'admin.saas.') || $name === 'admin.settings.certificates.index' || str_starts_with($name, 'admin.gpo.')) {
                continue; // saas: standalone mode off only; certificates: needs platform.admin; Group Policy: needs a Samba AD connection (own tests)
            }
            $response = $this->get(route($name));
            $this->assertSame(200, $response->getStatusCode(), $name);
            $html = $response->getContent();
            $this->assertStringContainsString('id="main-content"', $html, $name);
            if (! str_contains($html, 'data-page-header')) {
                $missing[] = $name;
            }
            $this->assertStringNotContainsString('Undefined variable', $html, $name);
            $this->assertStringNotContainsString('ErrorException', $html, $name);
        }
        $this->assertSame([], $missing, 'pages without the shared page header');
    }

    public function test_certificates_page_renders_for_a_platform_admin(): void
    {
        $this->actingAs($this->makeUser(['platform.admin']));
        $html = $this->get(route('admin.settings.certificates.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-page-header', $html);
    }
}
