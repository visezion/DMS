<?php

namespace App\Services\Backup;

use RuntimeException;

/**
 * The plaintext payload inside a DMSB1 backup: a manifest followed by files, no external archiver needed (works the same on
 * every host and in the restore tool). Record = u32 header length | header JSON {path,size,sha256} | data bytes.
 * The first record is always "manifest.json", which lists every other file with its SHA-256, so the manifest is also what an
 * administrator reads first after decrypting.
 */
final class BackupArchive
{
    public const MANIFEST = 'manifest.json';

    /**
     * @param  array<string,string>  $files   archive path => real file
     * @param  array<string,mixed>  $meta    extra manifest fields (app version, db driver, ...)
     * @return array<string,mixed>  the manifest (with per-file SHA-256)
     */
    public static function write(string $outPath, array $files, array $meta = []): array
    {
        $entries = [];
        foreach ($files as $path => $real) {
            self::assertSafePath($path);
            $hash = hash_file('sha256', $real);
            if ($hash === false) {
                throw new RuntimeException("Cannot read $real for the backup.");
            }
            $entries[] = ['path' => $path, 'size' => filesize($real), 'sha256' => $hash];
        }
        $manifest = $meta + ['format' => 'dms-backup-archive', 'version' => 1, 'created_at' => gmdate('c')];
        $manifest['files'] = $entries;
        $manifestJson = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        $out = fopen($outPath, 'wb');
        if ($out === false) {
            throw new RuntimeException('Cannot create the backup archive.');
        }
        try {
            self::writeRecord($out, self::MANIFEST, strlen($manifestJson), hash('sha256', $manifestJson), static function ($h) use ($manifestJson): void {
                fwrite($h, $manifestJson);
            });
            foreach ($files as $path => $real) {
                $size = (int) filesize($real);
                self::writeRecord($out, $path, $size, (string) hash_file('sha256', $real), static function ($h) use ($real): void {
                    $in = fopen($real, 'rb');
                    stream_copy_to_stream($in, $h);
                    fclose($in);
                });
            }
        } finally {
            fclose($out);
        }

        return $manifest;
    }

    /**
     * Reads an archive. Every file is re-hashed while it is read and compared with both its record and the manifest.
     *
     * @param  string|null  $destDir  when set, files are written below it (path traversal is refused); when null they are only verified
     * @return array{manifest:array<string,mixed>,files:array<string,string>} manifest and verified hashes by path
     */
    public static function read(string $path, ?string $destDir = null): array
    {
        $in = fopen($path, 'rb');
        if ($in === false) {
            throw new RuntimeException('Cannot open the backup archive.');
        }
        $manifest = null;
        $seen = [];
        try {
            while (! feof($in)) {
                $lenRaw = fread($in, 4);
                if ($lenRaw === '' || $lenRaw === false) {
                    break;
                }
                if (strlen($lenRaw) !== 4) {
                    throw new RuntimeException('The archive is truncated.');
                }
                $len = unpack('N', $lenRaw)[1];
                if ($len < 2 || $len > 8192) {
                    throw new RuntimeException('The archive is corrupt (record header).');
                }
                $head = json_decode((string) fread($in, $len), true);
                if (! is_array($head) || ! isset($head['path'], $head['size'], $head['sha256'])) {
                    throw new RuntimeException('The archive is corrupt (record header).');
                }
                $rel = (string) $head['path'];
                self::assertSafePath($rel);
                $size = (int) $head['size'];
                $target = null;
                $handle = null;
                if ($rel !== self::MANIFEST && $destDir !== null) {
                    $target = rtrim($destDir, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel);
                    if (! is_dir(dirname($target))) {
                        mkdir(dirname($target), 0700, true);
                    }
                    $handle = fopen($target, 'wb');
                }
                $ctx = hash_init('sha256');
                $buffer = '';
                $remaining = $size;
                while ($remaining > 0) {
                    $part = fread($in, min(1048576, $remaining));
                    if ($part === false || $part === '') {
                        throw new RuntimeException('The archive is truncated.');
                    }
                    hash_update($ctx, $part);
                    $remaining -= strlen($part);
                    if ($rel === self::MANIFEST) {
                        $buffer .= $part;
                    } elseif ($handle) {
                        fwrite($handle, $part);
                    }
                }
                if ($handle) {
                    fclose($handle);
                }
                $actual = hash_final($ctx);
                if (! hash_equals((string) $head['sha256'], $actual)) {
                    throw new RuntimeException("File $rel does not match its recorded SHA-256.");
                }
                if ($rel === self::MANIFEST) {
                    $manifest = json_decode($buffer, true);
                    if (! is_array($manifest)) {
                        throw new RuntimeException('The manifest is not valid JSON.');
                    }
                } else {
                    $seen[$rel] = $actual;
                }
            }
        } finally {
            fclose($in);
        }
        if ($manifest === null) {
            throw new RuntimeException('The archive has no manifest.');
        }
        $listed = [];
        foreach ($manifest['files'] ?? [] as $f) {
            $listed[(string) $f['path']] = (string) $f['sha256'];
        }
        if ($listed !== $seen) {
            throw new RuntimeException('The files in the archive differ from the manifest (missing or extra files).');
        }

        return ['manifest' => $manifest, 'files' => $seen];
    }

    private static function writeRecord($out, string $path, int $size, string $sha, callable $body): void
    {
        $head = json_encode(['path' => $path, 'size' => $size, 'sha256' => $sha], JSON_UNESCAPED_SLASHES);
        fwrite($out, pack('N', strlen($head)).$head);
        $body($out);
    }

    public static function assertSafePath(string $path): void
    {
        if ($path === '' || str_contains($path, '..') || str_starts_with($path, '/') || str_contains($path, '\\') || str_contains($path, ':') || str_contains($path, "\0")) {
            throw new RuntimeException("Unsafe path in backup archive: $path");
        }
    }
}
