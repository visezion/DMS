<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Modern view: a second skin (the Command Center look) over the same pages. It must ship on every dashboard page, be scoped so
 * the classic view is untouched, stay the browser's own choice (classic by default) and be translated.
 */
class ModernViewTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_every_dashboard_page_carries_the_switch_and_the_modern_skin(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        foreach (['admin.dashboard', 'admin.devices', 'admin.settings.organization'] as $name) {
            $html = (string) $this->withSession(['locale' => 'en'])->get(route($name))->assertOk()->getContent();

            $this->assertStringContainsString('data-ui-toggle', $html, $name);
            $this->assertStringContainsString('<span class="mu-when-classic">Modern view</span>', $html, $name);
            $this->assertStringContainsString('class="mu-wall"', $html, $name);
            $this->assertStringContainsString('data-mu-clock', $html, $name);
            // The desktop: a window title bar with text size and width controls; no search bar at the foot of the window
            // (the search in the top bar and Ctrl K open the quick search).
            $this->assertStringContainsString('class="mu-only mu-titlebar"', $html, $name);
            $this->assertStringContainsString('data-mu-zoom="1"', $html, $name);
            $this->assertStringContainsString('data-mu-wide', $html, $name);
            $this->assertStringNotContainsString('mu-commandbar', $html, $name);
            $this->assertStringContainsString('class="ds-search-btn" data-cmdk-open', $html, $name);
            $this->assertStringContainsString('images/wallpapers/painting-cole-consummation.jpg', $html, $name);
            // Each page as an app: the script that moves the page's link tabs into the window's sidebar, and safe prefetch.
            $this->assertStringContainsString("side.className = 'mu-appnav'", $html, $name);
            $this->assertStringContainsString("{ selector_matches: '.ds-sidebar a, .mu-appnav a, .ds-tabs a, .ds-crumb a' }", $html, $name);
            $this->assertStringContainsString("{ not: { href_matches: '/admin/*export*' } }", $html, $name);
            // The skin and the early switch: classic unless this browser chose modern.
            $this->assertStringContainsString('window.dmsApplyUi', $html, $name);
            $this->assertStringContainsString("read('dms-ui') === 'modern' ? 'modern' : 'classic'", $html, $name);
            $this->assertStringContainsString(':root[data-ui="modern"][data-theme]', $html, $name);
            // The Command Center rail link only shows in the modern view.
            $this->assertStringContainsString('mu-only mu-home', $html, $name);
        }
    }

    public function test_each_menu_group_is_its_own_app_with_its_own_menu_place(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $apps = ['admin.dashboard' => 'home', 'admin.devices' => 'devices', 'admin.settings.organization' => 'settings'];
        foreach ($apps as $name => $app) {
            $html = (string) $this->withSession(['locale' => 'en'])->get(route($name))->assertOk()->getContent();
            $this->assertStringContainsString('data-mu-app="'.$app.'"', $html, $name);
            $this->assertMatchesRegularExpression('/<body[^>]*data-mu-app="'.$app.'"/', $html, $name);
            $this->assertStringContainsString('class="mu-titlebar__appname"', $html, $name);
        }

        // Every app has its own accent and its own menu place in the skin.
        $css = (string) file_get_contents(resource_path('views/partials/modern-ui/apps.blade.php'));
        foreach (['devices', 'protection', 'software', 'security', 'automation', 'people', 'rooms', 'records', 'settings'] as $app) {
            $this->assertStringContainsString('[data-mu-app="'.$app.'"] { --acc:', $css, $app);
            $this->assertStringContainsString('[data-mu-app="'.$app.'"] .mu-appnav', $css, $app);
        }
    }

    public function test_the_dock_opens_each_app_and_the_app_pages_are_in_a_menu_card(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.devices'))->assertOk()->getContent();
        // Every dock group knows its app's home screen.
        $this->assertStringContainsString('data-nav-group="devices" data-mu-home="'.route('admin.devices').'"', $html);
        $this->assertStringContainsString('data-nav-group="people" data-mu-home="'.route('admin.helpdesk.index').'"', $html);
        $this->assertStringContainsString('data-nav-group="settings" data-mu-home="'.route('admin.settings.all').'"', $html);
        // The card of the open app: its pages, the open one marked, and counts beside the pages that have one.
        $this->assertMatchesRegularExpression('/<nav class="mu-only mu-groupmenu" aria-label="Pages in this app" data-mu-group="devices">/', $html);
        $this->assertMatchesRegularExpression('/mu-groupmenu__item is-active" href="'.preg_quote(route('admin.devices'), '/').'"\s+aria-current="page"\s*>/', $html);
        $this->assertMatchesRegularExpression('/<span class="mu-groupmenu__label">Groups<\/span>\s*<span class="mu-groupmenu__count" translate="no">0<\/span>/', $html);
        $this->assertStringContainsString("window.location.assign(home)", $html);

        // The dock widens to show the names when pointed at, but never opens into the long menu: the sub-page lists stay hidden.
        $css = (string) file_get_contents(resource_path('views/partials/modern-ui.blade.php'));
        $this->assertStringContainsString('.ds-sidebar:is(:hover, :focus-within)', $css);
        $this->assertStringContainsString('.ds-sidebar .ds-nav-group > ul { display: none; }', $css);
        $this->assertStringNotContainsString(':not(:hover):not(:focus-within)', $css);

        // Overview is the home screen: no app card there.
        $home = (string) $this->withSession(['locale' => 'en'])->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('class="mu-only mu-groupmenu"', $home);
    }

    public function test_the_painting_ships_with_dms(): void
    {
        // A sharp copy for ordinary screens and a 4K copy for high-DPI or very wide screens, each kept to a sensible size.
        foreach (['painting-cole-consummation.jpg' => [2560, 1600], 'painting-cole-consummation-4k.jpg' => [3840, 3000]] as $file => [$width, $maxKb]) {
            $path = public_path('images/wallpapers/'.$file);
            $this->assertFileExists($path);
            $this->assertLessThan($maxKb * 1024, filesize($path), $file);
            $this->assertSame($width, getimagesize($path)[0] ?? null, $file);
        }

        $this->actingAs($this->makeSuperAdmin());
        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.devices'))->assertOk()->getContent();
        $this->assertStringContainsString('images/wallpapers/painting-cole-consummation-4k.jpg', $html);
        $this->assertStringContainsString('(min-resolution: 1.5dppx)', $html);
    }

    public function test_the_branding_wallpaper_is_drawn_whole_the_card_stays_open_and_the_top_strip_stays_clear(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.devices'))->assertOk()->getContent();

        // The wallpaper of Settings > Branding (the painting until one is chosen), drawn whole and never enlarged; the copy
        // older versions kept in each browser is deleted once.
        $this->assertStringContainsString('window.dmsWallpaper', $html);
        $this->assertStringContainsString('{"name":"painting","url":"","w":0,"h":0}', $html);
        $this->assertStringContainsString("indexedDB.deleteDatabase('dms-wallpaper')", $html);
        $this->assertStringContainsString('var(--mu-wall-size, contain)', $html);
        // The page never shows in the strip behind the floating top bar.
        $this->assertStringContainsString('<div class="mu-wall-cap" aria-hidden="true"><div class="mu-wall"></div></div>', $html);
        // The menu card stays open by default: it only collapses to an icon column that opens on hover when Branding says so.
        $this->assertStringContainsString('root.dataset.muMenu = "open";', $html);
        $this->assertStringContainsString('html[data-ui="modern"][data-mu-menu="hover"] body.admin-layout-shell .mu-only.mu-groupmenu:is(:hover, :focus-within)', $html);
        $this->assertStringNotContainsString('html[data-ui="modern"] body.admin-layout-shell .mu-only.mu-groupmenu:is(:hover, :focus-within)', $html);

        $cc = (string) $this->withSession(['locale' => 'en'])->get(route('admin.command-center'))->assertOk()->getContent();
        $this->assertStringContainsString('window.dmsWallpaper', $cc);
        // The wallpaper is chosen in Branding; the Command Center menu keeps the Glass slider and links there.
        $this->assertStringContainsString('The wallpaper is the same for everyone and is chosen in Settings, Branding.', $cc);
        $this->assertStringContainsString(route('admin.settings.branding').'#wallpaper', $cc);
        $this->assertStringNotContainsString('data-cc-wall-file', $cc);
    }

    public function test_every_modern_rule_is_scoped_so_the_classic_view_is_untouched(): void
    {
        $files = array_merge(
            [resource_path('views/partials/modern-ui.blade.php')],
            glob(resource_path('views/partials/modern-ui/*.blade.php')),
            glob(resource_path('views/partials/modern-desk/*.blade.php')),
        );
        $this->assertGreaterThan(1, count($files));

        foreach ($files as $file) {
            $css = (string) file_get_contents($file);
            preg_match_all('/<style>(.*?)<\/style>/s', $css, $blocks);
            $body = implode("\n", $blocks[1]);
            // Drop comments, Blade loops, keyframes and view-transition pseudo-elements (only active in the modern view).
            $body = preg_replace('/\/\*.*?\*\//s', '', $body);
            $body = preg_replace('/\{\{--.*?--\}\}/s', '', $body);
            $body = preg_replace('/@(for|endfor).*$/m', '', $body);
            $body = preg_replace('/\{\{.*?\}\}/s', 'blade', $body);
            $body = preg_replace('/@keyframes[^{]*\{(?:[^{}]*\{[^}]*\})*[^}]*\}/s', '', $body);
            preg_match_all('/([^{};]+)\{/', $body, $selectors);
            foreach ($selectors[1] as $selector) {
                $selector = trim($selector);
                // @media and @container only wrap rules; the selectors inside them are still checked.
                if ($selector === '' || str_starts_with($selector, '@media') || str_starts_with($selector, '@container') || str_starts_with($selector, '::view-transition')) {
                    continue;
                }
                foreach ($this->topLevelParts($selector) as $part) {
                    $part = trim($part);
                    if ($part === '' || str_starts_with($part, '::view-transition')) {
                        continue;
                    }
                    $this->assertTrue(
                        str_contains($part, 'data-ui="modern"') || in_array($part, ['.mu-only', '.mu-when-modern', '.mu-wall', '.mu-wall-cap'], true),
                        basename($file).': selector not scoped to the modern view: '.$part,
                    );
                }
            }
        }
    }

    /** Split a selector list on commas that are not inside brackets (:is(a, b) stays one part). */
    private function topLevelParts(string $selector): array
    {
        $parts = [];
        $depth = 0;
        $current = '';
        foreach (str_split($selector) as $char) {
            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            }
            if ($char === ',' && $depth === 0) {
                $parts[] = $current;
                $current = '';

                continue;
            }
            $current .= $char;
        }
        $parts[] = $current;

        return $parts;
    }

    public function test_the_switch_is_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.devices'))->assertOk()->getContent();

        $this->assertStringContainsString('Modern görünüm', $html);
        $this->assertStringContainsString('Klasik görünüm', $html);
        $this->assertStringContainsString('Klasik ve modern görünüm arasında geçiş yapın', $html);
        $this->assertStringContainsString('Daha büyük yazı', $html);
    }

    public function test_pages_dock_and_menu_card_are_one_clear_glass_that_follows_the_glass_slider(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.dashboard'))->assertOk()->getContent();

        // One glass, driven by the Glass slider (--mu-frost), for the window, panels, dock, menu card and top bar pieces.
        $this->assertStringContainsString('--mu-pane-fill: linear-gradient(180deg, rgba(255, 255, 255, calc(.02 + var(--mu-frost)', $html);
        $this->assertStringContainsString('--mu-pane-blur: blur(calc(4px + var(--mu-frost)', $html);
        // The page window is the Command Center's smoky see-through glass, frosted by the same slider.
        $this->assertStringContainsString('--mu-glass-fill: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost) * .30))', $html);
        $this->assertStringContainsString('--mu-glass-blur: blur(calc(2px + var(--mu-frost) * 24px))', $html);
        $this->assertStringContainsString('--ds-surface: var(--mu-panel-fill);', $html);
        $this->assertGreaterThanOrEqual(3, substr_count($html, 'backdrop-filter: var(--mu-pane-blur);'));
        // No dark panels left: the old smoky fills and the thin dark home-screen window are gone.
        $this->assertStringNotContainsString('background: rgba(8, 8, 12, .55)', $html);
        $this->assertStringNotContainsString('background: rgba(34, 38, 48, .42)', $html);
        $this->assertStringNotContainsString('rgba(4, 8, 14, .28)', $html);
    }
}
