<?php

namespace Tests\Feature\Diagnostics;

use App\Models\AgentRelease;
use App\Models\Backup\BackupRun;
use App\Models\Diagnostics\DeviceDiagnosis;
use App\Models\Health\HealthCheckRun;
use App\Models\PlatformSetting;
use App\Models\ProtectionEngineRelease;
use App\Services\Backup\BackupSettings;
use App\Services\Diagnostics\DiagnosticsJobs;
use App\Services\Health\DeployedVersion;
use App\Services\Health\HealthCheckRunner;
use App\Services\Health\HealthCheckSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** The health check: every server check in its good and bad state, the test PC checks, the scheduler (after an upgrade, once). */
class HealthCheckTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private ?string $beatDir = null;
    private ?string $releaseFile = null;

    protected function tearDown(): void
    {
        if ($this->beatDir !== null) {
            array_map('unlink', glob($this->beatDir.DIRECTORY_SEPARATOR.'*') ?: []);
            @rmdir($this->beatDir);
        }
        if ($this->releaseFile !== null) {
            @unlink($this->releaseFile);
        }
        parent::tearDown();
    }

    private function beat(bool $scheduler = true, bool $queue = true): void
    {
        $this->beatDir = storage_path('framework/testing/health-beats-'.Str::random(8));
        @mkdir($this->beatDir, 0777, true);
        config(['dms.runtime_heartbeat_dir' => $this->beatDir]);
        if ($scheduler) {
            file_put_contents($this->beatDir.DIRECTORY_SEPARATOR.'scheduler-heartbeat', (string) time());
        }
        if ($queue) {
            file_put_contents($this->beatDir.DIRECTORY_SEPARATOR.'queue-heartbeat', (string) time());
        }
    }

    private function agentRelease(bool $withFile = true): AgentRelease
    {
        $relative = 'agent-releases/health-test-'.Str::random(6).'.zip';
        if ($withFile) {
            @mkdir(dirname(storage_path('app/'.$relative)), 0777, true);
            file_put_contents(storage_path('app/'.$relative), 'zip');
            $this->releaseFile = storage_path('app/'.$relative);
        }

        return AgentRelease::query()->create(['id' => (string) Str::uuid(), 'version' => '1.14.1', 'file_name' => 'a.zip', 'storage_path' => $relative, 'size_bytes' => 3, 'sha256' => str_repeat('a', 64), 'is_active' => true]);
    }

    private function healthyServer(): void
    {
        config(['dms.health.min_free_percent' => 0]); // the disk of a development PC may really be full
        $this->beat();
        $this->agentRelease();
        app(BackupSettings::class)->set(['enabled' => true]);
        BackupRun::query()->create(['status' => 'success', 'finished_at' => now()->subHour()]);
        ProtectionEngineRelease::query()->create(['id' => (string) Str::uuid(), 'version' => '1.0.0', 'channel' => 'stable', 'platform' => 'windows-x64', 'file_name' => 'e.zip', 'artifact_path' => 'e.zip', 'size_bytes' => 1, 'sha256' => str_repeat('b', 64), 'status' => ProtectionEngineRelease::STATUS_ACTIVE, 'activated_at' => now()]);
    }

    /** @return array<string,array<string,mixed>> */
    private function byKey(array $results): array
    {
        $out = [];
        foreach ($results as $r) {
            $out[$r['key']] = $r;
        }

        return $out;
    }

    public function test_a_healthy_server_passes_every_check(): void
    {
        $this->healthyServer();

        $run = app(HealthCheckRunner::class)->run('manual');

        $r = $this->byKey($run->results);
        foreach (['database', 'migrations', 'scheduler', 'queue', 'storage', 'signing', 'agent_release', 'engine_release', 'backups', 'disk'] as $key) {
            $this->assertArrayHasKey($key, $r);
            $this->assertContains($r[$key]['status'], ['pass'], $key.': '.$r[$key]['detail']);
            $this->assertSame('server', $r[$key]['scope']);
        }
        $this->assertSame('passed', $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'health_check.run', 'entity_id' => $run->id]);
        $this->assertStringNotContainsString('private', json_encode($run->results), 'no key material in the results');
    }

    /** @return iterable<string,array{0:string,1:string,2:string}> */
    public static function badStates(): iterable
    {
        yield 'no scheduler heartbeat' => ['scheduler', 'fail', 'noScheduler'];
        yield 'no queue heartbeat' => ['queue', 'fail', 'noQueue'];
        yield 'no agent release' => ['agent_release', 'fail', 'noRelease'];
        yield 'agent release file missing' => ['agent_release', 'fail', 'noReleaseFile'];
        yield 'no engine release' => ['engine_release', 'warn', 'noEngine'];
        yield 'backups off' => ['backups', 'warn', 'backupsOff'];
        yield 'backups old' => ['backups', 'warn', 'backupsOld'];
        yield 'backups never ran' => ['backups', 'warn', 'backupsNever'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badStates')]
    public function test_each_server_check_reports_its_problem(string $key, string $status, string $mutation): void
    {
        $this->healthyServer();
        match ($mutation) {
            'noScheduler' => unlink($this->beatDir.DIRECTORY_SEPARATOR.'scheduler-heartbeat'),
            'noQueue' => file_put_contents($this->beatDir.DIRECTORY_SEPARATOR.'queue-heartbeat', (string) (time() - 3600)),
            'noRelease' => AgentRelease::query()->update(['is_active' => false]),
            'noReleaseFile' => unlink($this->releaseFile),
            'noEngine' => ProtectionEngineRelease::query()->update(['status' => ProtectionEngineRelease::STATUS_RETIRED]),
            'backupsOff' => app(BackupSettings::class)->set(['enabled' => false]),
            'backupsOld' => BackupRun::query()->update(['finished_at' => now()->subDays(9)]),
            'backupsNever' => BackupRun::query()->delete(),
        };

        $run = app(HealthCheckRunner::class)->run('manual');

        $r = $this->byKey($run->results);
        $this->assertSame($status, $r[$key]['status'], $r[$key]['detail']);
        $this->assertSame($status === 'fail' ? 'failed' : 'warning', $run->status);
        $this->assertNotSame('', $r[$key]['detail']);
    }

    public function test_pending_migrations_fail_the_check(): void
    {
        $this->healthyServer();
        \DB::table('migrations')->where('migration', '2026_12_23_100000_create_device_diagnoses_table')->delete();

        $r = $this->byKey(app(HealthCheckRunner::class)->run('manual')->results);

        $this->assertSame('fail', $r['migrations']['status']);
        $this->assertSame('1', $r['migrations']['value']);
    }

    public function test_the_signing_check_signs_and_verifies_without_showing_secrets(): void
    {
        $this->healthyServer();

        $row = $this->byKey(app(HealthCheckRunner::class)->run('manual')->results)['signing'];

        $this->assertSame('pass', $row['status']);
        $this->assertStringNotContainsString('sodium', json_encode($row));
        $this->assertLessThan(80, strlen((string) $row['value']), 'only the key id is shown');
    }

    public function test_a_check_that_throws_fails_with_a_plain_message_not_the_exception(): void
    {
        $this->healthyServer();
        $this->app->bind(\App\Services\CommandEnvelopeSigner::class, fn () => throw new \RuntimeException('secret path /var/keys/x'));

        $row = $this->byKey(app(HealthCheckRunner::class)->run('manual')->results)['signing'];

        $this->assertSame('fail', $row['status']);
        $this->assertStringNotContainsString('/var/keys', json_encode($row));
    }

    public function test_the_overall_status_is_the_worst_check(): void
    {
        $this->assertSame('passed', HealthCheckRunner::overall([['status' => 'pass'], ['status' => 'skip']]));
        $this->assertSame('warning', HealthCheckRunner::overall([['status' => 'pass'], ['status' => 'warn']]));
        $this->assertSame('failed', HealthCheckRunner::overall([['status' => 'warn'], ['status' => 'fail']]));
    }

    public function test_the_test_pc_is_asked_for_a_diagnosis_and_the_run_waits_until_it_answers(): void
    {
        $this->healthyServer();
        $device = $this->makeDevice(['agent_version' => '1.14.1']);
        app(HealthCheckSettings::class)->setTestDeviceId($device->id);

        $run = app(HealthCheckRunner::class)->run('manual');

        $this->assertSame('running', $run->status);
        $this->assertNull($run->finished_at);
        $r = $this->byKey($run->results);
        $this->assertSame('pass', $r['pc_online']['status']);
        $this->assertTrue($r['pc_answers']['pending']);
        $diagnosis = DeviceDiagnosis::query()->find($run->diagnosis_id);
        $this->assertSame('health_check', $diagnosis->trigger);

        // The PC answers through the check-in code path.
        $job = \App\Models\DmsJob::query()->find($diagnosis->job_id);
        app(DiagnosticsJobs::class)->ingestJobResult($device, $job, [
            'schema' => 'dms.diagnostics.v1', 'agent' => ['version' => '1.14.0', 'outbox_pending' => 0, 'signature_bypass' => false],
            'os' => ['pending_reboot' => false], 'disks' => [['drive' => 'C:', 'total_bytes' => 100 * 1073741824, 'free_bytes' => 60 * 1073741824]],
            'network' => ['dns_ok' => true, 'tcp_ok' => true],
        ], 'success');

        $run->refresh();
        $this->assertSame('passed', $run->status);
        $r = $this->byKey($run->results);
        $this->assertSame('pass', $r['pc_answers']['status']);
        $this->assertSame('pass', $r['pc_findings']['status']);
        $this->assertArrayNotHasKey('pending', $r['pc_answers']);
    }

    public function test_critical_findings_of_the_test_pc_fail_the_run_and_warnings_warn(): void
    {
        foreach ([[['signature_bypass' => true], 'failed', 'fail'], [['outbox_pending' => 30], 'warning', 'warn']] as [$agent, $overall, $pcStatus]) {
            $this->healthyServer();
            $device = $this->makeDevice(['agent_version' => '1.14.1']);
            app(HealthCheckSettings::class)->setTestDeviceId($device->id);
            $run = app(HealthCheckRunner::class)->run('manual');
            $job = \App\Models\DmsJob::query()->find(DeviceDiagnosis::query()->find($run->diagnosis_id)->job_id);

            app(DiagnosticsJobs::class)->ingestJobResult($device, $job, ['schema' => 'dms.diagnostics.v1', 'agent' => $agent + ['version' => '1.14.0'], 'network' => ['dns_ok' => true, 'tcp_ok' => true]], 'success');

            $run->refresh();
            $this->assertSame($overall, $run->status);
            $this->assertSame($pcStatus, $this->byKey($run->results)['pc_findings']['status']);
            HealthCheckRun::query()->delete();
        }
    }

    public function test_a_test_pc_that_never_answers_fails_the_run_after_the_timeout(): void
    {
        $this->healthyServer();
        $device = $this->makeDevice(['agent_version' => '1.14.1']);
        app(HealthCheckSettings::class)->setTestDeviceId($device->id);
        $run = app(HealthCheckRunner::class)->run('manual');
        $this->assertSame('running', $run->status);

        app(HealthCheckRunner::class)->refresh();
        $this->assertSame('running', $run->refresh()->status, 'not yet');

        DeviceDiagnosis::query()->update(['requested_at' => now()->subSeconds(DiagnosticsJobs::HEALTH_TIMEOUT_SECONDS + 10)]);
        app(HealthCheckRunner::class)->refresh();

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertSame('fail', $this->byKey($run->results)['pc_answers']['status']);
    }

    public function test_an_offline_test_pc_fails_the_online_check_and_skips_the_rest(): void
    {
        $this->healthyServer();
        $device = $this->makeDevice(['agent_version' => '1.14.1', 'last_seen_at' => now()->subMinutes(30)]);
        app(HealthCheckSettings::class)->setTestDeviceId($device->id);

        $run = app(HealthCheckRunner::class)->run('manual');

        $r = $this->byKey($run->results);
        $this->assertSame('failed', $run->status);
        $this->assertSame('fail', $r['pc_online']['status']);
        $this->assertSame('skip', $r['pc_answers']['status']);
        $this->assertNull($run->diagnosis_id);
        $this->assertSame(0, \App\Models\DmsJob::query()->where('job_type', 'collect_diagnostics')->count());
    }

    public function test_a_test_pc_with_an_old_agent_only_warns(): void
    {
        $this->healthyServer();
        $device = $this->makeDevice(['agent_version' => '1.13.0']);
        app(HealthCheckSettings::class)->setTestDeviceId($device->id);

        $run = app(HealthCheckRunner::class)->run('manual');

        $this->assertSame('warning', $run->status);
        $this->assertSame('warn', $this->byKey($run->results)['pc_answers']['status']);
    }

    public function test_a_deleted_test_pc_fails_the_run(): void
    {
        $this->healthyServer();
        app(HealthCheckSettings::class)->setTestDeviceId((string) Str::uuid());

        $run = app(HealthCheckRunner::class)->run('manual');

        $this->assertSame('failed', $run->status);
    }

    public function test_no_test_pc_means_server_checks_only(): void
    {
        $this->healthyServer();

        $keys = array_keys($this->byKey(app(HealthCheckRunner::class)->run('manual')->results));

        $this->assertNotContains('pc_online', $keys);
    }

    public function test_the_command_runs_and_rejects_an_unknown_trigger(): void
    {
        $this->healthyServer();

        $this->assertSame(0, Artisan::call('dms:health-check', ['--trigger' => 'daily']));
        $this->assertSame('daily', HealthCheckRun::query()->first()->trigger);
        $this->assertStringContainsString('Health check passed', Artisan::output());
        $this->assertNotSame(0, Artisan::call('dms:health-check', ['--trigger' => 'bogus']));
        $this->assertSame(1, HealthCheckRun::query()->count());
    }

    public function test_the_command_fails_when_a_check_failed(): void
    {
        $this->healthyServer();
        unlink($this->beatDir.DIRECTORY_SEPARATOR.'scheduler-heartbeat');

        $this->assertSame(1, Artisan::call('dms:health-check'));
    }

    public function test_the_scheduler_runs_the_tick_every_minute_and_the_check_daily(): void
    {
        $events = collect(app(Schedule::class)->events());

        $tick = $events->first(fn ($e) => str_contains($e->command, 'dms:health:tick'));
        $daily = $events->first(fn ($e) => str_contains($e->command, 'dms:health-check') && str_contains($e->command, 'daily'));
        $this->assertNotNull($tick);
        $this->assertSame('* * * * *', $tick->expression);
        $this->assertTrue($tick->withoutOverlapping);
        $this->assertNotNull($daily);
        $this->assertTrue($daily->withoutOverlapping);
    }

    public function test_the_upgrade_run_starts_once_after_the_version_changed_and_has_settled(): void
    {
        $this->healthyServer();
        $tick = fn () => Artisan::call('dms:health:tick');

        // First sight of a deployed version: remembered, not run yet (the containers may still be restarting).
        $tick();
        $this->assertSame(0, HealthCheckRun::query()->count());
        $state = json_decode(PlatformSetting::query()->find(DeployedVersion::KEY)->value, true);
        $this->assertSame(app(DeployedVersion::class)->fingerprint(), $state['fingerprint']);

        $tick();
        $this->assertSame(0, HealthCheckRun::query()->count(), 'still settling');

        $this->backdate(DeployedVersion::SETTLE_SECONDS + 5);
        $tick();
        $this->assertSame(1, HealthCheckRun::query()->count());
        $this->assertSame('upgrade', HealthCheckRun::query()->first()->trigger);

        $tick();
        $tick();
        $this->assertSame(1, HealthCheckRun::query()->count(), 'one run per change, however often the tick runs');

        // A new deployment: a changed fingerprint runs again, once.
        PlatformSetting::query()->where('key', DeployedVersion::KEY)->update(['value' => json_encode(['fingerprint' => 'older', 'detected_at' => time() - 1000, 'ran' => true])]);
        $tick();
        $this->assertSame(1, HealthCheckRun::query()->count(), 'a new change settles first');
        $this->backdate(DeployedVersion::SETTLE_SECONDS + 5);
        $tick();
        $tick();
        $this->assertSame(2, HealthCheckRun::query()->count());
    }

    private function backdate(int $seconds): void
    {
        $state = json_decode(PlatformSetting::query()->find(DeployedVersion::KEY)->value, true);
        $state['detected_at'] = time() - $seconds;
        PlatformSetting::query()->where('key', DeployedVersion::KEY)->update(['value' => json_encode($state)]);
    }

    public function test_the_fingerprint_changes_with_the_code_and_not_between_calls(): void
    {
        $v = app(DeployedVersion::class);

        $this->assertSame($v->fingerprint(), $v->fingerprint());
        $this->assertStringContainsString('migrations', $v->fingerprint());
        $this->assertNotSame('', $v->label());
    }

    public function test_the_tick_ends_stale_runs(): void
    {
        $run = HealthCheckRun::query()->create(['trigger' => 'manual', 'status' => 'running', 'started_at' => now()->subHour(), 'results' => [
            ['key' => 'database', 'label' => 'x', 'status' => 'pass', 'detail' => 'ok', 'value' => null, 'scope' => 'server'],
            ['key' => 'pc_answers', 'label' => 'y', 'status' => 'skip', 'detail' => 'Waiting', 'value' => null, 'scope' => 'pc', 'pending' => true],
        ]]);

        Artisan::call('dms:health:tick');

        $this->assertSame('failed', $run->refresh()->status);
    }

    public function test_only_the_last_hundred_runs_are_kept(): void
    {
        $this->healthyServer();
        foreach (range(1, 102) as $i) {
            HealthCheckRun::query()->create(['trigger' => 'daily', 'status' => 'passed', 'started_at' => now()->subMinutes(500 - $i), 'results' => []]);
        }

        app(HealthCheckRunner::class)->run('manual');

        $this->assertSame(HealthCheckRunner::KEEP_RUNS, HealthCheckRun::query()->count());
    }
}
