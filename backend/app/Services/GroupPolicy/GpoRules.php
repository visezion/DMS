<?php

namespace App\Services\GroupPolicy;

/** Fixed rules of the Group Policy module: identifiers, flag bits and what DMS never changes. */
final class GpoRules
{
    public const DEFAULT_DOMAIN_POLICY = '{31B2F340-016D-11D2-945F-00C04FB984F9}';
    public const DEFAULT_DC_POLICY = '{6AC1786C-016F-11D2-945F-00C04FB984F9}';

    /** groupPolicyContainer "flags": bit 1 turns the user part off, bit 2 the computer part. */
    public const FLAG_USER_DISABLED = 1;
    public const FLAG_COMPUTER_DISABLED = 2;

    /** Container gPOptions: 1 blocks inheritance from parent containers. */
    public const GPOPTIONS_BLOCK = 1;

    /** gPLink options per link: 1 = link disabled, 2 = enforced (no override). */
    public const LINK_DISABLED = 1;
    public const LINK_ENFORCED = 2;

    private const GUID = '/^\{[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}\}$/';

    /** The GUID in canonical form ({UPPERCASE}), or null when it is not a GPO GUID. */
    public static function normalizeGuid(?string $guid): ?string
    {
        $guid = strtoupper(trim((string) $guid));
        if ($guid !== '' && $guid[0] !== '{') {
            $guid = '{'.$guid.'}';
        }

        return preg_match(self::GUID, $guid) === 1 ? $guid : null;
    }

    /** The two built-in GPOs are read-only in DMS: no delete, rename, status or settings change. */
    public static function isProtected(string $guid): bool
    {
        return in_array(self::normalizeGuid($guid), [self::DEFAULT_DOMAIN_POLICY, self::DEFAULT_DC_POLICY], true);
    }

    public static function isDomainControllersOu(string $dn, string $baseDn): bool
    {
        return strcasecmp(self::squash($dn), self::squash('OU=Domain Controllers,'.$baseDn)) === 0;
    }

    public static function isDomainRoot(string $dn, string $baseDn): bool
    {
        return strcasecmp(self::squash($dn), self::squash($baseDn)) === 0;
    }

    /** A binary SID given as hex (how the LDAP adapter returns objectSid) as text, S-1-5-21-…; null when it is not a SID. */
    public static function sidFromHex(string $hex): ?string
    {
        $bin = ctype_xdigit($hex) && strlen($hex) % 2 === 0 ? (string) hex2bin($hex) : '';
        if (strlen($bin) < 8 || ord($bin[0]) !== 1) {
            return null;
        }
        $count = ord($bin[1]);
        if ($count > 15 || strlen($bin) !== 8 + 4 * $count) {
            return null;
        }
        $authority = 0;
        for ($i = 2; $i < 8; $i++) {
            $authority = ($authority << 8) | ord($bin[$i]);
        }
        $sid = 'S-1-'.$authority;
        for ($i = 0; $i < $count; $i++) {
            $sid .= '-'.unpack('V', substr($bin, 8 + 4 * $i, 4))[1];
        }

        return $sid;
    }

    /** DN compared without spaces around separators. */
    public static function squash(string $dn): string
    {
        return (string) preg_replace('/\s*([,=])\s*/', '$1', trim($dn));
    }
}
