<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Every admin page must be fully Turkish when the user chooses Turkish (owner rule: all pages and words in Turkish and English).
 * The test renders each page in English and checks that the Turkish dictionaries (lang/tr/runtime*.php) cover every text node,
 * placeholder, title and confirmation message. Data (names of PCs, groups, software) is not part of the check.
 *
 * Report mode: DMS_I18N_REPORT=<file.json> php artisan test --filter=TurkishCoverageTest writes every missing phrase with the pages it
 * appears on instead of failing, so the translations can be added in one go.
 */
class TurkishCoverageTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    /** Pages that are downloads, redirects or JSON, not pages to read. */
    private const SKIP = ['admin.settings.certificates.root', 'admin.directory.users.export', 'admin.imaging.kits.tool', 'admin.imaging.files.download'];

    /** Fixture data shown on pages (names typed by admins): written the same in every language. */
    private const DATA_WORDS = ['Lab', 'LAB', 'Super', 'Admin', 'admin', 'example', 'dms', 'local', 'Test', 'test'];

    /** @return array<string,string> route name => URL */
    private function pages(): array
    {
        $device = Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => 'LAB2-PC07', 'os_name' => 'Windows 11 Education', 'status' => 'online', 'last_seen_at' => now(),
            'agent_version' => '1.8.1', 'tags' => ['inventory' => ['device_identity' => ['domain_joined' => false]]],
        ]);
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2']);
        $image = \App\Models\Imaging\GoldenImage::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2', 'architecture' => 'amd64']);

        $urls = [];
        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();
            if (! $name || ! in_array('GET', $route->methods(), true) || ! str_starts_with($name, 'admin.') || in_array($name, self::SKIP, true)) {
                continue;
            }
            if (! str_contains($route->uri(), '{')) {
                $urls[$name] = route($name);
            }
        }
        $urls['admin.devices.show'] = route('admin.devices.show', ['deviceId' => $device->id]);
        $urls['admin.groups.show'] = route('admin.groups.show', ['groupId' => $group->id]);
        $urls['admin.imaging.show'] = route('admin.imaging.show', $image);
        $urls['login'] = route('login');

        return $urls;
    }

    public function test_every_admin_page_is_fully_translated_into_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $localizer = app(UiTextLocalizer::class);
        $missing = [];
        $checked = 0;
        foreach ($this->pages() as $name => $url) {
            $response = $this->withSession(['locale' => 'en'])->get($url);
            if ($response->getStatusCode() !== 200 || ! str_contains((string) $response->headers->get('Content-Type'), 'html')) {
                continue;
            }
            $checked++;
            foreach ($localizer->untranslated((string) $response->getContent(), 'tr', self::DATA_WORDS) as $phrase) {
                $missing[$phrase][] = $name;
            }
        }
        $this->assertGreaterThan(100, $checked);

        // Error pages (an unknown address goes through the web middleware, so it is translated too).
        foreach (['403', '404', '409', '419', '429', '500', '503'] as $code) {
            foreach ($localizer->untranslated(view('errors.'.$code)->render(), 'tr', self::DATA_WORDS) as $phrase) {
                $missing[$phrase][] = 'errors.'.$code;
            }
        }
        // An unknown address has no route and no session: the language cookie the dashboard sets decides.
        $this->withSession(['locale' => 'tr'])->get(route('admin.imaging.index'))->assertCookie(\App\Http\Middleware\SetPreferredLocale::COOKIE, 'tr', false);
        $notFound = $this->withUnencryptedCookie(\App\Http\Middleware\SetPreferredLocale::COOKIE, 'tr')->get('/this-page-does-not-exist');
        $notFound->assertNotFound();
        $this->assertStringContainsString('Sayfa bulunamadı', (string) $notFound->getContent());
        $this->assertStringNotContainsString('Page not found', (string) $notFound->getContent(), 'the 404 page of an unknown address must be translated');

        if (($report = getenv('DMS_I18N_REPORT')) !== false && $report !== '') {
            uksort($missing, fn ($a, $b) => count($missing[$b]) <=> count($missing[$a]) ?: strcmp($a, $b));
            file_put_contents($report, json_encode(array_map(fn ($pages) => array_values(array_unique($pages)), $missing), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->markTestSkipped(count($missing).' untranslated phrases written to '.$report);
        }

        $this->assertSame([], array_slice(array_keys($missing), 0, 40), count($missing).' phrases on admin pages have no Turkish translation (first 40 shown). Add them to lang/tr/runtime/*.php.');
    }
}
