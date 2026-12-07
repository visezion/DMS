<?php

namespace Tests\Feature\Backup;

use App\Integrations\EventCatalog;
use App\Models\Backup\BackupRun;
use App\Models\ConnectorInstance;
use App\Models\IntegrationOutbox;
use App\Models\IntegrationRoute;
use App\Models\User;
use App\Services\Backup\BackupCrypto;
use App\Services\Backup\BackupScheduler;
use App\Services\Backup\BackupService;
use App\Services\Backup\BackupSettings;
use App\Services\Backup\BackupVerifier;
use App\Services\Backup\DatabaseDumper;
use App\Services\Backup\RestoreDrill;
use App\Services\Integrations\ConnectorManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BackupServiceTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;
    /** @var array{recipient:string,secret:string,key_id:string} */
    private array $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-bk-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        Config::set('backup.dir', $this->dir.DIRECTORY_SEPARATOR.'backups');
        $this->key = BackupCrypto::generateKeyPair();
        User::query()->create(['name' => 'Admin', 'email' => 'bk@example.com', 'password' => 'password', 'is_active' => true]);
        app(BackupSettings::class)->set(['enabled' => true, 'recipient' => $this->key['recipient'], 'key_id' => $this->key['key_id']]);
    }

    protected function tearDown(): void
    {
        app(BackupService::class)->removeTree($this->dir);
        parent::tearDown();
    }

    public function test_a_backup_is_encrypted_verifiable_and_passes_a_restore_drill(): void
    {
        $run = app(BackupService::class)->run('manual');

        $this->assertSame('success', $run->status, (string) $run->error);
        $path = $this->dir.'/backups/'.$run->file_name;
        $this->assertFileExists($path);
        $this->assertFileExists($path.'.manifest.json');
        $raw = (string) file_get_contents($path);
        $this->assertStringStartsWith("DMSB1\n", $raw);
        $this->assertStringNotContainsString('bk@example.com', $raw, 'the archive must not contain readable data');
        $this->assertStringNotContainsString((string) config('app.key'), $raw);
        $this->assertSame($this->key['key_id'], $run->key_id);
        $this->assertSame('ok', $run->drill_status, 'inline drill: '.json_encode($run->drill_report));
        $this->assertNotEmpty(array_filter($run->manifest['files'], fn ($f) => $f['path'] === 'secrets/app_key.txt'));
        $this->assertNotEmpty(array_filter($run->manifest['files'], fn ($f) => str_starts_with($f['path'], 'database/')));

        $verifier = app(BackupVerifier::class);
        $structure = $verifier->verify($run);
        $this->assertTrue($structure['ok'], $structure['detail']);
        $this->assertSame('structure', $structure['level']);

        $full = $verifier->verify($run->refresh(), $this->key['secret']);
        $this->assertTrue($full['ok'], $full['detail']);
        $this->assertSame('full', $full['level']);

        $drill = $verifier->drill($run->refresh(), $this->key['secret']);
        $this->assertTrue($drill['ok'], json_encode($drill['checks']));
        $this->assertSame('full', $drill['level']);
        $this->assertSame('ok', $run->refresh()->drill_status);
        // the drill never leaves decrypted data behind
        $this->assertSame([], glob($this->dir.'/backups/.tmp/*') ?: []);
        $this->assertSame([], glob($this->dir.'/backups/.staging-*') ?: []);

        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.run']);
    }

    public function test_a_wrong_key_fails_full_verification_and_the_drill_without_touching_the_database(): void
    {
        $run = app(BackupService::class)->run('manual');
        $users = DB::table('users')->count();
        $other = BackupCrypto::generateKeyPair();

        $r = app(BackupVerifier::class)->verify($run, $other['secret']);
        $this->assertFalse($r['ok']);
        $d = app(BackupVerifier::class)->drill($run->refresh(), $other['secret']);
        $this->assertFalse($d['ok']);
        $this->assertSame('failed', $run->refresh()->drill_status);
        $this->assertSame($users, DB::table('users')->count());
    }

    public function test_corruption_is_detected_and_raises_the_verify_failed_event(): void
    {
        $this->routeEventToAFolderConnector(EventCatalog::BACKUP_VERIFY_FAILED);
        $run = app(BackupService::class)->run('manual');
        $path = $this->dir.'/backups/'.$run->file_name;
        $bytes = (string) file_get_contents($path);
        $bytes[strlen($bytes) - 30] = $bytes[strlen($bytes) - 30] ^ "\x01";
        file_put_contents($path, $bytes);

        $r = app(BackupVerifier::class)->verify($run);

        $this->assertFalse($r['ok']);
        $this->assertSame('failed', $run->refresh()->verify_status);
        $this->assertSame(1, IntegrationOutbox::query()->withoutGlobalScopes()->where('event_type', EventCatalog::BACKUP_VERIFY_FAILED)->count());
    }

    public function test_without_a_key_nothing_is_written_and_backup_failed_is_published(): void
    {
        $this->routeEventToAFolderConnector(EventCatalog::BACKUP_FAILED);
        app(BackupSettings::class)->set(['recipient' => '']);

        $run = app(BackupService::class)->run('manual');

        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('never written unencrypted', (string) $run->error);
        $this->assertSame([], glob($this->dir.'/backups/dms-backup-*') ?: []);
        $this->assertSame(1, IntegrationOutbox::query()->withoutGlobalScopes()->where('event_type', EventCatalog::BACKUP_FAILED)->count());
    }

    public function test_retention_keeps_the_newest_and_recent_ones_and_removes_the_files_of_the_rest(): void
    {
        $service = app(BackupService::class);
        $runs = [];
        foreach ([40, 35, 2] as $i => $daysAgo) {
            $r = $service->run('manual');
            $r->forceFill(['finished_at' => now()->subDays($daysAgo)])->save();
            $runs[] = $r;
        }
        // Runs in the same second must not share a file name (UUIDv7 ids start with a timestamp).
        $this->assertCount(3, array_unique(array_map(fn ($r) => $r->file_name, $runs)));
        $pruned = $service->prune(['keep_last' => 1, 'keep_days' => 30, 'destinations' => []]);

        $this->assertSame(2, $pruned);
        $this->assertFileExists($this->dir.'/backups/'.$runs[2]->file_name);
        $this->assertFileDoesNotExist($this->dir.'/backups/'.$runs[0]->file_name);
        $this->assertFileDoesNotExist($this->dir.'/backups/'.$runs[1]->file_name.'.manifest.json');
        $this->assertTrue($runs[0]->refresh()->pruned);
    }

    public function test_backups_are_copied_to_a_configured_destination_and_a_failing_one_is_reported_not_fatal(): void
    {
        $dest = $this->dir.'/offsite';
        mkdir($dest);
        $manager = app(ConnectorManager::class);
        $good = $manager->create('backup_local', 'NAS', ['path' => $dest]);
        $manager->setEnabled($good, true);
        $bad = $manager->create('backup_local', 'Missing disk', ['path' => $this->dir.'/not-there']);
        $manager->setEnabled($bad, true);
        app(BackupSettings::class)->set(['destinations' => [$good->id, $bad->id]]);

        $run = app(BackupService::class)->run('manual');

        $this->assertSame('success', $run->status);
        $this->assertFileExists($dest.'/'.$run->file_name);
        $this->assertFileExists($dest.'/'.$run->file_name.'.manifest.json');
        $this->assertTrue($run->destinations[0]['ok']);
        $this->assertFalse($run->destinations[1]['ok']);
    }

    public function test_native_sqlite_snapshot_and_the_drill_on_a_real_file_database(): void
    {
        $file = $this->dir.'/live.sqlite';
        $pdo = new \PDO('sqlite:'.$file);
        foreach (['migrations (id integer primary key, migration text)', 'users (id integer primary key, name text)', 'permissions (id integer primary key, slug text)', 'platform_settings (key text primary key, value text)'] as $ddl) {
            $pdo->exec('CREATE TABLE '.$ddl);
        }
        $pdo->exec("INSERT INTO migrations (migration) VALUES ('a'),('b')");
        $pdo->exec("INSERT INTO users (name) VALUES ('root')");
        $pdo = null;
        Config::set('database.connections.drilltest', ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true]);

        $dump = app(DatabaseDumper::class)->dump($this->dir.'/dump', 'drilltest');
        $this->assertSame('sqlite-file', $dump['kind']);
        $this->assertSame(2, $dump['tables']['migrations']);

        $report = app(RestoreDrill::class)->run($this->dir.'/dump', ['kind' => $dump['kind'], 'file' => $dump['file'], 'tables' => $dump['tables']]);
        $this->assertTrue($report['ok'], json_encode($report['checks']));

        // A dump that lost rows no longer matches its manifest.
        $broken = $dump['tables'];
        $broken['users'] = 5;
        $report = app(RestoreDrill::class)->run($this->dir.'/dump', ['kind' => 'sqlite-file', 'file' => $dump['file'], 'tables' => $broken]);
        $this->assertFalse($report['ok']);
    }

    public function test_mysqldump_and_pg_dump_are_used_when_present_with_the_password_in_the_environment_only(): void
    {
        $calls = [];
        $dumper = (new DatabaseDumper)->useFinder(fn ($n) => '/usr/bin/'.$n)->useRunner(function (array $cmd, array $env, string $out) use (&$calls) {
            $calls[] = [$cmd, $env];
            foreach ($cmd as $i => $a) {
                if ($a === '-f') {
                    file_put_contents($cmd[$i + 1], 'PGDMP');
                }
            }
            if ($out !== '') {
                file_put_contents($out, "-- Dump completed\n");
            }

            return [0, ''];
        });
        Config::set('database.connections.fake_my', ['driver' => 'mysql', 'host' => 'h', 'port' => 3306, 'database' => 'dms', 'username' => 'u', 'password' => 'S3cr3t!']);
        Config::set('database.connections.fake_pg', ['driver' => 'pgsql', 'host' => 'h', 'port' => 5432, 'database' => 'dms', 'username' => 'u', 'password' => 'S3cr3t!']);
        // table counts need a live connection of that driver: stub through the sqlite one by dumping natively only (counts are not asserted here)
        try {
            $dumper->dump($this->dir.'/my', 'fake_my');
        } catch (\Throwable) {
            // the table listing needs a real server; what matters is the command line below
        }
        try {
            $dumper->dump($this->dir.'/pg', 'fake_pg');
        } catch (\Throwable) {
        }
        $this->assertCount(2, $calls);
        $this->assertStringEndsWith('mysqldump', $calls[0][0][0]);
        $this->assertSame('S3cr3t!', $calls[0][1]['MYSQL_PWD']);
        $this->assertSame('S3cr3t!', $calls[1][1]['PGPASSWORD']);
        foreach ($calls as [$cmd]) {
            $this->assertNotContains('S3cr3t!', $cmd);
            $this->assertStringNotContainsString('S3cr3t!', implode(' ', $cmd));
        }
    }

    public function test_scheduler_runs_daily_after_the_time_and_not_twice_and_never_when_disabled(): void
    {
        $s = app(BackupScheduler::class);
        app(BackupSettings::class)->set(['frequency' => 'daily', 'time' => '02:30']);
        $this->assertTrue($s->due(now()->setTime(3, 0)));
        $this->assertTrue($s->due(now()->setTime(1, 0)), 'yesterday slot is still missing');
        BackupRun::query()->create(['status' => 'success', 'finished_at' => now()->setTime(2, 31)]);
        $this->assertFalse($s->due(now()->setTime(5, 0)));
        app(BackupSettings::class)->set(['enabled' => false]);
        $this->assertFalse($s->due(now()->addDays(2)));
    }

    public function test_stale_detection(): void
    {
        $this->assertTrue(app(BackupService::class)->isStale());
        BackupRun::query()->create(['status' => 'success', 'finished_at' => now()->subHours(2)]);
        $this->assertFalse(app(BackupService::class)->isStale());
        BackupRun::query()->update(['finished_at' => now()->subHours(80)]);
        $this->assertTrue(app(BackupService::class)->isStale());
    }

    private function routeEventToAFolderConnector(string $event): void
    {
        $manager = app(ConnectorManager::class);
        $i = $manager->create('webhook', 'Alerts', ['url' => 'https://hooks.example.org/x']);
        $manager->setEnabled($i, true);
        IntegrationRoute::query()->create(['id' => (string) \Illuminate\Support\Str::uuid(), 'connector_instance_id' => $i->id, 'event_type' => $event, 'tenant_id' => $i->tenant_id]);
        $this->assertInstanceOf(ConnectorInstance::class, $i);
    }
}
