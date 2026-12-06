<?php

namespace App\Services\GroupPolicy;

use App\Models\GroupPolicy\GpoChange;
use App\Services\GroupPolicy\SambaTool\SambaToolCommands;
use App\Services\GroupPolicy\SambaTool\SambaToolRunner;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Who a GPO applies to, beyond where it is linked.
 *
 * Security filtering: the "Apply Group Policy" right on the GPO's directory object. Windows applies a GPO to a computer or user
 * only when its token holds that right. By default Authenticated Users have it; filtering to groups adds the read and apply
 * rules for those groups and removes the apply rule (never the read rule) of Authenticated Users, so computers can still read
 * the GPO (MS16-072). Changes go through samba-tool dsacl with rules DMS builds itself. The SYSVOL folder permissions are not
 * changed (they keep read access for Authenticated Users); Windows decides with the directory object's rules.
 *
 * WMI filters: msWMI-Som objects with WQL queries; a GPO points at one in gPCWQLFilter ("[domain;{id};0]"). The PC evaluates
 * the queries and skips the GPO when they return nothing.
 *
 * Built-in GPOs are never changed. Every change is recorded like any GPO change (history, audit).
 */
class GpoFilters
{
    public const APPLY_RIGHT = 'edacfd8f-ffb3-11d1-b41d-00a0c968f939';

    public const AUTHENTICATED_USERS = 'S-1-5-11';

    /**
     * SDDL aliases the domain controller prints instead of the SID of well-known domain groups (Domain Users is "DU", Domain
     * Computers "DC", ...): alias => relative identifier inside the domain.
     */
    public const DOMAIN_ALIASES = ['DA' => 512, 'DU' => 513, 'DG' => 514, 'DC' => 515, 'DD' => 516, 'CA' => 517, 'SA' => 518, 'EA' => 519, 'PA' => 520, 'RO' => 521];

    public function __construct(
        private readonly GroupPolicyAvailability $availability,
        private readonly GpoDirectoryReader $reader,
        private readonly SambaToolRunner $runner,
        private readonly GpoLdapWriter $writer,
        private readonly GpoService $service,
    ) {
    }

    /**
     * The trustees with the apply right now.
     *
     * @return array{apply:list<array{sid:string,name:string}>,authenticated_users:bool,sddl:string}
     */
    public function securityFilter(string $guid): array
    {
        $gpo = $this->reader->gpo($guid, true) ?? throw new RuntimeException('That GPO was not found in the directory.');
        $sddl = $this->readSddl($gpo->dn);
        $names = $this->sidNames();
        $parsed = self::parse($sddl, $this->domainSid());
        $apply = [];
        foreach (array_keys($parsed['apply']) as $sid) {
            $apply[] = ['sid' => $sid, 'name' => $names[$sid] ?? $sid];
        }

        return ['apply' => $apply, 'authenticated_users' => isset($parsed['apply'][self::AUTHENTICATED_USERS]), 'sddl' => $sddl];
    }

    /**
     * Makes the apply right equal to $sids (domain group SIDs, or AUTHENTICATED_USERS for everyone). At least one is needed.
     *
     * @param  list<string>  $sids
     */
    public function setSecurityFilter(string $guid, array $sids, ?int $actor): GpoChange
    {
        $gpo = $this->service->editableGpo($guid);
        $sids = array_values(array_unique(array_map('strtoupper', array_map('trim', $sids))));
        if ($sids === []) {
            throw new InvalidArgumentException('Choose at least one group (or Authenticated Users). A GPO without anyone to apply to does nothing.');
        }
        $groups = collect($this->reader->securityGroups(true))->keyBy('sid');
        foreach ($sids as $sid) {
            if ($sid !== self::AUTHENTICATED_USERS && (! isset($groups[$sid]) || $groups[$sid]['builtin'])) {
                throw new InvalidArgumentException('Only security groups of this domain (or Authenticated Users) can be used for security filtering.');
            }
        }

        return $this->service->record('security_filter', 'gpo', $gpo->guid, null, $gpo->name, $actor, fn () => ['apply' => array_keys(self::parse($this->readSddl($gpo->dn), $this->domainSid())['apply'])], function (GpoChange $change) use ($gpo, $sids) {
            $base = $this->availability->baseDn();
            $domainSid = $this->domainSid();
            $current = self::parse($this->readSddl($gpo->dn), $domainSid);
            $commands = [];
            foreach ($sids as $sid) {
                if (! isset($current['apply'][$sid])) {
                    $sddl = $sid === self::AUTHENTICATED_USERS ? self::applyAce('AU') : self::readAce($sid).self::applyAce($sid);
                    $this->runner->run($this->availability->target(), $c = SambaToolCommands::gpoFilterAcl('set', $gpo->dn, $base, $sddl));
                    $commands[] = $c->summary();
                }
            }
            foreach ($current['apply'] as $sid => $aces) {
                if (in_array($sid, $sids, true)) {
                    continue;
                }
                // The exact rules as the DC prints them; the read rule is only removed when it is the one DMS adds (never for AU).
                $remove = array_filter($aces, fn ($ace) => self::isApplyAce($ace));
                if ($sid !== self::AUTHENTICATED_USERS) {
                    // The DC may print the group as an alias (DU, DC, ...): compare the trustee as resolved, the rights as DMS adds them.
                    $remove = array_merge($remove, array_filter($current['read'][$sid] ?? [], fn ($ace) => preg_match('/^\(A;CI;LCRPLORC;;;[A-Z0-9-]+\)$/i', $ace) === 1));
                }
                if ($remove !== []) {
                    $this->runner->run($this->availability->target(), $c = SambaToolCommands::gpoFilterAcl('delete', $gpo->dn, $base, implode('', $remove)));
                    $commands[] = $c->summary();
                }
            }
            $change->command = $commands;
            $after = array_keys(self::parse($this->readSddl($gpo->dn), $domainSid)['apply']);
            sort($after);
            $wanted = $sids;
            sort($wanted);
            if ($after !== $wanted) {
                throw new RuntimeException('The domain controller did not keep the security filtering as asked (it now applies to '.implode(', ', $after).'). Check the GPO in GPMC.');
            }

            return ['apply' => $after];
        });
    }

    /** @return list<array<string,mixed>> */
    public function wmiFilters(): array
    {
        $links = $this->reader->wmiLinks(true);
        $out = [];
        foreach ($this->reader->wmiFilters(true) as $filter) {
            $filter['used_by'] = array_keys(array_filter($links, fn ($value) => self::linkedId($value) === $filter['id']));
            $out[] = $filter;
        }

        return $out;
    }

    /**
     * @param  list<array{namespace?:string,query:string}>  $queries
     * @return array{id:string,name:string}
     */
    public function createWmiFilter(string $name, string $description, array $queries, ?int $actor): array
    {
        $this->service->requireManagement();
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 200 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new InvalidArgumentException('Give the WMI filter a name (at most 200 characters).');
        }
        $clean = [];
        foreach ($queries as $q) {
            if (trim((string) ($q['query'] ?? '')) !== '') {
                $clean[] = GpoWmiFilterFormat::validateQuery((string) $q['query'], (string) ($q['namespace'] ?? GpoWmiFilterFormat::DEFAULT_NAMESPACE));
            }
        }
        if ($clean === [] || count($clean) > GpoWmiFilterFormat::MAX_QUERIES) {
            throw new InvalidArgumentException('A WMI filter needs 1 to '.GpoWmiFilterFormat::MAX_QUERIES.' queries.');
        }
        foreach ($this->reader->wmiFilters(true) as $existing) {
            if (strcasecmp($existing['name'], $name) === 0) {
                throw new InvalidArgumentException('A WMI filter with that name already exists.');
            }
        }
        $id = '{'.strtoupper((string) Str::uuid()).'}';
        $dn = 'CN='.$id.',CN=SOM,CN=WMIPolicy,CN=System,'.$this->availability->baseDn();
        $stamp = now('UTC')->format('YmdHis').'.000000-000';
        $this->service->record('wmi_filter_create', 'gpo', null, $dn, $name, $actor, fn () => null, function (GpoChange $change) use ($dn, $id, $name, $description, $clean, $stamp) {
            $this->writer->addWmiFilter($dn, array_filter([
                'objectClass' => 'msWMI-Som', 'msWMI-ID' => $id, 'msWMI-Name' => $name, 'msWMI-Parm1' => mb_substr(trim($description), 0, 1000),
                'msWMI-Parm2' => GpoWmiFilterFormat::encode($clean), 'msWMI-Author' => 'DMS', 'msWMI-ChangeDate' => $stamp, 'msWMI-CreationDate' => $stamp,
                'instanceType' => '4', 'showInAdvancedViewOnly' => 'TRUE',
            ], fn ($v) => $v !== ''));
            $change->command = ['ldap add '.$dn];

            return ['id' => $id, 'queries' => $clean];
        });

        return ['id' => $id, 'name' => $name];
    }

    public function deleteWmiFilter(string $id, ?int $actor): void
    {
        $this->service->requireManagement();
        $filter = collect($this->wmiFilters())->firstWhere('id', GpoRules::normalizeGuid($id)) ?? throw new RuntimeException('That WMI filter was not found.');
        if ($filter['used_by'] !== []) {
            throw new RuntimeException('GPOs still use this WMI filter. Remove it from them first.');
        }
        $this->service->record('wmi_filter_delete', 'gpo', null, $filter['dn'], $filter['name'], $actor, fn () => ['queries' => $filter['queries']], function (GpoChange $change) use ($filter) {
            $this->writer->deleteWmiFilter($filter['dn']);
            $change->command = ['ldap delete '.$filter['dn']];

            return null;
        });
    }

    /** Points the GPO at a WMI filter, or at none ($filterId null). */
    public function setWmiFilter(string $guid, ?string $filterId, ?int $actor): GpoChange
    {
        $gpo = $this->service->editableGpo($guid);
        $value = null;
        if ($filterId !== null && $filterId !== '') {
            $filter = collect($this->reader->wmiFilters(true))->firstWhere('id', GpoRules::normalizeGuid($filterId)) ?? throw new RuntimeException('That WMI filter was not found.');
            $value = '['.$this->domain().';'.$filter['id'].';0]';
        }
        $old = $this->reader->wmiLinks(true)[$gpo->guid] ?? null;

        return $this->service->record('wmi_filter_link', 'gpo', $gpo->guid, null, $gpo->name, $actor, fn () => ['gpcwqlfilter' => $old], function () use ($gpo, $old, $value) {
            if ($old !== $value) {
                $this->writer->replace($gpo->dn, 'gPCWQLFilter', $old, $value);
            }

            return ['gpcwqlfilter' => $value];
        });
    }

    /** The WMI filter id a GPO points at, or null. */
    public function wmiFilterOf(string $guid): ?string
    {
        return self::linkedId($this->reader->wmiLinks(true)[GpoRules::normalizeGuid($guid)] ?? null);
    }

    public static function linkedId(?string $value): ?string
    {
        return $value !== null && preg_match('/;(\{[0-9A-F-]{36}\});/i', $value, $m) === 1 ? GpoRules::normalizeGuid($m[1]) : null;
    }

    /**
     * The read and apply rules of the D: part of an SDDL, by trustee SID (AU becomes S-1-5-11).
     *
     * @return array{apply:array<string,list<string>>,read:array<string,list<string>>}
     */
    public static function parse(string $sddl, ?string $domainSid = null): array
    {
        $out = ['apply' => [], 'read' => []];
        $dacl = preg_match('/D:[A-Z]*((?:\([^)]*\))*)/', $sddl, $m) === 1 ? $m[1] : '';
        preg_match_all('/\(([^)]*)\)/', $dacl, $aces);
        foreach ($aces[0] as $i => $ace) {
            $parts = explode(';', $aces[1][$i]);
            if (count($parts) < 6) {
                continue;
            }
            [$type, , $rights, $object] = $parts;
            $sid = self::resolveTrustee($parts[5], $domainSid);
            $tokens = str_split(strtoupper($rights), 2); // SDDL rights are two-letter codes (LC RP LO RC ...)
            if (in_array(strtoupper($type), ['A', 'OA'], true) && in_array('CR', $tokens, true) && ($object === '' || strcasecmp($object, self::APPLY_RIGHT) === 0)) {
                $out['apply'][$sid][] = $ace;
            } elseif (strtoupper($type) === 'A' && in_array('RP', $tokens, true)) {
                $out['read'][$sid][] = $ace;
            }
        }

        return $out;
    }

    private static function applyAce(string $sid): string
    {
        return '(OA;CI;CR;'.self::APPLY_RIGHT.';;'.$sid.')';
    }

    private static function readAce(string $sid): string
    {
        return '(A;CI;LCRPLORC;;;'.$sid.')';
    }

    private static function isApplyAce(string $ace): bool
    {
        return preg_match('/^\(OA;CI;CR;'.self::APPLY_RIGHT.';;(AU|'.implode('|', array_keys(self::DOMAIN_ALIASES)).'|S-1-5-21(-\d+){4})\)$/i', $ace) === 1;
    }

    /** A trustee as printed in SDDL (AU, DU, S-1-5-21-…) as a SID; domain aliases need the domain SID. */
    public static function resolveTrustee(string $trustee, ?string $domainSid): string
    {
        $trustee = strtoupper(trim($trustee));
        if ($trustee === 'AU') {
            return self::AUTHENTICATED_USERS;
        }
        if (isset(self::DOMAIN_ALIASES[$trustee]) && $domainSid !== null) {
            return $domainSid.'-'.self::DOMAIN_ALIASES[$trustee];
        }

        return $trustee;
    }

    /** The domain's SID (S-1-5-21-a-b-c), from its security groups; null when none was read. */
    private function domainSid(): ?string
    {
        foreach ($this->reader->securityGroups() as $group) {
            if (preg_match('/^(S-1-5-21-\d+-\d+-\d+)-\d+$/', $group['sid'], $m) === 1) {
                return $m[1];
            }
        }

        return null;
    }

    private function readSddl(string $dn): string
    {
        $result = $this->runner->run($this->availability->target(), SambaToolCommands::dsaclGet($dn, $this->availability->baseDn()));
        if (preg_match('/(O:\S+)/', $result->stdout, $m) !== 1) {
            throw new RuntimeException('samba-tool did not print the access rules of the GPO.');
        }

        return $m[1];
    }

    /** @return array<string,string> SID => group name */
    private function sidNames(): array
    {
        $names = [self::AUTHENTICATED_USERS => 'Authenticated Users'];
        foreach ($this->reader->securityGroups() as $group) {
            $names[$group['sid']] = $group['name'];
        }

        return $names;
    }

    private function domain(): string
    {
        $realm = strtolower(trim((string) $this->availability->context()?->config('realm')));
        if ($realm === '') {
            preg_match_all('/DC=([^,]+)/i', $this->availability->baseDn(), $m);
            $realm = strtolower(implode('.', $m[1]));
        }

        return $realm;
    }
}
