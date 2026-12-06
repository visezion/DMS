<?php

namespace App\Services\Backup;

use App\Integrations\EventCatalog;
use App\Models\Backup\BackupRun;
use App\Services\AuditLogger;
use Throwable;

/**
 * Integrity verification of stored backups.
 *
 *  structure (no key, can run unattended):  the file exists, its SHA-256 equals the one recorded at backup time, the DMSB1 header and chunk
 *      framing are intact, and the clear sidecar manifest still names the same archive hash.
 *  full (the administrator supplies the secret key or passphrase for this one call; it is never stored): every chunk is decrypted and authenticated,
 *      every file inside is re-hashed against the manifest, and the manifest equals the sidecar. This is the "test decrypt of the manifest" check.
 */
class BackupVerifier
{
    public function __construct(private readonly BackupSettings $settings, private readonly BackupService $backups, private readonly RestoreDrill $drill, private readonly AuditLogger $audit)
    {
    }

    /** @return array{ok:bool,level:string,detail:string} */
    public function verify(BackupRun $run, ?string $secret = null, ?int $userId = null): array
    {
        $level = 'structure';
        try {
            $path = $this->path($run);
            if (! is_file($path)) {
                throw new \RuntimeException('The archive file is missing from the backup folder.');
            }
            if (! hash_equals((string) $run->sha256, (string) hash_file('sha256', $path))) {
                throw new \RuntimeException('The archive no longer matches the checksum recorded when it was made (corruption or tampering).');
            }
            $detail = 'Checksum matches.';
            if ($run->encryption === 'dmsb') {
                $info = BackupCrypto::inspect($path);
                $detail .= ' Encrypted container intact ('.$info['chunks'].' chunk(s), key '.($info['header']['kid'] ?? '?').').';
            }
            $sidecar = $path.'.manifest.json';
            if (is_file($sidecar)) {
                $side = json_decode((string) file_get_contents($sidecar), true);
                if (! is_array($side) || ($side['archive_sha256'] ?? null) !== $run->sha256) {
                    throw new \RuntimeException('The manifest next to the archive does not match it.');
                }
                $detail .= ' Manifest matches.';
            } else {
                $detail .= ' (No manifest file next to the archive.)';
            }

            if ($secret !== null && trim($secret) !== '') {
                if ($run->encryption !== 'dmsb') {
                    throw new \RuntimeException('Full verification of age backups needs the age tool: run "age -d -i KEYFILE" yourself, or use dmsctl restore --verify.');
                }
                $level = 'full';
                $tmp = $this->tempFile();
                try {
                    BackupCrypto::decryptFile($path, $tmp, $secret);
                    $read = BackupArchive::read($tmp);
                    $listed = collect((array) ($run->manifest['files'] ?? []))->mapWithKeys(fn ($f) => [(string) $f['path'] => (string) $f['sha256']])->all();
                    if ($listed !== $read['files']) {
                        throw new \RuntimeException('The decrypted archive differs from the manifest recorded at backup time.');
                    }
                    $detail .= ' Decrypted and re-hashed '.count($read['files']).' file(s): all match.';
                } finally {
                    @unlink($tmp);
                }
            }
            $result = ['ok' => true, 'level' => $level, 'detail' => $detail];
        } catch (Throwable $e) {
            $result = ['ok' => false, 'level' => $level, 'detail' => mb_substr($e->getMessage(), 0, 400)];
        }

        $run->forceFill(['verify_status' => $result['ok'] ? 'ok' : 'failed', 'verify_level' => $level, 'verify_detail' => $result['detail'], 'verified_at' => now()])->save();
        $this->audit->log('backup.verify', 'backup_run', $run->id, null, ['ok' => $result['ok'], 'level' => $level], $userId);
        if (! $result['ok']) {
            $this->backups->notify('Backup verification failed', $run->file_name.': '.$result['detail'], $run, 'critical', EventCatalog::BACKUP_VERIFY_FAILED);
        }

        return $result;
    }

    /**
     * Restore drill of a stored backup: decrypts it into a private temporary folder, checks the database in a throw-away SQLite file, deletes everything.
     * Needs the administrator's secret for this call only.
     *
     * @return array{ok:bool,checks:list<array<string,mixed>>,seconds:float,level:string}
     */
    public function drill(BackupRun $run, string $secret, ?int $userId = null): array
    {
        $tmp = $this->tempFile();
        $dir = $tmp.'.d';
        try {
            BackupCrypto::decryptFile($this->path($run), $tmp, $secret);
            $read = BackupArchive::read($tmp, $dir);
            $db = (array) ($read['manifest']['database'] ?? []);
            $db['file'] = substr((string) ($db['file'] ?? ''), strlen('database/'));
            $report = $this->drill->run($dir.DIRECTORY_SEPARATOR.'database', $db);
            $report['source'] = 'stored archive, decrypted with the administrator key';
        } catch (Throwable $e) {
            $report = ['ok' => false, 'checks' => [['name' => 'decrypt and read the archive', 'ok' => false, 'detail' => mb_substr($e->getMessage(), 0, 300)]], 'seconds' => 0.0, 'level' => 'none', 'source' => 'stored archive'];
        } finally {
            @unlink($tmp);
            $this->backups->removeTree($dir);
        }
        $run->forceFill(['drill_status' => $report['ok'] ? 'ok' : 'failed', 'drill_report' => $report, 'drill_at' => now()])->save();
        $this->audit->log('backup.drill', 'backup_run', $run->id, null, ['ok' => $report['ok']], $userId);
        if (! $report['ok']) {
            $this->backups->notify('Backup restore drill failed', ($run->file_name ?? '').': open Backups for the report.', $run, 'critical', EventCatalog::BACKUP_VERIFY_FAILED);
        }

        return $report;
    }

    /** The newest successful backup that has not been pruned. */
    public function latest(): ?BackupRun
    {
        return BackupRun::query()->where('status', 'success')->where('pruned', false)->orderByDesc('finished_at')->first();
    }

    public function path(BackupRun $run): string
    {
        return $this->settings->directory().DIRECTORY_SEPARATOR.basename((string) $run->file_name);
    }

    private function tempFile(): string
    {
        $dir = $this->settings->directory().DIRECTORY_SEPARATOR.'.tmp';
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        return $dir.DIRECTORY_SEPARATOR.'dec-'.bin2hex(random_bytes(6));
    }
}
