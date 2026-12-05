<?php

namespace App\Console\Commands;

use App\Models\Backup\BackupRun;
use App\Services\Backup\BackupArchive;
use App\Services\Backup\BackupCrypto;
use App\Services\Backup\BackupScheduler;
use App\Services\Backup\BackupService;
use App\Services\Backup\BackupSettings;
use App\Services\Backup\BackupVerifier;
use Illuminate\Console\Command;

/**
 * Server backup operations from the host (docs/strategy/BACKUP_AND_DR.md). `extract` is the decrypt half of `dmsctl restore`: it writes the
 * archive contents into an EMPTY folder and never touches the running system.
 */
class BackupCommand extends Command
{
    protected $signature = 'dms:backup
        {action=status : status | run | tick | verify | drill | prune | keygen | recipient | extract}
        {--file= : verify/drill/extract: archive file name or path (default: the newest backup)}
        {--out= : extract: an empty folder to write the decrypted files into}
        {--key-file= : verify/drill/extract: file holding the dmsk1 secret key or the passphrase (never stored by DMS)}
        {--passphrase-file= : recipient: file holding the passphrase to derive the recipient from}
        {--json : status: machine-readable output}';

    protected $description = 'DMS server backup: run, verify, restore drill, prune, create keys, decrypt an archive for dmsctl restore. Never restores into the live system.';

    public function handle(BackupService $backups, BackupVerifier $verifier, BackupSettings $settings, BackupScheduler $scheduler): int
    {
        try {
            return match (strtolower((string) $this->argument('action'))) {
                'status' => $this->status($settings, $backups),
                'run' => $this->runBackup($backups),
                'tick' => $this->tick($backups, $scheduler),
                'verify' => $this->verify($verifier),
                'drill' => $this->drill($verifier),
                'prune' => $this->prune($backups, $settings),
                'keygen' => $this->keygen(),
                'recipient' => $this->recipient($settings),
                'extract' => $this->extract($verifier),
                default => $this->fail2('Unknown action.'),
            };
        } catch (\Throwable $e) {
            return $this->fail2($e->getMessage());
        }
    }

    private function status(BackupSettings $settings, BackupService $backups): int
    {
        $last = BackupRun::query()->where('status', 'success')->orderByDesc('finished_at')->first();
        $data = ['enabled' => (bool) $settings->get('enabled'), 'recipient_set' => (string) $settings->get('recipient') !== '', 'last_success' => $last?->finished_at?->toIso8601String(), 'last_file' => $last?->file_name,
            'stale' => $backups->isStale(), 'age_available' => $backups->ageBinary() !== null];
        if ($this->option('json')) {
            $this->line(json_encode($data, JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }
        foreach ($data as $k => $v) {
            $this->line($k.': '.(is_bool($v) ? ($v ? 'yes' : 'no') : ($v ?? 'none')));
        }

        return self::SUCCESS;
    }

    private function runBackup(BackupService $backups): int
    {
        $run = $backups->run('cli');
        if ($run->status !== 'success') {
            return $this->fail2((string) $run->error);
        }
        $this->info('Backup written: '.$run->file_name.' ('.number_format((int) $run->size_bytes).' bytes, sha256 '.$run->sha256.')');
        $this->warn('The archive contains APP_KEY. Keep the decryption key OFF this server and copy the archive off the server.');

        return self::SUCCESS;
    }

    private function tick(BackupService $backups, BackupScheduler $scheduler): int
    {
        if ($scheduler->due()) {
            $backups->run('schedule');
        }
        try {
            app(\App\Services\Backup\EndpointBackupService::class)->tick();
        } catch (\Throwable $e) {
            report($e);
        }
        if ($scheduler->verifyDue()) {
            $scheduler->runVerify();
        }

        return self::SUCCESS;
    }

    private function verify(BackupVerifier $verifier): int
    {
        $run = $this->target($verifier);
        $r = $verifier->verify($run, $this->keySecret());
        $this->line(($r['ok'] ? 'OK' : 'FAILED').' ('.$r['level'].'): '.$r['detail']);

        return $r['ok'] ? self::SUCCESS : self::FAILURE;
    }

    private function drill(BackupVerifier $verifier): int
    {
        $secret = $this->keySecret() ?? throw new \RuntimeException('A restore drill of a stored backup needs --key-file (the key is not stored on the server).');
        $r = $verifier->drill($this->target($verifier), $secret);
        foreach ($r['checks'] as $c) {
            $this->line(($c['ok'] ? '  ok   ' : '  FAIL ').$c['name'].': '.$c['detail']);
        }
        $this->line($r['ok'] ? 'Drill passed.' : 'Drill FAILED.');

        return $r['ok'] ? self::SUCCESS : self::FAILURE;
    }

    private function prune(BackupService $backups, BackupSettings $settings): int
    {
        $this->info('Pruned '.$backups->prune($settings->all()).' backup(s).');

        return self::SUCCESS;
    }

    private function keygen(): int
    {
        $k = BackupCrypto::generateKeyPair();
        $this->line('Recipient (public, put this in DMS):  '.$k['recipient']);
        $this->line('Secret key (KEEP OFFLINE, shown once):  '.$k['secret']);
        $this->line('Key id: '.$k['key_id']);
        $this->warn('DMS never stores the secret key. Without it a backup cannot be read; store it in a password manager and on paper.');

        return self::SUCCESS;
    }

    private function recipient(BackupSettings $settings): int
    {
        $file = (string) $this->option('passphrase-file');
        $pass = $file !== '' && is_file($file) ? trim((string) file_get_contents($file)) : (string) $this->secret('Passphrase (min 12 characters)');
        $r = BackupCrypto::recipientFromPassphrase($pass);
        $this->line($r['recipient']);
        $this->line('Key id: '.$r['key_id']);
        $this->info('Not saved. Paste it into Backups, or run with the web page. Keep the passphrase offline.');

        return self::SUCCESS;
    }

    private function extract(BackupVerifier $verifier): int
    {
        $out = (string) $this->option('out');
        if ($out === '') {
            throw new \RuntimeException('--out FOLDER is required.');
        }
        if (is_dir($out) && (glob(rtrim($out, '/\\').DIRECTORY_SEPARATOR.'*') ?: []) !== []) {
            throw new \RuntimeException('The output folder must be empty.');
        }
        if (! is_dir($out)) {
            mkdir($out, 0700, true);
        }
        $secret = $this->keySecret() ?? throw new \RuntimeException('--key-file is required.');
        $file = $this->archiveFile($verifier);
        $tmp = rtrim($out, '/\\').DIRECTORY_SEPARATOR.'.payload.tmp';
        try {
            BackupCrypto::decryptFile($file, $tmp, $secret);
            $read = BackupArchive::read($tmp, $out);
        } finally {
            @unlink($tmp);
        }
        file_put_contents(rtrim($out, '/\\').DIRECTORY_SEPARATOR.'manifest.json', json_encode($read['manifest'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->info('Extracted and verified '.count($read['files']).' file(s) into '.$out);

        return self::SUCCESS;
    }

    private function target(BackupVerifier $verifier): BackupRun
    {
        $name = basename((string) $this->option('file'));
        $run = $name !== '' ? BackupRun::query()->where('file_name', $name)->first() : $verifier->latest();

        return $run ?? throw new \RuntimeException('No such backup.');
    }

    private function archiveFile(BackupVerifier $verifier): string
    {
        $given = (string) $this->option('file');
        if ($given !== '' && is_file($given)) {
            return $given; // an archive restored from off-server storage onto a fresh host
        }

        return $verifier->path($this->target($verifier));
    }

    private function keySecret(): ?string
    {
        $file = (string) $this->option('key-file');
        if ($file !== '') {
            if (! is_file($file)) {
                throw new \RuntimeException('Key file not found.');
            }

            return trim((string) file_get_contents($file));
        }

        return null;
    }

    private function fail2(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
