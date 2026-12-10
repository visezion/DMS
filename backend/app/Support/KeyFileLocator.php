<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Finds a private key file whose absolute path was stored in key_materials.metadata. When DMS is moved to another drive or folder
 * (backup restore, new server, F: to E:), the stored path no longer exists although the file was moved along with the key folder.
 * Without this fallback the trust root can no longer sign the keyset, and every agent stops running jobs.
 *
 * The fallback only looks for the same file name inside the expected key folder, and only for plain key file names: a stored value
 * can never make DMS read a file outside that folder.
 */
final class KeyFileLocator
{
    public static function resolve(mixed $storedPath, string $keyDir): ?string
    {
        if (! is_string($storedPath) || trim($storedPath) === '') {
            return null;
        }
        if (is_file($storedPath)) {
            return $storedPath;
        }

        $name = basename(str_replace('\\', '/', $storedPath));
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,150}\.sk$/D', $name) !== 1 || trim($keyDir) === '') {
            return null;
        }
        $candidate = rtrim($keyDir, '/\\').DIRECTORY_SEPARATOR.$name;

        return is_file($candidate) ? $candidate : null;
    }
}
