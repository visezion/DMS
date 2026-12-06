<?php

namespace App\Services\GroupPolicy;

use App\Integrations\Connectors\Ldap\LdapAdapter;
use App\Integrations\Connectors\SambaAdConnector;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Reads Group Policy from the directory over LDAP with the Samba AD connection's own read account (authenticated users can
 * read GPOs and links), so viewing works on any DMS server. Results are cached for a minute; writes read fresh.
 */
class GpoDirectoryReader
{
    private const CACHE_SECONDS = 60;

    public function __construct(private readonly GroupPolicyAvailability $availability, private readonly LdapAdapter $ldap)
    {
    }

    /** @return list<GpoRecord> sorted by name */
    public function gpos(bool $fresh = false): array
    {
        $rows = $this->cached('gpos', $fresh, function (string $base): array {
            $out = [];
            foreach ($this->ldap->search('CN=Policies,CN=System,'.$base, '(objectClass=groupPolicyContainer)', ['cn', 'displayName', 'flags', 'versionNumber', 'whenCreated', 'whenChanged', 'gPCMachineExtensionNames', 'gPCUserExtensionNames'], 'one') as $e) {
                $guid = GpoRules::normalizeGuid(self::first($e, 'cn'));
                if ($guid === null) {
                    continue;
                }
                $out[] = (new GpoRecord(
                    $guid, (string) ($e['dn'] ?? ''), self::first($e, 'displayname') ?: $guid, (int) self::first($e, 'flags'), (int) self::first($e, 'versionnumber'),
                    self::time(self::first($e, 'whencreated')), self::time(self::first($e, 'whenchanged')),
                    self::first($e, 'gpcmachineextensionnames'), self::first($e, 'gpcuserextensionnames'),
                ))->toArray();
            }
            usort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

            return $out;
        });

        return array_map(fn (array $a) => GpoRecord::fromArray($a), $rows);
    }

    public function gpo(string $guid, bool $fresh = false): ?GpoRecord
    {
        $guid = GpoRules::normalizeGuid($guid);
        foreach ($guid === null ? [] : $this->gpos($fresh) as $gpo) {
            if ($gpo->guid === $guid) {
                return $gpo;
            }
        }

        return null;
    }

    /** The domain root and every OU, parents before children. @return list<GpoContainer> */
    public function containers(bool $fresh = false): array
    {
        $rows = $this->cached('containers', $fresh, function (string $base): array {
            $root = null;
            foreach ($this->ldap->search($base, '(objectClass=*)', ['gPLink', 'gPOptions'], 'base', 1) as $e) {
                $root = $e;
            }
            $out = [['dn' => $base, 'name' => self::domainName($base), 'type' => 'domain', 'gplink' => self::first($root ?? [], 'gplink'), 'block' => ((int) self::first($root ?? [], 'gpoptions') & GpoRules::GPOPTIONS_BLOCK) !== 0, 'depth' => 0]];
            $ous = [];
            foreach ($this->ldap->search($base, '(objectClass=organizationalUnit)', ['ou', 'gPLink', 'gPOptions'], 'sub') as $e) {
                $dn = (string) ($e['dn'] ?? '');
                if ($dn === '') {
                    continue;
                }
                $ous[] = [
                    'dn' => $dn, 'name' => self::first($e, 'ou') ?: self::rdnValue($dn), 'type' => 'ou', 'gplink' => self::first($e, 'gplink'),
                    'block' => ((int) self::first($e, 'gpoptions') & GpoRules::GPOPTIONS_BLOCK) !== 0, 'depth' => self::depth($dn, $base),
                ];
            }
            // Tree order: sort by the path from the root (reversed RDNs), so children follow their parent.
            usort($ous, fn ($a, $b) => strcasecmp(self::treeKey($a['dn'], $base), self::treeKey($b['dn'], $base)));

            return array_merge($out, $ous);
        });

        return array_map(fn (array $a) => GpoContainer::fromArray($a), $rows);
    }

    public function container(string $dn, bool $fresh = false): ?GpoContainer
    {
        foreach ($this->containers($fresh) as $container) {
            if (strcasecmp(GpoRules::squash($container->dn), GpoRules::squash($dn)) === 0) {
                return $container;
            }
        }

        return null;
    }

    /** Every container a GPO is linked to, with the link. @return list<array{container:GpoContainer,link:GpLink}> */
    public function linksOf(string $guid, bool $fresh = false): array
    {
        $out = [];
        foreach ($this->containers($fresh) as $container) {
            if (($link = $container->linkFor($guid)) !== null) {
                $out[] = ['container' => $container, 'link' => $link];
            }
        }

        return $out;
    }

    /** Computer accounts by upper-case host name => the DN of the container they sit in. @return array<string,string> */
    public function computerContainers(bool $fresh = false): array
    {
        return $this->cached('computers', $fresh, function (string $base): array {
            $out = [];
            foreach ($this->ldap->search($base, '(objectClass=computer)', ['cn'], 'sub') as $e) {
                $dn = (string) ($e['dn'] ?? '');
                $name = strtoupper(self::first($e, 'cn') ?: self::rdnValue($dn));
                if ($dn !== '' && $name !== '' && str_contains($dn, ',')) {
                    $out[$name] = substr($dn, strpos($dn, ',') + 1);
                }
            }

            return $out;
        });
    }

    /**
     * Security groups of the domain (for security filtering), sorted by name: name, SID, DN, and whether it is a built-in group
     * (BUILTIN\..., SID S-1-5-32-...), which DMS does not offer as a filter.
     *
     * @return list<array{name:string,sid:string,dn:string,builtin:bool}>
     */
    public function securityGroups(bool $fresh = false): array
    {
        return $this->cached('security_groups', $fresh, function (string $base): array {
            $out = [];
            foreach ($this->ldap->search($base, '(&(objectClass=group)(groupType:1.2.840.113556.1.4.803:=2147483648))', ['samaccountname', 'objectsid'], 'sub') as $e) {
                $sid = GpoRules::sidFromHex(self::first($e, 'objectsid'));
                $name = self::first($e, 'samaccountname');
                if ($sid === null || $name === '') {
                    continue;
                }
                $out[] = ['name' => $name, 'sid' => $sid, 'dn' => (string) ($e['dn'] ?? ''), 'builtin' => ! str_starts_with($sid, 'S-1-5-21-')];
            }
            usort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

            return $out;
        });
    }

    /**
     * WMI filters (msWMI-Som under CN=SOM,CN=WMIPolicy,CN=System), sorted by name.
     *
     * @return list<array{id:string,dn:string,name:string,description:string,queries:list<array{namespace:string,query:string}>,author:string,changed:string}>
     */
    public function wmiFilters(bool $fresh = false): array
    {
        return $this->cached('wmi_filters', $fresh, function (string $base): array {
            $out = [];
            foreach ($this->ldap->search('CN=SOM,CN=WMIPolicy,CN=System,'.$base, '(objectClass=msWMI-Som)', ['mswmi-id', 'mswmi-name', 'mswmi-parm1', 'mswmi-parm2', 'mswmi-author', 'mswmi-changedate'], 'one') as $e) {
                $id = GpoRules::normalizeGuid(self::first($e, 'mswmi-id') ?: self::rdnValue((string) ($e['dn'] ?? '')));
                if ($id === null) {
                    continue;
                }
                $out[] = [
                    'id' => $id, 'dn' => (string) ($e['dn'] ?? ''), 'name' => self::first($e, 'mswmi-name') ?: $id, 'description' => self::first($e, 'mswmi-parm1'),
                    'queries' => GpoWmiFilterFormat::parse(self::first($e, 'mswmi-parm2')), 'author' => self::first($e, 'mswmi-author'), 'changed' => self::first($e, 'mswmi-changedate'),
                ];
            }
            usort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

            return $out;
        });
    }

    /** gPCWQLFilter of every GPO (GUID => the filter value, "[domain;{id};0]"); GPOs without a filter are left out. @return array<string,string> */
    public function wmiLinks(bool $fresh = false): array
    {
        return $this->cached('wmi_links', $fresh, function (string $base): array {
            $out = [];
            foreach ($this->ldap->search('CN=Policies,CN=System,'.$base, '(&(objectClass=groupPolicyContainer)(gPCWQLFilter=*))', ['cn', 'gpcwqlfilter'], 'one') as $e) {
                $guid = GpoRules::normalizeGuid(self::first($e, 'cn'));
                if ($guid !== null && self::first($e, 'gpcwqlfilter') !== '') {
                    $out[$guid] = self::first($e, 'gpcwqlfilter');
                }
            }

            return $out;
        });
    }

    public function forget(): void
    {
        $id = $this->availability->instance()?->id;
        foreach (['gpos', 'containers', 'computers', 'security_groups', 'wmi_filters', 'wmi_links'] as $kind) {
            Cache::forget('gpo.directory.'.$id.'.'.$kind);
        }
    }

    private function cached(string $kind, bool $fresh, callable $read): array
    {
        $context = $this->availability->context();
        $base = $this->availability->baseDn();
        if ($context === null || $base === '') {
            return [];
        }
        $key = 'gpo.directory.'.$this->availability->instance()?->id.'.'.$kind;
        if (! $fresh && is_array($hit = Cache::get($key))) {
            return $hit;
        }
        $this->ldap->open(SambaAdConnector::connectionOptions($context));
        try {
            $rows = $read($base);
        } finally {
            try {
                $this->ldap->close();
            } catch (Throwable) {
            }
        }
        Cache::put($key, $rows, self::CACHE_SECONDS);

        return $rows;
    }

    private static function first(array $entry, string $attr): string
    {
        $v = $entry[$attr] ?? null;

        return is_array($v) ? (string) ($v[0] ?? '') : (string) ($v ?? '');
    }

    private static function time(string $generalized): ?CarbonImmutable
    {
        return preg_match('/^(\d{14})/', $generalized, $m) === 1 ? CarbonImmutable::createFromFormat('YmdHis', $m[1], 'UTC') : null;
    }

    private static function rdnValue(string $dn): string
    {
        return preg_match('/^[^=]+=((?:\\\\.|[^,])*)/', $dn, $m) === 1 ? stripslashes($m[1]) : $dn;
    }

    private static function domainName(string $base): string
    {
        preg_match_all('/DC=([^,]+)/i', $base, $m);

        return $m[1] !== [] ? implode('.', $m[1]) : $base;
    }

    private static function depth(string $dn, string $base): int
    {
        $relative = substr(GpoRules::squash($dn), 0, -strlen(GpoRules::squash($base)) - 1);

        return max(1, count(preg_split('/(?<!\\\\),/', $relative) ?: []));
    }

    private static function treeKey(string $dn, string $base): string
    {
        $relative = substr(GpoRules::squash($dn), 0, -strlen(GpoRules::squash($base)) - 1);

        return implode('/', array_reverse(preg_split('/(?<!\\\\),/', $relative) ?: []));
    }
}
