<?php

namespace App\Services\Network;

use App\Models\Network\NetworkOui;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * MAC address to vendor name. DMS does NOT ship the IEEE registry: its redistribution terms were not verified, so the administrator downloads the
 * public list from the IEEE (https://standards-oui.ieee.org/oui/oui.csv or oui.txt) and imports it here. Without the import the vendor is simply unknown.
 * Both file formats are understood. Only assigned 24-bit prefixes (MA-L) are used.
 */
class OuiRegistry
{
    /** @var array<string,?string> */
    private array $memo = [];

    public function count(): int
    {
        return NetworkOui::query()->count();
    }

    public function lookup(?string $mac): ?string
    {
        $hex = strtoupper((string) preg_replace('/[^0-9A-Fa-f]/', '', (string) $mac));
        if (strlen($hex) < 6) {
            return null;
        }
        $prefix = substr($hex, 0, 6);
        if (! array_key_exists($prefix, $this->memo)) {
            $this->memo[$prefix] = NetworkOui::query()->whereKey($prefix)->value('vendor');
        }

        return $this->memo[$prefix];
    }

    /**
     * Replaces the stored list with the one in $text (csv or the IEEE oui.txt).
     *
     * @return int the number of prefixes stored
     */
    public function import(string $text): int
    {
        $rows = $this->parse($text);
        if ($rows === []) {
            throw new InvalidArgumentException('No vendor entries were found. Use the IEEE oui.csv or oui.txt file.');
        }

        DB::transaction(function () use ($rows): void {
            NetworkOui::query()->delete();
            foreach (array_chunk($rows, 400, true) as $chunk) {
                $insert = [];
                foreach ($chunk as $prefix => $vendor) {
                    $insert[] = ['prefix' => $prefix, 'vendor' => $vendor];
                }
                NetworkOui::query()->insert($insert);
            }
        });
        $this->memo = [];

        return count($rows);
    }

    /**
     * @return array<string,string> prefix => vendor
     */
    public function parse(string $text): array
    {
        $rows = [];
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $line) {
            // IEEE oui.txt: "28-6F-B9   (hex)\t\tNokia Shanghai Bell Co., Ltd."
            if (preg_match('/^\s*([0-9A-Fa-f]{2})-([0-9A-Fa-f]{2})-([0-9A-Fa-f]{2})\s+\(hex\)\s+(.+?)\s*$/', $line, $m) === 1) {
                $rows[strtoupper($m[1].$m[2].$m[3])] = mb_substr($m[4], 0, 190);

                continue;
            }
            // IEEE oui.csv: "MA-L,286FB9,Nokia Shanghai Bell Co., Ltd.,address..." (fields quoted when they contain a comma)
            if (str_starts_with($line, 'MA-L,')) {
                $f = str_getcsv($line, ',', '"', '\\');
                if (isset($f[1], $f[2]) && preg_match('/^[0-9A-Fa-f]{6}$/', $f[1]) === 1 && trim($f[2]) !== '') {
                    $rows[strtoupper($f[1])] = mb_substr(trim($f[2]), 0, 190);
                }
            }
        }

        return $rows;
    }
}
