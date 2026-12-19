<?php

namespace Tests\Feature\Web;

use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\PackageFile;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Services\Packages\PackageUrlImportService;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Modern view, Software packages: the library shelf, the package app page (hero, dock, rollout), the app catalog shelf, the guided
 * import and the policy preset shelf. Each keeps the classic page's forms, routes and field names, and is translated.
 */
class ModernDeskSoftwarePackagesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function package(string $name, string $type = 'msi', ?string $publisher = 'ACME'): PackageModel
    {
        return PackageModel::query()->create(['id' => (string) Str::uuid(), 'name' => $name, 'slug' => Str::slug($name), 'publisher' => $publisher, 'package_type' => $type, 'is_active' => true]);
    }

    private function version(PackageModel $package, string $version, bool $withFile = true): PackageVersion
    {
        $v = PackageVersion::query()->create(['id' => (string) Str::uuid(), 'package_id' => $package->id, 'version' => $version, 'channel' => 'stable', 'install_args' => ['msi_args' => '/qn'], 'uninstall_args' => [], 'detection_rules' => ['type' => 'file', 'path' => 'C:\\App\\a.exe'], 'is_deprecated' => false]);
        if ($withFile) {
            PackageFile::query()->create(['id' => (string) Str::uuid(), 'package_version_id' => $v->id, 'file_name' => 'app-'.$version.'.msi', 'size_bytes' => 1048576, 'sha256' => hash('sha256', $version), 'source_uri' => 'uploaded://x/'.$version]);
        }

        return $v;
    }

    /** @return array<int,string> the English texts of the page that have no Turkish entry */
    private function untranslated(string $html): array
    {
        return array_values(app(UiTextLocalizer::class)->untranslated($html, 'tr'));
    }

    // ---- /admin/packages: the library shelf ----

    public function test_the_library_is_a_shelf_without_hue_tiles_and_keeps_every_classic_control(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        foreach (range(1, 6) as $i) {
            $this->version($this->package('App '.$i, $i % 2 ? 'msi' : 'winget'), '1.'.$i);
        }
        $this->package('Empty App', 'exe');

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.packages'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-software', $html);
        $this->assertStringContainsString('class="mu-software-featured"', $html, 'a library of six or more features the newest');
        $this->assertStringContainsString('class="mu-software-seg"', $html);
        // The search asks the whole library; the types are links, not a script pressing the classic chips.
        $this->assertStringContainsString('role="search" method="GET" action="'.route('admin.packages').'"', $html);
        $this->assertStringContainsString('href="'.route('admin.packages', ['type' => 'winget']).'"', $html);
        // Black-and-white glass: no per-name hue gradient any more.
        $this->assertStringNotContainsString('--h1:', $html);
        $this->assertStringNotContainsString('hsl(', $html);
        // A package without a version is flagged; the classic create modal and its form are still there.
        $this->assertStringContainsString('mu-software-flag', $html);
        $this->assertStringContainsString('action="'.route('admin.packages.create').'"', $html);
        $this->assertStringContainsString('name="package_type"', $html);
    }

    public function test_the_library_search_and_type_ask_the_whole_library_and_count_every_type(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->package('Alpha Reader', 'msi');
        $this->package('Beta Reader', 'winget');
        $this->package('Gamma Tool', 'winget');

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.packages', ['q' => 'reader']))->assertOk()->getContent();
        $this->assertStringContainsString('data-search="alpha reader', $html);
        $this->assertStringContainsString('data-search="beta reader', $html);
        $this->assertStringNotContainsString('data-search="gamma tool', $html);

        $winget = (string) $this->withSession(['locale' => 'en'])->get(route('admin.packages', ['type' => 'winget']))->getContent();
        $this->assertStringContainsString('data-search="gamma tool', $winget);
        $this->assertStringNotContainsString('data-search="alpha reader', $winget);
        // Counts are of the whole library, whatever the filter.
        $this->assertMatchesRegularExpression('/Winget<\/span> <span class="mu-software-cap__n" translate="no">2</', $winget);

        $none = (string) $this->withSession(['locale' => 'en'])->get(route('admin.packages', ['q' => 'zzz-nothing']))->getContent();
        $this->assertStringContainsString('No software matches the current filter', $none);
        // A junk type is ignored, never an error.
        $this->get(route('admin.packages', ['type' => 'x"><script>']))->assertOk();
    }

    public function test_the_library_is_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->version($this->package('Turkish App'), '2.0');

        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.packages'))->getContent();
        // The classic grid underneath carries the package's own name (an icon alt text, its slug and the delete question).
        $this->assertSame([], array_values(array_filter($this->untranslated($en), fn (string $t) => ! str_contains(strtolower($t), 'turkish app') && $t !== 'turkish-app')));
        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.packages'))->getContent();
        $this->assertStringContainsString('Paketi Aç', $tr);
        $this->assertStringContainsString('Uygulama kataloğu', $tr);
    }

    // ---- /admin/packages/{id}: the app page ----

    public function test_a_package_is_an_app_page_with_a_hero_a_dock_and_a_rollout_bar_per_version(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $package = $this->package('Rollout App');
        $old = $this->version($package, '1.0');
        $new = $this->version($package, '2.0');
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'install_package', 'status' => 'completed', 'priority' => 100, 'payload' => ['package_version_id' => $new->id], 'target_type' => 'group', 'target_id' => (string) Str::uuid(), 'created_by' => 1]);
        $device = \App\Models\Device::query()->create(['hostname' => 'PC-1', 'os_name' => 'Windows 11', 'os_version' => '1', 'agent_version' => '1.0.0', 'status' => 'online', 'last_seen_at' => now()]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'success', 'exit_code' => 0]);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.packages.show', $package->id))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-swd', $html);
        $this->assertStringContainsString('data-mu-desk="software-package"', $html);
        $this->assertStringContainsString('class="swd-dock"', $html);
        $this->assertStringContainsString('class="swd-btn swd-btn--primary" data-swd-install', $html);
        $this->assertStringContainsString('href="#add-version"', $html);
        $this->assertStringContainsString('href="#install-history"', $html);
        $this->assertStringContainsString('id="install-history"', $html);
        $this->assertStringContainsString('data-swd-delete="'.route('admin.packages.delete', $package->id).'"', $html);
        // Only the version that was installed has a rollout bar.
        $this->assertSame(1, substr_count($html, 'data-version-rollout'));
        // Every classic control stays: deploy form, version and package deletes, add version.
        $this->assertStringContainsString('action="'.route('admin.packages.versions.deploy', $new->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.packages.versions.deploy', $old->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.packages.versions.delete', [$package->id, $new->id]).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.packages.delete', $package->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.packages.versions.create', $package->id).'"', $html);
        $this->assertStringContainsString("confirm('Delete this package with all its versions, files and install jobs?", $html);
        $this->assertStringContainsString('name="target_scope" value="all"', $html);
        // What the hero replaces is hidden in the modern view only.
        $this->assertStringContainsString('.pkg-page > [data-package-summary]', $html);
        $this->assertStringNotContainsString('--h1:', $html);
    }

    public function test_a_package_without_versions_offers_add_a_version_not_install(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $package = $this->package('Bare App');

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.packages.show', $package->id))->assertOk()->getContent();

        $this->assertStringNotContainsString('class="swd-btn swd-btn--primary" data-swd-install', $html);
        $this->assertStringContainsString('swd-state--none', $html);
        $this->assertStringNotContainsString('data-version-rollout', $html);
    }

    public function test_the_package_page_is_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $package = $this->package('TR App');
        $v = $this->version($package, '3.0');
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'install_package', 'status' => 'failed', 'priority' => 100, 'payload' => ['package_version_id' => $v->id], 'target_type' => 'device', 'target_id' => (string) Str::uuid(), 'created_by' => 1]);
        $device = \App\Models\Device::query()->create(['hostname' => 'PC-2', 'os_name' => 'Windows 11', 'os_version' => '1', 'agent_version' => '1.0.0', 'status' => 'online', 'last_seen_at' => now()]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'failed', 'exit_code' => 1]);

        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.packages.show', $package->id))->getContent();
        $this->assertSame([], $this->untranslated($en));
        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.packages.show', $package->id))->getContent();
        $this->assertStringContainsString('Bilgisayarlara kur', $tr);
        $this->assertStringContainsString('Sürüm ekle', $tr);
    }

    // ---- /admin/packages/catalog ----

    public function test_the_catalog_is_a_shelf_of_tiles_with_the_same_add_forms(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.packages.catalog'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-desk="software-catalog"', $html);
        $this->assertStringContainsString('class="mu-only swc-ico"', $html);
        $this->assertStringContainsString('data-catalog-add="firefox"', $html);
        $this->assertStringContainsString('action="'.route('admin.packages.catalog.add').'"', $html);
        $this->assertStringContainsString('name="key" value="firefox"', $html);
        $this->assertStringContainsString('action="'.route('admin.packages.catalog.winget').'"', $html);
        $this->assertStringContainsString('name="winget_id"', $html);
        // The category capsules say which one is open.
        $this->assertStringContainsString('data-catalog-category="" aria-pressed="true"', $html);
        $this->assertStringNotContainsString('hsl(', $html);

        $this->assertSame([], $this->untranslated($html));
        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.packages.catalog'))->getContent();
        $this->assertStringContainsString('Uygulama kataloğu', $tr);
    }

    // ---- /admin/packages/import-url ----

    public function test_the_import_is_three_steps_that_follow_its_real_state(): void
    {
        $user = $this->makeSuperAdmin();
        $this->actingAs($user);
        $base = ['user_id' => $user->id, 'url' => 'https://download.example.com/app.msi', 'created_at' => now()->toIso8601String()];
        $ids = ['downloading' => (string) Str::uuid(), 'failed' => (string) Str::uuid(), 'ready' => (string) Str::uuid()];
        Cache::put('package-import:'.$ids['downloading'], ['id' => $ids['downloading'], 'status' => 'downloading'] + $base, 600);
        Cache::put('package-import:'.$ids['failed'], ['id' => $ids['failed'], 'status' => 'failed', 'error' => 'This file is not a Windows installer (MSI or EXE).'] + $base, 600);
        Cache::put('package-import:'.$ids['ready'], ['id' => $ids['ready'], 'status' => 'ready', 'file_name' => 'app.msi', 'storage_path' => 'x', 'sha256' => hash('sha256', 'a'), 'size_bytes' => 1048576, 'final_url' => $base['url'], 'inspection' => ['kind' => 'msi', 'framework_label' => 'Windows Installer (MSI)', 'name' => 'App', 'version' => '1.0', 'silent_args' => '/qn /norestart']] + $base, 600);

        $start = (string) $this->withSession(['locale' => 'en'])->get(route('admin.packages.import.form'))->assertOk()->getContent();
        $this->assertStringContainsString('class="swi-steps"', $start);
        $this->assertMatchesRegularExpression('/<li class="is-on"\s+aria-current="step"/', $start);
        $this->assertStringContainsString('action="'.route('admin.packages.import.start').'"', $start);
        $this->assertStringContainsString('name="url"', $start);
        $this->assertStringContainsString('data-import-start', $start);

        $busy = (string) $this->get(route('admin.packages.import.form', ['import' => $ids['downloading']]))->assertOk()->getContent();
        $this->assertStringContainsString('is-on is-live', $busy);
        $this->assertStringContainsString('data-import-status="downloading"', $busy);
        $this->assertStringContainsString(str_replace('/', '\/', route('admin.packages.import.status', $ids['downloading'])), $busy);

        $failed = (string) $this->get(route('admin.packages.import.form', ['import' => $ids['failed']]))->assertOk()->getContent();
        $this->assertStringContainsString('<li class="is-bad"', $failed);
        $this->assertStringContainsString('data-import-status="failed"', $failed);

        $ready = (string) $this->get(route('admin.packages.import.form', ['import' => $ids['ready']]))->assertOk()->getContent();
        $this->assertStringContainsString('action="'.route('admin.packages.import.confirm', $ids['ready']).'"', $ready);
        $this->assertStringContainsString('action="'.route('admin.packages.import.discard', $ids['ready']).'"', $ready);
        foreach (['name', 'publisher', 'version', 'silent_args', 'detection_type', 'detection_value'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $ready, $field);
        }
        $this->assertStringContainsString('swi-group', $ready);

        foreach ([$start, $busy, $failed, $ready] as $page) {
            $this->assertSame([], $this->untranslated($page));
        }
        $this->assertTrue(is_object(app(PackageUrlImportService::class)));
        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.packages.import.form'))->getContent();
        $this->assertStringContainsString(e("URL'den içe aktar"), $tr);
    }

    // ---- /admin/catalog: the policy preset shelf ----

    public function test_the_policy_catalog_is_a_preset_shelf_with_the_same_forms(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.catalog'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-desk="policy-catalog"', $html);
        $this->assertStringContainsString('data-swp-toggle', $html);
        $this->assertStringContainsString('swp-create', $html);
        $this->assertStringContainsString('action="'.route('admin.policies.catalog.create').'"', $html);
        foreach (['label', 'name', 'slug', 'category', 'applies_to', 'rule_type', 'rule_json', 'remove_mode', 'remove_rule_type'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html, $field);
        }
        $this->assertStringContainsString('data-preset-edit', $html);
        $this->assertStringContainsString('id="catalog-filter"', $html);
        // The edit form's fields are named now (they had no label).
        $this->assertMatchesRegularExpression('/name="label"[^>]*aria-label="Label"/', $html);

        $this->assertSame([], $this->untranslated($html));
        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.catalog'))->getContent();
        $this->assertStringContainsString('İlke Kataloğu', $tr);
    }

    public function test_the_classic_view_markup_is_unchanged_underneath(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $package = $this->package('Classic App');
        $this->version($package, '1.0');

        // Every modern block is a .mu-only element (hidden in the classic view) or a rule scoped to the modern view.
        $detail = (string) $this->get(route('admin.packages.show', $package->id))->getContent();
        $this->assertStringContainsString('data-package-summary', $detail);
        $this->assertStringContainsString('class="pkg-page space-y-6"', $detail);
        $this->assertStringContainsString('.pkg-page [hidden] { display: none !important; }', $detail);
    }
}
