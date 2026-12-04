<?php

namespace App\Services\GroupPolicy;

/**
 * The gPLink attribute of a container: "[LDAP://cn={GUID},cn=policies,cn=system,DC=…;options]…". Windows (GPMC) puts a new
 * link at the front and applies the string from the end, so the LAST entry is link order 1 (highest precedence).
 */
final class GpLinkParser
{
    /** @return list<GpLink> ordered by link order (1 first) */
    public static function parse(?string $gpLink): array
    {
        if ($gpLink === null || trim($gpLink) === '') {
            return [];
        }
        preg_match_all('/\[LDAP:\/\/([^;\]]+);(\d+)\]/i', $gpLink, $matches, PREG_SET_ORDER);
        $count = count($matches);
        $links = [];
        foreach ($matches as $i => $m) {
            $dn = trim($m[1]);
            $guid = preg_match('/^cn=(\{[0-9A-F-]{36}\})/i', $dn, $g) === 1 ? GpoRules::normalizeGuid($g[1]) : null;
            $links[] = new GpLink($dn, $guid, (int) $m[2], $count - $i);
        }
        usort($links, fn (GpLink $a, GpLink $b) => $a->order <=> $b->order);

        return $links;
    }

    /** @param list<GpLink> $links in link order (1 first) */
    public static function encode(array $links): string
    {
        $out = '';
        foreach (array_reverse(array_values($links)) as $link) {
            $out .= '[LDAP://'.$link->gpoDn.';'.$link->options.']';
        }

        return $out;
    }
}
