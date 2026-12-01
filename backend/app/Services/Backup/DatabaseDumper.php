<?php

namespace App\Services\Backup;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Takes a consistent copy of the DMS database into a directory and describes what it made.
 *
 *   sqlite  -> `VACUUM INTO` (SQLite's own consistent online snapshot; needs a file database and no open transaction)
 *   mysql   -> `mysqldump --single-transaction` when the binary exists
 *   pgsql   -> `pg_dump -Fc` when the binary exists
 *   else    -> a portable logical export (JSON lines: schema where known + every row), which every driver can produce via PDO.
 *
 * Passwords are handed to the dump tools through the environment, never on the command line. Nothing here writes to the live database.
 */
final class DatabaseDumper
{
    /** Tables that only hold caches/sessions/queue noise; leaving them out keeps backups small and restores clean. */
    private const SKIP_LOGICAL = ['sessions', 'cache', 'cache_locks', 'failed_jobs', 'job_batches'];

    /** @var Closure(array<int,string>, array<string,string>, string): array{0:int,1:string}|null  (command, env, outFile) => [exit code, stderr] */
    private ?Closure $runner = null;

    /** @var Closure(string): ?string|null  binary name => path, null when missing */
    private ?Closure $finder = null;

    public function useRunner(?Closure $runner): self
    {
        $this->runner = $runner;

        return $this;
    }

    public function useFinder(?Closure $finder): self
    {
        $this->finder = $finder;

        return $this;
    }

    /**
     * @return array{kind:string,file:string,path:string,driver:string,tables:array<string,int>,tool:?string}
     */
    public function dump(string $dir, ?string $connection = null, bool $preferNative = true): array
    {
        $connection ??= (string) config('database.default');
        $driver = (string) config("database.connections.$connection.driver");
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        if ($preferNative) {
            $native = match ($driver) {
                'sqlite' => $this->sqliteSnapshot($dir, $connection),
                'mysql', 'mariadb' => $this->mysqlDump($dir, $connection),
                'pgsql' => $this->pgDump($dir, $connection),
                default => null,
            };
            if ($native !== null) {
                $tables = $native['kind'] === 'sqlite-file' ? self::sqliteCounts($native['path']) : $this->tableCounts($connection);

                return $native + ['driver' => $driver, 'tables' => $tables];
            }
        }

        return $this->logicalExport($dir, $connection, $driver);
    }

    /** @return array<string,int> */
    public function tableCounts(string $connection): array
    {
        $out = [];
        foreach ($this->tables($connection) as $t) {
            $out[$t] = (int) DB::connection($connection)->table($t)->count();
        }

        return $out;
    }

    /** @return array<string,int> row counts of a SQLite file, read through a private PDO (never the app connection) */
    public static function sqliteCounts(string $file): array
    {
        $pdo = new \PDO('sqlite:'.$file);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $out = [];
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN) as $t) {
            $out[(string) $t] = (int) $pdo->query('SELECT COUNT(*) FROM "'.str_replace('"', '""', (string) $t).'"')->fetchColumn();
        }

        return $out;
    }

    /** @return list<string> */
    private function tables(string $connection): array
    {
        $names = array_map(static fn (array $t): string => (string) $t['name'], Schema::connection($connection)->getTables());
        $names = array_values(array_filter($names, static fn (string $n): bool => ! str_starts_with($n, 'sqlite_')));
        sort($names);

        return $names;
    }

    /** @return array{kind:string,file:string,path:string,tool:?string}|null */
    private function sqliteSnapshot(string $dir, string $connection): ?array
    {
        $dbPath = (string) config("database.connections.$connection.database");
        if ($dbPath === '' || $dbPath === ':memory:' || str_starts_with($dbPath, 'file::memory:') || DB::connection($connection)->transactionLevel() > 0) {
            return null;
        }
        $target = $dir.DIRECTORY_SEPARATOR.'database.sqlite';
        @unlink($target);
        try {
            DB::connection($connection)->statement('VACUUM INTO '.DB::connection($connection)->getPdo()->quote(str_replace('\\', '/', $target)));
        } catch (\Throwable) {
            return null;
        }

        return is_file($target) ? ['kind' => 'sqlite-file', 'file' => 'database.sqlite', 'path' => $target, 'tool' => 'VACUUM INTO'] : null;
    }

    /** @return array{kind:string,file:string,path:string,tool:?string}|null */
    private function mysqlDump(string $dir, string $connection): ?array
    {
        $bin = $this->find((string) config('backup.mysqldump_path', '') ?: 'mysqldump');
        if ($bin === null) {
            return null;
        }
        $c = config("database.connections.$connection");
        $target = $dir.DIRECTORY_SEPARATOR.'database.sql';
        $cmd = [$bin, '--single-transaction', '--routines', '--triggers', '--no-tablespaces', '--default-character-set=utf8mb4',
            '-h', (string) ($c['host'] ?? '127.0.0.1'), '-P', (string) ($c['port'] ?? 3306), '-u', (string) ($c['username'] ?? ''), (string) $c['database']];
        [$code, $err] = $this->run($cmd, ['MYSQL_PWD' => (string) ($c['password'] ?? '')], $target);
        if ($code !== 0) {
            @unlink($target);
            throw new RuntimeException('mysqldump failed: '.$this->scrub($err, (string) ($c['password'] ?? '')));
        }

        return ['kind' => 'mysql-dump', 'file' => 'database.sql', 'path' => $target, 'tool' => 'mysqldump'];
    }

    /** @return array{kind:string,file:string,path:string,tool:?string}|null */
    private function pgDump(string $dir, string $connection): ?array
    {
        $bin = $this->find((string) config('backup.pg_dump_path', '') ?: 'pg_dump');
        if ($bin === null) {
            return null;
        }
        $c = config("database.connections.$connection");
        $target = $dir.DIRECTORY_SEPARATOR.'database.pgdump';
        $cmd = [$bin, '-Fc', '--no-owner', '-h', (string) ($c['host'] ?? '127.0.0.1'), '-p', (string) ($c['port'] ?? 5432), '-U', (string) ($c['username'] ?? ''), '-f', $target, (string) $c['database']];
        [$code, $err] = $this->run($cmd, ['PGPASSWORD' => (string) ($c['password'] ?? '')], null);
        if ($code !== 0) {
            @unlink($target);
            throw new RuntimeException('pg_dump failed: '.$this->scrub($err, (string) ($c['password'] ?? '')));
        }

        return ['kind' => 'pg-dump', 'file' => 'database.pgdump', 'path' => $target, 'tool' => 'pg_dump'];
    }

    /** @return array{kind:string,file:string,path:string,driver:string,tables:array<string,int>,tool:?string} */
    private function logicalExport(string $dir, string $connection, string $driver): array
    {
        $target = $dir.DIRECTORY_SEPARATOR.'database.jsonl';
        $h = fopen($target, 'wb');
        if ($h === false) {
            throw new RuntimeException('Cannot write the database export.');
        }
        $counts = [];
        try {
            $db = DB::connection($connection);
            fwrite($h, json_encode(['type' => 'meta', 'driver' => $driver, 'created_at' => gmdate('c'), 'version' => 1])."\n");
            foreach ($this->tables($connection) as $table) {
                if (in_array($table, self::SKIP_LOGICAL, true)) {
                    continue;
                }
                $ddl = $driver === 'sqlite' ? $db->table('sqlite_master')->where('type', 'table')->where('name', $table)->value('sql') : null;
                $columns = Schema::connection($connection)->getColumnListing($table);
                fwrite($h, json_encode(['type' => 'table', 'name' => $table, 'columns' => $columns, 'ddl' => $ddl], JSON_UNESCAPED_SLASHES)."\n");
                $n = 0;
                foreach ($db->table($table)->cursor() as $row) {
                    fwrite($h, json_encode(['type' => 'row', 't' => $table, 'd' => $this->encodeRow((array) $row)], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
                    $n++;
                }
                $counts[$table] = $n;
            }
            fwrite($h, json_encode(['type' => 'end', 'tables' => $counts])."\n");
        } finally {
            fclose($h);
        }

        return ['kind' => 'logical-jsonl', 'file' => 'database.jsonl', 'path' => $target, 'driver' => $driver, 'tables' => $counts, 'tool' => 'built-in'];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function encodeRow(array $row): array
    {
        foreach ($row as $k => $v) {
            if (is_resource($v)) {
                $v = stream_get_contents($v);
            }
            if (is_string($v) && ! mb_check_encoding($v, 'UTF-8')) {
                $row[$k] = ['$b64' => base64_encode($v)];
            } else {
                $row[$k] = $v;
            }
        }

        return $row;
    }

    private function find(string $name): ?string
    {
        if ($this->finder !== null) {
            return ($this->finder)($name);
        }
        if (is_file($name)) {
            return $name;
        }

        return (new ExecutableFinder)->find($name);
    }

    /** @param array<int,string> $cmd @param array<string,string> $env @return array{0:int,1:string} */
    private function run(array $cmd, array $env, ?string $stdoutFile): array
    {
        if ($this->runner !== null) {
            return ($this->runner)($cmd, $env, (string) ($stdoutFile ?? ''));
        }
        $p = new Process($cmd, null, $env, null, 3600);
        $out = $stdoutFile !== null ? fopen($stdoutFile, 'wb') : null;
        $p->run($out ? static function (string $type, string $buf) use ($out): void {
            if ($type === Process::OUT) {
                fwrite($out, $buf);
            }
        } : null);
        if ($out) {
            fclose($out);
        }

        return [$p->getExitCode() ?? 1, $p->getErrorOutput()];
    }

    private function scrub(string $text, string $secret): string
    {
        $text = $secret !== '' ? str_replace($secret, '***', $text) : $text;

        return mb_substr($text, 0, 400);
    }
}
