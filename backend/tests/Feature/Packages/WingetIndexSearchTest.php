<?php

namespace Tests\Feature\Packages;

use App\Models\AuditLog;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Services\Packages\RemoteArtifactService;
use App\Services\Packages\WingetIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PDO;
use RuntimeException;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;
use ZipArchive;

/** App catalog: search over the whole public winget catalog (Microsoft's index, an MSIX with Public/index.db), Add, Update now. */
class WingetIndexSearchTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('PHP zip extension missing');
        }
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-winget-'.bin2hex(random_bytes(4));
        config(['app_catalog.winget_index.path' => $this->dir, 'app_catalog.winget_index.enabled' => true]);
        $this->actingAs($this->makeUser(['packages.read', 'packages.write']));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** An index in the layout Microsoft publishes (packages, tags2, tags2_map), zipped as Public/index.db. */
    private function msix(array $apps, string $entry = 'Public/index.db'): string
    {
        @mkdir($this->dir, 0777, true);
        $db = $this->dir.'/fixture-'.bin2hex(random_bytes(3)).'.db';
        $pdo = new PDO('sqlite:'.$db);
        $pdo->exec('CREATE TABLE packages(rowid INTEGER PRIMARY KEY, id TEXT NOT NULL, name TEXT NOT NULL, moniker TEXT, latest_version TEXT NOT NULL, arp_min_version TEXT, arp_max_version TEXT, hash BLOB)');
        $pdo->exec('CREATE TABLE tags2(rowid INTEGER PRIMARY KEY, tag TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE tags2_map(tag INT64 NOT NULL, package INT64 NOT NULL, PRIMARY KEY(tag, package))');
        $tagIds = [];
        foreach ($apps as $i => $app) {
            $pdo->prepare('INSERT INTO packages(rowid, id, name, moniker, latest_version) VALUES (?, ?, ?, ?, ?)')->execute([$i + 1, $app[0], $app[1], $app[3] ?? null, $app[2]]);
            foreach ($app[4] ?? [] as $tag) {
                if (! isset($tagIds[$tag])) {
                    $pdo->prepare('INSERT INTO tags2(tag) VALUES (?)')->execute([$tag]);
                    $tagIds[$tag] = (int) $pdo->lastInsertId();
                }
                $pdo->prepare('INSERT INTO tags2_map(tag, package) VALUES (?, ?)')->execute([$tagIds[$tag], $i + 1]);
            }
        }
        $pdo = null;
        $zipPath = $this->dir.'/fixture.msix';
        @unlink($zipPath);
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('AppxManifest.xml', '<Package/>');
        $zip->addFile($db, $entry);
        $zip->close();
        $bytes = (string) file_get_contents($zipPath);
        @unlink($db);

        return $bytes;
    }

    private function fakeDownload(string $bytes, ?string $fail = null): void
    {
        $this->app->instance(RemoteArtifactService::class, new class($bytes, $fail) extends RemoteArtifactService {
            public array $urls = [];

            public function __construct(private string $bytes, private ?string $fail)
            {
            }

            public function downloadToFile(string $url, string $destination, ?int $maxBytes = null): array
            {
                $this->urls[] = $url;
                if ($this->fail !== null) {
                    throw new RuntimeException($this->fail);
                }
                file_put_contents($destination, $this->bytes);

                return ['sha256' => hash('sha256', $this->bytes), 'size_bytes' => strlen($this->bytes), 'content_type' => 'application/octet-stream', 'final_url' => $url, 'file_name' => 'source2.msix'];
            }
        });
    }

    private function seedIndex(): void
    {
        $this->fakeDownload($this->msix([
            ['Google.Chrome', 'Google Chrome', '158.0.8127.108', 'chrome', ['browser']],
            ['Google.Chrome.EXE', 'Google Chrome (EXE)', '159.0.8154.59'],
            ['Mozilla.Firefox', 'Mozilla Firefox', '150.0', 'firefox', ['browser']],
            ['Microsoft.Office', 'Microsoft 365 Apps for enterprise', '16.0.19127.20000'],
            ['Bad Id; rm -rf', 'Evil', '1.0'],
        ]));
        $this->assertSame(0, $this->artisan('dms:packages:winget-index')->run());
    }

    public function test_sync_downloads_checks_and_reports_the_index(): void
    {
        $this->seedIndex();
        $status = app(WingetIndex::class)->status();
        $this->assertTrue($status['available']);
        $this->assertSame(5, $status['apps']);
        $this->assertNull($status['error']);
        $this->assertSame([config('app_catalog.winget_index.url')], app(RemoteArtifactService::class)->urls);
    }

    public function test_search_ranks_exact_matches_first_and_finds_tags_and_monikers(): void
    {
        $this->seedIndex();
        $index = app(WingetIndex::class);

        $this->assertSame(['Google.Chrome', 'Google.Chrome.EXE'], array_column($index->search('google chrome'), 'id'));
        $this->assertSame('Google.Chrome', $index->search('chrome')[0]['id'], 'the moniker match comes first');
        $this->assertEqualsCanonicalizing(['Google.Chrome', 'Mozilla.Firefox'], array_column($index->search('browser'), 'id'));
        $this->assertSame([], $index->search('evil'), 'an id the package form would refuse is never offered');
        $this->assertSame([], $index->search('%'), 'LIKE wildcards are matched literally');
        $this->assertSame([], $index->search(''));
    }

    public function test_the_catalog_page_shows_results_and_add_creates_the_package(): void
    {
        $this->seedIndex();

        $this->get('/admin/packages/catalog?q=office')->assertOk()
            ->assertSee('Search all winget apps')
            ->assertSee('Microsoft 365 Apps for enterprise')
            ->assertSee('data-winget-add="Microsoft.Office"', false);

        $this->post('/admin/packages/catalog/winget', ['winget_id' => 'Microsoft.Office', 'name' => 'Microsoft 365 Apps for enterprise', 'scope' => 'machine'])->assertRedirect();
        $package = PackageModel::query()->where('name', 'Microsoft 365 Apps for enterprise')->firstOrFail();
        $this->assertSame('winget', $package->package_type);
        $this->assertSame('Microsoft.Office', PackageVersion::query()->where('package_id', $package->id)->value('install_args')['winget_id']);

        $this->get('/admin/packages/catalog?q=office')->assertOk()
            ->assertDontSee('data-winget-add="Microsoft.Office"', false)
            ->assertSee(route('admin.packages.show', $package->id), false);
    }

    public function test_a_failed_update_keeps_the_previous_index_and_shows_why(): void
    {
        $this->seedIndex();
        $this->fakeDownload('', 'HTTP 503');
        $this->assertSame(1, $this->artisan('dms:packages:winget-index')->run());

        $status = app(WingetIndex::class)->status();
        $this->assertTrue($status['available']);
        $this->assertSame(5, $status['apps']);
        $this->assertSame('HTTP 503', $status['error']);
        $this->assertNotEmpty(app(WingetIndex::class)->search('firefox'));
    }

    public function test_a_download_that_is_not_a_winget_index_is_refused(): void
    {
        $this->fakeDownload('not a zip at all');
        $this->assertSame(1, $this->artisan('dms:packages:winget-index')->run());
        $this->fakeDownload($this->msix([['A.B', 'A', '1']], 'Other/thing.db'));
        $this->assertSame(1, $this->artisan('dms:packages:winget-index')->run());
        $this->assertFalse(app(WingetIndex::class)->status()['available']);
    }

    public function test_update_now_needs_write_permission_and_is_audited(): void
    {
        $this->fakeDownload($this->msix([['Mozilla.Firefox', 'Mozilla Firefox', '150.0']]));
        $this->post('/admin/packages/catalog/winget-index')->assertRedirect()->assertSessionHas('status');
        $this->assertTrue(AuditLog::query()->where('action', 'packages.winget_index.refreshed')->exists());

        $this->actingAs($this->makeUser(['packages.read']));
        $this->post('/admin/packages/catalog/winget-index')->assertForbidden();
    }

    public function test_if_stale_skips_a_fresh_index_and_off_switch_stops_everything(): void
    {
        $this->seedIndex();
        $this->fakeDownload('', 'must not download');
        $this->assertSame(0, $this->artisan('dms:packages:winget-index --if-stale')->run());

        config(['app_catalog.winget_index.enabled' => false]);
        $this->assertSame(0, $this->artisan('dms:packages:winget-index')->run());
        $this->get('/admin/packages/catalog')->assertOk()->assertDontSee('data-winget-search', false);
    }
}
