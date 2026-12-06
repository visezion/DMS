<?php

namespace Tests\Feature\GroupPolicy;

use App\Models\AuditLog;
use App\Models\GroupPolicy\GpoCatalogEntry;
use App\Models\GroupPolicy\GpoChange;
use App\Services\GroupPolicy\AdmxImporter;
use App\Services\GroupPolicy\GpoFilters;
use App\Services\GroupPolicy\GpoRegistryEntry;
use App\Services\GroupPolicy\GpoRegistryPol;
use App\Services\GroupPolicy\GpoRules;
use App\Services\GroupPolicy\GpoWmiFilterFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\FakeGpoLdapWriter;
use Tests\Support\FakeLdapAdapter;
use Tests\Support\FakeSambaToolRunner;
use Tests\Support\GroupPolicyFixtures;
use Tests\TestCase;

/** Security filtering, WMI filters, GPO export/import (DMS file, Registry.pol) and ADMX templates. */
class GpoFiltersAndTransferTest extends TestCase
{
    use CreatesProtectionFixtures;
    use GroupPolicyFixtures;
    use RefreshDatabase;

    private const STUDENTS_SID = 'S-1-5-21-1001-2002-3003-1105';
    private const LABPCS_SID = 'S-1-5-21-1001-2002-3003-1106';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGroupPolicy();
        $this->sambaConnection();
        $this->actingAs($this->makeSuperAdmin());
        FakeLdapAdapter::$entries['groups'] = [
            FakeLdapAdapter::entry('CN=DMS Students,OU=DMS Groups,'.self::BASE, ['sAMAccountName' => 'DMS Students', 'objectSid' => self::sidHex(self::STUDENTS_SID)]),
            FakeLdapAdapter::entry('CN=Lab PCs,'.self::BASE, ['sAMAccountName' => 'Lab PCs', 'objectSid' => self::sidHex(self::LABPCS_SID)]),
            FakeLdapAdapter::entry('CN=Administrators,CN=Builtin,'.self::BASE, ['sAMAccountName' => 'Administrators', 'objectSid' => self::sidHex('S-1-5-32-544')]),
        ];
    }

    private static function sidHex(string $sid): string
    {
        $parts = explode('-', $sid);
        $subs = array_slice($parts, 3);
        $bin = chr(1).chr(count($subs)).substr(pack('J', (int) $parts[2]), 2);
        foreach ($subs as $sub) {
            $bin .= pack('V', (int) $sub);
        }

        return bin2hex($bin);
    }

    private function lab(): string
    {
        return trim(self::LAB_GPO, '{}');
    }

    public function test_sids_are_read_from_ldap_hex(): void
    {
        $this->assertSame(self::STUDENTS_SID, GpoRules::sidFromHex(self::sidHex(self::STUDENTS_SID)));
        $this->assertSame('S-1-5-32-544', GpoRules::sidFromHex('01020000000000052000000020020000'));
        $this->assertNull(GpoRules::sidFromHex('zz'));
    }

    public function test_security_filtering_moves_from_authenticated_users_to_groups_and_back(): void
    {
        $this->get(route('admin.gpo.show', $this->lab()).'?tab=filtering')->assertOk()
            ->assertSee('data-gpo-security-filter', false)->assertSee('Authenticated Users')->assertSee('DMS Students')->assertDontSee('>Administrators<', false);

        $this->post(route('admin.gpo.security-filter', $this->lab()), ['sids' => [self::STUDENTS_SID, self::LABPCS_SID]])->assertSessionHasNoErrors();
        $acl = FakeSambaToolRunner::$acl[strtolower($this->gpoDn(self::LAB_GPO))];
        $this->assertStringContainsString('(A;CI;LCRPLORC;;;'.self::STUDENTS_SID.')(OA;CI;CR;'.GpoFilters::APPLY_RIGHT.';;'.self::STUDENTS_SID.')', $acl);
        $this->assertStringNotContainsString('(OA;CI;CR;'.GpoFilters::APPLY_RIGHT.';;AU)', $acl);
        $this->assertStringContainsString('(A;CI;LCRPLORC;;;AU)', $acl); // computers keep read access (MS16-072)
        $this->assertSame('succeeded', GpoChange::query()->where('action', 'security_filter')->latest('id')->first()->status);

        $this->post(route('admin.gpo.security-filter', $this->lab()), ['sids' => [GpoFilters::AUTHENTICATED_USERS]])->assertSessionHasNoErrors();
        $acl = FakeSambaToolRunner::$acl[strtolower($this->gpoDn(self::LAB_GPO))];
        $this->assertStringContainsString('(OA;CI;CR;'.GpoFilters::APPLY_RIGHT.';;AU)', $acl);
        $this->assertStringNotContainsString(self::STUDENTS_SID, $acl);
        $this->assertTrue(AuditLog::query()->where('action', 'gpo.security_filter')->exists());
    }

    public function test_well_known_groups_printed_as_sddl_aliases_are_understood(): void
    {
        // Samba prints Domain Users as DU and Domain Computers as DC instead of their SIDs (seen on the lab DC, 4.19.5).
        FakeLdapAdapter::$entries['groups'][] = FakeLdapAdapter::entry('CN=Domain Users,CN=Users,'.self::BASE, ['sAMAccountName' => 'Domain Users', 'objectSid' => self::sidHex('S-1-5-21-1001-2002-3003-513')]);
        $dn = strtolower($this->gpoDn(self::LAB_GPO));
        FakeSambaToolRunner::$acl[$dn] = 'O:DAG:DAD:P(A;CI;CCDCLCSWRPWPDTLOSDRCWDWO;;;DA)(A;CI;LCRPLORC;;;AU)(A;CI;LCRPLORC;;;DU)(OA;CI;CR;'.GpoFilters::APPLY_RIGHT.';;DU)S:AI';
        $this->assertSame(['S-1-5-21-1001-2002-3003-513'], array_keys(GpoFilters::parse(FakeSambaToolRunner::$acl[$dn], 'S-1-5-21-1001-2002-3003')['apply']));

        $this->get(route('admin.gpo.show', $this->lab()).'?tab=filtering')->assertOk()->assertSee('Domain Users');
        $this->post(route('admin.gpo.security-filter', $this->lab()), ['sids' => [GpoFilters::AUTHENTICATED_USERS]])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString(';;DU)', FakeSambaToolRunner::$acl[$dn]);
        $this->assertStringContainsString('(OA;CI;CR;'.GpoFilters::APPLY_RIGHT.';;AU)', FakeSambaToolRunner::$acl[$dn]);
    }

    public function test_security_filtering_refuses_built_in_groups_nobody_and_built_in_gpos(): void
    {
        $this->post(route('admin.gpo.security-filter', $this->lab()), ['sids' => ['S-1-5-32-544']])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.security-filter', $this->lab()), ['sids' => []])->assertSessionHasErrors('sids');
        $this->post(route('admin.gpo.security-filter', trim(self::DDP, '{}')), ['sids' => [self::STUDENTS_SID]])->assertSessionHasErrors('gpo');
        $this->assertSame([], FakeSambaToolRunner::$acl);
    }

    public function test_wmi_filters_are_created_linked_and_only_deleted_when_unused(): void
    {
        $this->post(route('admin.gpo.wmi.store'), ['name' => 'Windows 11 only', 'description' => 'Lab PCs', 'query' => ["SELECT * FROM Win32_OperatingSystem WHERE Version LIKE '10.0.2%'", ''], 'namespace' => ['root\\CIMv2', '']])
            ->assertSessionHasNoErrors();
        $add = collect(FakeGpoLdapWriter::$writes)->firstWhere('attribute', '(add)');
        $this->assertMatchesRegularExpression('/^CN=\{[0-9A-F-]{36}\},CN=SOM,CN=WMIPolicy,CN=System,'.preg_quote(self::BASE, '/').'$/', $add['dn']);
        $attrs = json_decode($add['new'], true);
        $this->assertSame("1;3;10;64;WQL;root\\CIMv2;SELECT * FROM Win32_OperatingSystem WHERE Version LIKE '10.0.2%';", $attrs['msWMI-Parm2']);
        $id = $attrs['msWMI-ID'];
        $this->get(route('admin.gpo.wmi'))->assertOk()->assertSee('Windows 11 only')->assertSee('Win32_OperatingSystem');

        $this->post(route('admin.gpo.wmi-link', $this->lab()), ['filter_id' => $id])->assertSessionHasNoErrors();
        $this->assertSame('[dmslab.example;'.$id.';0]', collect(FakeGpoLdapWriter::$writes)->firstWhere('attribute', 'gPCWQLFilter')['new']);
        $this->post(route('admin.gpo.wmi.destroy', trim($id, '{}')))->assertSessionHasErrors('gpo');

        $this->post(route('admin.gpo.wmi-link', $this->lab()), ['filter_id' => ''])->assertSessionHasNoErrors();
        $this->post(route('admin.gpo.wmi.destroy', trim($id, '{}')))->assertSessionHasNoErrors();
        $this->assertSame([], FakeLdapAdapter::$entries['wmi']);

        $this->post(route('admin.gpo.wmi.store'), ['name' => 'Bad', 'query' => ['DROP TABLE x']])->assertSessionHasErrors('gpo');
    }

    public function test_the_wmi_query_format_round_trips(): void
    {
        $queries = [['namespace' => 'root\\CIMv2', 'query' => 'SELECT * FROM Win32_ComputerSystem WHERE PCSystemType = 2'], ['namespace' => 'root\\CIMv2', 'query' => 'SELECT * FROM Win32_OperatingSystem WHERE ProductType = 1']];
        $this->assertSame($queries, GpoWmiFilterFormat::parse(GpoWmiFilterFormat::encode($queries)));
        $this->assertSame([], GpoWmiFilterFormat::parse('garbage'));
    }

    public function test_a_gpo_is_exported_and_imported_with_its_filters(): void
    {
        FakeSambaToolRunner::$settings[self::LAB_GPO] = [
            'u' => ['keyname' => 'Software\\Policies\\Microsoft\\Windows\\System', 'valuename' => 'DisableCMD', 'class' => 'USER', 'type' => 'REG_DWORD', 'data' => 1],
        ];
        $this->post(route('admin.gpo.security-filter', $this->lab()), ['sids' => [self::STUDENTS_SID]]);
        $response = $this->get(route('admin.gpo.export', $this->lab()))->assertOk();
        $doc = json_decode($response->streamedContent(), true);
        $this->assertSame('dms-gpo-export', $doc['format']);
        $this->assertSame('DisableCMD', $doc['settings'][0]['valuename']);
        $this->assertSame(['DMS Students'], $doc['security_filter']);

        $new = '{AAAAAAAA-0000-0000-0000-000000000001}';
        FakeSambaToolRunner::$stdout['create'] = "GPO 'Lab copy' created as {$new}\n";
        FakeLdapAdapter::$entries['gpos'][] = FakeLdapAdapter::entry($this->gpoDn($new), ['cn' => $new, 'displayName' => 'Staged', 'flags' => '0', 'versionNumber' => '0']);
        $file = UploadedFile::fake()->createWithContent('lab.dms-gpo.json', (string) json_encode($doc));
        $this->post(route('admin.gpo.import'), ['name' => 'Lab copy', 'kind' => 'dms', 'file' => $file, 'with_filters' => 1])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.gpo.show', trim($new, '{}')));
        $this->assertCount(1, FakeSambaToolRunner::$settings[$new]);
        $this->assertStringContainsString(self::STUDENTS_SID, FakeSambaToolRunner::$acl[strtolower($this->gpoDn($new))]);

        // The same name again is refused; a file that is not an export is refused.
        $this->post(route('admin.gpo.import'), ['name' => 'Students - Lab lockdown', 'kind' => 'dms', 'file' => UploadedFile::fake()->createWithContent('x.json', (string) json_encode($doc))])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.import'), ['name' => 'Other', 'kind' => 'dms', 'file' => UploadedFile::fake()->createWithContent('x.json', '{"a":1}')])->assertSessionHasErrors('gpo');
    }

    public function test_a_registry_pol_from_a_gpmc_backup_becomes_a_new_gpo(): void
    {
        $pol = GpoRegistryPol::encode([
            new GpoRegistryEntry('MACHINE', 'Software\\Policies\\Microsoft\\Windows\\WindowsUpdate\\AU', 'NoAutoUpdate', 'REG_DWORD', 1),
            new GpoRegistryEntry('MACHINE', 'Software\\Policies\\Microsoft\\Edge', 'HomepageLocation', 'REG_SZ', 'https://intranet.example'),
            new GpoRegistryEntry('MACHINE', 'Software\\Policies\\Microsoft\\Edge', '**delvals.', 'REG_SZ', ' '),
        ]);
        $parsed = GpoRegistryPol::parse($pol, 'MACHINE');
        $this->assertCount(2, $parsed['entries']);
        $this->assertSame(1, $parsed['skipped']);
        $this->assertSame('https://intranet.example', $parsed['entries'][1]->data);

        $new = '{AAAAAAAA-0000-0000-0000-000000000002}';
        FakeSambaToolRunner::$stdout['create'] = "GPO 'From GPMC' created as {$new}\n";
        FakeLdapAdapter::$entries['gpos'][] = FakeLdapAdapter::entry($this->gpoDn($new), ['cn' => $new, 'displayName' => 'Staged 2', 'flags' => '0', 'versionNumber' => '0']);
        $this->post(route('admin.gpo.import'), ['name' => 'From GPMC', 'kind' => 'registry_pol', 'class' => 'MACHINE', 'file' => UploadedFile::fake()->createWithContent('Registry.pol', $pol)])
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn ($s) => str_contains($s, '2 setting(s)') && str_contains($s, '1 entr'));
        $this->assertCount(2, FakeSambaToolRunner::$settings[$new]);

        $this->post(route('admin.gpo.import'), ['name' => 'Broken', 'kind' => 'registry_pol', 'class' => 'MACHINE', 'file' => UploadedFile::fake()->createWithContent('Registry.pol', 'nope')])->assertSessionHasErrors('gpo');
    }

    private function admx(): string
    {
        return '<?xml version="1.0" encoding="utf-8"?>
<policyDefinitions xmlns="http://schemas.microsoft.com/GroupPolicy/2006/07/PolicyDefinitions" revision="1.0" schemaVersion="1.0">
  <policyNamespaces><target prefix="lab" namespace="Lab.Policies.Kiosk"/></policyNamespaces>
  <resources minRequiredRevision="1.0"/>
  <categories><category name="Kiosk" displayName="$(string.Kiosk)"/><category name="Screen" displayName="$(string.Screen)"><parentCategory ref="Kiosk"/></category></categories>
  <policies>
    <policy name="NoTaskbar" class="Both" displayName="$(string.NoTaskbar)" explainText="$(string.NoTaskbar_Help)" key="Software\Policies\Lab\Kiosk" valueName="NoTaskbar">
      <parentCategory ref="Screen"/>
      <enabledValue><decimal value="1"/></enabledValue><disabledValue><decimal value="0"/></disabledValue>
    </policy>
    <policy name="Idle" class="Machine" displayName="$(string.Idle)" explainText="$(string.Idle_Help)" key="Software\Policies\Lab\Kiosk" presentation="$(presentation.Idle)">
      <parentCategory ref="Kiosk"/>
      <elements>
        <decimal id="IdleMinutes" valueName="IdleMinutes" minValue="1" maxValue="120"/>
        <enum id="Mode" valueName="Mode"><item displayName="$(string.ModeLock)"><value><decimal value="1"/></value></item><item displayName="$(string.ModeSignOut)"><value><decimal value="2"/></value></item></enum>
        <text id="Banner" valueName="Banner"/>
        <list id="Apps" key="Software\Policies\Lab\Kiosk\Apps"/>
      </elements>
    </policy>
  </policies>
</policyDefinitions>';
    }

    private function adml(): string
    {
        return '<?xml version="1.0" encoding="utf-8"?>
<policyDefinitionResources xmlns="http://schemas.microsoft.com/GroupPolicy/2006/07/PolicyDefinitions" revision="1.0" schemaVersion="1.0">
  <displayName>Kiosk</displayName><description>Kiosk</description>
  <resources>
    <stringTable>
      <string id="Kiosk">Kiosk mode</string><string id="Screen">Screen</string>
      <string id="NoTaskbar">Hide the taskbar</string><string id="NoTaskbar_Help">Hides the taskbar for kiosk PCs.</string>
      <string id="Idle">Idle action</string><string id="Idle_Help">What happens when nobody uses the PC.</string>
      <string id="ModeLock">Lock</string><string id="ModeSignOut">Sign out</string>
    </stringTable>
    <presentationTable>
      <presentation id="Idle"><decimalTextBox refId="IdleMinutes">Minutes before the action:</decimalTextBox><dropdownList refId="Mode">Action</dropdownList><textBox refId="Banner"><label>Banner text</label></textBox></presentation>
    </presentationTable>
  </resources>
</policyDefinitionResources>';
    }

    public function test_admx_templates_add_settings_to_the_list_and_the_editor(): void
    {
        $parsed = AdmxImporter::parse($this->admx(), $this->adml());
        $this->assertSame(2, $parsed['policies']);
        $this->assertSame(1, $parsed['skipped']); // the list element
        $labels = array_column($parsed['entries'], 'label');
        $this->assertContains('Hide the taskbar', $labels);
        $this->assertContains('Idle action: Minutes before the action', $labels);
        $this->assertContains('Idle action: Action', $labels);
        $this->assertSame('Kiosk mode / Screen', collect($parsed['entries'])->firstWhere('valuename', 'NoTaskbar')['category']);

        // Some Windows templates are UTF-16 with a byte order mark, say encoding="unicode" and have no namespace (Search.admx).
        $old = str_replace([' xmlns="http://schemas.microsoft.com/GroupPolicy/2006/07/PolicyDefinitions"', 'encoding="utf-8"'], ['', "encoding='unicode'"], $this->admx());
        $utf16 = AdmxImporter::parse("\xFF\xFE".mb_convert_encoding($old, 'UTF-16LE', 'UTF-8'), $this->adml());
        $this->assertSame(count($parsed['entries']), count($utf16['entries']));

        $this->post(route('admin.gpo.catalog.admx'), [
            'admx' => UploadedFile::fake()->createWithContent('Kiosk.admx', $this->admx()),
            'adml' => UploadedFile::fake()->createWithContent('Kiosk.adml', $this->adml()),
        ])->assertSessionHasNoErrors()->assertSessionHas('status', fn ($s) => str_contains($s, '5 setting(s) added'));
        $this->assertSame(5, GpoCatalogEntry::query()->where('source', 'admx:kiosk.admx')->count()); // NoTaskbar x2 (Both) + 3 elements
        $range = GpoCatalogEntry::query()->where('valuename', 'IdleMinutes')->sole();
        $this->assertSame([1, 120], [$range->range_min, $range->range_max]);

        $this->get(route('admin.gpo.catalog'))->assertOk()->assertSee('kiosk.admx')->assertSee('5 settings');
        \App\Models\GroupPolicy\GpoSettingsCache::query()->create(['connector_instance_id' => \App\Models\ConnectorInstance::query()->value('id'), 'gpo_guid' => self::LAB_GPO, 'entries' => [], 'entries_sha256' => 'x', 'version_number' => 65537, 'source' => 'show', 'read_at' => now()]);
        $this->get(route('admin.gpo.show', $this->lab()))->assertOk()->assertSee('data-gpo-admx', false)->assertSee('Imported Administrative Templates (ADMX)')->assertSee('Hide the taskbar');

        // Importing the same file again replaces it; removing the template empties the list.
        $this->post(route('admin.gpo.catalog.admx'), ['admx' => UploadedFile::fake()->createWithContent('Kiosk.admx', $this->admx())])->assertSessionHasNoErrors();
        $this->assertSame(5, GpoCatalogEntry::query()->where('source', 'admx:kiosk.admx')->count());
        $this->post(route('admin.gpo.catalog.admx.destroy'), ['source' => 'admx:kiosk.admx'])->assertSessionHasNoErrors();
        $this->assertSame(0, GpoCatalogEntry::query()->count());

        $this->post(route('admin.gpo.catalog.admx'), ['admx' => UploadedFile::fake()->createWithContent('Evil.admx', '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><policyDefinitions/>')])->assertSessionHasErrors('gpo');
    }

    public function test_the_new_group_policy_pages_are_turkish(): void
    {
        $this->post(route('admin.gpo.wmi.store'), ['name' => 'Windows 11 only', 'query' => ['SELECT * FROM Win32_OperatingSystem WHERE ProductType = 1']]);
        $localizer = app(\App\Support\UiTextLocalizer::class);
        foreach ([route('admin.gpo.show', $this->lab()).'?tab=filtering', route('admin.gpo.wmi'), route('admin.gpo.catalog'), route('admin.gpo.index'), route('admin.gpo.show', $this->lab()).'?tab=status'] as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $missing = array_filter($localizer->untranslated($html, 'tr', ['DMS', 'GPO', 'WMI', 'ADMX', 'ADML', 'GPMC', 'PC', 'OU', 'WQL', 'SYSVOL']),
                fn ($p) => preg_match('/WMI|filter|ADMX|ADML|Registry\.pol|import|Import|export|Export|Authenticated Users|security|Template|template/', $p) === 1);
            $this->assertSame([], array_values($missing), $url);
        }
    }
}
