<?php

namespace Tests\Feature\Web;

use App\Support\PageHelp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Owner rule: every page shows one short line (<= 50 characters) and keeps the details behind the "?" button.
 * The "?" panel is a structured explanation (purpose, actions, what you see, good to know, related pages).
 */
class PageHelpCatalogTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    /** @return list<string> */
    private function pageRouteNames(): array
    {
        $names = [];
        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();
            if (! $name || ! in_array('GET', $route->methods(), true) || ! str_starts_with($name, 'admin.') || str_contains($route->uri(), '{')) {
                continue;
            }
            $names[] = $name;
        }

        return $names;
    }

    public function test_every_catalog_entry_is_well_formed_and_links_only_to_existing_routes(): void
    {
        foreach (PageHelp::catalog() as $name => $entry) {
            $this->assertTrue(Route::has($name), "catalog entry for unknown route {$name}");
            $this->assertNotSame('', trim((string) ($entry['purpose'] ?? '')), "{$name}: purpose");
            foreach (['actions', 'sees', 'know'] as $key) {
                $this->assertIsArray($entry[$key] ?? null, "{$name}: {$key}");
                $this->assertNotEmpty($entry[$key], "{$name}: {$key}");
            }
            foreach ($entry['related'] ?? [] as $pair) {
                $this->assertTrue(Route::has($pair[1]), "{$name}: related route {$pair[1]} does not exist");
            }
        }
    }

    public function test_every_rendered_page_has_a_one_line_description_and_a_structured_help_panel(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $checked = 0;
        $problems = [];
        foreach ($this->pageRouteNames() as $name) {
            if (in_array($name, ['admin.settings.certificates.root', 'admin.directory.users.export'], true)) {
                continue;
            }
            $response = $this->get(route($name));
            if ($response->getStatusCode() !== 200 || ! str_contains($response->getContent(), 'data-page-header')) {
                continue; // redirects, downloads, JSON, pages that need a platform flag
            }
            $html = $response->getContent();
            $checked++;
            if (preg_match_all('/<p class="ds-page-header__desc">(.*?)<\/p>/s', $html, $m)) {
                foreach ($m[1] as $desc) {
                    $text = html_entity_decode(trim($desc));
                    if (mb_strlen($text) > 50) {
                        $problems[] = "{$name}: description is ".mb_strlen($text).' characters: '.$text;
                    }
                }
            }
            if (! str_contains($html, 'data-page-help')) {
                $problems[] = "{$name}: no help button";
            } elseif (! str_contains($html, 'data-help-section="actions"')) {
                $problems[] = "{$name}: help panel has no 'What you can do here' section";
            }
        }
        $this->assertGreaterThan(40, $checked);
        $this->assertSame([], $problems);
    }

    public function test_a_rich_help_slot_wins_over_the_string_and_the_catalog(): void
    {
        $html = \Illuminate\Support\Facades\Blade::render('<x-ui.page-header title="X" description="Short" help="plain"><x-slot:help><h3>Rich</h3></x-slot:help></x-ui.page-header>');
        $this->assertStringContainsString('<h3>Rich</h3>', $html);
        $this->assertStringNotContainsString('<p>plain</p>', $html);
    }
}
