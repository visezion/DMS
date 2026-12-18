<?php

namespace Tests\Feature\Web;

use App\Integrations\Connectors\Ldap\LdapAdapter;
use App\Models\ConnectorInstance;
use App\Models\ControlPlaneSetting;
use App\Models\Identity\DirectoryAdAccount;
use App\Models\Identity\DirectoryUser;
use App\Models\Identity\IdentityRoleRule;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Identity\Lifecycle\AdAccountDirectory;
use App\Services\Identity\Lifecycle\LifecycleSettings;
use App\Services\Identity\Logon\LogonSettings;
use App\Services\Identity\Sync\LdapSyncService;
use App\Services\Integrations\ConnectorManager;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FakeAdAccountDirectory as AD;
use Tests\Support\FakeLdapAdapter;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Modern view, Windows sign-in: the account lifecycle "Timeline" and the role rules "Rules" app keep every route, field and safety form. */
class ModernDeskLogonRulesTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private const MANAGED = 'OU=DMS Users,DC=dmslab,DC=example';

    private ConnectorInstance $ldap;

    protected function setUp(): void
    {
        parent::setUp();
        AD::reset();
        FakeLdapAdapter::reset();
        $this->app->bind(LdapAdapter::class, FakeLdapAdapter::class);
        $this->app->bind(AdAccountDirectory::class, AD::class);
        $m = app(ConnectorManager::class);
        $this->ldap = $m->create('ldap', 'OpenLDAP', [
            'host' => 'ldap.example.org', 'encryption' => 'ldaps', 'base_dn' => 'dc=example,dc=org', 'bind_dn' => 'cn=search,dc=example,dc=org',
            'bind_password' => 'search-pass-4242', 'attr_username' => 'uid',
        ]);
        $samba = $m->create('samba_ad', 'Samba AD', [
            'hosts' => 'dc1.dmslab.example', 'bind_dn' => 'CN=dms-signin,OU=DMS Service Accounts,DC=dmslab,DC=example', 'bind_password' => 'reset-pass-9191',
            'base_dn' => 'DC=dmslab,DC=example', 'managed_ou' => self::MANAGED, 'realm' => 'dmslab.example', 'netbios_domain' => 'dmslab',
        ]);
        $samba->forceFill(['enabled' => true])->save();
        app(LogonSettings::class)->set(['ldap_connector_id' => $this->ldap->id, 'samba_connector_id' => $samba->id]);
        ControlPlaneSetting::query()->updateOrCreate(['key' => 'directory.sync.last.'.$this->ldap->id], ['value' => ['value' => [
            'finished_at' => now()->subMinutes(5)->toIso8601String(), 'aborted' => null,
        ]]]);
    }

    private function operator(array $permissions): User
    {
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'slug' => 'op-'.Str::random(6), 'name' => 'Operator']);
        $role->permissions()->sync(array_map(fn ($s) => (string) Permission::query()->firstOrCreate(['slug' => $s], ['name' => $s])->id, $permissions));
        $user = User::factory()->create();
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    public function test_lifecycle_is_a_timeline_with_the_same_routes_and_fields(): void
    {
        app(LifecycleSettings::class)->set(['mode' => 'enforce']);
        DirectoryUser::query()->create(['username' => 'nora', 'display_name' => 'Nora', 'state' => 'disabled', 'source' => LdapSyncService::sourceFor($this->ldap), 'external_id' => 'uuid-nora']);
        AD::add('nora', self::MANAGED);
        $admin = $this->grantSuperAdmin(User::factory()->create());

        $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route('admin.identity.logon.lifecycle'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mud mud-lc', $html);
        $this->assertStringContainsString('data-stage="disabled"', $html);
        foreach (['admin.identity.logon.lifecycle.preview', 'admin.identity.logon.lifecycle.run', 'admin.identity.logon.lifecycle.update'] as $name) {
            $this->assertStringContainsString('action="'.route($name).'"', $html, $name);
        }
        foreach (['mode', 'interval_minutes', 'max_sync_age_hours', 'reenable', 'logoff_sessions', 'move_disabled', 'quarantine_ou', 'delete_after_days', 'orphan_action', 'orphan_grace_hours', 'max_changes_per_run', 'max_percent_per_run'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html, $field);
        }
        // The safety limit override still needs the typed phrase.
        $this->assertStringContainsString('name="force" value="1"', $html);
        $this->assertStringContainsString('name="confirm"', $html);
        $this->assertStringContainsString('name="_token"', $html);
        $this->assertStringContainsString('data-dir-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-dir-classic] { display: none !important; }', $html);
    }

    public function test_lifecycle_not_enforcing_warning_and_viewer_without_run_forms(): void
    {
        $viewer = $this->operator(['identity.logon.view']);
        $html = (string) $this->actingAs($viewer)->withSession(['locale' => 'en'])->get(route('admin.identity.logon.lifecycle'))->assertOk()->getContent();
        $this->assertStringContainsString('data-lifecycle-not-enforcing', $html);
        $this->assertStringContainsString('People who lose access in OpenLDAP still have a working Windows account.', $html);
        $this->assertStringNotContainsString(route('admin.identity.logon.lifecycle.preview'), $html);
        $this->assertStringNotContainsString(route('admin.identity.logon.lifecycle.run'), $html);
    }

    public function test_roles_are_rule_cards_with_the_same_approval_forms(): void
    {
        $admin = $this->grantSuperAdmin(User::factory()->create());
        $this->actingAs($admin)->post(route('admin.identity.logon.roles.store'), [
            'name' => 'Students', 'priority' => 10, 'enabled' => 1, 'match' => 'all',
            'cond_attribute' => ['department'], 'cond_op' => ['equals'], 'cond_value' => ['Science'], 'target_ou' => 'Students', 'ad_groups' => 'DMS Students',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.identity.logon.roles.store'), [
            'name' => 'Staff admins', 'priority' => 20, 'enabled' => 1, 'match' => 'all', 'privileged' => 1,
            'cond_attribute' => ['group'], 'cond_op' => ['equals'], 'cond_value' => ['it-staff'], 'ad_groups' => 'DMS Local Admins', 'confirm_password' => 'password',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $rule = IdentityRoleRule::query()->where('name', 'Students')->firstOrFail();
        $priv = IdentityRoleRule::query()->where('name', 'Staff admins')->firstOrFail();
        // An edit without the password takes it out of effect: it now needs a confirmed request.
        app(\App\Services\Identity\Roles\RoleRuleService::class)->update($priv, ['name' => 'Staff admins', 'priority' => 20, 'enabled' => true, 'match' => 'all', 'conditions' => [['attribute' => 'group', 'op' => 'in', 'value' => 'it-staff,helpdesk']], 'target_ou' => '', 'ad_groups' => 'DMS Local Admins'], $admin->id);

        $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route('admin.identity.logon.roles'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mud mud-rl', $html);
        $this->assertStringContainsString('data-mu-role-rule="'.$rule->id.'"', $html);
        $this->assertStringContainsString('action="'.route('admin.identity.logon.roles.destroy', $rule).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.identity.logon.roles.store').'"', $html);
        // The privileged rule must still ask for a request with a reason and the own password.
        $this->assertStringContainsString('action="'.route('admin.identity.logon.roles.request', $priv).'"', $html);
        $this->assertStringContainsString('name="reason"', $html);
        $this->assertStringContainsString('name="confirm_password"', $html);
        $this->assertStringContainsString("return confirm('Delete this rule?", $html);
        foreach (['cond_attribute[]', 'cond_op[]', 'cond_value[]', 'exc_attribute[]', 'target_ou', 'ad_groups', 'privileged', 'priority'] as $f) {
            $this->assertStringContainsString('name="'.$f.'"', $html, $f);
        }
        $this->assertStringContainsString('data-dir-classic', $html);

        $viewer = $this->operator(['identity.logon.view']);
        $v = (string) $this->actingAs($viewer)->withSession(['locale' => 'en'])->get(route('admin.identity.logon.roles'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-mu-role-rule-form', $v);
        $this->assertStringNotContainsString('roles.destroy', $v);
        $this->assertStringNotContainsString('/destroy', $v);
        $this->assertStringNotContainsString('name="confirm_password"', $v);
    }

    public function test_both_pages_are_translated(): void
    {
        app(LifecycleSettings::class)->set(['mode' => 'report']);
        $admin = $this->grantSuperAdmin(User::factory()->create());
        $this->actingAs($admin)->post(route('admin.identity.logon.roles.store'), [
            'name' => 'Students', 'priority' => 10, 'enabled' => 1, 'match' => 'all',
            'cond_attribute' => ['department'], 'cond_op' => ['equals'], 'cond_value' => ['Science'], 'target_ou' => 'Students', 'ad_groups' => 'DMS Students',
        ]);

        foreach (['admin.identity.logon.lifecycle', 'admin.identity.logon.roles'] as $name) {
            $en = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route($name))->getContent();
            $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr', ['DMS', 'OpenLDAP', 'AD'])), $name);
        }
    }
}
