<?php

namespace App\Services\GroupPolicy\SambaTool;

use App\Services\GroupPolicy\GpoRules;

/**
 * The only way to build a samba-tool call. Every value is checked here: GPO GUIDs must be canonical, DNs must sit under the
 * domain's search base and contain no control characters, display names come from a fixed character set. Whether a DN is a
 * real container is checked by GpoService against the live directory before it calls these builders.
 */
final class SambaToolCommands
{
    private const NAME = '/^[\p{L}\p{N} ._()&,\'+-]{1,200}$/u';

    public static function create(string $name): SambaToolInvocation
    {
        return new SambaToolInvocation('create', [], [self::name($name)]);
    }

    public static function delete(string $guid): SambaToolInvocation
    {
        return new SambaToolInvocation('del', [], [self::guid($guid)]);
    }

    public static function show(string $guid): SambaToolInvocation
    {
        return new SambaToolInvocation('show', [], [self::guid($guid)]);
    }

    public static function setlink(string $dn, string $guid, string $baseDn, bool $disabled, bool $enforced): SambaToolInvocation
    {
        $options = [];
        if ($disabled) {
            $options[] = '--disable';
        }
        if ($enforced) {
            $options[] = '--enforce';
        }

        return new SambaToolInvocation('setlink', $options, [self::dn($dn, $baseDn), self::guid($guid)]);
    }

    public static function dellink(string $dn, string $guid, string $baseDn): SambaToolInvocation
    {
        return new SambaToolInvocation('dellink', [], [self::dn($dn, $baseDn), self::guid($guid)]);
    }

    public static function getinheritance(string $dn, string $baseDn): SambaToolInvocation
    {
        return new SambaToolInvocation('getinheritance', [], [self::dn($dn, $baseDn)]);
    }

    public static function setinheritance(string $dn, string $baseDn, bool $block): SambaToolInvocation
    {
        return new SambaToolInvocation('setinheritance', [], [self::dn($dn, $baseDn), $block ? 'block' : 'inherit']);
    }

    /** @param list<array<string,mixed>> $entries validated registry entries (class, keyname, valuename, type, data) */
    public static function load(string $guid, array $entries): SambaToolInvocation
    {
        return new SambaToolInvocation('load', [], [self::guid($guid)], array_values($entries));
    }

    /** @param list<array<string,mixed>> $entries registry entries to take out (class, keyname, valuename) */
    public static function remove(string $guid, array $entries): SambaToolInvocation
    {
        $keys = array_map(fn (array $e) => ['keyname' => $e['keyname'], 'valuename' => $e['valuename'], 'class' => $e['class']], array_values($entries));

        return new SambaToolInvocation('remove', [], [self::guid($guid)], $keys);
    }

    /** Copies the GPO (settings and permissions) into a folder on this server before it is deleted. */
    public static function backup(string $guid, string $tmpDir): SambaToolInvocation
    {
        return new SambaToolInvocation('backup', [], [self::guid($guid)], null, $tmpDir);
    }

    /** Creates an OU (its parent must exist). */
    public static function ouAdd(string $dn, string $baseDn, string $description): SambaToolInvocation
    {
        $options = trim($description) !== '' ? ['--description='.self::name($description)] : [];

        return new SambaToolInvocation('add', $options, [self::dn($dn, $baseDn)], null, null, ['ou']);
    }

    /** Deletes an OU. Never with --force-subtree-delete: Samba refuses an OU that still holds objects. */
    public static function ouDelete(string $dn, string $baseDn): SambaToolInvocation
    {
        return new SambaToolInvocation('delete', [], [self::dn($dn, $baseDn)], null, null, ['ou']);
    }

    /** Renames an OU in place ("samba-tool ou rename <old DN> <new DN>"): its GPO links, computers and child OUs stay with it. */
    public static function ouRename(string $dn, string $newDn, string $baseDn): SambaToolInvocation
    {
        return new SambaToolInvocation('rename', [], [self::dn($dn, $baseDn), self::dn($newDn, $baseDn)], null, null, ['ou']);
    }

    /** Moves an OU (with everything in it) under another container ("samba-tool ou move <OU DN> <new parent DN>"). */
    public static function ouMove(string $dn, string $newParentDn, string $baseDn): SambaToolInvocation
    {
        return new SambaToolInvocation('move', [], [self::dn($dn, $baseDn), self::dn($newParentDn, $baseDn)], null, null, ['ou']);
    }

    /** Moves a computer account into a container. */
    public static function computerMove(string $computer, string $targetDn, string $baseDn): SambaToolInvocation
    {
        if (preg_match('/^[A-Za-z0-9-]{1,15}$/', $computer) !== 1) {
            throw new SambaToolException('That is not a computer name.');
        }

        return new SambaToolInvocation('move', [], [$computer, self::dn($targetDn, $baseDn)], null, null, ['computer']);
    }

    /** Deletes a computer account ("samba-tool computer delete <name>"), after its PC left the domain. */
    public static function computerDelete(string $computer): SambaToolInvocation
    {
        if (preg_match('/^[A-Za-z0-9-]{1,15}$/', $computer) !== 1) {
            throw new SambaToolException('That is not a computer name.');
        }

        return new SambaToolInvocation('delete', [], [$computer], null, null, ['computer']);
    }

    /**
     * Offline domain join: "net offlinejoin provision" creates (or with reuse, takes over) the computer account and prints the
     * provisioning blob a PC applies with its answer file (UnattendedJoin/Provisioning/AccountData), so no domain password ever reaches
     * the PC. The existing account is reused, never deleted: its SID, group memberships and GPO filtering stay.
     */
    public static function offlineJoinProvision(string $realm, string $computer, ?string $ouDn, string $baseDn): SambaToolInvocation
    {
        if (preg_match('/^[A-Za-z0-9-]{1,15}$/', $computer) !== 1 || preg_match('/^[0-9]+$/', $computer) === 1) {
            throw new SambaToolException('That is not a computer name (1 to 15 letters, digits or dashes, not only digits).');
        }
        if (preg_match('/^[A-Za-z0-9.-]{1,253}$/', $realm) !== 1) {
            throw new SambaToolException('The Samba AD connection has an invalid realm.');
        }
        $words = ['domain='.$realm, 'machine_name='.$computer];
        if ($ouDn !== null && $ouDn !== '') {
            $words[] = 'machine_account_ou='.self::dn($ouDn, $baseDn);
        }
        array_push($words, 'reuse', 'printblob');

        return new SambaToolInvocation('provision', [], $words, null, null, ['offlinejoin'], 'net');
    }

    /** Adds access rules to a directory object (delegation). The SDDL is built by DMS from fixed rights and a checked SID. */
    public static function dsaclSet(string $dn, string $baseDn, string $sddl): SambaToolInvocation
    {
        if (preg_match('/^(\((OA|A);[A-Z]*;[A-Z]+;[0-9a-f-]*;[0-9a-f-]*;S-1-5-21(-\d+){4}\))+$/', $sddl) !== 1) {
            throw new SambaToolException('DMS refused an access rule it did not build.');
        }

        return new SambaToolInvocation('set', ['--objectdn='.self::dn($dn, $baseDn), '--sddl='.$sddl], [], null, null, ['dsacl']);
    }

    /** Prints the access rules (SDDL) of a directory object. */
    public static function dsaclGet(string $dn, string $baseDn): SambaToolInvocation
    {
        return new SambaToolInvocation('get', ['--objectdn='.self::dn($dn, $baseDn)], [], null, null, ['dsacl']);
    }

    /**
     * Security filtering of a GPO: adds ("set") or removes ("delete") the read and "Apply Group Policy" rules of one trustee on the
     * GPO's directory object. Only these two rule shapes, for Authenticated Users (AU) or a domain SID, on a GPO object, pass.
     */
    public static function gpoFilterAcl(string $sub, string $dn, string $baseDn, string $sddl): SambaToolInvocation
    {
        // Trustees: Authenticated Users, a domain SID, or the alias the DC prints for a well-known domain group (DU, DC, ...).
        $ace = '\((A;CI;LCRPLORC;;|OA;CI;CR;edacfd8f-ffb3-11d1-b41d-00a0c968f939;);(AU|DA|DU|DG|DC|DD|CA|SA|EA|PA|RO|S-1-5-21(-\d+){4})\)';
        if (! in_array($sub, ['set', 'delete'], true) || preg_match('/^('.$ace.')+$/i', $sddl) !== 1
            || preg_match('/^CN=\{[0-9A-F-]{36}\},CN=Policies,CN=System,/i', GpoRules::squash($dn)) !== 1) {
            throw new SambaToolException('DMS refused an access rule it did not build.');
        }

        return new SambaToolInvocation($sub, ['--objectdn='.self::dn($dn, $baseDn), '--sddl='.$sddl], [], null, null, ['dsacl']);
    }

    /** Removes access rules DMS granted earlier (samba-tool 4.17+). Same checks as dsaclSet. */
    public static function dsaclDelete(string $dn, string $baseDn, string $sddl): SambaToolInvocation
    {
        $set = self::dsaclSet($dn, $baseDn, $sddl);

        return new SambaToolInvocation('delete', $set->options, [], null, null, ['dsacl']);
    }

    /**
     * The fine-grained password policy for people who sign in with DMS: their AD password is a copy of the OpenLDAP one, which
     * OpenLDAP's own policy already checked, so complexity, history and age are off for them only. The domain-wide rules stay as
     * they are. AD lockout stays on (10 attempts) against guessing straight at the domain controller.
     *
     * @return list<string>
     */
    public static function psoOptions(): array
    {
        return ['--complexity=off', '--history-length=0', '--min-pwd-length=1', '--min-pwd-age=0', '--max-pwd-age=0',
            '--account-lockout-threshold=10', '--account-lockout-duration=30', '--reset-account-lockout-after=30'];
    }

    public static function psoCreate(string $name, int $precedence): SambaToolInvocation
    {
        return new SambaToolInvocation('create', self::psoOptions(), [self::name($name), (string) max(1, $precedence)], null, null, ['domain', 'passwordsettings', 'pso']);
    }

    public static function psoSet(string $name): SambaToolInvocation
    {
        return new SambaToolInvocation('set', self::psoOptions(), [self::name($name)], null, null, ['domain', 'passwordsettings', 'pso']);
    }

    /** Applies the PSO to a group (by its sAMAccountName). */
    public static function psoApply(string $name, string $groupSam): SambaToolInvocation
    {
        return new SambaToolInvocation('apply', [], [self::name($name), self::name($groupSam)], null, null, ['domain', 'passwordsettings', 'pso']);
    }

    /**
     * Samba's default domain password rules (complexity, history 24, length 7, minimum age 1 day), to undo the domain-wide relaxation
     * older DMS versions made. The maximum age is left alone so no existing password expires because of this.
     */
    public static function passwordSettingsDefaults(): SambaToolInvocation
    {
        return new SambaToolInvocation('set', ['--complexity=on', '--history-length=24', '--min-pwd-length=7', '--min-pwd-age=1'], [], null, null, ['domain', 'passwordsettings']);
    }

    /** The GUID printed by "samba-tool gpo create" ("GPO 'x' created as {GUID}"), or null. */
    public static function createdGuid(string $stdout): ?string
    {
        return preg_match('/\{[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}\}/i', $stdout, $m) === 1 ? GpoRules::normalizeGuid($m[0]) : null;
    }

    public static function guid(string $guid): string
    {
        return GpoRules::normalizeGuid($guid) ?? throw new SambaToolException('That is not a Group Policy object identifier.');
    }

    public static function name(string $name): string
    {
        $name = trim($name);
        if ($name === '' || $name[0] === '-' || preg_match(self::NAME, $name) !== 1) {
            throw new SambaToolException('Use up to 200 letters, digits, spaces and . _ ( ) & , \' + - for the name, not starting with -.');
        }

        return $name;
    }

    public static function dn(string $dn, string $baseDn): string
    {
        $dn = trim($dn);
        $base = GpoRules::squash($baseDn);
        if ($dn === '' || strlen($dn) > 1000 || preg_match('/[\x00-\x1F\x7F]/', $dn) === 1 || $base === ''
            || ! str_ends_with(strtolower(GpoRules::squash($dn)), strtolower($base))) {
            throw new SambaToolException('That container is not inside this domain.');
        }

        return $dn;
    }
}
