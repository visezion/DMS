<?php

namespace App\Services\Packages;

use Illuminate\Support\Facades\File;
use PDO;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Search over the whole public winget catalog (Packages > App catalog).
 *
 * Microsoft publishes the catalog's search index as an MSIX package (a zip) holding Public/index.db, a SQLite database with one row
 * per app (id, name, latest version). DMS downloads it once a day (dms:packages:winget-index, or "Update now"), checks it, and keeps
 * one copy for every organisation: it is public data. The index only lists apps; the PC still installs with winget, which checks the
 * installer itself. Turn it off with DMS_WINGET_INDEX_ENABLED=false (servers without internet access); the URL is configurable.
 */
class WingetIndex
{
    private const ENTRY = 'Public/index.db';

    public function __construct(private readonly RemoteArtifactService $downloads)
    {
    }

    public static function enabled(): bool
    {
        return (bool) config('app_catalog.winget_index.enabled', true);
    }

    private static function directory(): string
    {
        return rtrim((string) (config('app_catalog.winget_index.path') ?: storage_path('app/winget-index')), '/'.DIRECTORY_SEPARATOR);
    }

    public static function databasePath(): string
    {
        return self::directory().'/index.db';
    }

    private static function metaPath(): string
    {
        return self::directory().'/meta.json';
    }

    /** @return array{available: bool, apps: int, synced_at: ?string, error: ?string, enabled: bool} */
    public function status(): array
    {
        $meta = is_file(self::metaPath()) ? json_decode((string) file_get_contents(self::metaPath()), true) : null;
        $meta = is_array($meta) ? $meta : [];

        return [
            'enabled' => self::enabled(),
            'available' => is_file(self::databasePath()),
            'apps' => (int) ($meta['apps'] ?? 0),
            'synced_at' => is_string($meta['synced_at'] ?? null) ? $meta['synced_at'] : null,
            'error' => is_string($meta['error'] ?? null) ? $meta['error'] : null,
        ];
    }

    /**
     * Downloads and checks a fresh index, then swaps it in. The previous index stays in use when anything fails.
     *
     * @return int the number of apps in the new index
     */
    public function sync(): int
    {
        if (! self::enabled()) {
            throw new RuntimeException('The winget catalog search is turned off on this server (DMS_WINGET_INDEX_ENABLED).');
        }
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP has no zip extension, which is needed to open the winget catalog.');
        }
        $dir = dirname(self::databasePath());
        File::ensureDirectoryExists($dir, 0750);
        $msix = $dir.'/download-'.bin2hex(random_bytes(6)).'.msix';
        $db = $dir.'/index-'.bin2hex(random_bytes(6)).'.db';
        try {
            $this->downloads->downloadToFile((string) config('app_catalog.winget_index.url'), $msix, (int) config('app_catalog.winget_index.max_bytes', 64 * 1024 * 1024));
            $this->extract($msix, $db);
            $apps = $this->check($db);
            if (! @rename($db, self::databasePath())) {
                throw new RuntimeException('The new winget catalog could not be put in place.');
            }
            // writeMeta also gives the new files to the web server's user when this runs as root.
            $this->writeMeta(['apps' => $apps, 'synced_at' => now()->toIso8601String(), 'error' => null]);

            return $apps;
        } catch (Throwable $e) {
            $this->writeMeta(array_merge($this->status(), ['error' => mb_substr($e->getMessage(), 0, 300), 'failed_at' => now()->toIso8601String()]));
            throw $e instanceof RuntimeException ? $e : new RuntimeException('The winget catalog could not be updated: '.$e->getMessage(), 0, $e);
        } finally {
            @unlink($msix);
            @unlink($db);
        }
    }

    /**
     * @return list<array{id: string, name: string, version: string}>
     */
    public function search(string $query, int $limit = 50): array
    {
        $query = trim(preg_replace('/\s+/', ' ', $query) ?? '');
        if ($query === '' || mb_strlen($query) > 100 || ! is_file(self::databasePath())) {
            return [];
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($query)).'%';
        $exact = mb_strtolower($query);
        $pdo = $this->open(self::databasePath());
        // Exact id, name or moniker first, then names that start with the words, then everything else that contains them.
        $sql = "SELECT id, name, latest_version FROM packages
                WHERE lower(id) LIKE :l1 ESCAPE '\\' OR lower(name) LIKE :l2 ESCAPE '\\' OR lower(ifnull(moniker, '')) LIKE :l3 ESCAPE '\\'
                   OR rowid IN (SELECT m.package FROM tags2_map m JOIN tags2 t ON t.rowid = m.tag WHERE lower(t.tag) = :tag)
                ORDER BY CASE WHEN lower(id) = :e1 OR lower(name) = :e2 OR lower(ifnull(moniker, '')) = :e3 THEN 0
                              WHEN lower(name) LIKE :p1 ESCAPE '\\' THEN 1 ELSE 2 END, length(name), name
                LIMIT :lim";
        $st = $pdo->prepare($sql);
        $prefix = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $exact).'%';
        foreach (['l1' => $like, 'l2' => $like, 'l3' => $like, 'tag' => $exact, 'e1' => $exact, 'e2' => $exact, 'e3' => $exact, 'p1' => $prefix] as $k => $v) {
            $st->bindValue(':'.$k, $v);
        }
        $st->bindValue(':lim', max(1, min(200, $limit)), PDO::PARAM_INT);
        $st->execute();
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (string) $row['id'];
            if (! AppCatalogService::validWingetId($id)) {
                continue; // never offer an id the package form would refuse
            }
            $out[] = ['id' => $id, 'name' => mb_substr((string) $row['name'], 0, 255), 'version' => mb_substr((string) $row['latest_version'], 0, 64)];
        }

        return $out;
    }

    private function extract(string $msix, string $target): void
    {
        $zip = new ZipArchive();
        if ($zip->open($msix) !== true) {
            throw new RuntimeException('The downloaded winget catalog is not a valid package.');
        }
        try {
            $stat = $zip->statName(self::ENTRY);
            if ($stat === false) {
                throw new RuntimeException('The downloaded winget catalog has no '.self::ENTRY.'.');
            }
            if ((int) $stat['size'] > (int) config('app_catalog.winget_index.max_db_bytes', 256 * 1024 * 1024)) {
                throw new RuntimeException('The winget catalog database is larger than the size limit.');
            }
            $in = $zip->getStream(self::ENTRY);
            $out = fopen($target, 'wb');
            if ($in === false || $out === false) {
                throw new RuntimeException('The winget catalog could not be unpacked.');
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
        } finally {
            $zip->close();
        }
    }

    /** A SQLite database with the packages table and at least one valid app; returns the number of apps. */
    private function check(string $db): int
    {
        if (@file_get_contents($db, false, null, 0, 16) !== "SQLite format 3\0") {
            throw new RuntimeException('The winget catalog database is not a SQLite file.');
        }
        try {
            $pdo = $this->open($db);
            $count = (int) $pdo->query('SELECT count(*) FROM packages')->fetchColumn();
            $pdo->query('SELECT id, name, moniker, latest_version FROM packages LIMIT 1')->fetchAll();
            $pdo->query('SELECT m.package FROM tags2_map m JOIN tags2 t ON t.rowid = m.tag LIMIT 1')->fetchAll();
        } catch (Throwable $e) {
            throw new RuntimeException('The winget catalog database has an unexpected layout ('.$e->getMessage().').');
        }
        if ($count < 1) {
            throw new RuntimeException('The winget catalog database is empty.');
        }

        return $count;
    }

    private function open(string $path): PDO
    {
        $pdo = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA query_only = ON');

        return $pdo;
    }

    /** @param array<string, mixed> $meta */
    private function writeMeta(array $meta): void
    {
        File::ensureDirectoryExists(dirname(self::metaPath()), 0750);
        $tmp = self::metaPath().'.tmp';
        file_put_contents($tmp, json_encode($meta, JSON_UNESCAPED_SLASHES));
        @rename($tmp, self::metaPath());
        self::handToStorageOwner();
    }

    /**
     * The Docker scheduler runs as root, the web server as www-data: files the daily update created belonged to root (folder mode 0750),
     * so the App catalog search said "not downloaded yet" and "Update now" failed with "Permission denied" (found on an Ubuntu server).
     * When running as root, the folder and its files are given to the owner of storage/app.
     */
    private static function handToStorageOwner(): void
    {
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        $owner = @fileowner(storage_path('app'));
        $group = @filegroup(storage_path('app'));
        if (! is_int($owner) || $owner === 0) {
            return;
        }
        $dir = self::directory();
        foreach (array_merge([$dir], glob($dir.'/*') ?: []) as $path) {
            @chown($path, $owner);
            if (is_int($group)) {
                @chgrp($path, $group);
            }
        }
    }
}
