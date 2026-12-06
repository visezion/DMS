<?php

namespace Tests\Feature\GroupPolicy;

use App\Integrations\Connectors\SambaAdConnector;
use App\Models\AuditLog;
use App\Models\ConnectorInstance;
use App\Models\GroupPolicy\GpoCatalogEntry;
use App\Services\GroupPolicy\GroupPolicyAvailability;
use App\Services\GroupPolicy\SambaTool\SshSambaToolRunner;
use App\Services\GroupPolicy\Setup\PhpLdapSambaDirectoryAdmin;
use App\Services\GroupPolicy\Setup\SambaDirectoryAdmin;
use App\Services\GroupPolicy\Setup\SambaSetupService;
use App\Services\Integrations\ConnectorManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\FakeSambaDirectoryAdmin;
use Tests\Support\FakeSambaToolRunner;
use Tests\Support\GroupPolicyFixtures;
use Tests\TestCase;

/** Setting the domain up from the console (no manual work on a DC), and the organisation's own settings in the editor list. */
class GpoSetupAndCatalogTest extends TestCase
{
    use CreatesProtectionFixtures;
    use GroupPolicyFixtures;
    use RefreshDatabase;

    private const ADMIN_PASSWORD = 'Admin-Pass-0042-xyz';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGroupPolicy();
        FakeSambaDirectoryAdmin::reset();
        $this->app->bind(SambaDirectoryAdmin::class, FakeSambaDirectoryAdmin::class);
    }

    public function test_a_connection_without_any_dms_account_can_be_created_and_enabled(): void
    {
        $m = app(ConnectorManager::class);
        $instance = $m->create('samba_ad', 'Samba AD', [
            'hosts' => 'dc1.dmslab.example', 'base_dn' => self::BASE, 'managed_ou' => 'OU=DMS Users,'.self::BASE, 'realm' => 'dmslab.example', 'netbios_domain' => 'DMSLAB',
        ]);
        $m->setEnabled($instance, true);
        $this->assertTrue($instance->fresh()->enabled);
        $health = app(SambaAdConnector::class)->health($m->context($instance->fresh()));
        $this->assertFalse($health->ok);
        $this->assertStringContainsString('Set up automatically', (string) $health->message);
    }

    public function test_the_automatic_setup_creates_accounts_rights_and_stores_them_without_the_admin_password(): void
    {
        $instance = $this->sambaConnection(withAdmin: false);
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.gpo.setup.run'), ['admin_user' => 'Administrator', 'admin_password' => self::ADMIN_PASSWORD, 'gpo' => '1', 'signin' => '1', 'password_policy' => '1'])
            ->assertRedirect()->assertSessionHas('status');

        $this->assertSame(['open', 'Administrator', strlen(self::ADMIN_PASSWORD)], FakeSambaDirectoryAdmin::$calls[0]);
        $this->assertContains(['sid', 'Administrator'], FakeSambaDirectoryAdmin::$calls);
        $this->assertContains(['delete', 'dms-gpo', 'OU=DMS Service Accounts,'.self::BASE, 'DMS Group Policy'], FakeSambaDirectoryAdmin::$calls);
        $this->assertContains(['account', 'dms-signin', 'OU=DMS Service Accounts,'.self::BASE, 32], FakeSambaDirectoryAdmin::$calls);

        // Delegation and password rules ran with samba-tool as the administrator.
        $dsacl = array_values(array_filter(FakeSambaToolRunner::$calls, fn ($c) => $c['prefix'] === ['dsacl'] && $c['sub'] === 'set' && in_array('--objectdn=OU=DMS Users,'.self::BASE, $c['options'], true)));
        $this->assertCount(4, $dsacl, 'create users, reset password, userAccountControl, marker; never full control');
        $this->assertSame('Administrator', $dsacl[0]['target']['user']);
        $sddl = implode(' ', array_map(fn ($c) => $c['options'][1], $dsacl));
        $this->assertStringNotContainsString(';GA;', $sddl);
        $this->assertStringContainsString(';CR;00299570-246d-11d0-a768-00aa006e0529;', $sddl);
        $this->assertStringContainsString(';WP;bf967919-0de6-11d0-a285-00aa003049e2;', $sddl, 'the marker attribute (adminDescription) from the schema');
        // The full control older versions granted is removed.
        $deleted = array_values(array_filter(FakeSambaToolRunner::$calls, fn ($c) => $c['prefix'] === ['dsacl'] && $c['sub'] === 'delete'));
        $this->assertStringContainsString(';GA;', $deleted[0]['options'][1]);
        // Password rules: a fine-grained policy for the DMS group only; the domain-wide settings are not touched.
        $pso = collect(FakeSambaToolRunner::$calls)->first(fn ($c) => $c['prefix'] === ['domain', 'passwordsettings', 'pso'] && $c['sub'] === 'create');
        $this->assertContains('--complexity=off', $pso['options']);
        $this->assertContains('--account-lockout-threshold=10', $pso['options']);
        $this->assertSame(['DMS OpenLDAP users', '10'], $pso['positionals']);
        $this->assertNotNull(collect(FakeSambaToolRunner::$calls)->first(fn ($c) => $c['sub'] === 'apply' && $c['positionals'] === ['DMS OpenLDAP users', 'dms-password-policy']));
        $this->assertNull(collect(FakeSambaToolRunner::$calls)->first(fn ($c) => $c['prefix'] === ['domain', 'passwordsettings']), 'domain-wide rules unchanged');
        $this->assertContains(['ensureGroup', 'CN=DMS OpenLDAP Password Policy,OU=DMS Service Accounts,'.self::BASE, 'dms-password-policy'], FakeSambaDirectoryAdmin::$calls);
        $context = app(ConnectorManager::class)->context($instance->fresh());
        $this->assertSame('Administrator', $context->config('gpo_admin_user'));
        $this->assertSame(self::ADMIN_PASSWORD, (string) $context->secret('gpo_admin_password'));
        $this->assertSame('CN=dms-signin,OU=DMS Service Accounts,'.self::BASE, $context->config('bind_dn'));
        $this->assertSame(32, strlen((string) $context->secret('bind_password')));
        $this->assertSame('CN=DMS OpenLDAP Password Policy,OU=DMS Service Accounts,'.self::BASE, $context->config('password_policy_group_dn'));
        // Stored encrypted (the raw column never holds it), and never in the audit log.
        $this->assertStringNotContainsString(self::ADMIN_PASSWORD, json_encode($instance->fresh()->getAttributes()));
        $this->assertStringNotContainsString(self::ADMIN_PASSWORD, json_encode(AuditLog::query()->get()->toArray()));
        $this->assertTrue(app(GroupPolicyAvailability::class)->management()->available);
    }

    public function test_the_lifecycle_account_and_restoring_domain_password_rules(): void
    {
        $instance = $this->sambaConnection(withAdmin: false);
        FakeSambaDirectoryAdmin::$users = ['CN=alice,OU=DMS Users,'.self::BASE];
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.gpo.setup.run'), ['admin_user' => 'Administrator', 'admin_password' => self::ADMIN_PASSWORD, 'lifecycle' => '1', 'password_policy' => '1', 'restore_password_rules' => '1'])
            ->assertRedirect()->assertSessionHas('status');

        $this->assertContains(['account', 'dms-sync', 'OU=DMS Service Accounts,'.self::BASE, 32], FakeSambaDirectoryAdmin::$calls);
        $sddl = collect(FakeSambaToolRunner::$calls)->filter(fn ($c) => $c['prefix'] === ['dsacl'] && $c['sub'] === 'set' && in_array('--objectdn=OU=DMS Users,'.self::BASE, $c['options'], true))
            ->map(fn ($c) => $c['options'][1])->implode(' ');
        $this->assertStringContainsString(';WP;bf967a68-0de6-11d0-a285-00aa003049e2;', $sddl, 'userAccountControl');
        $this->assertStringNotContainsString('00299570-246d-11d0-a768-00aa006e0529', $sddl, 'the lifecycle account cannot reset passwords');
        $this->assertStringNotContainsString(';GA;', $sddl);
        // People who signed in before join the password policy group; the sign-in account may add new ones.
        $this->assertContains(['group', 'dms-password-policy', 'CN=alice,OU=DMS Users,'.self::BASE], FakeSambaDirectoryAdmin::$calls);
        $this->assertNotNull(collect(FakeSambaToolRunner::$calls)->first(fn ($c) => $c['sub'] === 'set' && in_array('--objectdn=CN=DMS OpenLDAP Password Policy,OU=DMS Service Accounts,'.self::BASE, $c['options'], true)));
        $defaults = collect(FakeSambaToolRunner::$calls)->first(fn ($c) => $c['prefix'] === ['domain', 'passwordsettings']);
        $this->assertSame(['--complexity=on', '--history-length=24', '--min-pwd-length=7', '--min-pwd-age=1'], $defaults['options']);
        $context = app(ConnectorManager::class)->context($instance->fresh());
        $this->assertSame('CN=dms-sync,OU=DMS Service Accounts,'.self::BASE, $context->config('sync_bind_dn'));
        $this->assertSame(32, strlen((string) $context->secret('sync_bind_password')));

        // Role-rule groups: an OU of their own, and group rights there only (create groups, write member), never on the managed OU.
        $groupsOu = 'OU=DMS Groups,OU=DMS Users,'.self::BASE;
        $this->assertSame($groupsOu, $context->config('groups_ou'));
        $groupSddl = collect(FakeSambaToolRunner::$calls)->filter(fn ($c) => $c['prefix'] === ['dsacl'] && $c['sub'] === 'set' && in_array('--objectdn='.$groupsOu, $c['options'], true))
            ->map(fn ($c) => $c['options'][1])->implode(' ');
        $this->assertStringContainsString(';CC;bf967a9c-0de6-11d0-a285-00aa003049e2;', $groupSddl, 'create groups');
        $this->assertStringContainsString(';WP;bf9679c0-0de6-11d0-a285-00aa003049e2;bf967a9c-0de6-11d0-a285-00aa003049e2;', $groupSddl, 'write member of groups');
        $this->assertStringNotContainsString('bf967a9c-0de6-11d0-a285-00aa003049e2', $sddl, 'no group rights on the managed OU');
    }

    public function test_an_existing_policy_is_updated_and_a_missing_dsacl_delete_is_reported_not_fatal(): void
    {
        $this->sambaConnection(withAdmin: false);
        FakeSambaToolRunner::$fail['delete'] = 'Unknown command "delete"';
        FakeSambaToolRunner::$fail['create'] = 'PSO "DMS OpenLDAP users" already exists';
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.gpo.setup.run'), ['admin_user' => 'Administrator', 'admin_password' => self::ADMIN_PASSWORD, 'signin' => '1', 'password_policy' => '1'])
            ->assertSessionHas('status');
        $log = collect(session('gpo_setup_log'));
        $this->assertStringContainsString('by hand', $log->firstWhere('step', 'Remove the full control older DMS versions granted')['detail']);
        $this->assertNotNull(collect(FakeSambaToolRunner::$calls)->first(fn ($c) => $c['prefix'] === ['domain', 'passwordsettings', 'pso'] && $c['sub'] === 'set'));
    }

    public function test_group_policy_needs_the_built_in_administrator(): void
    {
        $instance = $this->sambaConnection(withAdmin: false);
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.gpo.setup.run'), ['admin_user' => 'helpdesk-admin', 'admin_password' => self::ADMIN_PASSWORD, 'gpo' => '1'])->assertSessionHas('warning');
        $failed = collect(session('gpo_setup_log'))->firstWhere('ok', false);
        $this->assertStringContainsString('built-in Administrator', $failed['detail']);
        $this->assertSame('', (string) app(ConnectorManager::class)->context($instance->fresh())->config('gpo_admin_user'));
    }

    public function test_a_failed_step_stops_the_setup_and_says_why(): void
    {
        $this->sambaConnection(withAdmin: false);
        FakeSambaDirectoryAdmin::$failOpen = 'The domain controller refused the administrator login: Invalid credentials';
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.gpo.setup.run'), ['admin_user' => 'Administrator', 'admin_password' => 'wrong', 'gpo' => '1'])->assertSessionHas('warning');
        $log = session('gpo_setup_log');
        $this->assertFalse($log[0]['ok']);
        $this->assertStringContainsString('Invalid credentials', $log[0]['detail']);
        $this->assertCount(1, $log);
        $this->assertSame('', (string) app(ConnectorManager::class)->context(ConnectorInstance::query()->sole())->config('gpo_admin_user'));
    }

    public function test_setup_needs_both_group_policy_and_settings_permissions(): void
    {
        $this->sambaConnection(withAdmin: false);
        $this->actingAs($this->makeUser(['gpo.view', 'gpo.manage']));
        $this->get(route('admin.gpo.setup'))->assertOk()->assertDontSee('data-gpo-setup-form', false);
        $this->post(route('admin.gpo.setup.run'), ['admin_user' => 'Administrator', 'admin_password' => 'x', 'gpo' => '1'])->assertForbidden();
        $this->actingAs($this->makeUser(['gpo.view']));
        $this->get(route('admin.gpo.setup'))->assertForbidden();
    }

    public function test_ssh_setup_from_windows_needs_a_trusted_host_key_first(): void
    {
        config(['gpo.os_family' => 'Windows']);
        $this->sambaConnection(withAdmin: false, extra: ['gpo_channel' => 'ssh', 'ssh_user' => 'labadmin', 'ssh_password' => 'ssh-pass-1234']);
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.gpo.setup.run'), ['admin_user' => 'Administrator', 'admin_password' => self::ADMIN_PASSWORD, 'gpo' => '1'])->assertSessionHasErrors('gpo');
        $this->assertSame([], FakeSambaDirectoryAdmin::$calls);
        $this->get(route('admin.gpo.setup'))->assertOk()->assertSee('Read the host key');
    }

    public function test_generated_passwords_are_strong(): void
    {
        $a = SambaSetupService::password();
        $this->assertSame(32, strlen($a));
        $this->assertMatchesRegularExpression('/[A-Z]/', $a);
        $this->assertMatchesRegularExpression('/[a-z]/', $a);
        $this->assertMatchesRegularExpression('/[0-9]/', $a);
        $this->assertMatchesRegularExpression('/[-_.!@%+=]/', $a);
        $this->assertNotSame($a, SambaSetupService::password());
    }

    public function test_ssh_helpers(): void
    {
        $line = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';
        $hex = SshSambaToolRunner::fingerprint($line);
        $this->assertSame(64, strlen($hex));
        $this->assertSame($hex, SshSambaToolRunner::normalizePin('SHA256:'.rtrim(base64_encode(hex2bin($hex)), '=')));
        $this->assertSame($hex, SshSambaToolRunner::normalizePin(strtoupper($hex)));
        $this->assertSame("'a'\\''b'", SshSambaToolRunner::quote("a'b"));
        $this->assertSame('S-1-5-21-1778993832-1908058300-2445660630-512', PhpLdapSambaDirectoryAdmin::sidToString(hex2bin('010500000000000515000000a84a096abca8ba71d6d1c59100020000')));
    }

    public function test_own_settings_can_be_added_edited_used_and_deleted(): void
    {
        $this->sambaConnection();
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.gpo.catalog.store'), [
            'label' => 'Block the Xbox app', 'class' => 'MACHINE', 'keyname' => 'HKLM\\Software\\Policies\\Vendor\\Xbox', 'valuename' => 'Block', 'type' => 'REG_DWORD', 'options' => "1 = Blocked\n0 = Allowed",
        ])->assertRedirect(route('admin.gpo.catalog'));
        $entry = GpoCatalogEntry::query()->sole();
        $this->assertSame(['Software\\Policies\\Vendor\\Xbox', ['1' => 'Blocked', '0' => 'Allowed']], [$entry->keyname, $entry->options]);
        $this->get(route('admin.gpo.catalog'))->assertOk()->assertSee('Block the Xbox app');

        // Duplicates of built-in values and invalid values are refused.
        $this->post(route('admin.gpo.catalog.store'), ['label' => 'Dup', 'class' => 'USER', 'keyname' => 'Software\\Policies\\Microsoft\\Windows\\System', 'valuename' => 'DisableCMD', 'type' => 'REG_DWORD'])->assertSessionHasErrors('gpo');
        $this->post(route('admin.gpo.catalog.store'), ['label' => 'Bad', 'class' => 'MACHINE', 'keyname' => 'Software\\X', 'valuename' => 'V', 'type' => 'REG_DWORD', 'options' => 'abc = Text'])->assertSessionHasErrors('gpo');

        $this->post(route('admin.gpo.catalog.update', $entry->id), ['label' => 'Block Xbox', 'class' => 'MACHINE', 'keyname' => 'Software\\Policies\\Vendor\\Xbox', 'valuename' => 'Block', 'type' => 'REG_DWORD', 'range_min' => 0, 'range_max' => 1])->assertRedirect();
        $this->assertSame([0, 1, null], [$entry->fresh()->range_min, $entry->fresh()->range_max, $entry->fresh()->options]);

        // It appears in the GPO editor and can be saved to a GPO.
        FakeSambaToolRunner::$settings[self::LAB_GPO] = [];
        $this->post(route('admin.gpo.settings.read', trim(self::LAB_GPO, '{}')));
        $this->get(route('admin.gpo.show', trim(self::LAB_GPO, '{}')))->assertOk()->assertSee('Your own settings')->assertSee('Block Xbox');
        $this->post(route('admin.gpo.settings', trim(self::LAB_GPO, '{}')), ['base_version' => 65537, 'catalog' => ['custom_'.$entry->id => '1']])->assertSessionHasNoErrors();
        $load = collect(FakeSambaToolRunner::$calls)->firstWhere('sub', 'load');
        $this->assertSame([['keyname' => 'Software\\Policies\\Vendor\\Xbox', 'valuename' => 'Block', 'class' => 'MACHINE', 'type' => 'REG_DWORD', 'data' => 1]], $load['content']);

        $this->post(route('admin.gpo.catalog.destroy', $entry->id))->assertRedirect();
        $this->assertSame(0, GpoCatalogEntry::query()->count());
    }
}
