<?php

namespace App\Integrations\Contracts;

/**
 * Capability "backup_target": an off-server place for encrypted DMS backups (local/network path, SFTP, S3-compatible).
 * Only already-encrypted archives and their manifests are ever handed to a target, so a target never sees a secret.
 * Remote names are plain file names (letters, digits, dot, dash, underscore), never paths.
 */
interface BackupTarget
{
    /** Uploads a local file under $remoteName (overwrites). */
    public function put(ConnectorContext $context, string $localPath, string $remoteName): Outcome;

    /** @return array<string,int> remote file name => size in bytes (only DMS backup files) */
    public function listFiles(ConnectorContext $context): array;

    public function delete(ConnectorContext $context, string $remoteName): Outcome;
}
