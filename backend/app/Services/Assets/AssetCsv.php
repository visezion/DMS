<?php

namespace App\Services\Assets;

use App\Models\Assets\Asset;
use App\Models\User;

/**
 * CSV import and export of the asset register. Import is two-step in the UI (preview, then apply). Rows are matched by
 * asset tag, else by serial number; unknown columns are ignored; spreadsheet-formula prefixes are neutralised on export.
 */
class AssetCsv
{
    public const COLUMNS = [
        'asset_tag', 'name', 'kind', 'manufacturer', 'model', 'serial_number', 'status', 'condition', 'assigned_to',
        'site', 'building', 'room', 'supplier', 'purchase_date', 'purchase_cost', 'currency', 'invoice_ref',
        'warranty_end', 'warranty_provider', 'notes',
    ];

    public const MAX_ROWS = 5000;

    public function __construct(private readonly AssetRegistry $registry)
    {
    }

    /** @return resource */
    public function export(): mixed
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, self::COLUMNS);
        foreach (Asset::query()->orderBy('asset_tag')->cursor() as $a) {
            $row = [];
            foreach (self::COLUMNS as $col) {
                $value = match ($col) {
                    'assigned_to' => $a->assigned_label,
                    'purchase_date', 'warranty_end' => $a->{$col}?->toDateString(),
                    default => $a->{$col},
                };
                $row[] = $this->safeCell($value);
            }
            fputcsv($out, $row);
        }
        rewind($out);

        return $out;
    }

    /**
     * @return array{rows:array<int,array<string,mixed>>,errors:array<int,string>}
     */
    public function parse(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $csv);
        rewind($stream);
        $header = fgetcsv($stream);
        $errors = [];
        if (! is_array($header)) {
            return ['rows' => [], 'errors' => ['The file is empty.']];
        }
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), $header);
        if (! in_array('asset_tag', $header, true) && ! in_array('serial_number', $header, true) && ! in_array('name', $header, true)) {
            return ['rows' => [], 'errors' => ['The first row must contain column names, at least one of: asset_tag, serial_number, name.']];
        }
        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($stream)) !== false) {
            $line++;
            if ($cells === [null] || count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                $errors[] = 'Only the first '.self::MAX_ROWS.' rows are read.';
                break;
            }
            $row = [];
            foreach ($header as $i => $col) {
                if (in_array($col, self::COLUMNS, true)) {
                    $row[$col] = trim((string) ($cells[$i] ?? ''));
                }
            }
            $row = $this->normalise($row);
            if ($row['__error'] ?? null) {
                // Every bad value of the row is listed (a bad kind and a bad cost both), not only the first one.
                foreach ((array) ($row['__errors'] ?? [$row['__error']]) as $problem) {
                    $errors[] = "Line {$line}: ".$problem;
                }
                continue;
            }
            $existing = $this->match($row);
            $row['__action'] = $existing ? 'update' : 'create';
            $row['__line'] = $line;
            $row['__changes'] = $existing ? $this->changes($existing, $row) : [];
            $rows[] = $row;
        }
        fclose($stream);

        return ['rows' => $rows, 'errors' => $errors];
    }

    /**
     * @param  array<int,array<string,mixed>>  $rows  result of parse()
     * @return array{created:int,updated:int}
     */
    public function apply(array $rows, ?User $actor): array
    {
        $created = $updated = 0;
        foreach ($rows as $row) {
            $assignedTo = $row['assigned_to'] ?? null;
            $data = array_diff_key($row, ['assigned_to' => 1, '__action' => 1, '__line' => 1, '__error' => 1, '__errors' => 1, '__changes' => 1]);
            $existing = $this->match($row);
            if ($existing) {
                $this->registry->update($existing, array_filter($data, fn ($v, $k) => $k !== 'asset_tag' && $v !== null, ARRAY_FILTER_USE_BOTH), $actor);
                if ($assignedTo !== null) {
                    $this->registry->assign($existing, null, $assignedTo, $actor);
                }
                $updated++;
            } else {
                $asset = $this->registry->create($data + ($assignedTo !== null ? ['assigned_label' => $assignedTo] : []), $actor);
                if ($assignedTo !== null && $asset->status === 'in_stock') {
                    $asset->update(['status' => 'deployed']);
                }
                $created++;
            }
        }

        return compact('created', 'updated');
    }

    /** @param array<string,mixed> $row */
    private function match(array $row): ?Asset
    {
        if (! empty($row['asset_tag'])) {
            $a = Asset::query()->where('asset_tag', $row['asset_tag'])->first();
            if ($a) {
                return $a;
            }
        }
        if (! empty($row['serial_number'])) {
            return Asset::query()->where('serial_number', $row['serial_number'])->first();
        }

        return null;
    }

    /**
     * @param  array<string,string>  $row
     * @return array<string,mixed>
     */
    private function normalise(array $row): array
    {
        $out = [];
        foreach ($row as $k => $v) {
            $out[$k] = $v === '' ? null : mb_substr($v, 0, $k === 'notes' ? 2000 : 190);
        }
        if (empty($out['asset_tag']) && empty($out['serial_number']) && empty($out['name'])) {
            return ['__error' => 'needs an asset tag, serial number or name.'];
        }
        if (isset($out['asset_tag']) && ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,63}$/', $out['asset_tag'])) {
            return ['__error' => 'asset tag may only contain letters, digits and . _ / -'];
        }
        if (isset($out['kind'])) {
            $kind = strtolower($out['kind']);
            $out['kind'] = $kind;
        }
        // A kind that does not exist was turned into "other" silently (GUI test): it is reported like a bad status now.
        // All bad values of the row are collected so one fix-and-retry round is enough.
        $problems = [];
        foreach (['kind' => Asset::KINDS, 'status' => Asset::STATUSES, 'condition' => Asset::CONDITIONS] as $field => $allowed) {
            if (isset($out[$field])) {
                $val = strtolower(str_replace([' ', '-'], '_', $out[$field]));
                if (! isset($allowed[$val])) {
                    $problems[] = "unknown {$field} '{$out[$field]}'.";

                    continue;
                }
                $out[$field] = $val;
            }
        }
        foreach (['purchase_date', 'warranty_end'] as $field) {
            if (isset($out[$field])) {
                try {
                    $out[$field] = \Illuminate\Support\Carbon::parse($out[$field])->toDateString();
                } catch (\Throwable) {
                    $problems[] = "{$field} is not a date.";
                    unset($out[$field]);
                }
            }
        }
        if (isset($out['purchase_date'], $out['warranty_end']) && $out['warranty_end'] < $out['purchase_date']) {
            $problems[] = 'the warranty cannot end before the purchase date.';
        }
        if (isset($out['purchase_cost'])) {
            $clean = str_replace([',', ' '], '', $out['purchase_cost']);
            if (! is_numeric($clean) || (float) $clean < 0) {
                $problems[] = 'purchase_cost is not a number.';
            } else {
                $out['purchase_cost'] = $clean;
            }
        }
        if ($problems !== []) {
            return ['__error' => $problems[0], '__errors' => $problems];
        }

        return $out;
    }

    /**
     * What an update row would change on the matched asset: field => [old, new]. Empty cells keep the stored value, so they are not changes.
     *
     * @param  array<string,mixed>  $row
     * @return array<string,array{0:?string,1:string}>
     */
    private function changes(Asset $asset, array $row): array
    {
        $changes = [];
        foreach (self::COLUMNS as $col) {
            if ($col === 'asset_tag' || ! isset($row[$col])) {
                continue;
            }
            $old = match ($col) {
                'assigned_to' => $asset->assigned_label,
                'purchase_date', 'warranty_end' => $asset->{$col}?->toDateString(),
                default => $asset->{$col},
            };
            $new = (string) $row[$col];
            $same = $col === 'purchase_cost' && $old !== null && is_numeric((string) $old)
                ? (float) $old === (float) $new
                : (string) $old === $new;
            if (! $same) {
                $changes[$col] = [$old === null || $old === '' ? null : (string) $old, $new];
            }
        }

        return $changes;
    }

    private function safeCell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
