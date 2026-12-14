<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Models\AgentRelease;
use App\Models\Backup\BackupRun;
use App\Models\Device;
use App\Models\Diagnostics\DeviceDiagnosis;
use App\Models\Health\HealthCheckRun;
use App\Models\ProtectionEngineRelease;
use App\Services\AuditLogger;
use App\Services\Backup\BackupSettings;
use App\Services\CommandEnvelopeSigner;
use App\Services\Diagnostics\DiagnosticsJobs;
use App\Services\Power\PowerOffWindow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The health check: a self-test of the server (database, scheduler, queue worker, storage, command signing, agent and engine
 * releases, backups, disk space) and, when a test PC is chosen, of one real PC (it is online, it answers "Diagnose this PC" within
 * five minutes, its diagnosis has no critical finding). It only reads and asks the test PC for a read-only diagnosis; it changes nothing.
 *
 * A result is {key, label, status: pass|warn|fail|skip, detail, value, scope: server|pc, pending?}. The run is "running" while the test
 * PC has not answered yet; the check-in (or the scheduler, after the timeout) finishes it. status: failed when any check failed,
 * warning when any warned, otherwise passed.
 */
final class HealthCheckRunner
{
    public const KEEP_RUNS = 100;
    public const PC_ONLINE_MINUTES = 10;
    public const HEARTBEAT_MAX_AGE_SECONDS = 180;
    public const STALE_RUN_SECONDS = 900;

    public function __construct(
        private readonly HealthCheckSettings $settings,
        private readonly DiagnosticsJobs $diagnostics,
        private readonly DeployedVersion $version,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * Starts a run for the current organization. Returns the run (still "running" when the test PC has to answer).
     * With $pcOnly the server checks are left out (an organization's users never see them, so they must not fill its history).
     */
    public function run(string $trigger = 'manual', ?int $userId = null, bool $pcOnly = false): HealthCheckRun
    {
        $run = HealthCheckRun::query()->create([
            'trigger' => in_array($trigger, ['manual', 'upgrade', 'daily'], true) ? $trigger : 'manual',
            'status' => HealthCheckRun::RUNNING, 'version' => mb_substr($this->version->fingerprint(), 0, 200),
            'requested_by' => $userId, 'started_at' => now(), 'results' => [],
        ]);
        try {
            $results = $pcOnly ? [] : $this->serverChecks();

            $deviceId = $this->settings->testDeviceId();
            $run->test_device_id = $deviceId;
            if ($deviceId !== null) {
                $device = Device::query()->find($deviceId);
                if ($device === null) {
                    $results[] = $this->row('pc_online', 'The test PC is online', 'fail', 'The test PC no longer exists. Choose another one.', null, 'pc');
                } else {
                    $results = array_merge($results, $this->startPcChecks($run, $device));
                }
            }
            $run->results = $results;
            $run->save();
            $this->settle($run);
        } catch (Throwable $e) {
            report($e);
            $run->results = array_merge(array_values(array_filter((array) $run->results, fn ($r) => ($r['pending'] ?? false) !== true)), [
                $this->row('health_check', 'The health check could run', 'fail', 'The health check stopped with an error. The server log has the cause.', null, 'server'),
            ]);
            $run->forceFill(['status' => HealthCheckRun::FAILED, 'finished_at' => now()])->save();
        }
        $this->audit->log('health_check.run', 'health_check_run', (string) $run->id, null, ['trigger' => $run->trigger, 'status' => $run->status], $userId);
        $this->prune();

        return $run->fresh() ?? $run;
    }

    /** The diagnosis of a run finished (answer, failure or timeout): fill in the PC checks and end the run. */
    public function onDiagnosisFinished(DeviceDiagnosis $diagnosis): void
    {
        $run = HealthCheckRun::query()->where('diagnosis_id', $diagnosis->id)->where('status', HealthCheckRun::RUNNING)->first();
        if ($run === null) {
            return;
        }
        $results = array_values(array_filter((array) $run->results, fn ($r) => ! in_array($r['key'] ?? '', ['pc_answers', 'pc_findings'], true)));
        $results = array_merge($results, $this->pcAnswerRows($diagnosis));
        $run->results = $results;
        $run->save();
        $this->settle($run);
    }

    /** Finishes what is waiting: diagnoses the PC never answered, then the runs that depended on them. */
    public function refresh(): void
    {
        $this->diagnostics->expireStale();
        $this->expireStale();
    }

    /** Ends runs that can no longer finish (the PC never answered and the diagnosis is gone). Returns how many. */
    public function expireStale(): int
    {
        $count = 0;
        foreach (HealthCheckRun::query()->where('status', HealthCheckRun::RUNNING)->where('started_at', '<', now()->subSeconds(self::STALE_RUN_SECONDS))->get() as $run) {
            $results = array_map(function ($r) {
                if (($r['pending'] ?? false) === true) {
                    return $this->row((string) $r['key'], (string) $r['label'], 'fail', 'The test PC did not answer in time.', null, 'pc');
                }

                return $r;
            }, (array) $run->results);
            $run->results = $results;
            $run->save();
            $this->settle($run, true);
            $count++;
        }

        return $count;
    }

    /** Overall status of a list of results. */
    public static function overall(array $results): string
    {
        $statuses = array_column($results, 'status');
        if (in_array('fail', $statuses, true)) {
            return HealthCheckRun::FAILED;
        }

        return in_array('warn', $statuses, true) ? HealthCheckRun::WARNING : HealthCheckRun::PASSED;
    }

    /** True when any result is still waiting for the PC. */
    private function hasPending(HealthCheckRun $run): bool
    {
        foreach ((array) $run->results as $r) {
            if (($r['pending'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    private function settle(HealthCheckRun $run, bool $force = false): void
    {
        if (! $force && $this->hasPending($run)) {
            return;
        }
        $run->forceFill(['status' => self::overall((array) $run->results), 'finished_at' => now()])->save();
    }

    /** @return list<array<string,mixed>> */
    private function startPcChecks(HealthCheckRun $run, Device $device): array
    {
        $online = $device->last_seen_at !== null && $device->last_seen_at->gte(now()->subMinutes(self::PC_ONLINE_MINUTES));
        if (! $online && $run->trigger === 'daily') {
            // The daily run happens at night, when a power schedule often has the test PC switched off: that is not a failure.
            $detail = app(PowerOffWindow::class)->scheduleFor((string) $device->id) !== null
                ? 'The test PC was off on purpose (power schedule); the PC part was skipped.'
                : 'The test PC was off; the PC part was skipped.';

            return [
                $this->row('pc_online', 'The test PC is online', 'warn', $detail, $device->hostname, 'pc'),
                $this->row('pc_answers', 'The test PC answers a diagnosis', 'skip', 'Not tried: the PC is offline.', null, 'pc'),
                $this->row('pc_findings', 'The test PC has no serious problem', 'skip', 'Not checked: the PC is offline.', null, 'pc'),
            ];
        }
        if (! $online) {
            return [
                $this->row('pc_online', 'The test PC is online', 'fail', 'The test PC has not contacted the server in the last 10 minutes.', $device->hostname, 'pc'),
                $this->row('pc_answers', 'The test PC answers a diagnosis', 'skip', 'Not tried: the PC is offline.', null, 'pc'),
                $this->row('pc_findings', 'The test PC has no serious problem', 'skip', 'Not checked: the PC is offline.', null, 'pc'),
            ];
        }
        $rows = [$this->row('pc_online', 'The test PC is online', 'pass', 'The test PC contacted the server in the last 10 minutes.', $device->hostname, 'pc')];

        $diagnosis = $this->diagnostics->request($device, $run->requested_by, 'health_check');
        $run->diagnosis_id = $diagnosis->id;
        if ($diagnosis->status === DeviceDiagnosis::REQUESTED) {
            return array_merge($rows, [
                $this->row('pc_answers', 'The test PC answers a diagnosis', 'skip', 'Waiting for the test PC to answer.', null, 'pc', true),
                $this->row('pc_findings', 'The test PC has no serious problem', 'skip', 'Waiting for the answer of the test PC.', null, 'pc', true),
            ]);
        }

        return array_merge($rows, $this->pcAnswerRows($diagnosis));
    }

    /** @return list<array<string,mixed>> */
    private function pcAnswerRows(DeviceDiagnosis $diagnosis): array
    {
        $answered = $diagnosis->status === DeviceDiagnosis::RECEIVED && $diagnosis->report !== null;
        if (! $answered) {
            $detail = $diagnosis->status === DeviceDiagnosis::TIMED_OUT
                ? 'The test PC did not answer within 5 minutes.'
                : ($diagnosis->note ?: 'The test PC could not run the diagnosis.');
            $oldAgent = $diagnosis->note === DiagnosticsJobs::NOTE_OLD_AGENT;

            return [
                $this->row('pc_answers', 'The test PC answers a diagnosis', $oldAgent ? 'warn' : 'fail', $detail, null, 'pc'),
                $this->row('pc_findings', 'The test PC has no serious problem', 'skip', 'Not checked: the PC did not send its own check.', null, 'pc'),
            ];
        }
        $findings = (array) $diagnosis->findings;
        $critical = count(array_filter($findings, fn ($f) => ($f['severity'] ?? '') === 'critical'));
        $warnings = count(array_filter($findings, fn ($f) => ($f['severity'] ?? '') === 'warning'));
        $status = $critical > 0 ? 'fail' : ($warnings > 0 ? 'warn' : 'pass');
        $detail = $critical > 0 ? 'The diagnosis of the test PC has serious findings.' : ($warnings > 0 ? 'The diagnosis of the test PC has warnings.' : 'The diagnosis of the test PC found no problems.');

        return [
            $this->row('pc_answers', 'The test PC answers a diagnosis', 'pass', 'The test PC answered the diagnosis.', null, 'pc'),
            $this->row('pc_findings', 'The test PC has no serious problem', $status, $detail, $critical + $warnings > 0 ? $critical.' / '.$warnings : null, 'pc'),
        ];
    }

    /** @return list<array<string,mixed>> */
    public function serverChecks(): array
    {
        $checks = [
            ['database', 'The database answers', fn () => $this->checkDatabase()],
            ['migrations', 'No database changes are waiting', fn () => $this->checkMigrations()],
            ['scheduler', 'The scheduler is running', fn () => $this->checkHeartbeat('scheduler-heartbeat', 'The scheduler is running.', 'The scheduler is not running. Scheduled work (backups, jobs, health checks) does not happen. On the server run sudo dmsctl status, then sudo dmsctl restart.')],
            ['queue', 'The queue worker is running', fn () => $this->checkHeartbeat('queue-heartbeat', 'The queue worker is running.', 'The queue worker is not running. Background jobs wait. On the server run sudo dmsctl status, then sudo dmsctl restart.')],
            ['storage', 'The storage folder can be written', fn () => $this->checkStorage()],
            ['signing', 'Commands can be signed and checked', fn () => $this->checkSigning()],
            ['agent_release', 'An agent release is ready', fn () => $this->checkAgentRelease()],
            ['engine_release', 'A protection engine release is active', fn () => $this->checkEngine()],
            ['backups', 'A recent good backup exists', fn () => $this->checkBackups()],
            ['disk', 'The server disk has free space', fn () => $this->checkDisk()],
        ];
        $rows = [];
        foreach ($checks as [$key, $label, $fn]) {
            try {
                [$status, $detail, $value] = $fn();
            } catch (Throwable $e) {
                report($e);
                [$status, $detail, $value] = ['fail', 'This check could not be done. The server log has the cause.', null];
            }
            $rows[] = $this->row($key, $label, $status, $detail, $value, 'server');
        }

        return $rows;
    }

    /** @return array{0:string,1:string,2:?string} */
    private function checkDatabase(): array
    {
        DB::select('select 1');

        return ['pass', 'The database answers.', null];
    }

    /** @return array{0:string,1:string,2:?string} */
    private function checkMigrations(): array
    {
        $migrator = app('migrator');
        if (! $migrator->repositoryExists()) {
            return ['fail', 'The migrations table is missing: the database was never set up.', null];
        }
        $files = array_keys($migrator->getMigrationFiles([database_path('migrations')]));
        $pending = array_diff($files, $migrator->getRepository()->getRan());

        return $pending === []
            ? ['pass', 'Every database change is applied.', null]
            : ['fail', 'Some database changes are not applied yet. Run the upgrade again (sudo dmsctl upgrade) or php artisan migrate --force on the server.', (string) count($pending)];
    }

    /** @return array{0:string,1:string,2:?string} */
    private function checkHeartbeat(string $name, string $ok, string $bad): array
    {
        $dir = (string) config('dms.runtime_heartbeat_dir', '') ?: storage_path('runtime');
        $path = $dir.DIRECTORY_SEPARATOR.$name;
        $raw = is_file($path) ? trim((string) @file_get_contents($path)) : '';
        $time = $raw === '' ? 0 : (is_numeric($raw) ? (int) $raw : (int) (strtotime($raw) ?: 0));

        return $time > 0 && abs(time() - $time) <= self::HEARTBEAT_MAX_AGE_SECONDS ? ['pass', $ok, null] : ['fail', $bad, null];
    }

    /** @return array{0:string,1:string,2:?string} */
    private function checkStorage(): array
    {
        $dir = storage_path('app');
        $file = $dir.DIRECTORY_SEPARATOR.'health-check-'.bin2hex(random_bytes(6)).'.tmp';
        $ok = @file_put_contents($file, 'ok') === 2 && @file_get_contents($file) === 'ok';
        @unlink($file);

        return $ok ? ['pass', 'DMS can write to its storage folder.', null] : ['fail', 'DMS cannot write to its storage folder. Uploads, backups and releases will fail. Check the permissions and the free space of the disk.', null];
    }

    /** @return array{0:string,1:string,2:?string} */
    private function checkSigning(): array
    {
        $signer = app(CommandEnvelopeSigner::class);
        $envelope = ['health_check' => true, 'nonce' => bin2hex(random_bytes(8)), 'at' => time()];
        $signature = $signer->signEnvelope($envelope);
        $mode = strtolower((string) config('dms.signature_mode', 'digest'));
        $public = null;
        foreach ($signer->keyset() as $key) {
            if (($key['kid'] ?? null) === ($signature['kid'] ?? '')) {
                $public = base64_decode((string) ($key['public_key_base64'] ?? ''), true);
            }
        }
        $sig = base64_decode((string) ($signature['sig'] ?? ''), true);
        $ok = is_string($public) && is_string($sig) && strlen($public) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && sodium_crypto_sign_verify_detached($sig, $signer->signingMessage($envelope, $mode), $public);

        return $ok ? ['pass', 'A test command was signed and its signature checked.', (string) ($signature['kid'] ?? '')] : ['fail', 'A test command could not be signed and checked. PCs would refuse commands. Check the signing keys.', null];
    }

    /** @return array{0:string,1:string,2:?string} */
    private function checkAgentRelease(): array
    {
        $release = AgentRelease::query()->where('is_active', true)->latest('created_at')->first();
        if ($release === null) {
            return ['fail', 'No agent release is active, so new PCs cannot be enrolled. Build or upload one under Agent delivery.', null];
        }
        $path = storage_path('app'.DIRECTORY_SEPARATOR.$release->storage_path);
        if (! is_file($path)) {
            return ['fail', 'The active agent release has no file on the server. Upload or build it again under Agent delivery.', (string) $release->version];
        }

        return ['pass', 'The active agent release and its file are present.', (string) $release->version];
    }

    /** @return array{0:string,1:string,2:?string} */
    private function checkEngine(): array
    {
        $release = ProtectionEngineRelease::query()->where('status', ProtectionEngineRelease::STATUS_ACTIVE)->latest('activated_at')->first();

        return $release !== null
            ? ['pass', 'A protection engine release is active.', (string) $release->version]
            : ['warn', 'No protection engine release is active. Workstation Protection cannot be installed on PCs until one is (the server builds one by itself within minutes after an upgrade).', null];
    }

    /** @return array{0:string,1:string,2:?string} */
    private function checkBackups(): array
    {
        if (! app(BackupSettings::class)->get('enabled')) {
            return ['warn', 'Scheduled backups are off. Without a backup the server cannot be recovered.', null];
        }
        $last = BackupRun::query()->where('status', 'success')->max('finished_at');
        if ($last === null) {
            return ['warn', 'Backups are on, but none has finished yet.', null];
        }
        $hours = (int) config('backup.stale_after_hours', 36);
        $when = Carbon::parse($last);

        return $when->lt(now()->subHours($hours))
            ? ['warn', 'The last good backup is older than '.$hours.' hours.', $when->toDateTimeString()]
            : ['pass', 'A good backup finished recently.', $when->toDateTimeString()];
    }

    /** @return array{0:string,1:string,2:?string} */
    private function checkDisk(): array
    {
        $dir = storage_path();
        $free = @disk_free_space($dir);
        $total = @disk_total_space($dir);
        if ($free === false || $total === false || $total <= 0) {
            return ['skip', 'The free space of the server disk could not be read.', null];
        }
        $percent = $free * 100 / $total;
        $value = round($percent).'%';

        return $percent < (float) config('dms.health.min_free_percent', 10)
            ? ['warn', 'The server disk is almost full. Backups, releases and uploads need space.', $value]
            : ['pass', 'The server disk has enough free space.', $value];
    }

    /** @return array<string,mixed> */
    private function row(string $key, string $label, string $status, string $detail, ?string $value, string $scope, bool $pending = false): array
    {
        $row = ['key' => $key, 'label' => $label, 'status' => $status, 'detail' => $detail, 'value' => $value, 'scope' => $scope];
        if ($pending) {
            $row['pending'] = true;
        }

        return $row;
    }

    private function prune(): void
    {
        $old = HealthCheckRun::query()->orderByDesc('started_at')->skip(self::KEEP_RUNS)->take(1000)->pluck('id');
        if ($old->isNotEmpty()) {
            HealthCheckRun::query()->whereIn('id', $old->all())->delete();
        }
    }
}
