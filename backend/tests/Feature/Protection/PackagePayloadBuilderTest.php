<?php

namespace Tests\Feature\Protection;

use App\Models\DmsJob;
use App\Models\PackageFile;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Services\Packages\PackagePayloadBuilder;
use App\Services\Packages\PackagePayloadException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * The package payload builder is the request-independent form of the logic in the admin "deploy package version"
 * action. These tests pin the two together: for every package type the payload built here must equal the payload
 * the existing action queues, so maintenance tasks always carry exactly what the software handlers already accept.
 */
class PackagePayloadBuilderTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private const BASE = 'https://dms.school.example';

    /**
     * @param  array<string,mixed>  $installArgs
     * @param  array<string,mixed>|null  $file  null = no artifact
     */
    private function makeVersion(string $type, array $installArgs = [], ?array $file = null, array $detection = []): PackageVersion
    {
        $package = PackageModel::query()->create(['id' => (string) Str::uuid(), 'name' => 'Sample App', 'slug' => 'vendor.sample-'.Str::lower(Str::random(6)), 'package_type' => $type, 'is_active' => true]);
        $version = PackageVersion::query()->create([
            'id' => (string) Str::uuid(), 'package_id' => $package->id, 'version' => '1.0.0', 'channel' => 'stable',
            'install_args' => $installArgs, 'detection_rules' => $detection,
        ]);
        if ($file !== null) {
            PackageFile::query()->create(array_merge([
                'id' => (string) Str::uuid(), 'package_version_id' => $version->id, 'size_bytes' => 100, 'sha256' => strtoupper(str_repeat('ab', 32)),
                'source_uri' => 'uploaded://package-artifacts/'.$file['file_name'],
                'signature_metadata' => ['storage_path' => 'package-artifacts/'.$file['file_name']],
            ], $file));
        }

        return $version;
    }

    /**
     * @return array<string,array{0:string,1:array<string,mixed>,2:?array<string,mixed>,3:array<string,mixed>,4:string}>
     */
    public static function packageTypes(): array
    {
        return [
            'winget' => ['winget', ['winget_id' => 'Vendor.Sample'], null, ['type' => 'product_code', 'product_code' => '{AAA}'], 'install_package'],
            'winget falls back to the slug' => ['winget', [], null, [], 'install_package'],
            'msi artifact' => ['msi', ['msi_args' => '/qn ALLUSERS=1'], ['file_name' => 'app.msi'], ['type' => 'file', 'path' => 'C:\\Program Files\\Sample\\app.exe'], 'install_msi'],
            'msi with default args' => ['msi', [], ['file_name' => 'app.msi'], [], 'install_msi'],
            'exe artifact' => ['exe', ['silent_args' => '/VERYSILENT /NORESTART'], ['file_name' => 'setup.exe'], ['type' => 'registry', 'path' => 'HKLM\\SOFTWARE\\Sample', 'name' => 'Version', 'expected' => '1.0.0'], 'install_exe'],
            'custom type with an exe artifact' => ['custom', [], ['file_name' => 'setup.EXE'], [], 'install_exe'],
            'exe hosted externally' => ['exe', [], ['file_name' => 'setup.exe', 'source_uri' => 'https://vendor.example/downloads/setup.exe', 'signature_metadata' => null], [], 'install_exe'],
            'archive bundle' => ['archive_bundle', ['extract_to' => 'C:\\Tools\\Sample', 'clean_target' => true, 'strip_top_level' => true, 'post_install_command' => 'C:\\Tools\\Sample\\init.cmd', 'keep_artifact' => false], ['file_name' => 'bundle.zip'], [], 'install_archive'],
            'archive bundle with install_dir alias' => ['archive_bundle', ['install_dir' => 'C:\\Tools\\Sample'], ['file_name' => 'bundle.zip'], [], 'install_archive'],
            'config file push' => ['config_file', ['config_target_path' => 'C:\\ProgramData\\Sample\\', 'backup_existing' => false, 'restart_service' => 'SampleSvc'], ['file_name' => 'settings.json'], [], 'install_exe'],
        ];
    }

    /**
     * @param  array<string,mixed>  $installArgs
     * @param  array<string,mixed>|null  $file
     * @param  array<string,mixed>  $detection
     */
    #[DataProvider('packageTypes')]
    public function test_the_builder_produces_exactly_what_the_existing_deploy_action_queues(string $type, array $installArgs, ?array $file, array $detection, string $expectedJobType): void
    {
        $this->travelTo(now()->startOfSecond()); // signed links embed an expiry: freeze it
        $version = $this->makeVersion($type, $installArgs, $file, $detection);
        $device = $this->makeDevice();
        $this->actingAs($this->makeSuperAdmin());

        $this->post(route('admin.packages.versions.deploy', $version->id), [
            'target_scope' => 'device', 'target_id' => $device->id, 'public_base_url' => self::BASE, 'expires_hours' => 24,
        ])->assertSessionHasNoErrors();
        $queued = DmsJob::query()->where('target_id', $device->id)->firstOrFail();

        $built = app(PackagePayloadBuilder::class)->buildInstall($version, self::BASE, 24);

        $this->assertSame($expectedJobType, $queued->job_type);
        $this->assertSame($queued->job_type, $built['job_type']);
        $this->assertEquals($queued->payload, $built['payload']);
        $this->assertSame($version->id, $built['payload']['package_version_id']);
    }

    public function test_the_group_assignment_action_builds_the_same_payload_too(): void
    {
        $this->travelTo(now()->startOfSecond());
        $version = $this->makeVersion('msi', ['msi_args' => '/qn'], ['file_name' => 'app.msi']);
        $device = $this->makeDevice();
        $group = $this->makeGroup([$device->id]);
        $this->actingAs($this->makeSuperAdmin());

        $this->post(route('admin.groups.packages.add', $group->id), ['package_version_id' => $version->id, 'public_base_url' => self::BASE, 'expires_hours' => 24])->assertSessionHasNoErrors();
        $queued = DmsJob::query()->where('target_type', 'group')->firstOrFail();

        $built = app(PackagePayloadBuilder::class)->buildInstall($version, self::BASE, 24, 'group');
        $this->assertEquals($queued->payload, $built['payload']);
    }

    public function test_download_links_are_relative_signed_package_file_urls(): void
    {
        $version = $this->makeVersion('msi', [], ['file_name' => 'app.msi']);
        $fileId = PackageFile::query()->where('package_version_id', $version->id)->value('id');

        $url = app(PackagePayloadBuilder::class)->buildInstall($version, self::BASE.'/', 6)['payload']['download_url'];

        $this->assertStringStartsWith(self::BASE.'/packages/files/'.$fileId.'/download?', $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringContainsString('expires=', $url);
        $this->assertSame(strtolower(str_repeat('ab', 32)), app(PackagePayloadBuilder::class)->buildInstall($version, self::BASE)['payload']['sha256'], 'hashes are normalised to lower case');
    }

    /**
     * @return array<string,array{0:string,1:array<string,mixed>,2:?array<string,mixed>,3:string}>
     */
    public static function failingPackages(): array
    {
        return [
            'config file without artifact' => ['config_file', [], null, 'Config file package requires an artifact or source URI with SHA256.'],
            'config file without target path' => ['config_file', [], ['file_name' => 's.json'], 'config_target_path'],
            'archive without artifact' => ['archive_bundle', [], null, 'Archive bundle package requires an artifact or source URI with SHA256.'],
            'archive without extract_to' => ['archive_bundle', [], ['file_name' => 'b.zip'], 'extract_to'],
            'archive that is not a zip' => ['archive_bundle', ['extract_to' => 'C:\\x'], ['file_name' => 'b.tar'], 'Archive bundle currently supports .zip artifacts only.'],
            'exe/msi without artifact' => ['msi', [], null, 'No package artifact found for this version. Upload a file or configure source URI first.'],
            'unsupported extension' => ['custom', [], ['file_name' => 'installer.dmg'], 'Only .msi and .exe artifacts are supported for remote package deploy.'],
        ];
    }

    /**
     * @param  array<string,mixed>  $installArgs
     * @param  array<string,mixed>|null  $file
     */
    #[DataProvider('failingPackages')]
    public function test_unusable_packages_fail_with_the_same_messages_as_the_deploy_action(string $type, array $installArgs, ?array $file, string $expectedMessagePart): void
    {
        $version = $this->makeVersion($type, $installArgs, $file);
        $device = $this->makeDevice();
        $this->actingAs($this->makeSuperAdmin());

        $response = $this->post(route('admin.packages.versions.deploy', $version->id), ['target_scope' => 'device', 'target_id' => $device->id, 'public_base_url' => self::BASE]);
        $response->assertSessionHasErrors('package_deploy');
        $actionMessage = session('errors')->first('package_deploy');
        $this->assertStringContainsString($expectedMessagePart, $actionMessage);

        try {
            app(PackagePayloadBuilder::class)->buildInstall($version, self::BASE);
            $this->fail('Expected the builder to fail');
        } catch (PackagePayloadException $e) {
            $this->assertSame($actionMessage, $e->getMessage());
        }
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_local_only_hosts_are_refused_for_artifact_downloads_but_not_for_winget(): void
    {
        $msi = $this->makeVersion('msi', [], ['file_name' => 'app.msi']);

        foreach (['http://localhost', 'http://127.0.0.1:8000', 'http://[::1]'] as $base) {
            try {
                app(PackagePayloadBuilder::class)->buildInstall($msi, $base);
                $this->fail("Expected [$base] to be refused");
            } catch (PackagePayloadException $e) {
                $this->assertStringContainsString('cannot use localhost', $e->getMessage());
            }
        }

        $winget = $this->makeVersion('winget', ['winget_id' => 'Vendor.Sample']);
        $this->assertSame('install_package', app(PackagePayloadBuilder::class)->buildInstall($winget, 'http://localhost')['job_type']);
        $this->assertTrue(PackagePayloadBuilder::isLocalOnlyHost('http://localhost:8080/x'));
        $this->assertFalse(PackagePayloadBuilder::isLocalOnlyHost('https://192.168.1.10'));
    }

    public function test_config_target_paths_resolve_like_the_existing_action(): void
    {
        $builder = app(PackagePayloadBuilder::class);

        $this->assertSame('C:\\ProgramData\\App\\settings.json', $builder->resolveConfigDeployTargetPath('C:\\ProgramData\\App\\', 'settings.json'), 'a trailing separator means "this folder"');
        $this->assertSame('C:\\ProgramData\\App\\settings.json', $builder->resolveConfigDeployTargetPath('C:/ProgramData/App/settings.json', 'settings.json'));
        $this->assertSame('C:\\ProgramData\\App\\other.json', $builder->resolveConfigDeployTargetPath('C:\\ProgramData\\App\\other.json', 'settings.json'), 'an explicit file name is kept');
        $this->assertSame('C:\\ProgramData\\App\\settings.json', $builder->resolveConfigDeployTargetPath('C:\\ProgramData\\App', 'settings.json'), 'no extension means a folder');
    }
}
