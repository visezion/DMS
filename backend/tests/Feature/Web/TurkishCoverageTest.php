<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\GroupPolicyFixtures;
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
    use GroupPolicyFixtures;
    use RefreshDatabase;

    /** Pages that are downloads, redirects or JSON, not pages to read. */
    private const SKIP = ['admin.settings.certificates.root', 'admin.directory.users.export', 'admin.imaging.kits.tool', 'admin.imaging.files.download'];

    /** Fixture data shown on pages (names typed by admins): written the same in every language. */
    private const DATA_WORDS = ['Lab', 'LAB', 'Super', 'Admin', 'admin', 'example', 'dms', 'local', 'Test', 'test'];

    /** Names in the scripted test domain (GPOs, the built-in OU, registry keys, samba-tool's version): data, the same in every language. */
    private const GPO_DATA_WORDS = ['dmslab', 'Students', 'lockdown', 'Default', 'Domain', 'Policy', 'Controllers', 'Software', 'Policies', 'Microsoft', 'WindowsStore', 'RemoveWindowsStore', 'Version', 'Ubuntu', 'gpo', 'dms-gpo', 'signin', 'Users', 'samba-tool'];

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

    /** A package of $type with a version, its file and one install that succeeded on $device. */
    private function packageFixture(string $type, Device $device, int $index): string
    {
        $package = \App\Models\PackageModel::query()->create([
            'id' => (string) Str::uuid(), 'name' => 'Lab tool', 'slug' => 'lab-tool-'.$index, 'publisher' => 'Lab', 'package_type' => $type, 'is_active' => true,
        ]);
        $version = \App\Models\PackageVersion::query()->create([
            'id' => (string) Str::uuid(), 'package_id' => $package->id, 'version' => '2.1.0', 'channel' => 'stable',
            'install_args' => match ($type) {
                'winget' => ['winget_id' => 'Lab.Tool', 'scope' => 'machine'],
                'archive_bundle' => ['extract_to' => 'C:\\Apps\\Lab'],
                'config_file' => ['config_target_path' => 'C:\\ProgramData\\Lab\\lab.json'],
                default => null,
            },
            'detection_rules' => $type === 'msi' ? ['type' => 'product_code', 'product_code' => '{23170F69-40C1-2702-2409-000001000000}'] : ['type' => 'file', 'path' => 'C:\\Apps\\Lab\\lab.exe'],
            'is_deprecated' => false,
        ]);
        if ($type !== 'winget') {
            \App\Models\PackageFile::query()->create([
                'id' => (string) Str::uuid(), 'package_version_id' => $version->id, 'file_name' => 'lab.'.($type === 'msi' ? 'msi' : 'exe'),
                'source_uri' => 'uploaded://package-artifacts/x/lab', 'size_bytes' => 2048000, 'sha256' => str_repeat('a', 64),
            ]);
        }
        $job = \App\Models\DmsJob::query()->create([
            'id' => (string) Str::uuid(), 'job_type' => $type === 'winget' ? 'install_package' : 'install_exe', 'status' => 'completed', 'priority' => 100,
            'payload' => ['package_version_id' => $version->id], 'target_type' => 'device', 'target_id' => $device->id,
        ]);
        \App\Models\JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'success']);
        $failed = \App\Models\DmsJob::query()->create([
            'id' => (string) Str::uuid(), 'job_type' => 'uninstall_exe', 'status' => 'failed', 'priority' => 100,
            'payload' => ['package_version_id' => $version->id], 'target_type' => 'device', 'target_id' => $device->id,
        ]);
        \App\Models\JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $failed->id, 'device_id' => $device->id, 'status' => 'failed']);

        return $package->id;
    }

    /** The package page differs per package type (install fields) and once it has versions and installs: every variant is checked. */
    public function test_the_package_page_is_fully_translated_for_every_package_type(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => 'LAB2-PC07', 'os_name' => 'Windows 11 Education', 'status' => 'online', 'last_seen_at' => now(),
            'agent_version' => '1.14.0',
        ]);
        DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2']);
        $urls = [];
        foreach (['exe', 'msi', 'winget', 'archive_bundle', 'config_file', 'custom'] as $i => $type) {
            $urls[$type] = route('admin.packages.show', $this->packageFixture($type, $device, $i));
        }
        $urls['no versions'] = route('admin.packages.show', \App\Models\PackageModel::query()->create([
            'id' => (string) Str::uuid(), 'name' => 'Lab tool', 'slug' => 'lab-tool-empty', 'publisher' => 'Lab', 'package_type' => 'exe', 'is_active' => true,
        ])->id);
        $localizer = app(UiTextLocalizer::class);
        $missing = [];
        foreach ($urls as $name => $url) {
            $response = $this->withSession(['locale' => 'en'])->get($url);
            $this->assertSame(200, $response->getStatusCode(), $name);
            foreach ($localizer->untranslated((string) $response->getContent(), 'tr', [...self::DATA_WORDS, 'tool']) as $phrase) {
                $missing[$phrase][] = $name;
            }
        }

        $this->assertSame([], $missing, 'phrases on the package page have no Turkish translation');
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

    /** Group Policy pages exist only with a Samba AD connection: rendered here against the scripted test domain. */
    public function test_group_policy_pages_are_fully_translated_into_turkish(): void
    {
        $this->setUpGroupPolicy();
        \Tests\Support\FakeLdapAdapter::$entries['computers'][] = \Tests\Support\FakeLdapAdapter::entry('CN=NEW-PC09,CN=Computers,'.self::BASE, ['cn' => 'NEW-PC09']);
        $this->sambaConnection();
        $this->actingAs($this->makeSuperAdmin());
        $localizer = app(UiTextLocalizer::class);
        $missing = [];
        $urls = [
            route('admin.gpo.index'), route('admin.gpo.containers'), route('admin.gpo.containers', ['ou' => 'OU=Lab,'.self::BASE]),
            route('admin.gpo.containers', ['ou' => 'OU=Domain Controllers,'.self::BASE]), route('admin.gpo.containers', ['ou' => 'unplaced']),
            route('admin.gpo.catalog'), route('admin.gpo.history'), route('admin.gpo.setup'), route('admin.gpo.show', trim(self::LAB_GPO, '{}')),
            route('admin.gpo.show', trim(self::LAB_GPO, '{}')).'?tab=links',
        ];
        foreach ($urls as $url) {
            $response = $this->withSession(['locale' => 'en'])->get($url);
            $this->assertSame(200, $response->getStatusCode(), $url);
            foreach ($localizer->untranslated((string) $response->getContent(), 'tr', [...self::DATA_WORDS, ...self::GPO_DATA_WORDS]) as $phrase) {
                $missing[$phrase][] = $url;
            }
        }
        if (($report = getenv('DMS_I18N_REPORT')) !== false && $report !== '') {
            file_put_contents($report.'.gpo.json', json_encode(array_map(fn ($pages) => array_values(array_unique($pages)), $missing), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->markTestSkipped(count($missing).' untranslated Group Policy phrases written to '.$report.'.gpo.json');
        }

        $this->assertSame([], array_slice(array_keys($missing), 0, 40), count($missing).' phrases on Group Policy pages have no Turkish translation (first 40 shown).');
    }
}
