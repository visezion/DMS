<?php

namespace App\Integrations\Connectors;

use App\Integrations\Connectors\Backup\BackupNames;
use App\Integrations\Contracts\BackupTarget;
use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use Throwable;

/** Backup target: a directory on this server or a mounted network share (NFS/SMB mount, USB disk). */
final class BackupLocalConnector implements Connector, BackupTarget
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'backup_local',
            name: 'Backups: folder or mounted share',
            description: 'Copies encrypted DMS backups to another folder, for example a mounted NAS share or an external disk.',
            category: 'backup',
            capabilities: ['backup_target'],
            schema: [
                'type' => 'object',
                'required' => ['path'],
                'additionalProperties' => false,
                'properties' => [
                    'path' => ['type' => 'string', 'title' => 'Folder', 'pattern' => '^(?:/|\\\\|[A-Za-z]:[\\\\/])(?!.*(?:[\\\\/]|^)\.\.(?:[\\\\/]|$))', 'x-pattern-message' => 'The folder must be an absolute path without "..", for example /mnt/nas/dms-backups.', 'x-placeholder' => '/mnt/nas/dms-backups', 'x-help' => 'Absolute path; it must already exist and be writable by the DMS server. Only encrypted backups are copied there.', 'x-order' => 1],
                ],
            ],
        );
    }

    private function dir(ConnectorContext $c): string
    {
        $p = rtrim((string) $c->config('path'), '/\\');
        $absolute = str_starts_with($p, '/') || str_starts_with($p, '\\\\') || preg_match('~^[A-Za-z]:[\\\\/]~', $p) === 1;
        if ($p === '' || ! $absolute || str_contains($p, '..')) {
            throw new \InvalidArgumentException('The folder must be an absolute path.');
        }

        return $p;
    }

    public function health(ConnectorContext $context): Health
    {
        try {
            $d = $this->dir($context);
        } catch (Throwable $e) {
            return Health::failed($e->getMessage());
        }

        return is_dir($d) && is_writable($d) ? Health::ok('Folder is writable.') : Health::failed('The folder does not exist or is not writable.');
    }

    public function test(ConnectorContext $context): Outcome
    {
        try {
            $d = $this->dir($context);
            $probe = $d.DIRECTORY_SEPARATOR.'dms-backup-test-'.bin2hex(random_bytes(3)).'.tmp';
            if (@file_put_contents($probe, 'dms') === false) {
                return Outcome::failed('Cannot write to the folder.', false);
            }
            @unlink($probe);

            return Outcome::delivered('Wrote and removed a test file.');
        } catch (Throwable $e) {
            return Outcome::failed($e->getMessage(), false);
        }
    }

    public function put(ConnectorContext $context, string $localPath, string $remoteName): Outcome
    {
        try {
            $dest = $this->dir($context).DIRECTORY_SEPARATOR.BackupNames::assert($remoteName);
            $tmp = $dest.'.part';
            if (! @copy($localPath, $tmp) || ! @rename($tmp, $dest)) {
                @unlink($tmp);

                return Outcome::failed('Copy to the folder failed.');
            }

            return Outcome::delivered('Copied.');
        } catch (Throwable $e) {
            return Outcome::failed($e->getMessage(), false);
        }
    }

    public function listFiles(ConnectorContext $context): array
    {
        $out = [];
        foreach (glob($this->dir($context).DIRECTORY_SEPARATOR.'dms-backup-*') ?: [] as $f) {
            if (is_file($f) && BackupNames::is(basename($f))) {
                $out[basename($f)] = (int) filesize($f);
            }
        }

        return $out;
    }

    public function delete(ConnectorContext $context, string $remoteName): Outcome
    {
        try {
            $f = $this->dir($context).DIRECTORY_SEPARATOR.BackupNames::assert($remoteName);

            return (! is_file($f) || @unlink($f)) ? Outcome::delivered('Removed.') : Outcome::failed('Could not remove the file.');
        } catch (Throwable $e) {
            return Outcome::failed($e->getMessage(), false);
        }
    }
}
