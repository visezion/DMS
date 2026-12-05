<?php

namespace Tests\Unit\GroupPolicy;

use App\Services\GroupPolicy\GpLinkParser;
use App\Services\GroupPolicy\GpoEntryValidator;
use App\Services\GroupPolicy\GpoRegistryEntry;
use App\Services\GroupPolicy\GpoRules;
use App\Services\GroupPolicy\GpoSettingsCatalog;
use App\Services\GroupPolicy\GpoShowParser;
use App\Services\GroupPolicy\SambaTool\SambaToolCommands;
use App\Services\GroupPolicy\SambaTool\SambaToolException;
use App\Services\GroupPolicy\SambaTool\SambaToolTarget;
use App\Services\Policies\RegistrySignature;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Parsers, command builders, validation and the settings catalog of the Group Policy module (no framework, no network). */
class GroupPolicyUnitTest extends TestCase
{
    private const BASE = 'DC=dmslab,DC=ciu,DC=local';

    public function test_gplink_order_is_last_entry_first_and_round_trips(): void
    {
        $raw = '[LDAP://cn={AAAAAAAA-0000-0000-0000-000000000001},cn=policies,cn=system,'.self::BASE.';0][LDAP://CN={31B2F340-016D-11D2-945F-00C04FB984F9},CN=Policies,CN=System,'.self::BASE.';3]';
        $links = GpLinkParser::parse($raw);
        $this->assertSame([GpoRules::DEFAULT_DOMAIN_POLICY, '{AAAAAAAA-0000-0000-0000-000000000001}'], array_map(fn ($l) => $l->guid, $links));
        $this->assertSame([1, 2], array_map(fn ($l) => $l->order, $links));
        $this->assertTrue($links[0]->enforced() && $links[0]->disabled());
        $this->assertSame($raw, GpLinkParser::encode($links));
        $this->assertSame([], GpLinkParser::parse(''));
        $this->assertCount(1, GpLinkParser::parse('garbage[LDAP://cn={AAAAAAAA-0000-0000-0000-000000000001},cn=policies;2]'));
    }

    public function test_guids_are_strict(): void
    {
        $this->assertSame(GpoRules::DEFAULT_DOMAIN_POLICY, GpoRules::normalizeGuid('31b2f340-016d-11d2-945f-00c04fb984f9'));
        $this->assertNull(GpoRules::normalizeGuid('{31B2F340-016D-11D2-945F-00C04FB984F}'));
        $this->assertNull(GpoRules::normalizeGuid('{31B2F340-016D-11D2-945F-00C04FB984F9};rm'));
        $this->assertTrue(GpoRules::isProtected('{6ac1786c-016f-11d2-945f-00c04fb984f9}'));
    }

    public function test_samba_tool_commands_keep_values_after_double_dash_and_check_them(): void
    {
        $c = SambaToolCommands::setlink('OU=Lab,'.self::BASE, '{AAAAAAAA-0000-0000-0000-000000000001}', self::BASE, true, true);
        $this->assertSame(['setlink', ['--disable', '--enforce'], ['OU=Lab,'.self::BASE, '{AAAAAAAA-0000-0000-0000-000000000001}']], [$c->sub, $c->options, $c->positionals]);
        $this->assertSame(['sub' => 'setlink', 'options' => ['--disable', '--enforce'], 'positionals' => ['OU=Lab,'.self::BASE, '{AAAAAAAA-0000-0000-0000-000000000001}']], $c->summary());

        foreach ([fn () => SambaToolCommands::create('-H ldap://evil'), fn () => SambaToolCommands::create(''), fn () => SambaToolCommands::create("a\nb"),
            fn () => SambaToolCommands::dn('OU=Lab,DC=other,DC=org', self::BASE), fn () => SambaToolCommands::dn("OU=La\x00b,".self::BASE, self::BASE),
            fn () => SambaToolCommands::delete('not-a-guid')] as $bad) {
            try {
                $bad();
                $this->fail('accepted bad input');
            } catch (SambaToolException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('{AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE}', SambaToolCommands::createdGuid("GPO 'x' created as {aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee}\n"));
    }

    public function test_remove_sends_only_the_identity_of_each_setting(): void
    {
        $c = SambaToolCommands::remove('{AAAAAAAA-0000-0000-0000-000000000001}', [['keyname' => 'K', 'valuename' => 'V', 'class' => 'USER', 'type' => 'REG_SZ', 'data' => 'secret-ish']]);
        $this->assertSame([['keyname' => 'K', 'valuename' => 'V', 'class' => 'USER']], $c->content);
    }

    public function test_the_target_never_serialises_or_dumps_the_password(): void
    {
        $t = new SambaToolTarget('dc1', 'DMSLAB', 'dmslab.local', 'dms-gpo', 'pw-123456', 'samba-tool', 60);
        $this->assertStringNotContainsString('pw-123456', print_r($t, true));
        $this->expectException(\LogicException::class);
        serialize($t);
    }

    public function test_show_output_captured_from_a_samba_419_dc(): void
    {
        $parsed = GpoShowParser::parse((string) file_get_contents(__DIR__.'/../../Fixtures/gpo/show-default-domain-policy.txt'));
        $this->assertSame('Default Domain Policy', $parsed['header']['display name']);
        $this->assertSame([], $parsed['entries']);
        // Run remotely (as DMS does), samba-tool prints the full ACL line instead of "<hidden>".
        $remote = GpoShowParser::parse((string) file_get_contents(__DIR__.'/../../Fixtures/gpo/show-remote-default-domain-policy.txt'));
        $this->assertSame('{31B2F340-016D-11D2-945F-00C04FB984F9}', $remote['header']['gpo']);
        $this->assertStringStartsWith('O:S-1-5-21', $remote['header']['acl']);
        $this->assertSame([], $remote['entries']);

        $withPolicies = "GPO          : {X}\nPolicies     :\n".json_encode([['keyname' => 'Software\\Policies\\Microsoft\\Windows\\System', 'valuename' => 'DisableCMD', 'class' => 'USER', 'type' => 'REG_DWORD', 'data' => 2]], JSON_PRETTY_PRINT);
        $entries = GpoShowParser::parse($withPolicies)['entries'];
        $this->assertSame('USER|software\\policies\\microsoft\\windows\\system|disablecmd', $entries[0]->key());
        $this->assertSame(2, $entries[0]->data);
    }

    public function test_entry_validation(): void
    {
        $e = GpoEntryValidator::validate(['keyname' => 'HKCU\\Software\\Policies\\Microsoft\\Windows\\System', 'valuename' => 'DisableCMD', 'type' => 'REG_DWORD', 'data' => '1']);
        $this->assertSame(['USER', 'Software\\Policies\\Microsoft\\Windows\\System', 1], [$e->class, $e->keyname, $e->data]);
        $this->assertFalse(GpoEntryValidator::tattoos($e));
        $this->assertTrue(GpoEntryValidator::tattoos(GpoEntryValidator::validate(['class' => 'MACHINE', 'keyname' => 'Software\\Vendor', 'valuename' => 'X', 'type' => 'REG_SZ', 'data' => 'y'])));

        foreach ([
            ['class' => 'MACHINE', 'keyname' => 'HKCU\\Software\\X', 'valuename' => 'V', 'type' => 'REG_SZ', 'data' => 'x'],
            ['class' => 'MACHINE', 'keyname' => 'Software\\X', 'valuename' => 'V', 'type' => 'REG_DWORD', 'data' => '4294967296'],
            ['class' => 'MACHINE', 'keyname' => 'Software\\X', 'valuename' => 'V', 'type' => 'REG_DWORD', 'data' => '-1'],
            ['class' => 'MACHINE', 'keyname' => 'Software\\X', 'valuename' => 'V', 'type' => 'REG_BINARY', 'data' => '00'],
            ['class' => 'MACHINE', 'keyname' => 'Software\\X', 'valuename' => '**delvals.', 'type' => 'REG_SZ', 'data' => ''],
            ['class' => 'OTHER', 'keyname' => 'Software\\X', 'valuename' => 'V', 'type' => 'REG_SZ', 'data' => 'x'],
            ['class' => 'MACHINE', 'keyname' => "Software\\X\x07", 'valuename' => 'V', 'type' => 'REG_SZ', 'data' => 'x'],
        ] as $bad) {
            try {
                GpoEntryValidator::validate($bad);
                $this->fail('accepted '.json_encode($bad));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertTrue((new GpoRegistryEntry('MACHINE', 'K', '**del.V', 'REG_SZ', ''))->readOnly());
    }

    public function test_every_catalog_entry_is_valid_unique_and_its_options_fit_the_type(): void
    {
        $keys = [];
        $identities = [];
        foreach (GpoSettingsCatalog::all() as $entry) {
            $this->assertArrayHasKey($entry['category'], GpoSettingsCatalog::CATEGORIES, $entry['key']);
            $keys[] = $entry['key'];
            $identities[] = $entry['class'].'|'.strtolower($entry['keyname']).'|'.strtolower($entry['valuename']);
            $this->assertDoesNotMatchRegularExpression('/^HK/i', $entry['keyname']);
            $text = $entry['pattern'] !== null && str_contains($entry['pattern'], 'http') ? 'http://wsus.example.org:8530' : '600';
            $sample = is_array($entry['options']) ? array_key_first($entry['options']) : ($entry['range'][0] ?? ($entry['type'] === 'REG_SZ' ? $text : 1));
            foreach (is_array($entry['options']) ? array_keys($entry['options']) : [$sample] as $value) {
                $built = GpoSettingsCatalog::entryFor($entry['key'], (string) $value);
                $this->assertSame($entry['type'], $built->type, $entry['key']);
            }
            $this->assertNotNull(GpoSettingsCatalog::match($entry['class'], strtoupper($entry['keyname']), $entry['valuename']));
        }
        $this->assertSame(count($keys), count(array_unique($keys)));
        $this->assertSame(count($identities), count(array_unique($identities)));
        $this->expectException(InvalidArgumentException::class);
        GpoSettingsCatalog::entryFor('user_disable_cmd', '7');
    }

    public function test_registry_signatures_match_across_spellings_and_hives(): void
    {
        $a = RegistrySignature::normalize('HKEY_LOCAL_MACHINE\\Software\\Policies\\X\\', 'Val');
        $b = RegistrySignature::normalize('hklm:\\SOFTWARE\\\\Policies\\X', 'val');
        $this->assertSame($a['full'], $b['full']);
        $user = RegistrySignature::fromGpo(new GpoRegistryEntry('USER', 'Software\\Policies\\X', 'Val', 'REG_DWORD', 1));
        $this->assertSame('HKCU', $user['hive']);
        $this->assertSame($a['loose'], $user['loose']);
        $this->assertNull(RegistrySignature::normalize('Software\\X', 'V'));
    }
}
