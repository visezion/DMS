<?php

namespace App\Services\Backup;

use App\Integrations\ConnectorRegistry;
use App\Integrations\Contracts\BackupTarget;
use App\Integrations\EventCatalog;
use App\Models\Backup\BackupRun;
use App\Models\ConnectorInstance;
use App\Models\PlatformSetting;
use App\Services\AuditLogger;
use App\Services\Integrations\ConnectorManager;
use App\Services\Integrations\NotificationRouter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Creates DMS server backups. One archive holds: a consistent database copy, storage/app/keys, the PKI directory, APP_KEY and the .env
 * (optional), an export of non-secret settings and integration configuration, and optionally uploaded artifacts. It is encrypted to the
 * administrator's PUBLIC recipient key before it touches the backup folder, so a stolen backup (or server) does not yield the contents.
 */
class BackupService
{
    public function __construct(
        private readonly BackupSettings $settings,
        private readonly DatabaseDumper $dumper,
        private readonly RestoreDrill $drill,
        private readonly ConnectorRegistry $registry,
        private readonly ConnectorManager $connectors,
        private readonly AuditLogger $audit,
        private readonly NotificationRouter $router,
    ) {
    }

    /** @var (callable(string,string,string):void)|null test seam for the age binary: (plain, out, recipient) */
    public $ageEncryptor = null;

    public function run(string $trigger = 'manual', ?int $userId = null): BackupRun
    {
        $lock = Cache::lock('dms-backup-run', 7200);
        if (! $lock->get()) {
            throw new RuntimeException('A backup is already running.');
        }
        $cfg = $this->settings->all();
        $run = BackupRun::query()->create(['status' => 'running', 'trigger' => $trigger, 'started_at' => now(), 'created_by' => $userId]);
        // The random end of the id: Laravel 12 ids are UUIDv7, whose first characters are a timestamp shared by runs close together.
        $suffix = substr(str_replace('-', '', (string) $run->id), -8);
        $stage = $this->settings->directory().DIRECTORY_SEPARATOR.'.staging-'.$suffix;
        try {
            $recipient = trim((string) $cfg['recipient']);
            if ($recipient === '' || (! BackupCrypto::isValidRecipient($recipient) && ! $this->isAge($recipient))) {
                throw new RuntimeException('No backup encryption key is configured. Set a recipient (public key) first: backups are never written unencrypted.');
            }
            mkdir($stage, 0700, true);
            $db = $this->dumper->dump($stage.DIRECTORY_SEPARATOR.'db');
            $files = $this->collect($stage, $db, $cfg);

            $drill = null;
            if (! empty($cfg['inline_drill'])) {
                // The plaintext database exists only now, so this is the only moment a scheduled drill can run without holding a decryption key.
                $drill = $this->drill->run($stage.DIRECTORY_SEPARATOR.'db', ['kind' => $db['kind'], 'file' => $db['file'], 'tables' => $db['tables']]);
            }

            $plain = $stage.DIRECTORY_SEPARATOR.'payload.bin';
            $manifest = BackupArchive::write($plain, $files, [
                'app' => config('app.name'), 'host' => gethostname() ?: null, 'php' => PHP_VERSION, 'run_id' => $run->id,
                'database' => ['kind' => $db['kind'], 'file' => 'database/'.$db['file'], 'driver' => $db['driver'], 'tool' => $db['tool'], 'tables' => $db['tables']],
            ]);
            $name = 'dms-backup-'.gmdate('Ymd\THis\Z').'-'.$suffix.($this->isAge($recipient) ? '.age' : '.dmsb');
            $final = $this->settings->directory().DIRECTORY_SEPARATOR.$name;
            $this->encrypt($plain, $final, $recipient);
            @unlink($plain);

            $sha = (string) hash_file('sha256', $final);
            $keyId = $this->isAge($recipient) ? substr(hash('sha256', $recipient), 0, 16) : BackupCrypto::keyId(BackupCrypto::parseRecipient($recipient)['pk']);
            $sidecar = $this->writeSidecar($final, $name, $manifest, $sha, $keyId, $run->id);

            $run->forceFill([
                'status' => 'success', 'file_name' => $name, 'size_bytes' => filesize($final), 'sha256' => $sha, 'encryption' => $this->isAge($recipient) ? 'age' : 'dmsb',
                'key_id' => $keyId, 'db_kind' => $db['kind'], 'manifest' => $this->publicManifest($manifest), 'finished_at' => now(),
                'drill_status' => $drill ? ($drill['ok'] ? 'ok' : 'failed') : null, 'drill_report' => $drill ? $drill + ['source' => 'inline (plaintext, at backup time)'] : null, 'drill_at' => $drill ? now() : null,
            ])->save();

            $destinations = $this->upload($final, $sidecar, $name, (array) $cfg['destinations']);
            $run->forceFill(['destinations' => $destinations])->save();
            $this->prune($cfg);

            $this->audit->log('backup.run', 'backup_run', $run->id, null, ['file' => $name, 'size' => $run->size_bytes, 'trigger' => $trigger, 'destinations' => array_map(fn ($d) => $d['ok'], $destinations)], $userId);
            $failedDest = array_filter($destinations, fn ($d) => ! $d['ok']);
            if ($failedDest !== []) {
                $this->notify('Backup copy failed', 'The backup '.$name.' was created but could not be copied to: '.implode(', ', array_map(fn ($d) => $d['name'], $failedDest)), $run, 'warning');
            }
            if ($drill !== null && ! $drill['ok']) {
                $this->notify('Backup restore drill failed', 'The restore drill of '.$name.' found problems. Open Backups for the report.', $run, 'critical', EventCatalog::BACKUP_VERIFY_FAILED);
            }
        } catch (Throwable $e) {
            $run->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000), 'finished_at' => now()])->save();
            $this->audit->log('backup.failed', 'backup_run', $run->id, null, ['error' => mb_substr($e->getMessage(), 0, 300), 'trigger' => $trigger], $userId);
            $this->notify('Backup failed', mb_substr($e->getMessage(), 0, 300), $run, 'critical');
        } finally {
            $this->removeTree($stage);
            $lock->release();
        }

        return $run->refresh();
    }

    public function isAge(string $recipient): bool
    {
        return str_starts_with($recipient, 'age1');
    }

    /** True when the age binary is present (used by the page to say which engine will encrypt). */
    public function ageBinary(): ?string
    {
        $configured = (string) config('backup.age_path', '');

        return $configured !== '' && is_file($configured) ? $configured : (new ExecutableFinder)->find('age');
    }

    /** @param array<string,mixed> $cfg @param array<string,mixed> $db @return array<string,string> */
    private function collect(string $stage, array $db, array $cfg): array
    {
        $files = ['database/'.$db['file'] => $db['path']];

        $meta = $stage.DIRECTORY_SEPARATOR.'meta';
        mkdir($meta, 0700, true);
        $info = ['created_at' => gmdate('c'), 'app_url' => config('app.url'), 'php' => PHP_VERSION, 'laravel' => app()->version(), 'db_driver' => $db['driver'], 'db_kind' => $db['kind'],
            'restore' => 'Use dmsctl restore FILE (see docs/strategy/BACKUP_AND_DR.md). APP_KEY is in secrets/app_key.txt: without it the encrypted keys and settings cannot be read.'];
        file_put_contents($meta.DIRECTORY_SEPARATOR.'info.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $files['meta/info.json'] = $meta.DIRECTORY_SEPARATOR.'info.json';

        $secrets = $stage.DIRECTORY_SEPARATOR.'secrets';
        mkdir($secrets, 0700, true);
        file_put_contents($secrets.DIRECTORY_SEPARATOR.'app_key.txt', (string) config('app.key'));
        $files['secrets/app_key.txt'] = $secrets.DIRECTORY_SEPARATOR.'app_key.txt';
        if (! empty($cfg['include_env']) && is_file(base_path('.env'))) {
            $files['secrets/dot-env'] = base_path('.env');
        }

        $config = $stage.DIRECTORY_SEPARATOR.'config';
        mkdir($config, 0700, true);
        $settings = PlatformSetting::query()->where('is_secret', false)->get(['key', 'value'])->map(fn ($r) => ['key' => $r->key, 'value' => $r->value])->all();
        file_put_contents($config.DIRECTORY_SEPARATOR.'platform_settings.json', json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $files['config/platform_settings.json'] = $config.DIRECTORY_SEPARATOR.'platform_settings.json';
        $integrations = ConnectorInstance::query()->withoutGlobalScopes()->get()->map(function ($i) {
            $manifest = $this->registry->manifest($i->connector);

            return ['id' => $i->id, 'tenant_id' => $i->tenant_id, 'connector' => $i->connector, 'name' => $i->name, 'enabled' => $i->enabled, 'config' => array_diff_key((array) $i->config, array_flip($manifest->secretFields()))];
        })->all();
        file_put_contents($config.DIRECTORY_SEPARATOR.'integrations.json', json_encode($integrations, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $files['config/integrations.json'] = $config.DIRECTORY_SEPARATOR.'integrations.json';

        $dirs = ['storage/app/keys' => storage_path('app'.DIRECTORY_SEPARATOR.'keys'), 'storage/app/pki' => (string) (config('dms.pki.dir') ?: storage_path('app'.DIRECTORY_SEPARATOR.'pki'))];
        if (! empty($cfg['include_artifacts'])) {
            foreach (['agent-releases', 'uploads', 'private'] as $d) {
                $dirs['storage/app/'.$d] = storage_path('app'.DIRECTORY_SEPARATOR.$d);
            }
        }
        foreach ($dirs as $prefix => $dir) {
            if (! is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (! $file->isFile() || $file->isLink()) {
                    continue;
                }
                $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
                if (str_starts_with($rel, 'deploy/') || str_contains($rel, '..') || str_ends_with($rel, '.gitignore')) {
                    continue; // the reverse-proxy copy is regenerated from the CA
                }
                $files[$prefix.'/'.$rel] = $file->getPathname();
            }
        }

        return $files;
    }

    private function encrypt(string $plain, string $final, string $recipient): void
    {
        if (! $this->isAge($recipient)) {
            BackupCrypto::encryptFile($plain, $final, $recipient);

            return;
        }
        if ($this->ageEncryptor !== null) {
            ($this->ageEncryptor)($plain, $final, $recipient);

            return;
        }
        $bin = $this->ageBinary() ?? throw new RuntimeException('The age binary was not found. Install age or use a dmsr1 recipient.');
        $p = new Process([$bin, '-r', $recipient, '-o', $final, $plain], null, null, null, 3600);
        $p->run();
        if (! $p->isSuccessful() || ! is_file($final)) {
            @unlink($final);
            throw new RuntimeException('age failed: '.mb_substr($p->getErrorOutput(), 0, 200));
        }
    }

    /** @param array<string,mixed> $manifest @return string path of the sidecar manifest */
    private function writeSidecar(string $final, string $name, array $manifest, string $sha, string $keyId, string $runId): string
    {
        $public = $this->publicManifest($manifest) + ['archive' => $name, 'archive_sha256' => $sha, 'key_id' => $keyId, 'run_id' => $runId];
        $path = $final.'.manifest.json';
        file_put_contents($path, json_encode($public, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $path;
    }

    /** What may sit next to the encrypted file in clear: names, sizes and hashes, never contents. @param array<string,mixed> $m @return array<string,mixed> */
    public function publicManifest(array $m): array
    {
        return [
            'format' => $m['format'] ?? 'dms-backup-archive', 'version' => $m['version'] ?? 1, 'created_at' => $m['created_at'] ?? null, 'database' => $m['database'] ?? null,
            'files' => array_map(fn ($f) => ['path' => $f['path'], 'size' => $f['size'], 'sha256' => $f['sha256']], (array) ($m['files'] ?? [])),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return list<array{id:string,name:string,ok:bool,message:?string}>
     */
    private function upload(string $final, string $sidecar, string $name, array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $instance = ConnectorInstance::query()->withoutGlobalScopes()->find($id);
            if (! $instance || ! $instance->enabled) {
                $out[] = ['id' => (string) $id, 'name' => $instance?->name ?? (string) $id, 'ok' => false, 'message' => 'Destination missing or disabled.'];
                continue;
            }
            try {
                $target = $this->target($instance);
                $ctx = $this->connectors->context($instance);
                $a = $target->put($ctx, $final, $name);
                $b = $a->ok ? $target->put($ctx, $sidecar, $name.'.manifest.json') : $a;
                $out[] = ['id' => $instance->id, 'name' => $instance->name, 'ok' => $b->ok, 'message' => $b->ok ? null : $this->connectors->scrub($instance, (string) $b->message)];
            } catch (Throwable $e) {
                $out[] = ['id' => $instance->id, 'name' => $instance->name, 'ok' => false, 'message' => $this->connectors->scrub($instance, $e->getMessage())];
            }
        }

        return $out;
    }

    private function target(ConnectorInstance $instance): BackupTarget
    {
        $c = $this->registry->make($instance->connector);
        if (! $c instanceof BackupTarget) {
            throw new RuntimeException('This connector cannot store backups.');
        }

        return $c;
    }

    /**
     * Retention: keep the newest keep_last successful backups, plus anything younger than keep_days; the newest successful backup is never removed.
     *
     * @param  array<string,mixed>  $cfg
     * @return int number of backups pruned
     */
    public function prune(array $cfg): int
    {
        $keepLast = max(1, (int) $cfg['keep_last']);
        $cutoff = now()->subDays(max(1, (int) $cfg['keep_days']));
        $runs = BackupRun::query()->where('status', 'success')->where('pruned', false)->orderByDesc('finished_at')->get();
        $pruned = 0;
        foreach ($runs as $i => $r) {
            if ($i < $keepLast || ($r->finished_at !== null && $r->finished_at->greaterThan($cutoff))) {
                continue;
            }
            $dir = $this->settings->directory();
            foreach ([$r->file_name, $r->file_name.'.manifest.json'] as $f) {
                if ($f !== null && is_file($dir.DIRECTORY_SEPARATOR.$f)) {
                    @unlink($dir.DIRECTORY_SEPARATOR.$f);
                }
            }
            foreach ((array) $cfg['destinations'] as $id) {
                $instance = ConnectorInstance::query()->withoutGlobalScopes()->find($id);
                if ($instance && $instance->enabled) {
                    try {
                        $t = $this->target($instance);
                        $ctx = $this->connectors->context($instance);
                        $t->delete($ctx, (string) $r->file_name);
                        $t->delete($ctx, $r->file_name.'.manifest.json');
                    } catch (Throwable) {
                        // a remote that is down keeps its copy; the next prune retries only for newly pruned rows, so list-based cleanup is the admin's job
                    }
                }
            }
            $r->forceFill(['pruned' => true])->save();
            $pruned++;
        }
        BackupRun::query()->where('status', 'failed')->where('created_at', '<', now()->subDays(90))->delete();

        return $pruned;
    }

    public function notify(string $title, string $body, BackupRun $run, string $severity, string $type = EventCatalog::BACKUP_FAILED): void
    {
        try {
            DB::transaction(fn () => $this->router->publish($type, $severity, $title, $body, ['run_id' => $run->id, 'file' => $run->file_name], $type.':'.$run->id));
        } catch (Throwable) {
            // an alert path must never hide the real failure
        }
    }

    /** Backups older than the stale threshold (or none at all) while backups are enabled. */
    public function isStale(): bool
    {
        if (! $this->settings->get('enabled')) {
            return false;
        }
        $last = BackupRun::query()->where('status', 'success')->max('finished_at');

        return $last === null || \Illuminate\Support\Carbon::parse($last)->lt(now()->subHours((int) config('backup.stale_after_hours', 36)));
    }

    public function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() && ! $f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
