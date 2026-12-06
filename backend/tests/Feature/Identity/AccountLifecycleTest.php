<?php

namespace Tests\Feature\Identity;

use App\Exceptions\ProtectionException;
use App\Integrations\Connectors\Ldap\LdapAdapter;
use App\Models\AuditLog;
use App\Models\ConnectorInstance;
use App\Models\ControlPlaneSetting;
use App\Models\Device;
use App\Models\Identity\DirectoryAdAccount;
use App\Models\Identity\DirectoryUser;
use App\Models\Identity\IdentityLogonEvent;
use App\Models\ProtectionCommand;
use App\Services\Identity\Lifecycle\AdAccountDirectory;
use App\Services\Identity\Lifecycle\AdAccountLifecycleService;
use App\Services\Identity\Lifecycle\LifecycleSettings;
use App\Services\Identity\Lifecycle\SamAccountName;
use App\Services\Identity\Logon\LogonSettings;
use App\Services\Identity\Sync\LdapSyncService;
use App\Services\Integrations\ConnectorManager;
use App\Services\Protection\ProtectionCommandValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\FakeAdAccountDirectory as AD;
use Tests\Support\FakeLdapAdapter;
use Tests\TestCase;

/** Account lifecycle: Samba AD accounts in the managed OU follow the people synced from OpenLDAP. */
class AccountLifecycleTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private const MANAGED = 'OU=DMS Users,DC=dmslab,DC=example';

    private ConnectorInstance $ldap;
    private ConnectorInstance $samba;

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
        $this->samba = $m->create('samba_ad', 'Samba AD', [
            'hosts' => 'dc1.dmslab.example', 'bind_dn' => 'CN=dms-signin,OU=DMS Service Accounts,DC=dmslab,DC=example', 'bind_password' => 'reset-pass-9191',
            'base_dn' => 'DC=dmslab,DC=example', 'managed_ou' => self::MANAGED, 'realm' => 'dmslab.example', 'netbios_domain' => 'dmslab',
        ]);
        $this->samba->forceFill(['enabled' => true])->save();
        app(LogonSettings::class)->set(['ldap_connector_id' => $this->ldap->id, 'samba_connector_id' => $this->samba->id]);
        $this->syncedMinutesAgo(5);
    }

    private function syncedMinutesAgo(int $minutes, ?string $aborted = null): void
    {
        ControlPlaneSetting::query()->updateOrCreate(['key' => 'directory.sync.last.'.$this->ldap->id], ['value' => ['value' => [
            'finished_at' => now()->subMinutes($minutes)->toIso8601String(), 'aborted' => $aborted,
        ]]]);
    }

    private function person(string $username, string $state = 'active'): DirectoryUser
    {
        return DirectoryUser::query()->create([
            'username' => $username, 'display_name' => ucfirst($username), 'state' => $state, 'source' => LdapSyncService::sourceFor($this->ldap), 'external_id' => 'uuid-'.$username,
        ]);
    }

    private function enforce(array $over = []): void
    {
        app(LifecycleSettings::class)->set($over + ['mode' => 'enforce']);
    }

    private function service(): AdAccountLifecycleService
    {
        return app(AdAccountLifecycleService::class);
    }

    public function test_report_mode_is_the_default_and_changes_nothing_in_ad(): void
    {
        $this->person('alice');
        $this->person('bob', 'disabled');
        AD::add('alice', self::MANAGED);
        AD::add('bob', self::MANAGED);

        $report = $this->service()->run();

        $this->assertNull($report['aborted']);
        $this->assertTrue($report['dry_run']);
        $this->assertSame(1, $report['planned']['disable']);
        $this->assertSame(['kind' => 'disable', 'sam' => 'bob', 'detail' => 'disabled'], $report['changes'][0]);
        $this->assertFalse(AD::find('bob')->disabled());
        $this->assertSame([], array_values(array_filter(AD::$calls, fn ($c) => in_array($c[0], ['disable', 'enable', 'move', 'delete'], true))));
    }

    public function test_enforce_disables_leavers_with_the_dms_off_marker_and_enables_them_again(): void
    {
        $this->enforce();
        $alice = $this->person('alice');
        $bob = $this->person('bob', 'disabled');
        $carol = $this->person('carol', 'deleted');
        AD::add('alice', self::MANAGED);
        AD::add('bob', self::MANAGED);
        AD::add('carol', self::MANAGED);

        $report = $this->service()->run();

        $this->assertNull($report['aborted']);
        $this->assertSame(2, $report['done']['disabled']);
        $this->assertFalse(AD::find('alice')->disabled());
        $this->assertTrue(AD::find('bob')->disabled());
        $this->assertTrue(AD::find('bob')->disabledByDms());
        $this->assertStringStartsWith('dms-off:', (string) AD::find('carol')->marker);
        $this->assertContains(['disable', 'bob', 'adminDescription', AD::find('bob')->marker], AD::$calls);
        $link = DirectoryAdAccount::query()->where('sam_account_name', 'bob')->first();
        $this->assertSame($bob->id, $link->directory_user_id);
        $this->assertSame('disabled', $link->state);
        $this->assertSame('disabled', $link->disabled_reason);
        $this->assertNotNull($link->disabled_by_dms_at);
        $this->assertTrue(AuditLog::query()->where('action', 'identity.ad_account.disable')->where('entity_id', $link->id)->exists());

        // Bob is active again: enabled, and the marker makes the next DMS sign-in align the password afresh.
        $bob->forceFill(['state' => 'active'])->save();
        $report = $this->service()->run();
        $this->assertSame(1, $report['done']['enabled']);
        $this->assertFalse(AD::find('bob')->disabled());
        $this->assertSame(AdAccountLifecycleService::MARKER_REENABLED, AD::find('bob')->marker);
        $this->assertSame('enabled', $link->fresh()->state);
        $this->assertNull($link->fresh()->disabled_by_dms_at);
        $this->assertTrue(AD::find('carol')->disabled(), 'still deleted in OpenLDAP');
        $this->assertSame($alice->id, DirectoryAdAccount::query()->where('sam_account_name', 'alice')->value('directory_user_id'));
    }

    public function test_an_account_disabled_by_someone_else_is_never_enabled(): void
    {
        $this->enforce();
        $this->person('dave');
        AD::add('dave', self::MANAGED, disabled: true, marker: 'dms-pwd:20260101000000Z');

        $report = $this->service()->run();

        $this->assertSame(0, $report['done']['enabled']);
        $this->assertTrue(AD::find('dave')->disabled());
        $this->assertSame(['kind' => 'disabled_elsewhere', 'sam' => 'dave'], $report['changes'][0]);
    }

    public function test_the_account_is_matched_by_guid_after_a_rename_in_openldap(): void
    {
        $this->enforce();
        $erin = $this->person('erin');
        AD::add('erin', self::MANAGED);
        $this->service()->run();
        $this->assertSame(1, DirectoryAdAccount::query()->count());

        // OpenLDAP renames erin to erin.k (same entry): the linked account is still hers, so disabling her still finds it.
        $erin->forceFill(['username' => 'erin.k', 'state' => 'disabled'])->save();
        $report = $this->service()->run();

        $this->assertSame(1, $report['done']['disabled']);
        $this->assertTrue(AD::find('erin')->disabled());
    }

    public function test_quarantine_moves_out_and_back_and_must_be_inside_the_managed_ou(): void
    {
        $this->enforce(['move_disabled' => true]);
        $frank = $this->person('frank', 'suspended');
        AD::add('frank', 'OU=Students,'.self::MANAGED);

        $this->service()->run();
        $quarantine = 'OU=Disabled by DMS,'.self::MANAGED;
        $this->assertContains(['ensureOu', $quarantine], AD::$calls);
        $this->assertSame('CN=frank,'.$quarantine, AD::find('frank')->dn);
        $this->assertSame('OU=Students,'.self::MANAGED, DirectoryAdAccount::query()->value('moved_from_dn'));

        $frank->forceFill(['state' => 'active'])->save();
        $this->service()->run();
        $this->assertSame('CN=frank,OU=Students,'.self::MANAGED, AD::find('frank')->dn);
        $this->assertFalse(AD::find('frank')->disabled());

        app(LifecycleSettings::class)->set(['quarantine_ou' => 'OU=Elsewhere,DC=dmslab,DC=example']);
        $report = $this->service()->run();
        $this->assertStringContainsString('must be inside the managed OU', (string) $report['aborted']);
    }

    public function test_nothing_happens_on_a_stale_or_stopped_sync(): void
    {
        $this->enforce();
        $this->person('gina', 'disabled');
        AD::add('gina', self::MANAGED);

        $this->syncedMinutesAgo(60 * 7);
        $report = $this->service()->run();
        $this->assertStringContainsString('hours old', (string) $report['aborted']);

        $this->syncedMinutesAgo(5, 'The directory returned no people at all');
        $report = $this->service()->run();
        $this->assertStringContainsString('last OpenLDAP sync was stopped', (string) $report['aborted']);

        ControlPlaneSetting::query()->where('key', 'directory.sync.last.'.$this->ldap->id)->delete();
        $report = $this->service()->run();
        $this->assertStringContainsString('has not been synced yet', (string) $report['aborted']);

        $this->assertFalse(AD::find('gina')->disabled());
        $this->assertSame([], array_values(array_filter(AD::$calls, fn ($c) => $c[0] === 'open')), 'not even a bind on stale data');
    }

    public function test_the_safety_brake_stops_a_mass_disable_unless_forced(): void
    {
        $this->enforce(['max_changes_per_run' => 3, 'max_percent_per_run' => 10]);
        foreach (range(1, 12) as $i) {
            $this->person('s'.$i, $i <= 5 ? 'disabled' : 'active');
            AD::add('s'.$i, self::MANAGED);
        }

        $report = $this->service()->run();
        $this->assertStringContainsString('would disable or delete 5 AD accounts at once (the limit is 3)', (string) $report['aborted']);
        $this->assertFalse(AD::find('s1')->disabled());

        $report = $this->service()->run(force: true);
        $this->assertNull($report['aborted']);
        $this->assertSame(5, $report['done']['disabled']);
    }

    public function test_orphans_are_reported_then_disabled_after_the_grace_period(): void
    {
        $this->enforce(['orphan_action' => 'disable', 'orphan_grace_hours' => 24]);
        AD::add('ghost', self::MANAGED);
        AD::add('svc-print', self::MANAGED, marker: null); // never aligned by DMS: not ours to judge

        $report = $this->service()->run();
        $this->assertSame(1, $report['accounts']['orphans']);
        $this->assertSame(['kind' => 'orphan', 'sam' => 'ghost'], $report['changes'][0]);
        $this->assertFalse(AD::find('ghost')->disabled());

        DirectoryAdAccount::query()->where('sam_account_name', 'ghost')->update(['orphan_since' => now()->subHours(25)]);
        $report = $this->service()->run();
        $this->assertSame(1, $report['done']['disabled']);
        $this->assertTrue(AD::find('ghost')->disabled());
        $this->assertFalse(AD::find('svc-print')->disabled());
        $this->assertSame(1, DirectoryAdAccount::query()->count());
    }

    public function test_deletion_is_off_by_default_and_only_after_the_configured_days(): void
    {
        $this->enforce();
        $this->person('hank', 'deleted');
        AD::add('hank', self::MANAGED);
        $this->service()->run();
        $this->assertTrue(AD::find('hank')->disabled());
        DirectoryAdAccount::query()->update(['disabled_by_dms_at' => now()->subDays(40)]);

        $this->service()->run();
        $this->assertNotNull(AD::find('hank'), 'never deleted while delete_after_days is 0');

        app(LifecycleSettings::class)->set(['delete_after_days' => 30]);
        $report = $this->service()->run();
        $this->assertSame(1, $report['done']['deleted']);
        $this->assertNull(AD::find('hank'));
        $this->assertSame('deleted', DirectoryAdAccount::query()->value('state'));
    }

    public function test_a_failing_write_is_recorded_and_the_rest_continues(): void
    {
        $this->enforce();
        $this->person('ivan', 'disabled');
        $this->person('jill', 'disabled');
        AD::add('ivan', self::MANAGED);
        AD::add('jill', self::MANAGED);
        AD::$failFor = ['ivan'];

        $report = $this->service()->run();

        $this->assertSame(1, $report['done']['failed']);
        $this->assertSame(1, $report['done']['disabled']);
        $this->assertTrue(AD::find('jill')->disabled());
        $this->assertSame(['kind' => 'failed', 'sam' => 'ivan', 'detail' => 'disable', 'error' => 'Insufficient access rights for ivan'], end($report['changes']));
        $this->assertStringContainsString('Insufficient access', (string) DirectoryAdAccount::query()->where('sam_account_name', 'ivan')->value('last_error'));
    }

    public function test_recent_sessions_are_logged_off_only_on_agents_that_target_one_user(): void
    {
        $this->enforce();
        $this->person('kate', 'disabled');
        AD::add('kate', self::MANAGED);
        $new = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB-NEW', 'os_name' => 'Windows 11', 'agent_version' => '1.9.0', 'status' => 'online', 'tags' => []]);
        $old = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB-OLD', 'os_name' => 'Windows 11', 'agent_version' => '1.8.2', 'status' => 'online', 'tags' => []]);
        $far = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB-FAR', 'os_name' => 'Windows 11', 'agent_version' => '1.9.0', 'status' => 'online', 'tags' => []]);
        $service = (string) Str::uuid();
        foreach ([[$new, 1], [$old, 1], [$far, 30]] as $i => [$device, $hoursAgo]) {
            IdentityLogonEvent::query()->create(['service_id' => $service, 'request_id' => 'r'.$i, 'at' => now()->subHours($hoursAgo), 'username' => 'Kate', 'device_id' => $device->id, 'op' => 'logon', 'result' => 'aligned']);
        }

        $report = $this->service()->run();

        $this->assertSame(1, $report['done']['logoffs']);
        $commands = ProtectionCommand::query()->where('action', 'power')->get();
        $this->assertCount(1, $commands);
        $this->assertSame($new->id, $commands[0]->device_id);
        $this->assertSame('logoff', $commands[0]->params['action']);
        $this->assertSame('kate', $commands[0]->params['user']);
    }

    public function test_the_lifecycle_account_is_used_when_set(): void
    {
        $this->person('lena');
        AD::add('lena', self::MANAGED);
        $this->service()->run();
        $this->assertSame('CN=dms-signin,OU=DMS Service Accounts,DC=dmslab,DC=example', AD::$bound);

        $m = app(ConnectorManager::class);
        $m->update($this->samba->fresh(), 'Samba AD', array_merge((array) $this->samba->fresh()->config, [
            'sync_bind_dn' => 'CN=dms-sync,OU=DMS Service Accounts,DC=dmslab,DC=example', 'sync_bind_password' => 'sync-pass-777',
        ]), null);
        $this->service()->run();
        $this->assertSame('CN=dms-sync,OU=DMS Service Accounts,DC=dmslab,DC=example', AD::$bound);
    }

    public function test_due_follows_the_mode_and_interval_and_run_due_runs_it(): void
    {
        $this->assertTrue($this->service()->due());
        app(LifecycleSettings::class)->set(['mode' => 'off']);
        $this->assertFalse($this->service()->due());
        $this->assertFalse($this->service()->enabled());

        app(LifecycleSettings::class)->set(['mode' => 'report', 'interval_minutes' => 15]);
        $this->artisan('dms:identity:run-due')->assertSuccessful();
        $this->assertNotNull($this->service()->lastReport());
        $this->assertFalse($this->service()->due());
        $this->travel(16)->minutes();
        $this->assertTrue($this->service()->due());
    }

    public function test_the_page_with_runs_previews_and_accounts_is_fully_turkish(): void
    {
        $this->enforce(['orphan_action' => 'report']);
        $this->person('nora', 'disabled');
        $this->person('omar');
        $this->person('pia');
        AD::add('nora', self::MANAGED);
        AD::add('omar', self::MANAGED, disabled: true);
        AD::add('pia', self::MANAGED);
        AD::add('quinn', self::MANAGED);
        AD::$failFor = ['pia'];
        $this->service()->run(preview: true);
        $this->service()->run();
        $this->actingAs($this->makeUser(['identity.logon.view', 'identity.logon.manage']));

        foreach ([[], ['state' => 'disabled'], ['filter' => 'problems']] as $query) {
            $html = (string) $this->get(route('admin.identity.logon.lifecycle', $query))->assertOk()->getContent();
            $this->assertSame([], app(\App\Support\UiTextLocalizer::class)->untranslated($html, 'tr', ['DMS', 'OpenLDAP', 'AD']), 'query '.json_encode($query));
        }
    }

    public function test_sam_account_name_mapping_matches_the_authentication_service(): void
    {
        $this->assertSame('alice', SamAccountName::map('alice'));
        $this->assertSame('a.b-c_d', SamAccountName::map('a.b-c_d'));
        $this->assertNull(SamAccountName::map(''));
        $this->assertNull(SamAccountName::map(str_repeat('x', 21)));
        $this->assertNull(SamAccountName::map('a@b'));
        $this->assertNull(SamAccountName::map('trailing.'));
        $this->assertNull(SamAccountName::map(' lead'));
    }

    public function test_power_logoff_accepts_a_user_only_for_logoff(): void
    {
        $v = app(ProtectionCommandValidator::class);
        $this->assertSame('kate', $v->normalize('power', ['action' => 'logoff', 'user' => 'kate'])['user']);
        $this->assertArrayNotHasKey('user', $v->normalize('power', ['action' => 'logoff']));
        $this->expectException(ProtectionException::class);
        $v->normalize('power', ['action' => 'restart', 'user' => 'kate']);
    }

    public function test_page_settings_preview_and_run_need_the_right_permissions(): void
    {
        $this->person('mona', 'disabled');
        AD::add('mona', self::MANAGED);
        $view = $this->makeUser(['identity.logon.view']);
        $manage = $this->makeUser(['identity.logon.view', 'identity.logon.manage']);
        $none = $this->makeUser(['devices.read']);

        $this->actingAs($none)->get(route('admin.identity.logon.lifecycle'))->assertForbidden();
        $this->actingAs($view)->get(route('admin.identity.logon.lifecycle'))->assertOk()
            ->assertSee('data-page-help', false)->assertSee('data-lifecycle-not-enforcing', false)->assertDontSee(route('admin.identity.logon.lifecycle.preview'), false);
        $this->actingAs($view)->post(route('admin.identity.logon.lifecycle.preview'))->assertForbidden();
        $this->actingAs($view)->post(route('admin.identity.logon.lifecycle.update'), ['mode' => 'enforce'])->assertForbidden();

        $this->actingAs($manage)->post(route('admin.identity.logon.lifecycle.preview'))->assertRedirect()->assertSessionHas('status');
        $this->actingAs($manage)->get(route('admin.identity.logon.lifecycle'))->assertOk()->assertSee(route('admin.identity.logon.lifecycle.preview'), false)
            ->assertSee('data-lifecycle-report="preview"', false)->assertSee('<span translate="no">mona</span>', false);

        // Run refuses outside enforce mode; forcing needs the typed word.
        $this->actingAs($manage)->post(route('admin.identity.logon.lifecycle.run'))->assertSessionHasErrors('mode');
        $input = ['mode' => 'enforce', 'interval_minutes' => 15, 'max_sync_age_hours' => 6, 'reenable' => '1', 'orphan_action' => 'report', 'orphan_grace_hours' => 24,
            'delete_after_days' => 0, 'max_changes_per_run' => 25, 'max_percent_per_run' => 10, 'logoff_sessions' => '1', 'quarantine_ou' => ''];
        $this->actingAs($manage)->post(route('admin.identity.logon.lifecycle.update'), $input)->assertSessionHas('status', 'Account lifecycle settings saved.');
        $this->assertTrue(AuditLog::query()->where('action', 'identity.lifecycle.settings.updated')->exists());
        $this->actingAs($manage)->post(route('admin.identity.logon.lifecycle.run'), ['force' => '1', 'confirm' => 'nope'])->assertSessionHasErrors('confirm');
        $this->actingAs($manage)->post(route('admin.identity.logon.lifecycle.run'))->assertSessionHas('status');
        $this->assertTrue(AD::find('mona')->disabled());
        $this->actingAs($manage)->get(route('admin.identity.logon.lifecycle', ['state' => 'disabled']))->assertOk()->assertSee('data-lifecycle-report="run"', false);

        $this->actingAs($manage)->post(route('admin.identity.logon.lifecycle.update'), ['quarantine_ou' => 'not a dn'] + $input)->assertSessionHasErrors('quarantine_ou');
    }
}
