<?php

namespace App\Support;

/** Plain words for the source keys an assistant answer cites ("fleet:counts" is "Fleet counts"). */
final class CitationLabel
{
    /** @var array<string,string> */
    public const KEYS = [
        'fleet:counts' => 'Fleet counts',
        'fleet:top_risky_devices' => 'Riskiest devices',
        'fleet:question_matches' => 'Devices matching the question',
        'risk:latest' => 'Latest risk scores',
        'health:latest' => 'Latest health scores',
        'protection:fleet' => 'Protection of all devices',
    ];

    /** @var array<string,string> the label for a key of the form "kind:id" or "kind:device:id" */
    public const KINDS = [
        'device' => 'This device',
        'group' => 'This group',
        'package' => 'This package',
        'finding' => 'This finding',
        'protection' => 'Protection of this device',
    ];

    public static function words(string $key): string
    {
        if (isset(self::KEYS[$key])) {
            return self::KEYS[$key];
        }
        $kind = explode(':', $key, 2)[0];

        return self::KINDS[$kind] ?? $key;
    }

    /**
     * @param  array<int,mixed>  $keys
     * @return list<string> the distinct labels
     */
    public static function labels(array $keys): array
    {
        return array_values(array_unique(array_map(fn ($k): string => self::words((string) $k), $keys)));
    }
}
