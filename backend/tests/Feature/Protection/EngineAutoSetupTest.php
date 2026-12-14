<?php

namespace Tests\Feature\Protection;

use App\Models\ProtectionEngineRelease;
use App\Models\User;
use App\Services\Protection\EngineAutoSetup;
use App\Services\Protection\EngineBuildService;
use App\Services\Protection\EngineReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * The server builds the protection engine itself (Engine updates page): the package layout the agent's installer expects, the
 * registration and activation rules, the automatic build after an upgrade and the "Build now" button.
 */
class EngineAutoSetupTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    private User $releaser;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Cache::forget(EngineAutoSetup::STATE_KEY);
        $this->releaser = $this->makeUser(['protection.view', 'protection.releases']);
        $this->actingAs($this->releaser);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /** A builder that does not run dotnet: build() returns a small zip, or throws when told to fail. */
    private function fakeBuilder(string $version = '0.7.2-preview', bool $fail = false): EngineBuildService
    {
        $zip = tempnam(sys_get_temp_dir(), 'eng').'.zip';
        $this->tempFiles[] = $zip;
        file_put_contents($zip, 'engine-zip-'.$version);
        $builder = new class($version, $zip, $fail) extends EngineBuildService
        {
            public int $builds = 0;

            public function __construct(private string $fakeVersion, private string $fakeZip, private bool $fail)
            {
            }

            public function sourceVersion(): ?string
            {
                return $this->fakeVersion;
            }

            public function availability(): array
            {
                return ['ok' => true, 'reason' => null, 'version' => $this->fakeVersion];
            }

            public function build(): array
            {
                $this->builds++;
                if ($this->fail) {
                    throw new \RuntimeException('dotnet publish failed at /var/www/html/storage/app/engine-builds/work-abc/src-copy/x.cs');
                }

                return ['zip_path' => $this->fakeZip, 'file_name' => 'dms-freeze-'.$this->fakeVersion.'-win-x64.zip', 'version' => $this->fakeVersion,
                    'sha256' => hash_file('sha256', $this->fakeZip), 'size_bytes' => filesize($this->fakeZip), 'signed_thumbprint' => 'ABCDEF0123', 'log' => 'Built.'];
            }

            public function discard(string $zipPath): void
            {
            }
        };
        $this->app->instance(EngineBuildService::class, $builder);

        return $builder;
    }

    private function release(array $overrides = []): ProtectionEngineRelease
    {
        $path = 'protection-engine-releases/'.Str::random(8).'.zip';
        Storage::disk('local')->put($path, 'engine-package');

        return ProtectionEngineRelease::query()->create(array_merge([
            'id' => (string) Str::uuid(), 'version' => '0.2.0', 'channel' => 'stable', 'platform' => 'windows-x64', 'file_name' => 'engine.zip',
            'artifact_path' => $path, 'size_bytes' => 14, 'sha256' => hash('sha256', 'engine-package'), 'status' => ProtectionEngineRelease::STATUS_DRAFT,
        ], $overrides));
    }

    public function test_the_server_build_has_the_layout_the_engine_installer_expects(): void
    {
        $builder = new class extends EngineBuildService
        {
            protected function dotnetBinary(): ?string
            {
                return 'dotnet';
            }

            protected function publish(string $cwd, string $project, string $bin, string $nugetConfig, string $root): string
            {
                // The work folder holds a copy of the source and a NuGet configuration with nuget.org only.
                if (! is_file($project) || ! str_contains((string) file_get_contents($nugetConfig), 'api.nuget.org') || str_contains((string) file_get_contents($nugetConfig), '.nuget/packages')) {
                    throw new \RuntimeException('unexpected build input');
                }
                foreach (['Dms.Freeze.Service.exe', 'dmsfreeze.exe', 'Dms.Freeze.Core.dll', 'Dms.Freeze.Client.dll', 'coreclr.dll'] as $name) {
                    file_put_contents($bin.DIRECTORY_SEPARATOR.$name, 'binary '.$name);
                }
                file_put_contents($bin.DIRECTORY_SEPARATOR.'Dms.Freeze.Service.deps.json', json_encode(['libraries' => ['Serilog/3.1.1' => ['type' => 'package'], 'Dms.Freeze.Core/1.0.0' => ['type' => 'project']]]));

                return 'Built '.basename($project);
            }

            protected function signPrograms(string $bin, string $work): array
            {
                return ['thumbprint' => null, 'log' => 'not signed in this test'];
            }
        };
        $this->assertNotNull($builder->sourceRoot(), 'the freeze folder next to the backend is the engine source');
        $version = (string) $builder->sourceVersion();
        $this->assertMatchesRegularExpression(EngineBuildService::VERSION_PATTERN, $version);

        $built = $builder->build();
        $this->tempFiles[] = $built['zip_path'];

        $top = 'dms-freeze-'.$version.'-win-x64/';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($built['zip_path']) === true);
        foreach (['bin/Dms.Freeze.Service.exe', 'bin/dmsfreeze.exe', 'installer/install-engine.ps1', 'installer/uninstall-engine.ps1',
            'bin/recovery/winpe/dms-recovery-runner.ps1', 'bin/recovery/winpe/dms-recovery-loader.ps1', 'VERSION', 'INSTALL.txt', 'SHA256SUMS', 'dependencies.txt'] as $entry) {
            $this->assertNotFalse($zip->locateName($top.$entry), $entry.' is in the package');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $this->assertStringStartsWith($top, (string) $zip->getNameIndex($i), 'one top folder with forward slashes, like build-release.ps1');
        }
        $this->assertSame($version, trim((string) $zip->getFromName($top.'VERSION')));
        $this->assertStringContainsString('Serilog 3.1.1  [package]', (string) $zip->getFromName($top.'dependencies.txt'));

        // install-engine.ps1 verifies bin\ against SHA256SUMS: every file of bin/ and installer/ is listed with its real hash.
        $sums = [];
        foreach (preg_split('/\r?\n/', trim((string) $zip->getFromName($top.'SHA256SUMS'))) as $line) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}  (bin|installer)\/\S/', $line);
            [$hash, $relative] = explode('  ', $line, 2);
            $sums[$relative] = $hash;
        }
        $this->assertSame(hash('sha256', 'binary Dms.Freeze.Service.exe'), $sums['bin/Dms.Freeze.Service.exe']);
        foreach ($sums as $relative => $hash) {
            $this->assertSame($hash, hash('sha256', (string) $zip->getFromName($top.$relative)), $relative);
        }
        $this->assertArrayHasKey('installer/install-engine.ps1', $sums);
        $zip->close();

        $this->assertSame([], glob(storage_path('app/engine-builds/work-*')) ?: [], 'the work folder is removed after the build');
        $builder->discard($built['zip_path']);
        $this->assertFileDoesNotExist($built['zip_path']);
    }

    public function test_the_server_signs_every_dms_program_of_the_engine_including_its_command_line(): void
    {
        $bin = storage_path('framework/testing/engine-sign-'.Str::random(8));
        @mkdir($bin, 0777, true);
        foreach (['Dms.Freeze.Service.exe', 'Dms.Freeze.Core.dll', 'dmsfreeze.exe', 'dmsfreeze.dll', 'coreclr.dll', 'Microsoft.CSharp.dll'] as $name) {
            file_put_contents($bin.DIRECTORY_SEPARATOR.$name, 'binary '.$name);
        }

        // The signer signs the Dms.* entries of the zip it gets; here it marks them so the test sees what came back.
        $seen = new \ArrayObject;
        $this->app->instance(\App\Services\Agent\AgentCodeSigner::class, new class(app(\App\Services\Trust\CodeSigningService::class), $seen) extends \App\Services\Agent\AgentCodeSigner
        {
            public function __construct(\App\Services\Trust\CodeSigningService $certificate, private readonly \ArrayObject $seen)
            {
                parent::__construct($certificate);
            }

            public function signZip(string $zipPath): array
            {
                $zip = new ZipArchive;
                $zip->open($zipPath);
                $files = [];
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = (string) $zip->getNameIndex($i);
                    if (preg_match(self::SIGNABLE, $name) === 1) {
                        $files[] = $name;
                        $zip->addFromString($name, 'SIGNED '.$zip->getFromName($name));
                    }
                    $this->seen[] = $name;
                }
                $zip->close();

                return ['thumbprint' => 'ABC123', 'method' => 'test', 'files' => $files, 'log' => ''];
            }
        });

        $builder = new class extends EngineBuildService
        {
            public function sign(string $bin, string $work): array
            {
                return $this->signPrograms($bin, $work);
            }
        };
        $result = $builder->sign($bin, $bin);

        $this->assertSame('ABC123', $result['thumbprint']);
        foreach (['Dms.Freeze.Service.exe', 'Dms.Freeze.Core.dll', 'dmsfreeze.exe', 'dmsfreeze.dll'] as $name) {
            $this->assertSame('SIGNED binary '.$name, file_get_contents($bin.DIRECTORY_SEPARATOR.$name), $name.' is signed');
        }
        foreach (['coreclr.dll', 'Microsoft.CSharp.dll'] as $name) {
            $this->assertSame('binary '.$name, file_get_contents($bin.DIRECTORY_SEPARATOR.$name), $name.' keeps Microsoft\'s own signature');
            $this->assertNotContains($name, $seen->getArrayCopy());
        }
        $this->assertContains('Dms.Engine.dmsfreeze.exe', $seen->getArrayCopy(), 'the command line goes to the signer under a Dms. name');

        array_map('unlink', glob($bin.DIRECTORY_SEPARATOR.'*') ?: []);
        @rmdir($bin);
    }

    public function test_a_first_build_is_registered_for_the_organization_and_activated(): void
    {
        $builder = $this->fakeBuilder();
        $setup = app(EngineAutoSetup::class);

        $this->assertTrue($setup->needed(), 'an organization without the engine version needs a build');
        $result = $setup->run();

        $this->assertSame('succeeded', $result['status']);
        $release = ProtectionEngineRelease::query()->firstOrFail();
        $this->assertSame('0.7.2-preview', $release->version);
        $this->assertSame('stable', $release->channel);
        $this->assertSame(ProtectionEngineRelease::STATUS_ACTIVE, $release->status);
        $this->assertSame(EngineReleaseService::ORIGIN_SERVER_BUILD, $release->origin);
        $this->assertSame(hash('sha256', 'engine-zip-0.7.2-preview'), $release->sha256, 'the server computes the hash of its copy again');
        Storage::disk('local')->assertExists($release->artifact_path);
        $this->assertStringContainsString('ABCDEF0123', (string) $release->notes);
        $this->assertSame('succeeded', $setup->state()['status']);

        $this->assertFalse($setup->needed(), 'nothing to do once the version is registered');
        $setup->run();
        $this->assertSame(1, ProtectionEngineRelease::query()->count(), 'no duplicate release');
        $this->assertSame(2, $builder->builds);
    }

    public function test_an_uploaded_package_stays_active_and_the_new_build_waits_as_a_draft(): void
    {
        $uploaded = $this->release(['version' => '0.6.9-preview', 'status' => ProtectionEngineRelease::STATUS_ACTIVE, 'origin' => EngineReleaseService::ORIGIN_UPLOAD]);
        $this->fakeBuilder('0.7.2-preview');

        app(EngineAutoSetup::class)->run();

        $this->assertSame(ProtectionEngineRelease::STATUS_ACTIVE, $uploaded->fresh()->status, 'a package somebody uploaded (maybe with the driver) is never replaced on its own');
        $built = ProtectionEngineRelease::query()->where('version', '0.7.2-preview')->firstOrFail();
        $this->assertSame(ProtectionEngineRelease::STATUS_DRAFT, $built->status);

        $this->get(route('admin.protection.releases'))->assertOk()
            ->assertSee('data-engine-waiting="'.$built->id.'"', false)
            ->assertSee('Use the new engine');
    }

    public function test_a_newer_server_build_replaces_an_older_server_build(): void
    {
        $old = $this->release(['version' => '0.7.1-preview', 'status' => ProtectionEngineRelease::STATUS_ACTIVE, 'origin' => EngineReleaseService::ORIGIN_SERVER_BUILD]);
        $this->fakeBuilder('0.7.2-preview');

        app(EngineAutoSetup::class)->run();

        $this->assertSame(ProtectionEngineRelease::STATUS_RETIRED, $old->fresh()->status);
        $this->assertSame(ProtectionEngineRelease::STATUS_ACTIVE, ProtectionEngineRelease::query()->where('version', '0.7.2-preview')->value('status'));
    }

    public function test_a_failed_automatic_build_is_not_retried_in_a_loop_but_the_button_retries(): void
    {
        $this->fakeBuilder(fail: true);
        $setup = app(EngineAutoSetup::class);

        $result = $setup->run();
        $state = $setup->state();
        $this->assertSame('failed', $result['status']);
        $this->assertSame('failed', $state['status']);
        $this->assertStringNotContainsString('/var/www/html/storage', (string) $state['log'], 'server paths are shortened in the log');
        $this->assertSame(0, ProtectionEngineRelease::query()->count());
        $this->assertFalse($setup->needed(), 'a failed automatic build waits before it is tried again');

        $this->assertTrue($setup->request($this->releaser->id));
        $this->assertTrue($setup->needed(), 'Build now asks again at once');
        $this->assertFalse($setup->request($this->releaser->id), 'a second click while one is queued does nothing');
    }

    public function test_build_now_without_a_scheduler_builds_at_once_and_the_page_shows_the_engine(): void
    {
        $this->fakeBuilder();

        $this->post(route('admin.protection.releases.build'))
            ->assertRedirect(route('admin.protection.releases'))
            ->assertSessionHasNoErrors();

        $this->assertStringContainsString('0.7.2-preview', (string) session('status'));
        $release = ProtectionEngineRelease::query()->firstOrFail();
        $this->get(route('admin.protection.releases'))->assertOk()
            ->assertSee('data-engine-state="ready"', false)
            ->assertSee('The engine is ready: version')
            ->assertSee('data-engine-install', false)
            ->assertSee('name="release_id" value="'.$release->id.'"', false)
            ->assertSee('Build again');
        $this->getJson(route('admin.protection.releases.build-status'))->assertOk()->assertJson(['status' => 'succeeded', 'version' => '0.7.2-preview']);
    }

    public function test_a_queued_build_shows_progress_and_the_page_follows_it(): void
    {
        $this->fakeBuilder();
        app(EngineAutoSetup::class)->request($this->releaser->id);

        $this->get(route('admin.protection.releases'))->assertOk()
            ->assertSee('data-engine-state="building"', false)
            ->assertSee('data-engine-poll="'.route('admin.protection.releases.build-status').'"', false)
            ->assertSee('Building the engine')
            ->assertDontSee('data-engine-build-form', false);
    }

    public function test_an_empty_page_offers_to_build_and_viewers_cannot_build(): void
    {
        $this->fakeBuilder();
        $this->get(route('admin.protection.releases'))->assertOk()
            ->assertSee('data-engine-state="missing"', false)
            ->assertSee('Build the engine now');

        $viewer = $this->makeUser(['protection.view']);
        $this->actingAs($viewer);
        $this->get(route('admin.protection.releases'))->assertOk()->assertDontSee('data-engine-build-form', false);
        $this->post(route('admin.protection.releases.build'))->assertForbidden();
        $this->assertSame(0, ProtectionEngineRelease::query()->count());
    }

    /** The crawl of every admin page sees only the empty state: each other state (and the messages after a click) is checked here. */
    public function test_every_engine_state_is_fully_translated_into_turkish(): void
    {
        $localizer = app(\App\Support\UiTextLocalizer::class);
        $missing = [];
        $check = function (string $state) use ($localizer, &$missing): void {
            $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.protection.releases'))->assertOk()->getContent();
            foreach ($localizer->untranslated($html, 'tr', []) as $phrase) {
                $missing[$phrase][] = $state;
            }
        };

        // A failed build (with its log), then "Build now" that succeeds (flash message), the ready page, a queued build.
        $this->fakeBuilder(fail: true);
        app(EngineAutoSetup::class)->run();
        $check('failed');
        $this->fakeBuilder();
        $this->followingRedirects()->post(route('admin.protection.releases.build'))->assertOk();
        $html = (string) $this->withSession(['locale' => 'en', 'status' => (string) session('status')])->get(route('admin.protection.releases'))->getContent();
        foreach ($localizer->untranslated($html, 'tr', []) as $phrase) {
            $missing[$phrase][] = 'ready, built here';
        }
        Cache::forget(EngineAutoSetup::STATE_KEY);
        app(EngineAutoSetup::class)->request($this->releaser->id);
        $check('building');
        Cache::forget(EngineAutoSetup::STATE_KEY);

        // An uploaded package is active and a newer server build waits.
        ProtectionEngineRelease::query()->update(['status' => ProtectionEngineRelease::STATUS_RETIRED]);
        $this->release(['version' => '0.6.9-preview', 'status' => ProtectionEngineRelease::STATUS_ACTIVE, 'origin' => EngineReleaseService::ORIGIN_UPLOAD]);
        $this->release(['version' => '0.7.3-preview', 'status' => ProtectionEngineRelease::STATUS_DRAFT, 'origin' => EngineReleaseService::ORIGIN_SERVER_BUILD]);
        $check('uploaded active, newer waiting');

        // A server that cannot build.
        $this->app->instance(EngineBuildService::class, new class extends EngineBuildService
        {
            public function availability(): array
            {
                return ['ok' => false, 'reason' => 'The .NET SDK (dotnet) is not installed on this server, so it cannot build the engine.', 'version' => '0.7.2-preview'];
            }
        });
        ProtectionEngineRelease::query()->delete();
        $check('cannot build');

        $this->assertSame([], $missing, 'phrases of the Engine updates page have no Turkish translation');
    }

    public function test_the_scheduler_checks_every_minute_and_the_command_builds_only_when_needed(): void
    {
        $builder = $this->fakeBuilder();
        $this->artisan('dms:protection:engine-build --if-needed')->assertSuccessful();
        $this->assertSame(1, $builder->builds);
        $this->artisan('dms:protection:engine-build --if-needed')->assertSuccessful();
        $this->assertSame(1, $builder->builds, 'nothing to do the second time');

        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'dms:protection:engine-build --if-needed'));
        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events->first()->expression);
    }
}
