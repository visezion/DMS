<?php

namespace App\Services\GroupPolicy;

use InvalidArgumentException;

/**
 * The query list of a WMI filter as GPMC stores it in msWMI-Parm2: "<count>;" and then, per query,
 * "<length of language>;<length of namespace>;<length of query>;<language>;<namespace>;<query>;". The language is always WQL.
 */
final class GpoWmiFilterFormat
{
    public const DEFAULT_NAMESPACE = 'root\\CIMv2';

    public const MAX_QUERIES = 10;

    /** @return list<array{namespace:string,query:string}> */
    public static function parse(string $parm2): array
    {
        $out = [];
        if (preg_match('/^(\d+);/', $parm2, $m) !== 1) {
            return [];
        }
        $pos = strlen($m[0]);
        for ($i = 0; $i < min((int) $m[1], self::MAX_QUERIES); $i++) {
            if (preg_match('/\G(\d+);(\d+);(\d+);/', $parm2, $l, 0, $pos) !== 1) {
                break;
            }
            $pos += strlen($l[0]);
            $language = substr($parm2, $pos, (int) $l[1]);
            $pos += (int) $l[1] + 1;
            $namespace = substr($parm2, $pos, (int) $l[2]);
            $pos += (int) $l[2] + 1;
            $query = substr($parm2, $pos, (int) $l[3]);
            $pos += (int) $l[3] + 1;
            if (strcasecmp($language, 'WQL') === 0 && $query !== '') {
                $out[] = ['namespace' => $namespace, 'query' => $query];
            }
        }

        return $out;
    }

    /** @param list<array{namespace:string,query:string}> $queries */
    public static function encode(array $queries): string
    {
        $out = count($queries).';';
        foreach ($queries as $q) {
            $out .= '3;'.strlen($q['namespace']).';'.strlen($q['query']).';WQL;'.$q['namespace'].';'.$q['query'].';';
        }

        return $out;
    }

    /**
     * One query a WMI filter may hold: SELECT ... FROM ..., at most 2000 characters, no line breaks; the namespace is a WMI path
     * such as root\CIMv2.
     *
     * @return array{namespace:string,query:string}
     */
    public static function validateQuery(string $query, string $namespace = self::DEFAULT_NAMESPACE): array
    {
        $query = trim($query);
        $namespace = trim($namespace) === '' ? self::DEFAULT_NAMESPACE : trim($namespace);
        if ($query === '' || strlen($query) > 2000 || preg_match('/[\x00-\x1F\x7F]/', $query) === 1 || preg_match('/^SELECT\s+.+\s+FROM\s+\w+/i', $query) !== 1) {
            throw new InvalidArgumentException('A WMI filter query starts with SELECT ... FROM, for example SELECT * FROM Win32_OperatingSystem WHERE ProductType = 1 (at most 2000 characters, one line).');
        }
        if (preg_match('/^root(\\\\[A-Za-z0-9_]+){0,5}$/i', $namespace) !== 1) {
            throw new InvalidArgumentException('The WMI namespace must look like root\\CIMv2.');
        }

        return ['namespace' => $namespace, 'query' => $query];
    }
}
