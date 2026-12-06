<?php

namespace App\Services\GroupPolicy;

/**
 * Reads "samba-tool gpo show <guid>": "key : value" lines, then "Policies :" followed by a JSON list of registry settings
 * (the same shape "samba-tool gpo load" takes). Format pinned by tests/Fixtures/gpo/show-*.txt captured from a Samba 4.19 DC.
 */
final class GpoShowParser
{
    /** @return array{header:array<string,string>,entries:list<GpoRegistryEntry>} */
    public static function parse(string $stdout): array
    {
        $header = [];
        $entries = [];
        $pos = strpos($stdout, "\nPolicies");
        $head = $pos === false ? $stdout : substr($stdout, 0, $pos);
        foreach (preg_split('/\R/', $head) ?: [] as $line) {
            if (preg_match('/^([A-Za-z][A-Za-z ]*?)\s*:\s*(.*)$/', $line, $m) === 1) {
                $header[strtolower(trim($m[1]))] = trim($m[2]);
            }
        }
        if ($pos !== false) {
            $rest = substr($stdout, $pos);
            $start = strpos($rest, '[');
            if ($start !== false) {
                $decoded = json_decode(trim(substr($rest, $start)), true);
                foreach (is_array($decoded) ? $decoded : [] as $row) {
                    if (is_array($row) && isset($row['keyname'], $row['valuename'], $row['class'])) {
                        $entries[] = GpoRegistryEntry::fromArray($row);
                    }
                }
            }
        }

        return ['header' => $header, 'entries' => $entries];
    }
}
