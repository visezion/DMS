<?php

namespace App\Services\SoftwareUsage;

use App\Models\Device;
use App\Models\SoftwareUsage\SoftwareUsageDaily;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stores what the agent reports (docs/SOFTWARE_USAGE.md, contract dms.usage.v1). The values are cumulative totals for the day, so each
 * (PC, day, program path) row is replaced, never added to. Paths are compared case-insensitively through path_key.
 */
final class SoftwareUsageIngestor
{
    public const MAX_REPORTS = 7;
    public const MAX_PROGRAMS = 300;
    public const MAX_DAYS_BACK = 30;
    public const MAX_DAYS_AHEAD = 1;

    /**
     * @param  list<array{day:string,programs:list<array<string,mixed>>}>  $reports  already validated
     * @return int the number of program rows stored or replaced
     */
    public function ingest(Device $device, array $reports): int
    {
        $accepted = 0;
        DB::transaction(function () use ($device, $reports, &$accepted): void {
            foreach ($reports as $report) {
                $day = (string) $report['day'];
                $rows = [];
                foreach ((array) ($report['programs'] ?? []) as $p) {
                    $path = self::clean((string) ($p['path'] ?? ''), 400);
                    $exe = self::clean((string) ($p['exe'] ?? ''), 200);
                    if ($exe === '') {
                        $exe = self::clean(basename(str_replace('\\', '/', $path)), 200);
                    }
                    if ($path === '' || $exe === '') {
                        continue;
                    }
                    $key = SoftwareUsageDaily::pathKey($path);
                    $minutes = max(0, min(1440, (int) ($p['minutes'] ?? 0)));
                    $launches = max(0, min(100000, (int) ($p['launches'] ?? 0)));
                    // The same path twice in one report (different case): keep the larger totals.
                    if (isset($rows[$key])) {
                        $minutes = max($minutes, $rows[$key]['minutes']);
                        $launches = max($launches, $rows[$key]['launches']);
                    }
                    $rows[$key] = [
                        'exe' => $exe, 'path' => $path, 'product' => self::cleanOrNull($p['product'] ?? null, 200),
                        'publisher' => self::cleanOrNull($p['publisher'] ?? null, 200), 'minutes' => $minutes, 'launches' => $launches,
                    ];
                }
                if ($rows === []) {
                    continue;
                }

                // One upsert per report: two reports for the same PC and day at the same moment cannot hit the unique key.
                $now = now();
                $records = [];
                foreach ($rows as $key => $row) {
                    $records[] = $row + [
                        'id' => (string) Str::orderedUuid(), 'tenant_id' => $device->tenant_id, 'device_id' => $device->id, 'day' => $day, 'path_key' => $key, 'updated_at' => $now,
                    ];
                }
                foreach (array_chunk($records, 100) as $chunk) {
                    SoftwareUsageDaily::query()->upsert($chunk, ['device_id', 'day', 'path_key'], ['exe', 'path', 'product', 'publisher', 'minutes', 'launches', 'updated_at']);
                }
                $accepted += count($records);
            }
        });

        return $accepted;
    }

    /** Text without control characters, trimmed and cut to length (no user data beyond what the agent reads from the file). */
    public static function clean(string $value, int $max): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '';

        return mb_substr(trim($value), 0, $max);
    }

    public static function cleanOrNull(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $v = self::clean($value, $max);

        return $v === '' ? null : $v;
    }
}
