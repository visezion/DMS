<?php

namespace Tests\Support;

use App\Integrations\Connectors\Ldap\LdapAdapter;
use App\Models\ConnectorInstance;
use App\Services\GroupPolicy\GpoLdapWriter;
use App\Services\GroupPolicy\SambaTool\SambaToolRunner;
use App\Services\Integrations\ConnectorManager;

/**
 * A scripted Samba AD domain for Group Policy tests: the two built-in GPOs, a lab GPO, the domain root, a Lab OU and the
 * Domain Controllers OU. Fakes replace LDAP reads, LDAP writes and samba-tool; the server counts as Linux unless a test says so.
 */
trait GroupPolicyFixtures
{
    protected const BASE = 'DC=dmslab,DC=example';
    protected const LAB_GPO = '{11111111-2222-3333-4444-555555555555}';
    protected const DDP = '{31B2F340-016D-11D2-945F-00C04FB984F9}';
    protected const DCP = '{6AC1786C-016F-11D2-945F-00C04FB984F9}';
    protected const GPO_PASSWORD = 'gpo-admin-pass-7731-q';

    protected function setUpGroupPolicy(): void
    {
        FakeLdapAdapter::reset();
        FakeSambaToolRunner::reset();
        FakeGpoLdapWriter::reset();
        $this->app->bind(LdapAdapter::class, FakeLdapAdapter::class);
        $this->app->bind(SambaToolRunner::class, FakeSambaToolRunner::class);
        $this->app->bind(GpoLdapWriter::class, FakeGpoLdapWriter::class);
        config(['gpo.os_family' => 'Linux', 'gpo.backup_dir' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-gpo-backups-test']);
        $this->scriptDirectory();
    }

    protected function sambaConnection(bool $enabled = true, bool $withAdmin = true, array $extra = []): ConnectorInstance
    {
        $m = app(ConnectorManager::class);
        $instance = $m->create('samba_ad', 'Samba AD', array_merge([
            'hosts' => 'dc1.dmslab.example', 'bind_dn' => 'cn=dms-logon,ou=Service,dc=dmslab,dc=example', 'bind_password' => 'reset-pass-1234-abc',
            'base_dn' => self::BASE, 'managed_ou' => 'OU=DMS Users,'.self::BASE, 'realm' => 'dmslab.example', 'netbios_domain' => 'DMSLAB',
        ], $withAdmin ? ['gpo_admin_user' => 'dms-gpo', 'gpo_admin_password' => self::GPO_PASSWORD] : [], $extra));
        if ($enabled) {
            $m->setEnabled($instance, true);
        }

        return $instance->fresh();
    }

    protected function gpoDn(string $guid): string
    {
        return 'CN='.$guid.',CN=Policies,CN=System,'.self::BASE;
    }

    protected function scriptDirectory(): void
    {
        $gpo = fn (string $guid, string $name, int $flags = 0, int $version = 0, string $exts = '') => FakeLdapAdapter::entry($this->gpoDn($guid), [
            'cn' => $guid, 'displayName' => $name, 'flags' => (string) $flags, 'versionNumber' => (string) $version,
            'whenChanged' => '20261204120000.0Z', 'whenCreated' => '20261201090000.0Z', 'gPCMachineExtensionNames' => $exts,
        ]);
        FakeLdapAdapter::$entries['gpos'] = [
            $gpo(self::DDP, 'Default Domain Policy', 0, 0, '[{35378EAC-683F-11D2-A89A-00C04FBBCFA2}{53D6AB1B-2488-11D1-A28C-00C04FB94F17}][{827D319E-6EAC-11D2-A4EA-00C04F79F83A}{803E14A0-B4FB-11D0-A0D0-00A0C90F574B}]'),
            $gpo(self::DCP, 'Default Domain Controllers Policy'),
            $gpo(self::LAB_GPO, 'Students - Lab lockdown', 0, 65537),
        ];
        FakeLdapAdapter::$baseEntries[strtolower(self::BASE)] = FakeLdapAdapter::entry(self::BASE, ['gPLink' => '[LDAP://cn='.self::DDP.',cn=policies,cn=system,'.self::BASE.';0]']);
        FakeLdapAdapter::$entries['ous'] = [
            FakeLdapAdapter::entry('OU=Domain Controllers,'.self::BASE, ['ou' => 'Domain Controllers', 'gPLink' => '[LDAP://CN='.self::DCP.',CN=Policies,CN=System,'.self::BASE.';0]']),
            FakeLdapAdapter::entry('OU=Lab,'.self::BASE, ['ou' => 'Lab', 'gPLink' => '[LDAP://cn='.self::LAB_GPO.',cn=policies,cn=system,'.self::BASE.';2]']),
        ];
        FakeLdapAdapter::$entries['computers'] = [
            FakeLdapAdapter::entry('CN=LAB-PC01,OU=Lab,'.self::BASE, ['cn' => 'LAB-PC01']),
        ];
    }
}
