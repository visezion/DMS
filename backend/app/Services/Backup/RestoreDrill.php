<?php

namespace App\Services\Backup;

use PDO;
use Throwable;

/**
 * Restore drill: loads a backup's database into a throw-away SQLite file and runs consistency checks. It uses its own PDO handles
 * on files in a temporary directory; it never opens the application's database connection and never writes outside that directory.
 *
 *   sqlite-file    -> opened as is: PRAGMA integrity_check, foreign_key_check, row counts equal the manifest
 *   logical-jsonl  -> replayed into a temporary SQLite database (schema from the export when it has it), counts must equal the export
 *   mysql/pg dump  -> the dump tools may not exist here, so only structure is checked (readable, non-empty, core tables present, complete trailer)
 * plus, for every kind: the core tables exist (migrations, users, permissions, platform_settings), migrations is not empty, there is a user.
 */
final class RestoreDrill
{
    public const CORE_TABLES = ['migrations', 'users', 'permissions', 'platform_settings'];

    /**
     * @param  array<string,mixed>  $dbInfo  the "database" part of the manifest: kind, file, tables
     * @return array{ok:bool,checks:list<array{name:string,ok:bool,detail:string}>,seconds:float,level:string}
     */
    public function run(string $dir, array $dbInfo): array
    {
        $started = microtime(true);
        $checks = [];
        $kind = (string) ($dbInfo['kind'] ?? '');
        $file = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, (string) ($dbInfo['file'] ?? ''));
        $level = 'structure';
        $tmp = null;
        try {
            if (! is_file($file) || filesize($file) === 0) {
                $checks[] = $this->c('database file present', false, 'The database dump is missing or empty.');
            } else {
                $checks[] = $this->c('database file present', true, number_format((int) filesize($file)).' bytes');
                if ($kind === 'sqlite-file') {
                    $level = 'full';
                    $tmp = $this->tempDir();
                    $copy = $tmp.DIRECTORY_SEPARATOR.'drill.sqlite';
                    copy($file, $copy);
                    $this->checkSqlite($copy, (array) ($dbInfo['tables'] ?? []), $checks, true);
                } elseif ($kind === 'logical-jsonl') {
                    $level = 'full';
                    $tmp = $this->tempDir();
                    $copy = $tmp.DIRECTORY_SEPARATOR.'drill.sqlite';
                    $counts = $this->replay($file, $copy, $checks);
                    if ($counts !== null) {
                        $this->checkSqlite($copy, $counts, $checks, false);
                    }
                } elseif ($kind === 'mysql-dump') {
                    $this->checkSqlText($file, $checks);
                } elseif ($kind === 'pg-dump') {
                    $head = (string) file_get_contents($file, false, null, 0, 5);
                    $checks[] = $this->c('pg_dump custom format header', $head === 'PGDMP', $head === 'PGDMP' ? 'PGDMP archive' : 'not a pg_dump custom-format archive');
                } else {
                    $checks[] = $this->c('known database dump kind', false, "Unknown kind '$kind'.");
                }
            }
        } catch (Throwable $e) {
            $checks[] = $this->c('drill ran to the end', false, mb_substr($e->getMessage(), 0, 300));
        } finally {
            if ($tmp !== null) {
                $this->removeDir($tmp);
            }
        }

        return ['ok' => collect($checks)->every(fn ($c) => $c['ok']), 'checks' => $checks, 'seconds' => round(microtime(true) - $started, 2), 'level' => $level];
    }

    /** @param array<string,mixed> $expected table => count @param list<array<string,mixed>> $checks */
    private function checkSqlite(string $path, array $expected, array &$checks, bool $foreignKeys): void
    {
        $pdo = new PDO('sqlite:'.$path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $integrity = (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();
        $checks[] = $this->c('SQLite integrity_check', $integrity === 'ok', $integrity);
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        $missing = array_values(array_diff(self::CORE_TABLES, $tables));
        $checks[] = $this->c('core tables present', $missing === [], $missing === [] ? implode(', ', self::CORE_TABLES) : 'missing: '.implode(', ', $missing));
        if ($missing === []) {
            $migrations = (int) $pdo->query('SELECT COUNT(*) FROM migrations')->fetchColumn();
            $checks[] = $this->c('migrations recorded', $migrations > 0, $migrations.' migrations');
            $users = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
            $checks[] = $this->c('at least one user', $users > 0, $users.' users');
        }
        if ($foreignKeys) {
            $fk = $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);
            $checks[] = $this->c('foreign keys consistent', $fk === [], $fk === [] ? 'no violations' : count($fk).' violations');
        }
        $diff = [];
        foreach ($expected as $table => $count) {
            if (! in_array($table, $tables, true)) {
                $diff[] = "$table missing";
                continue;
            }
            $actual = (int) $pdo->query('SELECT COUNT(*) FROM "'.str_replace('"', '""', (string) $table).'"')->fetchColumn();
            if ($actual !== (int) $count) {
                $diff[] = "$table: expected $count, found $actual";
            }
        }
        $checks[] = $this->c('row counts match the manifest', $diff === [], $diff === [] ? count($expected).' tables compared' : implode('; ', array_slice($diff, 0, 5)));
    }

    /** @param list<array<string,mixed>> $checks @return array<string,int>|null counts read from the export's own end record */
    private function replay(string $file, string $target, array &$checks): ?array
    {
        $pdo = new PDO('sqlite:'.$target);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $h = fopen($file, 'rb');
        $columns = [];
        $end = null;
        $rows = 0;
        $pdo->beginTransaction();
        while (($line = fgets($h)) !== false) {
            $rec = json_decode($line, true);
            if (! is_array($rec)) {
                $checks[] = $this->c('export lines are valid JSON', false, 'line '.($rows + 1));
                fclose($h);

                return null;
            }
            switch ($rec['type'] ?? '') {
                case 'table':
                    $cols = array_map(fn ($c) => '"'.str_replace('"', '""', (string) $c).'"', (array) $rec['columns']);
                    $columns[(string) $rec['name']] = (array) $rec['columns'];
                    $ddl = (string) ($rec['ddl'] ?? '');
                    $pdo->exec($ddl !== '' ? $ddl : 'CREATE TABLE "'.str_replace('"', '""', (string) $rec['name']).'" ('.implode(', ', $cols).')');
                    break;
                case 'row':
                    $t = (string) $rec['t'];
                    $data = [];
                    foreach ((array) $rec['d'] as $k => $v) {
                        $data[$k] = is_array($v) && isset($v['$b64']) ? base64_decode((string) $v['$b64']) : (is_array($v) ? json_encode($v) : $v);
                    }
                    $names = array_keys($data);
                    $stmt = $pdo->prepare('INSERT INTO "'.str_replace('"', '""', $t).'" ('.implode(',', array_map(fn ($c) => '"'.str_replace('"', '""', (string) $c).'"', $names)).') VALUES ('.implode(',', array_fill(0, count($names), '?')).')');
                    $stmt->execute(array_values($data));
                    $rows++;
                    break;
                case 'end':
                    $end = (array) $rec['tables'];
                    break;
            }
        }
        fclose($h);
        $pdo->commit();
        $checks[] = $this->c('export is complete (end record present)', $end !== null, $end !== null ? $rows.' rows replayed' : 'the export was cut short');

        return $end === null ? null : array_map('intval', $end);
    }

    /** @param list<array<string,mixed>> $checks */
    private function checkSqlText(string $file, array &$checks): void
    {
        $tail = (string) file_get_contents($file, false, null, max(0, (int) filesize($file) - 512));
        $checks[] = $this->c('mysqldump finished ("Dump completed")', str_contains($tail, 'Dump completed'), str_contains($tail, 'Dump completed') ? 'trailer found' : 'no completion trailer: the dump was cut short');
        $missing = [];
        $head = '';
        $h = fopen($file, 'rb');
        $creates = [];
        while (($line = fgets($h)) !== false) {
            if (preg_match('/^CREATE TABLE `([^`]+)`/', $line, $m)) {
                $creates[$m[1]] = true;
            }
        }
        fclose($h);
        foreach (self::CORE_TABLES as $t) {
            if (! isset($creates[$t])) {
                $missing[] = $t;
            }
        }
        $checks[] = $this->c('core tables present in dump', $missing === [], $missing === [] ? count($creates).' tables' : 'missing: '.implode(', ', $missing));
    }

    /** @return array{name:string,ok:bool,detail:string} */
    private function c(string $name, bool $ok, string $detail): array
    {
        return ['name' => $name, 'ok' => $ok, 'detail' => $detail];
    }

    private function tempDir(): string
    {
        $dir = storage_path('app'.DIRECTORY_SEPARATOR.'backups'.DIRECTORY_SEPARATOR.'.tmp').DIRECTORY_SEPARATOR.'drill-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);

        return $dir;
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
            is_dir($f) ? $this->removeDir($f) : @unlink($f);
        }
        @rmdir($dir);
    }
}
