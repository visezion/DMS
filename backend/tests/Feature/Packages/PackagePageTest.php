<?php

namespace Tests\Feature\Packages;

use App\Models\PackageFile;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * The package page made easy (owner request): plain install fields instead of JSON, the upload with a progress bar (JSON answers),
 * a new version that starts from the newest one, and Install on PCs with One PC / A group / Every PC.
 */
class PackagePageTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function package(string $type): PackageModel
    {
        return PackageModel::query()->create(['id' => (string) Str::uuid(), 'name' => 'Page App', 'slug' => 'page-app-'.$type, 'publisher' => 'V', 'package_type' => $type, 'is_active' => true]);
    }

    public function test_an_upload_with_a_progress_bar_gets_json_and_the_plain_fields_are_stored_where_the_agent_reads_them(): void
    {
        Storage::fake('local');
        $this->actingAs($this->makeSuperAdmin());
        $package = $this->package('exe');

        $response = $this->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])->post(route('admin.packages.versions.create', $package->id), [
            'version' => '2.0.1',
            'artifact' => UploadedFile::fake()->create('setup.exe', 64),
            'silent_args' => '/VERYSILENT /NORESTART',
            'uninstall_command' => '"C:\\Program Files\\App\\unins000.exe" /VERYSILENT',
            'install_args_json' => '{"silent_args":"/S","extra":"kept"}',
            'detection_type' => 'file',
            'detection_value' => 'C:\\Program Files\\App\\app.exe',
        ]);

        $version = PackageVersion::query()->where('package_id', $package->id)->firstOrFail();
        $response->assertOk()->assertJson(['status' => 'created', 'version_id' => $version->id]);
        $this->assertStringStartsWith(route('admin.packages.show', $package->id), (string) $response->json('redirect'));
        $this->assertSame(['silent_args' => '/VERYSILENT /NORESTART', 'extra' => 'kept'], $version->install_args, 'the plain field wins over the JSON');
        $this->assertSame(['uninstall_command' => '"C:\\Program Files\\App\\unins000.exe" /VERYSILENT'], $version->uninstall_args);
        $this->assertSame('setup.exe', PackageFile::query()->where('package_version_id', $version->id)->value('file_name'));
        $this->assertSame('Package version created.', session('status'), 'the page that opens next says it was saved');
    }

    public function test_errors_come_back_per_field_as_json(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $package = $this->package('archive_bundle');
        $json = ['Accept' => 'application/json'];

        $this->withHeaders($json)->post(route('admin.packages.versions.create', $package->id), ['detection_type' => 'file', 'detection_value' => 'C:\\Apps\\A\\a.exe'])
            ->assertStatus(422)->assertJsonValidationErrors(['version']);
        $this->withHeaders($json)->post(route('admin.packages.versions.create', $package->id), ['version' => '1', 'detection_type' => 'file', 'detection_value' => 'C:\\Apps\\A\\a.exe'])
            ->assertStatus(422)->assertJsonPath('errors.extract_to.0', 'Choose the folder the ZIP archive is extracted to, for example C:\\Apps\\MyApp.');
        $this->withHeaders($json)->post(route('admin.packages.versions.create', $package->id), ['version' => '1', 'detection_type' => 'registry', 'detection_value' => 'only-one-part', 'extract_to' => 'C:\\Apps\\A'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['detection_value']]);
        $this->withHeaders($json)->post(route('admin.packages.versions.create', $package->id), ['version' => '1', 'detection_type' => 'file', 'detection_value' => 'C:\\a.exe', 'extract_to' => 'C:\\A', 'source_uri' => 'https://example.org/a.zip'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['sha256', 'package_version']]);
        $this->withHeaders($json)->post(route('admin.packages.versions.create', $package->id), ['version' => '1', 'detection_type' => 'file', 'detection_value' => 'C:\\a.exe', 'extract_to' => 'C:\\A', 'install_args_json' => '"text"'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['install_args_json']]);
        $this->assertSame(0, PackageVersion::query()->count());
    }

    public function test_archive_msi_and_winget_fields_and_the_classic_form_post(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $zip = $this->package('archive_bundle');
        $this->from(route('admin.packages.show', $zip->id))->post(route('admin.packages.versions.create', $zip->id), [
            'version' => '1.0', 'extract_to' => 'C:\\Apps\\Zip', 'archive_options' => '1', 'strip_top_level' => '1', 'remove_path' => 'C:\\Apps\\Zip',
            'detection_type' => 'file', 'detection_value' => 'C:\\Apps\\Zip\\zip.exe',
        ])->assertRedirect(route('admin.packages.show', $zip->id));
        $v = PackageVersion::query()->where('package_id', $zip->id)->firstOrFail();
        $this->assertSame(['extract_to' => 'C:\\Apps\\Zip', 'clean_target' => false, 'strip_top_level' => true], $v->install_args);
        $this->assertSame(['remove_path' => 'C:\\Apps\\Zip'], $v->uninstall_args);

        $msi = $this->package('msi');
        $this->post(route('admin.packages.versions.create', $msi->id), [
            'version' => '3', 'msi_args' => '/qn ALLUSERS=1', 'product_code' => '{23170f69-40c1-2702-2409-000001000000}',
            'detection_type' => 'file', 'detection_value' => 'C:\\Program Files\\M\\m.exe',
        ]);
        $v = PackageVersion::query()->where('package_id', $msi->id)->firstOrFail();
        $this->assertSame(['msi_args' => '/qn ALLUSERS=1'], $v->install_args);
        $this->assertSame(['product_code' => '{23170F69-40C1-2702-2409-000001000000}'], $v->uninstall_args);

        $winget = $this->package('winget');
        $this->post(route('admin.packages.versions.create', $winget->id), [
            'version' => 'latest', 'winget_id' => 'Vendor.App', 'winget_scope' => 'user', 'detection_type' => 'file', 'detection_value' => 'C:\\x.exe',
        ]);
        $this->assertSame(['winget_id' => 'Vendor.App', 'scope' => 'user'], PackageVersion::query()->where('package_id', $winget->id)->firstOrFail()->install_args);
        $this->withHeaders(['Accept' => 'application/json'])->post(route('admin.packages.versions.create', $winget->id), [
            'version' => 'x', 'winget_id' => 'bad id; rm', 'detection_type' => 'file', 'detection_value' => 'C:\\x.exe',
        ])->assertStatus(422)->assertJsonPath('errors.winget_id.0', 'A winget ID looks like Vendor.App, for example 7zip.7zip.');
    }

    public function test_a_new_version_starts_from_the_newest_one_and_the_page_explains_each_version(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $package = $this->package('exe');
        PackageVersion::query()->create([
            'id' => (string) Str::uuid(), 'package_id' => $package->id, 'version' => '1.0', 'channel' => 'stable',
            'install_args' => ['silent_args' => '/VERYSILENT'], 'uninstall_args' => ['uninstall_command' => 'C:\\App\\unins000.exe /SILENT'],
            'detection_rules' => ['type' => 'version', 'path' => 'C:\\App\\app.exe', 'min_version' => '1.0'], 'is_deprecated' => false,
        ]);

        $html = (string) $this->get(route('admin.packages.show', $package->id))->assertOk()->getContent();
        $this->assertStringContainsString('name="silent_args" value="/VERYSILENT"', $html);
        $this->assertStringContainsString('value="C:\\App\\unins000.exe /SILENT"', $html);
        $this->assertMatchesRegularExpression('/<option value="version"\s+selected/', $html);
        $this->assertStringContainsString('value="C:\\App\\app.exe|1.0"', $html);
        $this->assertStringContainsString('this file has at least version', $html);
        $this->assertStringContainsString('No file yet: this version cannot be installed.', $html, 'a version without its file says so instead of offering Install on PCs');
        $this->assertStringNotContainsString('class="deploy-form', $html);
        $this->assertStringContainsString('data-max-bytes="'.(1048576 * 1024).'"', $html);
        $this->assertStringContainsString('.pkg-page [hidden] { display: none !important; }', $html, 'hidden parts (the download link fields, Cancel upload) stay hidden although their classes set a display');
        $this->assertMatchesRegularExpression('/<h1\s+translate="no"/', $html, 'the package name is shown as written');
    }

    public function test_install_on_pcs_offers_one_pc_a_group_or_every_pc(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $package = $this->package('winget');
        PackageVersion::query()->create([
            'id' => (string) Str::uuid(), 'package_id' => $package->id, 'version' => 'latest', 'channel' => 'stable',
            'install_args' => ['winget_id' => 'Vendor.App'], 'detection_rules' => ['type' => 'file', 'path' => 'C:\\x.exe'], 'is_deprecated' => false,
        ]);

        $html = (string) $this->get(route('admin.packages.show', $package->id))->assertOk()->getContent();
        $this->assertStringContainsString('class="deploy-form', $html);
        foreach (['device', 'group', 'all'] as $scope) {
            $this->assertStringContainsString('name="target_scope" value="'.$scope.'"', $html);
        }
        $this->assertStringContainsString('Install now', $html);
    }
}
