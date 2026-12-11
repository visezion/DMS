<?php

namespace Tests\Feature\Packages;

use App\Models\AuditLog;
use App\Models\PackageFile;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Services\Packages\InstallerInspector;
use App\Services\Packages\PackagePayloadBuilder;
use App\Services\Packages\RemoteArtifactService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Easier packages: one click turns a catalog app (or any winget id) into a ready winget package, and a pasted download URL becomes a
 * package whose file PCs download from DMS, with the installer type recognised and silent switches suggested.
 */
class AppCatalogAndUrlImportTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->actingAs($this->makeUser(['packages.read', 'packages.write']));
    }

    public function test_every_catalog_entry_is_complete_unique_and_translated(): void
    {
        $apps = (array) config('app_catalog.apps');
        $turkish = [];
        foreach (glob(base_path('lang/tr/runtime/*.php')) as $file) {
            $turkish += (array) require $file;
        }
        $this->assertGreaterThanOrEqual(40, count($apps));
        $this->assertSame(count($apps), count(array_unique(array_column($apps, 'key'))), 'catalog keys must be unique');
        $this->assertSame(count($apps), count(array_unique(array_map('strtolower', array_column($apps, 'winget_id')))), 'winget ids must be unique');
        foreach ($apps as $app) {
            $this->assertTrue(\App\Services\Packages\AppCatalogService::validWingetId($app['winget_id']), $app['winget_id']);
            $this->assertSame('machine', $app['scope'], $app['key'].': lab PCs need machine-wide installs');
            $this->assertArrayHasKey($app['category'], $turkish, $app['key'].': category needs Turkish');
            $this->assertArrayHasKey($app['description'], $turkish, $app['key'].': description needs Turkish');
            if ($app['detection'] !== null) {
                $this->assertStringStartsWith('C:\\Program Files\\', $app['detection'], $app['key']);
            }
        }
    }

    /** A downloader that "downloads" the given bytes instead of going to the internet. */
    private function fakeDownload(string $bytes, string $fileName): void
    {
        $this->app->instance(RemoteArtifactService::class, new class($bytes, $fileName) extends RemoteArtifactService {
            public function __construct(private string $bytes, private string $name)
            {
            }

            public function assertRemoteArtifactUrlIsAllowed(string $url): array
            {
                return [];
            }

            public function downloadToFile(string $url, string $destination, ?int $maxBytes = null): array
            {
                @mkdir(dirname($destination), 0777, true);
                file_put_contents($destination, $this->bytes);

                return ['sha256' => hash('sha256', $this->bytes), 'size_bytes' => strlen($this->bytes), 'content_type' => 'application/octet-stream', 'final_url' => $url, 'file_name' => $this->name];
            }
        });
    }

    private function msiBytes(): string
    {
        return "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 512);
    }

    public function test_the_catalog_lists_apps_and_one_click_creates_a_ready_winget_package(): void
    {
        $this->get(route('admin.packages'))->assertOk()->assertSee('App catalog')->assertSee('Import from URL');
        $this->get(route('admin.packages.catalog'))->assertOk()->assertSee('Mozilla Firefox')->assertSee('7-Zip')->assertSee('data-catalog-add="firefox"', false);

        $this->post(route('admin.packages.catalog.add'), ['key' => 'firefox'])->assertRedirect();

        $package = PackageModel::query()->firstOrFail();
        $this->assertSame('winget', $package->package_type);
        $version = PackageVersion::query()->where('package_id', $package->id)->firstOrFail();
        $this->assertSame(['winget_id' => 'Mozilla.Firefox', 'scope' => 'machine'], $version->install_args);
        $this->assertSame('latest', $version->version);

        $payload = app(PackagePayloadBuilder::class)->buildInstall($version, 'https://dms.example.test');
        $this->assertSame('install_package', $payload['job_type']);
        $this->assertSame('Mozilla.Firefox', $payload['payload']['winget_id']);
        $this->assertSame('machine', $payload['payload']['scope']);
        $this->assertSame(['type' => 'file', 'path' => 'C:\\Program Files\\Mozilla Firefox\\firefox.exe'], $payload['payload']['detection']);

        // A second click opens the same package instead of creating another one.
        $this->post(route('admin.packages.catalog.add'), ['key' => 'firefox'])->assertRedirect(route('admin.packages.show', $package->id));
        $this->assertSame(1, PackageModel::query()->count());
        $this->get(route('admin.packages.catalog'))->assertSee('In your packages: open');
        $this->assertTrue(AuditLog::query()->where('action', 'package.catalog.added')->exists());
    }

    public function test_uninstalls_carry_the_detection_so_the_pc_can_check_the_app_is_gone(): void
    {
        $device = $this->makeDevice(['hostname' => 'LAB-PC-UNINSTALL']);
        $uninstall = app(\App\Services\Packages\PackageUninstallService::class);

        $this->post(route('admin.packages.catalog.add'), ['key' => 'vlc']);
        $vlc = PackageModel::query()->where('name', 'VLC media player')->firstOrFail();
        $uninstall->queueUninstallForDeviceAndVersion($device->id, PackageVersion::query()->where('package_id', $vlc->id)->firstOrFail(), $vlc, null);
        $job = \App\Models\DmsJob::query()->where('job_type', 'uninstall_package')->firstOrFail();
        $this->assertSame('VideoLAN.VLC', $job->payload['winget_id']);
        $this->assertSame(['type' => 'file', 'path' => 'C:\\Program Files\\VideoLAN\\VLC\\vlc.exe'], $job->payload['detection']);

        // Mozilla's own silent uninstall replaces winget's, which reported success while the app stayed on a lab PC.
        $this->post(route('admin.packages.catalog.add'), ['key' => 'firefox']);
        $firefox = PackageModel::query()->where('name', 'Mozilla Firefox')->firstOrFail();
        $uninstall->queueUninstallForDeviceAndVersion($device->id, PackageVersion::query()->where('package_id', $firefox->id)->firstOrFail(), $firefox, null);
        $exe = \App\Models\DmsJob::query()->where('job_type', 'uninstall_exe')->firstOrFail();
        $this->assertSame('"C:\\Program Files\\Mozilla Firefox\\uninstall\\helper.exe" /S', $exe->payload['command']);
        $this->assertSame('C:\\Program Files\\Mozilla Firefox\\firefox.exe', $exe->payload['detection']['path']);
    }

    public function test_an_msi_uninstall_finds_the_product_code_in_the_saved_detection(): void
    {
        $device = $this->makeDevice(['hostname' => 'LAB-PC-MSI']);
        $package = PackageModel::query()->create(['id' => (string) \Illuminate\Support\Str::uuid(), 'name' => '7-Zip MSI', 'slug' => '7zip-msi', 'package_type' => 'msi', 'is_active' => true]);
        $version = PackageVersion::query()->create(['id' => (string) \Illuminate\Support\Str::uuid(), 'package_id' => $package->id, 'version' => '26.06', 'channel' => 'stable',
            'detection_rules' => PackagePayloadBuilder::detectionFromForm('product_code', '{23170F69-40C1-2702-2606-000001000000}')]);

        $result = app(\App\Services\Packages\PackageUninstallService::class)->queueUninstallForDeviceAndVersion($device->id, $version, $package, null);

        $this->assertTrue($result['queued']);
        $this->assertSame('{23170F69-40C1-2702-2606-000001000000}', \App\Models\DmsJob::query()->firstOrFail()->payload['product_code']);
    }

    public function test_any_winget_id_can_be_added_but_not_one_that_could_add_arguments(): void
    {
        $this->post(route('admin.packages.catalog.winget'), ['winget_id' => 'Foo.Bar & calc', 'scope' => 'machine'])->assertSessionHasErrors('winget_id');
        $this->assertSame(0, PackageModel::query()->count());

        $this->post(route('admin.packages.catalog.winget'), ['winget_id' => 'Greenshot.Greenshot', 'name' => 'Greenshot', 'scope' => 'user'])->assertRedirect();
        $this->assertSame(['winget_id' => 'Greenshot.Greenshot', 'scope' => 'user'], PackageVersion::query()->firstOrFail()->install_args);
    }

    public function test_a_pasted_msi_url_becomes_a_package_that_pcs_download_from_dms(): void
    {
        $this->fakeDownload($this->msiBytes(), 'vlc-3.0.21-win64.msi');

        $this->post(route('admin.packages.import.start'), ['url' => 'https://get.videolan.org/vlc/3.0.21/win64/vlc-3.0.21-win64.msi'])->assertRedirect();
        $page = $this->get(route('admin.packages.import.form', ['import' => $this->importId()]))->assertOk()
            ->assertSee('Downloaded and checked')->assertSee('Windows Installer (MSI)')->assertSee('vlc-3.0.21-win64.msi');
        $page->assertSee('value="3.0.21"', false)->assertSee('value="/qn /norestart"', false);

        $this->post(route('admin.packages.import.confirm', $this->importId()), [
            'name' => 'VLC', 'publisher' => 'VideoLAN', 'version' => '3.0.21', 'silent_args' => '/qn /norestart',
            'detection_type' => 'file', 'detection_value' => 'C:\\Program Files\\VideoLAN\\VLC\\vlc.exe',
        ])->assertRedirect();

        $package = PackageModel::query()->firstOrFail();
        $this->assertSame('msi', $package->package_type);
        $version = PackageVersion::query()->firstOrFail();
        $file = PackageFile::query()->firstOrFail();
        $this->assertStringStartsWith('uploaded://package-artifacts/', $file->source_uri);
        $this->assertSame(hash('sha256', $this->msiBytes()), $file->sha256);
        Storage::disk('local')->assertExists($file->signature_metadata['storage_path']);
        $this->assertSame([], Storage::disk('local')->allFiles('package-imports'), 'the temporary download is gone');

        $payload = app(PackagePayloadBuilder::class)->buildInstall($version, 'https://dms.example.test');
        $this->assertSame('install_msi', $payload['job_type']);
        $this->assertStringStartsWith('https://dms.example.test/', (string) $payload['payload']['download_url'], 'PCs download from DMS, not from the vendor');
        $this->assertSame('C:\\Program Files\\VideoLAN\\VLC\\vlc.exe', $payload['payload']['detection']['path']);
    }

    public function test_an_exe_gets_the_switches_of_its_installer_type_or_must_be_given_them(): void
    {
        $this->fakeDownload('MZ'.str_repeat("\0", 64).'Nullsoft.NSIS.exehead'.str_repeat("\0", 64), 'tool-setup-1.2.exe');
        $this->post(route('admin.packages.import.start'), ['url' => 'https://example.org/tool-setup-1.2.exe']);
        $this->get(route('admin.packages.import.form', ['import' => $this->importId()]))->assertSee('NSIS (Nullsoft)')->assertSee('value="/S"', false);

        $this->fakeDownload('MZ'.str_repeat("\0", 128), 'unknown.exe');
        $this->post(route('admin.packages.import.start'), ['url' => 'https://example.org/unknown.exe']);
        $id = $this->importId('unknown.exe');
        $this->post(route('admin.packages.import.confirm', $id), ['name' => 'Unknown', 'version' => '1.0', 'silent_args' => ''])->assertSessionHasErrors('import');
        $this->assertSame(0, PackageModel::query()->count());
    }

    public function test_a_zip_or_a_private_address_is_refused(): void
    {
        $this->fakeDownload("PK\x03\x04".str_repeat("\0", 64), 'tool.zip');
        $this->post(route('admin.packages.import.start'), ['url' => 'https://example.org/tool.zip']);
        $this->get(route('admin.packages.import.form', ['import' => $this->importId()]))->assertSee('This is a ZIP archive');

        $this->app->forgetInstance(RemoteArtifactService::class);
        $this->app->offsetUnset(RemoteArtifactService::class);
        $this->post(route('admin.packages.import.start'), ['url' => 'http://127.0.0.1/app.msi'])->assertSessionHasErrors('url');
    }

    public function test_another_admin_cannot_see_or_confirm_your_import(): void
    {
        $this->fakeDownload($this->msiBytes(), 'app-1.0.msi');
        $this->post(route('admin.packages.import.start'), ['url' => 'https://example.org/app-1.0.msi']);
        $id = $this->importId();

        $this->actingAs($this->makeUser(['packages.read', 'packages.write']));
        $this->get(route('admin.packages.import.status', $id))->assertNotFound();
        $this->post(route('admin.packages.import.confirm', $id), ['name' => 'App', 'version' => '1.0'])->assertSessionHasErrors('import');
        $this->assertSame(0, PackageModel::query()->count());
    }

    public function test_network_failures_are_shown_in_plain_words(): void
    {
        // GUI test: the page showed "cURL error 60: SSL certificate problem: unable to get local issuer certificate ...".
        $readable = \App\Services\Packages\PackageUrlImportService::readableError('cURL error 60: SSL certificate problem: unable to get local issuer certificate (see https://curl.se/libcurl/c/libcurl-errors.html)');
        $this->assertStringNotContainsString('cURL', $readable);
        $this->assertStringContainsString('certificate', $readable);
        $this->assertStringContainsString('could not be found', \App\Services\Packages\PackageUrlImportService::readableError('cURL error 6: Could not resolve host: x'));
        $this->assertSame('This file is not a Windows installer (MSI or EXE).', \App\Services\Packages\PackageUrlImportService::readableError('This file is not a Windows installer (MSI or EXE).'));
    }

    public function test_the_inspector_reads_name_and_version_from_the_file_name(): void
    {
        $this->assertSame(['LibreOffice', '24.8.2'], InstallerInspector::nameAndVersion('LibreOffice_24.8.2_Win_x86-64.msi'));
        $this->assertSame(['Firefox', '128.0.3'], InstallerInspector::nameAndVersion('Firefox Setup 128.0.3.exe'));
    }

    public function test_the_pages_are_fully_turkish(): void
    {
        $localizer = app(\App\Support\UiTextLocalizer::class);
        $pages = [
            'catalog' => (string) $this->get(route('admin.packages.catalog'))->getContent(),
            'import start' => (string) $this->get(route('admin.packages.import.form'))->getContent(),
        ];
        $this->fakeDownload($this->msiBytes(), 'app-1.0.msi');
        $this->post(route('admin.packages.import.start'), ['url' => 'https://example.org/app-1.0.msi']);
        $pages['import ready'] = (string) $this->get(route('admin.packages.import.form', ['import' => $this->importId()]))->getContent();
        $this->fakeDownload('MZ'.str_repeat("\0", 64), 'unknown.exe');
        $this->post(route('admin.packages.import.start'), ['url' => 'https://example.org/unknown.exe']);
        $pages['import exe unknown'] = (string) $this->get(route('admin.packages.import.form', ['import' => $this->importId()]))->getContent();
        $this->fakeDownload("PK\x03\x04".str_repeat("\0", 64), 'tool.zip');
        $this->post(route('admin.packages.import.start'), ['url' => 'https://example.org/tool.zip']);
        $pages['import failed'] = (string) $this->get(route('admin.packages.import.form', ['import' => $this->importId()]))->getContent();
        $package = $this->post(route('admin.packages.catalog.add'), ['key' => 'vlc']) ? PackageModel::query()->firstOrFail() : null;
        $pages['package detail'] = (string) $this->get(route('admin.packages.show', $package->id))->getContent();

        $missing = [];
        foreach ($pages as $name => $html) {
            foreach ($localizer->untranslated($html, 'tr', ['DMS', 'PC', 'MSI', 'EXE', 'winget', 'URL', 'SHA', 'MB', 'App', 'Publisher', 'ZIP', 'NSIS', 'WiX', 'Inno', 'Setup']) as $phrase) {
                $missing[$phrase] = $name;
            }
        }
        // The package detail page existed before: only the new detection help is checked there.
        $missing = array_filter($missing, fn ($page, $phrase) => $page !== 'package detail' || str_contains($phrase, 'How the PC checks'), ARRAY_FILTER_USE_BOTH);
        $this->assertSame([], $missing);
    }

    /** The id of the latest import that was started (from the audit log, as the redirect carries it too). */
    private function importId(?string $fileHint = null): string
    {
        return (string) AuditLog::query()->where('action', 'package.import.started')->orderByDesc('id')->value('entity_id');
    }
}
