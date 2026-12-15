<?php

namespace Tests\Feature\Identity;

use App\Integrations\Connectors\Ldap\LdapAdapter;
use App\Models\AuditLog;
use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\Identity\IdentityLogonEvent;
use App\Models\Identity\IdentityLogonService;
use App\Models\JobRun;
use App\Models\PkiCertificate;
use App\Services\Identity\IdentityJobs;
use App\Services\Identity\Logon\LogonEventService;
use App\Services\Identity\Logon\LogonJobService;
use App\Services\Identity\Logon\LogonServiceManager;
use App\Services\Identity\Logon\LogonSettings;
use App\Services\Integrations\ConnectorManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\FakeLdapAdapter as F;
use Tests\TestCase;

/** Windows sign-in backend: built-in service channel, events, settings, pages, agent job types, retention. */
class WindowsSignInTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private const SEARCH_PASSWORD = 'search-pass-4242-xyz';
    private const RESET_PASSWORD = 'reset-pass-9191-abc';

    private string $tokenDir;

    protected function setUp(): void
    {
        parent::setUp();
        F::reset();
        $this->app->bind(LdapAdapter::class, F::class);
        $this->tokenDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-logon-token-'.bin2hex(random_bytes(4));
        config(['dms.identity_token_dir' => $this->tokenDir]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tokenDir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tokenDir);
        parent::tearDown();
    }

    private function manager(): LogonServiceManager
    {
        return app(LogonServiceManager::class);
    }

    /**
     * Enables the service and reads the plain token from the token file, as the service on the server would. New installs have legacy
     * unsealed delivery off; these tests exercise the bearer-only channel, so it is switched on here (sealed delivery: SealedSecretDeliveryTest).
     */
    private function token(): string
    {
        $this->manager()->enable(null);
        $this->manager()->setAllowLegacy($this->manager()->current(), true, null);

        return trim((string) file_get_contents($this->manager()->tokenPath()));
    }

    /** @return array<string,string> */
    private function auth(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    private function connectors(array $sambaExtra = [], array $ldapExtra = []): array
    {
        $m = app(ConnectorManager::class);
        $ldap = $m->create('ldap', 'OpenLDAP', array_merge([
            'host' => 'ldap.example.org', 'encryption' => 'ldaps', 'base_dn' => 'dc=example,dc=org', 'bind_dn' => 'cn=search,dc=example,dc=org',
            'bind_password' => self::SEARCH_PASSWORD, 'attr_username' => 'uid',
        ], $ldapExtra));
        $samba = $m->create('samba_ad', 'Samba AD', array_merge([
            'hosts' => 'dc1.dmslab.example, dc2.dmslab.example', 'bind_dn' => 'cn=dms-logon,ou=Service,dc=dmslab,dc=example', 'bind_password' => self::RESET_PASSWORD,
            'base_dn' => 'dc=dmslab,dc=example', 'managed_ou' => 'ou=DMS Users,dc=dmslab,dc=example', 'realm' => 'dmslab.example', 'netbios_domain' => 'dmslab',
        ], $sambaExtra));

        return [$ldap, $samba];
    }

    /** @return array<string,mixed> */
    private function settingsInput(array $over = []): array
    {
        return $over + [
            'username_attribute' => 'uid', 'attribute_map' => "sAMAccountName=uid\nmail=mail", 'auto_provisioning' => '1',
            'rate_limit_user_per_min' => 5, 'rate_limit_device_per_min' => 30, 'on_bridge_unavailable' => 'deny', 'bridge_timeout_ms' => 4000,
            'service_port' => 8443, 'tile_label' => 'Sign in with your school account', 'tile_help' => 'Use your school user name.', 'event_retention_days' => 90,
        ];
    }

    private function device(string $host = 'LAB01-PC01'): Device
    {
        return Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => $host, 'os_name' => 'Windows 11', 'agent_version' => '2', 'status' => 'online', 'tags' => []]);
    }

    /** @return array<string,mixed> */
    private function event(array $over = []): array
    {
        return $over + ['at' => now()->subMinute()->toIso8601String(), 'request_id' => (string) Str::uuid(), 'username' => 'jdoe', 'computer' => 'LAB01-PC01', 'op' => 'logon', 'result' => 'ok', 'latency_ms' => 120, 'timings_ms' => ['ldap_bind' => 35]];
    }

    // ---- service token and loopback channel -----------------------------------------------------------

    public function test_enabling_writes_the_token_once_to_a_file_and_stores_only_its_hash(): void
    {
        $token = $this->token();
        $svc = IdentityLogonService::query()->firstOrFail();

        $this->assertStringStartsWith('dmsls_', $token);
        $this->assertSame(hash('sha256', $token), $svc->token_hash);
        $this->assertStringNotContainsString($token, json_encode($svc->getAttributes()));
        $this->assertArrayNotHasKey('token_hash', $svc->toArray());
        $this->assertSame('enabled', $svc->status);

        $this->manager()->rotate($svc, null);
        $new = trim((string) file_get_contents($this->manager()->tokenPath()));
        $this->assertNotSame($token, $new);
        $this->getJson('/api/v1/identity/service/config', $this->auth($token))->assertStatus(401);
        $this->getJson('/api/v1/identity/service/config', $this->auth($new))->assertOk();

        $this->manager()->disable(null);
        $this->assertFileDoesNotExist($this->manager()->tokenPath());
        $this->getJson('/api/v1/identity/service/config', $this->auth($new))->assertStatus(401);
    }

    public function test_the_token_command_rotates_without_printing_the_token(): void
    {
        $this->artisan('dms:identity:service-token')->assertExitCode(0);
        $token = trim((string) file_get_contents($this->manager()->tokenPath()));
        $this->assertStringStartsWith('dmsls_', $token);
        $this->artisan('dms:identity:service-token')->doesntExpectOutputToContain($token)->assertExitCode(0);
        // not enabled yet: the token does not work until the service is turned on
        $this->getJson('/api/v1/identity/service/config', $this->auth($token))->assertStatus(401);
    }

    public function test_config_needs_loopback_and_token_and_returns_secrets_with_an_etag(): void
    {
        [$ldap, $samba] = $this->connectors();
        app(LogonSettings::class)->set(['ldap_connector_id' => $ldap->id, 'samba_connector_id' => $samba->id]);
        PkiCertificate::query()->create(['kind' => 'intermediate', 'serial' => 'aa', 'subject' => 'CN=CA', 'fingerprint_sha256' => 'f', 'status' => 'active', 'certificate_pem' => "-----BEGIN CERTIFICATE-----\nMII\n-----END CERTIFICATE-----"]);
        PkiCertificate::query()->create(['kind' => 'device', 'serial' => 'DEADBEEF', 'subject' => 'CN=x', 'fingerprint_sha256' => 'g', 'status' => 'revoked', 'device_id' => $this->device()->id, 'certificate_pem' => 'x']);
        $token = $this->token();

        $res = $this->getJson('/api/v1/identity/service/config', $this->auth($token))->assertOk();
        $res->assertJsonPath('openldap.search_password', self::SEARCH_PASSWORD);
        $res->assertJsonPath('samba.reset_password', self::RESET_PASSWORD);
        $res->assertJsonPath('samba.realm', 'DMSLAB.EXAMPLE');
        $res->assertJsonPath('samba.write_dc', 'dc1.dmslab.example');
        $res->assertJsonPath('samba.marker_attribute', 'adminDescription');
        $res->assertJsonPath('revoked_serials.0', 'deadbeef');
        $this->assertStringContainsString('BEGIN CERTIFICATE', (string) $res->json('ca_pem'));
        // exact field names of the Authentication Service's RemoteConfig
        $res->assertJsonPath('openldap.hosts', ['ldap.example.org'])->assertJsonPath('openldap.port', 636)->assertJsonPath('openldap.username_attribute', 'uid')
            ->assertJsonPath('openldap.search_dn', 'cn=search,dc=example,dc=org')->assertJsonPath('openldap.attribute_map.given_name', 'givenName')->assertJsonPath('openldap.attribute_map.surname', 'sn')
            ->assertJsonPath('samba.hosts', ['dc1.dmslab.example', 'dc2.dmslab.example'])->assertJsonPath('samba.auto_provision', true)->assertJsonPath('samba.netbios_domain', 'DMSLAB')
            ->assertJsonPath('samba.reset_dn', 'cn=dms-logon,ou=Service,dc=dmslab,dc=example')->assertJsonPath('rate_limits.per_username_per_minute', 5)->assertJsonPath('rate_limits.per_device_per_minute', 30)
            ->assertJsonPath('bridge_id', IdentityLogonService::query()->value('id'));
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $etag = $res->headers->get('ETag');
        $this->assertNotEmpty($etag);

        $this->getJson('/api/v1/identity/service/config', $this->auth($token) + ['If-None-Match' => $etag])->assertStatus(304);
        app(LogonSettings::class)->set(['service_port' => 10443]); // anything but the default 9443, so the config really changes
        $this->getJson('/api/v1/identity/service/config', $this->auth($token) + ['If-None-Match' => $etag])->assertOk()->assertJsonPath('policy.service_port', 10443);

        // a valid token from anywhere but the loopback interface is refused, and so is anything that was forwarded
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])->getJson('/api/v1/identity/service/config', $this->auth($token))->assertStatus(403)->assertJsonPath('reason', 'loopback_only');
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->getJson('/api/v1/identity/service/config', $this->auth($token) + ['X-Forwarded-For' => '10.0.0.5'])->assertStatus(403);
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->getJson('/api/v1/identity/service/config')->assertStatus(401);
        $this->getJson('/api/v1/identity/service/config', $this->auth('dmsls_'.str_repeat('a', 64)))->assertStatus(401);
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])->postJson('/api/v1/identity/logon-events', ['events' => [$this->event()]], $this->auth($token))->assertStatus(403);
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])->postJson('/api/v1/identity/service/health', ['version' => '1'], $this->auth($token))->assertStatus(403);
    }

    public function test_secrets_and_tokens_never_reach_the_audit_log_or_the_application_log(): void
    {
        [$ldap, $samba] = $this->connectors();
        $admin = $this->makeUser(['identity.logon.view', 'identity.logon.manage']);
        $this->actingAs($admin)->post(route('admin.identity.logon.settings.update'), $this->settingsInput(['ldap_connector_id' => $ldap->id, 'samba_connector_id' => $samba->id, 'service_enabled' => '1']))->assertRedirect();
        $this->manager()->setAllowLegacy($this->manager()->current(), true, null);
        $token = trim((string) file_get_contents($this->manager()->tokenPath()));
        $this->post(route('admin.identity.logon.service.rotate'))->assertRedirect();
        $this->getJson('/api/v1/identity/service/config', $this->auth(trim((string) file_get_contents($this->manager()->tokenPath()))))->assertOk();

        $audit = json_encode(AuditLog::query()->get()->map->getAttributes()->all());
        foreach ([self::SEARCH_PASSWORD, self::RESET_PASSWORD, $token, 'dmsls_'] as $secret) {
            $this->assertFalse(str_contains($audit, $secret), 'a secret reached the audit log');
        }
        $this->assertTrue(str_contains($audit, 'identity.logon.service.token_rotated'));
        $log = storage_path('logs/laravel.log');
        if (is_file($log)) {
            // the log can be huge: look at its last megabyte only (everything this test wrote is there)
            $h = fopen($log, 'rb');
            fseek($h, max(0, (int) filesize($log) - 1048576));
            $tail = (string) stream_get_contents($h);
            fclose($h);
            $this->assertFalse(str_contains($tail, self::SEARCH_PASSWORD), 'search password reached the log');
            $this->assertFalse(str_contains($tail, self::RESET_PASSWORD), 'reset password reached the log');
        }
        // the connector pages never echo the secrets either
        $this->get(route('admin.identity.logon.settings'))->assertOk()->assertDontSee(self::SEARCH_PASSWORD)->assertDontSee(self::RESET_PASSWORD);
    }

    public function test_samba_connector_health_binds_and_reads_the_base_and_hides_the_password(): void
    {
        [, $samba] = $this->connectors();
        $manager = app(ConnectorManager::class);
        $this->assertTrue($manager->isConfigured($samba));
        $health = app(\App\Integrations\Connectors\SambaAdConnector::class)->health($manager->context($samba));
        $this->assertTrue($health->ok);
        $this->assertSame('dc1.dmslab.example', F::$opened[0]['host']);
        $this->assertSame('ldaps', F::$opened[0]['encryption']);
        F::$failOpen = 'The directory refused the bind account.';
        $this->assertFalse(app(\App\Integrations\Connectors\SambaAdConnector::class)->health($manager->context($samba))->ok);
        $view = $manager->viewModel($samba);
        $this->assertArrayNotHasKey('bind_password', $view['config']);
        $this->assertTrue($view['secrets_set']['bind_password']);
    }

    public function test_samba_manifest_has_the_connection_security_field_without_a_plain_option(): void
    {
        $props = \App\Integrations\Connectors\SambaAdConnector::manifest()->schema['properties'];
        $this->assertSame(['ldaps', 'starttls'], $props['encryption']['enum']);
        $this->assertSame('ldaps', $props['encryption']['default']);
        $this->assertSame('Port', $props['port']['title']);
        $this->assertArrayNotHasKey('default', $props['port']);
    }

    public function test_samba_health_uses_starttls_on_port_389_when_selected(): void
    {
        [, $samba] = $this->connectors(['encryption' => 'starttls']);
        $manager = app(ConnectorManager::class);
        $this->assertTrue(app(\App\Integrations\Connectors\SambaAdConnector::class)->health($manager->context($samba))->ok);
        $this->assertSame('starttls', F::$opened[0]['encryption']);
        $this->assertSame(389, F::$opened[0]['port']);
        $this->assertTrue(F::$opened[0]['tls_verify']);
    }

    public function test_samba_explicit_port_wins_and_default_mode_is_ldaps(): void
    {
        [, $samba] = $this->connectors(['encryption' => 'starttls', 'port' => 3269]);
        $manager = app(ConnectorManager::class);
        app(\App\Integrations\Connectors\SambaAdConnector::class)->health($manager->context($samba));
        $this->assertSame(3269, F::$opened[0]['port']);
    }

    public function test_samba_refuses_an_unencrypted_connection(): void
    {
        $this->expectException(ValidationException::class);
        $this->connectors(['encryption' => 'none']);
    }

    public function test_samba_health_fails_for_a_plain_value_that_slipped_into_stored_config(): void
    {
        [, $samba] = $this->connectors();
        $samba->forceFill(['config' => ['encryption' => 'none'] + (array) $samba->config])->save();
        $manager = app(ConnectorManager::class);
        $this->assertFalse(app(\App\Integrations\Connectors\SambaAdConnector::class)->health($manager->context($samba->fresh()))->ok);
        $this->assertSame([], F::$opened);
    }

    public function test_service_config_carries_encryption_for_openldap_and_samba(): void
    {
        [$ldap, $samba] = $this->connectors(['encryption' => 'starttls'], ['encryption' => 'starttls']);
        app(LogonSettings::class)->set(['ldap_connector_id' => $ldap->id, 'samba_connector_id' => $samba->id]);
        $token = $this->token();

        $this->getJson('/api/v1/identity/service/config', $this->auth($token))->assertOk()
            ->assertJsonPath('openldap.encryption', 'starttls')->assertJsonPath('openldap.port', 389)
            ->assertJsonPath('samba.encryption', 'starttls')->assertJsonPath('samba.port', 389);
    }

    public function test_service_config_defaults_to_ldaps_for_both(): void
    {
        [$ldap, $samba] = $this->connectors();
        app(LogonSettings::class)->set(['ldap_connector_id' => $ldap->id, 'samba_connector_id' => $samba->id]);
        $token = $this->token();

        $this->getJson('/api/v1/identity/service/config', $this->auth($token))->assertOk()
            ->assertJsonPath('openldap.encryption', 'ldaps')->assertJsonPath('samba.encryption', 'ldaps')->assertJsonPath('samba.port', 636);
    }

    // ---- sign-in availability (deny / offline_grace / native) -----------------------------------------------

    public function test_the_default_sign_in_availability_is_deny_with_24_hours_of_grace(): void
    {
        $this->assertSame('deny', LogonSettings::DEFAULTS['on_bridge_unavailable']);
        $this->assertSame('deny', app(LogonSettings::class)->availabilityMode());
        $this->assertSame(24, app(LogonSettings::class)->offlineGraceHours());
    }

    public function test_native_fallback_needs_an_explicit_confirmation_and_the_confirmation_is_not_stored(): void
    {
        $this->actingAs($this->makeUser(['identity.logon.view', 'identity.logon.manage']));

        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput(['on_bridge_unavailable' => 'native']))->assertSessionHasErrors('confirm_insecure_native');
        $this->assertSame('deny', app(LogonSettings::class)->availabilityMode());

        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput(['on_bridge_unavailable' => 'native', 'confirm_insecure_native' => '1']))->assertSessionHasNoErrors();
        $this->assertSame('native', app(LogonSettings::class)->availabilityMode());
        $this->assertArrayNotHasKey('confirm_insecure_native', app(LogonSettings::class)->all());

        // the page labels it insecure and warns while it is in force
        $this->get(route('admin.identity.logon.settings'))->assertOk()->assertSee('Native sign-in (insecure, legacy)')->assertSee('currently uses the insecure native fallback');

        // moving away from it needs no confirmation
        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput(['on_bridge_unavailable' => 'offline_grace', 'offline_grace_hours' => 48]))->assertSessionHasNoErrors();
        $this->assertSame('offline_grace', app(LogonSettings::class)->availabilityMode());
        $this->assertSame(48, app(LogonSettings::class)->offlineGraceHours());
    }

    public function test_offline_grace_hours_are_bounded_between_1_and_720(): void
    {
        $this->actingAs($this->makeUser(['identity.logon.view', 'identity.logon.manage']));
        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput(['on_bridge_unavailable' => 'offline_grace', 'offline_grace_hours' => 0]))->assertSessionHasErrors('offline_grace_hours');
        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput(['on_bridge_unavailable' => 'offline_grace', 'offline_grace_hours' => 721]))->assertSessionHasErrors('offline_grace_hours');
        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput(['on_bridge_unavailable' => 'offline_grace', 'offline_grace_hours' => 720]))->assertSessionHasNoErrors();
        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput(['on_bridge_unavailable' => 'offline_grace', 'offline_grace_hours' => 1]))->assertSessionHasNoErrors();
    }

    public function test_an_unknown_stored_mode_is_treated_as_deny(): void
    {
        app(LogonSettings::class)->set(['on_bridge_unavailable' => 'allow_everything']);
        $this->assertSame('deny', app(LogonSettings::class)->availabilityMode());
    }

    /** @return array<string,mixed> the configure payload for a given stored mode */
    private function configurePayloadFor(string $mode, int $hours = 24): array
    {
        [$ldap, $samba] = $this->connectors();
        app(LogonSettings::class)->set(['ldap_connector_id' => $ldap->id, 'samba_connector_id' => $samba->id, 'on_bridge_unavailable' => $mode, 'offline_grace_hours' => $hours]);
        PkiCertificate::query()->create(['kind' => 'intermediate', 'serial' => 'bb', 'subject' => 'CN=CA', 'fingerprint_sha256' => 'f', 'status' => 'active', 'certificate_pem' => "-----BEGIN CERTIFICATE-----\nCA\n-----END CERTIFICATE-----"]);

        return app(\App\Services\Identity\Logon\LogonJobService::class)->configurePayload('https://dms.school.example');
    }

    public function test_the_configure_payload_never_puts_offline_grace_into_the_legacy_key_so_old_software_stays_strict(): void
    {
        $payload = $this->configurePayloadFor('offline_grace', 72);
        $this->assertSame('deny', $payload['on_bridge_unavailable']);       // an old agent/service only knows native|deny; unknown would map to native
        $this->assertSame('offline_grace', $payload['sign_in_availability']);
        $this->assertSame(72, $payload['offline_grace_hours']);
    }

    public function test_the_configure_payload_carries_native_and_deny_in_both_keys(): void
    {
        $native = $this->configurePayloadFor('native');
        $this->assertSame(['native', 'native'], [$native['on_bridge_unavailable'], $native['sign_in_availability']]);
        $deny = $this->configurePayloadFor('deny');
        $this->assertSame(['deny', 'deny'], [$deny['on_bridge_unavailable'], $deny['sign_in_availability']]);
    }

    public function test_service_config_carries_the_multi_dc_and_password_policy_group_settings(): void
    {
        $group = 'CN=DMS OpenLDAP Password Policy,CN=Users,DC=dmslab,DC=example';
        [$ldap, $samba] = $this->connectors(['align_dcs' => 'dc2.dmslab.example, dc3.dmslab.example', 'align_other_dcs' => false, 'password_policy_group_dn' => $group]);
        app(LogonSettings::class)->set(['ldap_connector_id' => $ldap->id, 'samba_connector_id' => $samba->id]);

        $this->getJson('/api/v1/identity/service/config', $this->auth($this->token()))->assertOk()
            ->assertJsonPath('samba.align_dcs', ['dc2.dmslab.example', 'dc3.dmslab.example'])
            ->assertJsonPath('samba.align_other_dcs', false)
            ->assertJsonPath('samba.password_policy_group_dn', $group);
    }

    public function test_service_config_defaults_align_other_dcs_on_and_clears_the_group(): void
    {
        [$ldap, $samba] = $this->connectors();
        // a connection saved before these settings existed has none of the keys
        $samba->forceFill(['config' => array_diff_key((array) $samba->config, array_flip(['align_other_dcs', 'align_dcs', 'password_policy_group_dn']))])->save();
        app(LogonSettings::class)->set(['ldap_connector_id' => $ldap->id, 'samba_connector_id' => $samba->id]);

        $response = $this->getJson('/api/v1/identity/service/config', $this->auth($this->token()))->assertOk();
        $response->assertJsonPath('samba.align_other_dcs', true)->assertJsonPath('samba.password_policy_group_dn', '');
        $this->assertArrayNotHasKey('align_dcs', $response->json('samba'));
    }

    // ---- events ---------------------------------------------------------------------------------------

    public function test_events_batch_is_idempotent_maps_devices_and_never_stores_unknown_fields(): void
    {
        $token = $this->token();
        $device = $this->device();
        $a = $this->event(['device_id' => $device->id, 'extra_field' => 'ignored']);
        $b = $this->event(['device_id' => (string) Str::uuid(), 'result' => 'denied', 'reason' => 'bad credentials']);

        $this->postJson('/api/v1/identity/logon-events', ['events' => [$a, $b]], $this->auth($token))->assertOk()->assertJson(['accepted' => 2, 'duplicates' => 0]);
        $this->postJson('/api/v1/identity/logon-events', ['events' => [$a, $b, $this->event()]], $this->auth($token))->assertOk()->assertJson(['accepted' => 1, 'duplicates' => 2]);
        $this->postJson('/api/v1/identity/logon-events', ['events' => [$a, $a]], $this->auth($token))->assertOk()->assertJson(['accepted' => 0, 'duplicates' => 2]);

        $this->assertSame(3, IdentityLogonEvent::query()->count());
        $this->assertSame($device->id, IdentityLogonEvent::query()->where('request_id', $a['request_id'])->value('device_id'));
        $this->assertNull(IdentityLogonEvent::query()->where('request_id', $b['request_id'])->value('device_id')); // unknown device: kept, not linked
        $row = IdentityLogonEvent::query()->where('request_id', $a['request_id'])->first();
        $this->assertSame(['ldap_bind' => 35], $row->timings);
        $this->assertStringNotContainsString('extra_field', json_encode($row->getAttributes()));
    }

    public function test_password_like_fields_refuse_the_whole_batch(): void
    {
        $token = $this->token();
        foreach ([
            ['events' => [$this->event(['password' => 'hunter2'])]],
            ['events' => [$this->event(['new_password' => 'x'])]],
            ['events' => [$this->event(['timings_ms' => ['userPassword' => 1]])]],
            ['events' => [$this->event(), $this->event(['client_secret' => 'x'])]],
            [$this->event(['pwd' => 'x'])],
        ] as $body) {
            $this->postJson('/api/v1/identity/logon-events', $body, $this->auth($token))->assertStatus(422)->assertJsonPath('reason', 'password_field_rejected');
        }
        $this->postJson('/api/v1/identity/service/health', ['version' => '1', 'ldap' => [['host' => 'x', 'ok' => true, 'password' => 'p']]], $this->auth($token))->assertStatus(422);
        $this->assertSame(0, IdentityLogonEvent::query()->count());
    }

    public function test_events_are_validated_and_limited_to_500(): void
    {
        $token = $this->token();
        $this->postJson('/api/v1/identity/logon-events', ['events' => [$this->event(['op' => 'hack'])]], $this->auth($token))->assertStatus(422);
        $this->postJson('/api/v1/identity/logon-events', ['events' => [$this->event(['username' => ''])]], $this->auth($token))->assertStatus(422);
        $this->postJson('/api/v1/identity/logon-events', ['events' => []], $this->auth($token))->assertStatus(422);
        $many = array_map(fn () => $this->event(), range(1, 501));
        $this->postJson('/api/v1/identity/logon-events', ['events' => $many], $this->auth($token))->assertStatus(413);
        $ok = array_map(fn () => $this->event(), range(1, 500));
        $this->postJson('/api/v1/identity/logon-events', ['events' => $ok], $this->auth($token))->assertOk()->assertJson(['accepted' => 500]);
    }

    public function test_health_is_recorded_and_shown(): void
    {
        $token = $this->token();
        $this->postJson('/api/v1/identity/service/health', [
            'at' => now()->toIso8601String(), 'version' => '1.2.3',
            'ldap' => [['host' => 'ldap.example.org', 'ok' => true, 'ms' => 12]],
            'dcs' => [['host' => 'dc1.dmslab.example', 'ok' => false, 'ms' => 900, 'replication_ok' => false]],
        ], $this->auth($token))->assertOk();
        $svc = IdentityLogonService::query()->firstOrFail();
        $this->assertSame('1.2.3', $svc->version);
        $this->assertNotNull($svc->last_seen_at);

        $this->actingAs($this->makeUser(['identity.logon.view']))->get(route('admin.identity.logon.service'))->assertOk()
            ->assertSee('ldap.example.org')->assertSee('dc1.dmslab.example')->assertSee('1.2.3')->assertSee('Replication problem');
    }

    // ---- settings -------------------------------------------------------------------------------------

    public function test_settings_validate_save_and_audit_every_change(): void
    {
        [$ldap, $samba] = $this->connectors();
        $admin = $this->makeUser(['identity.logon.view', 'identity.logon.manage']);
        $this->actingAs($admin);

        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput(['bridge_timeout_ms' => 10]))->assertSessionHasErrors('bridge_timeout_ms');
        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput(['on_bridge_unavailable' => 'maybe']))->assertSessionHasErrors('on_bridge_unavailable');
        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput(['ldap_connector_id' => (string) Str::uuid()]))->assertSessionHasErrors('ldap_connector_id');
        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput(['ldap_connector_id' => $samba->id]))->assertSessionHasErrors('ldap_connector_id'); // wrong connector type
        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput(['attribute_map' => 'broken line']))->assertSessionHasErrors('attribute_map');
        $this->assertSame(0, AuditLog::query()->where('action', 'identity.logon.settings.updated')->count());

        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput([
            'ldap_connector_id' => $ldap->id, 'samba_connector_id' => $samba->id, 'tile_label' => 'DMS login', 'on_bridge_unavailable' => 'deny', 'event_retention_days' => 30, 'service_enabled' => '1',
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $s = app(LogonSettings::class)->all();
        $this->assertSame('DMS login', $s['tile_label']);
        $this->assertSame('deny', $s['on_bridge_unavailable']);
        $this->assertSame(30, $s['event_retention_days']);
        $this->assertSame(['sAMAccountName' => 'uid', 'mail' => 'mail'], $s['attribute_map']);
        $this->assertTrue($this->manager()->enabled());
        $log = AuditLog::query()->where('action', 'identity.logon.settings.updated')->latest('id')->firstOrFail();
        $this->assertSame('DMS login', $log->after['tile_label']);
        $this->assertSame('Sign in with your organization account', $log->before['tile_label']);
        $this->assertSame(1, AuditLog::query()->where('action', 'identity.logon.service.enabled')->count());

        // unchecking the box turns the service off again
        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput($s))->assertRedirect();
        $this->assertFalse($this->manager()->enabled());
        $this->assertSame(1, AuditLog::query()->where('action', 'identity.logon.service.disabled')->count());
    }

    public function test_settings_refuse_secret_like_keys_and_password_attribute_maps(): void
    {
        $settings = app(LogonSettings::class);
        foreach (['bind_password', 'samba_secret', 'userPassword'] as $key) {
            try {
                $settings->set([$key => 'x']);
                $this->fail('stored '.$key);
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
            try {
                $settings->validate($this->settingsInput([$key => 'x']));
                $this->fail('validated '.$key);
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(ValidationException::class);
        $settings->validate($this->settingsInput(['attribute_map' => 'unicodePwd=userPassword']));
    }

    // ---- pages and permissions ------------------------------------------------------------------------

    public function test_pages_render_for_allowed_roles_and_refuse_others(): void
    {
        $view = $this->makeUser(['identity.logon.view']);
        $none = $this->makeUser(['devices.read']);
        foreach (['admin.identity.logon.activity', 'admin.identity.logon.service', 'admin.identity.logon.settings'] as $route) {
            $this->actingAs($view)->get(route($route))->assertOk()->assertSee('data-page-header', false)->assertSee('data-page-help', false);
            $this->actingAs($none)->get(route($route))->assertForbidden();
        }
        $this->actingAs($view)->get(route('admin.identity.logon.settings'))->assertDontSee('<span>Save settings</span>', false);
        $this->actingAs($view)->post(route('admin.identity.logon.settings.update'), $this->settingsInput())->assertForbidden();
        $this->actingAs($view)->post(route('admin.identity.logon.service.rotate'))->assertForbidden();
        $this->actingAs($view)->post(route('admin.identity.logon.service.deploy'), [])->assertForbidden();

        $manage = $this->makeUser(['identity.logon.view', 'identity.logon.manage']);
        $this->actingAs($manage)->get(route('admin.identity.logon.settings'))->assertOk()->assertSee('<span>Save settings</span>', false);
        $this->actingAs($manage)->get(route('admin.identity.logon.service'))->assertOk()->assertSee('Send to computers');
        $this->get(route('admin.identity.logon.activity'))->assertOk()->assertSee('Windows sign-in', false);
    }

    public function test_activity_page_filters_and_kpis(): void
    {
        $token = $this->token();
        $events = [
            $this->event(['username' => 'alice', 'computer' => 'LAB01-PC01', 'result' => 'ok', 'latency_ms' => 100]),
            $this->event(['username' => 'alice', 'computer' => 'LAB01-PC02', 'result' => 'aligned', 'latency_ms' => 200]),
            $this->event(['username' => 'bob', 'computer' => 'LAB01-PC01', 'result' => 'in_sync', 'latency_ms' => 300]),
            $this->event(['username' => 'carol', 'computer' => 'LAB02-PC09', 'result' => 'denied', 'reason' => 'bad credentials', 'latency_ms' => 400]),
            $this->event(['username' => 'dave', 'computer' => 'LAB02-PC09', 'result' => 'locked', 'reason' => 'account locked', 'latency_ms' => 500]),
            $this->event(['username' => 'old', 'at' => now()->subDays(3)->toIso8601String(), 'result' => 'denied', 'latency_ms' => 9000]),
        ];
        $this->postJson('/api/v1/identity/logon-events', ['events' => $events], $this->auth($token))->assertOk();

        $stats = app(LogonEventService::class)->stats(['window' => '24h']);
        $this->assertSame(3, $stats['successful']);
        $this->assertSame(2, $stats['failed']);
        $this->assertSame(300, $stats['avg_latency_ms']);
        $this->assertSame(500, $stats['p95_latency_ms']);
        $this->assertSame(5, array_sum(array_map(fn ($p) => $p['ok'] + $p['failed'], $stats['series'])));
        $week = app(LogonEventService::class)->stats(['window' => '7d']);
        $this->assertSame(3, $week['failed']);
        $this->assertFalse($week['hourly']);

        $this->actingAs($this->makeUser(['identity.logon.view', 'devices.read']));
        $this->get(route('admin.identity.logon.activity'))->assertOk()->assertSee('alice')->assertSee('bad credentials')->assertDontSee('>old<', false)->assertSee('data-activity-chart', false);
        $this->get(route('admin.identity.logon.activity', ['result' => 'failed']))->assertOk()->assertSee('carol')->assertSee('dave')->assertDontSee('alice');
        $this->get(route('admin.identity.logon.activity', ['user' => 'bob']))->assertOk()->assertSee('bob')->assertDontSee('carol');
        $this->get(route('admin.identity.logon.activity', ['computer' => 'LAB02']))->assertOk()->assertSee('carol')->assertDontSee('alice');
        $this->get(route('admin.identity.logon.activity', ['window' => '7d', 'result' => 'failed']))->assertOk()->assertSee('old');
        // A bad window is said on the page and not used (the default 24h window is shown), instead of a redirect.
        $this->get(route('admin.identity.logon.activity', ['window' => 'bogus']))->assertOk()->assertSee('The time window is not one of the choices and is not used.');
        // never a password field
        $html = $this->get(route('admin.identity.logon.activity'))->getContent();
        $start = (int) strpos($html, 'data-logon-activity');
        $page = substr($html, $start, (int) strpos($html, '</table>', $start) - $start);
        $this->assertGreaterThan(500, strlen($page));
        $this->assertSame(0, preg_match('/type="password"|name="[^"]*pass/i', $page));
    }

    public function test_the_device_page_shows_the_windows_sign_in_card(): void
    {
        $token = $this->token();
        $device = $this->device('LAB07-PC03');
        $device->forceFill(['tags' => ['inventory' => ['identity_logon' => ['installed' => true, 'version' => '1.0.4', 'provider_registered' => true, 'service_running' => true, 'bridge_reachable' => false, 'last_result' => 'denied']], 'inventory_updated_at' => now()->toIso8601String()]])->save();
        $this->postJson('/api/v1/identity/logon-events', ['events' => [$this->event(['computer' => 'LAB07-PC03', 'device_id' => $device->id, 'username' => 'zoe', 'result' => 'denied'])]], $this->auth($token))->assertOk();

        $this->actingAs($this->makeSuperAdmin())->get(route('admin.devices.show', $device->id))->assertOk()
            ->assertSee('data-logon-device-card', false)->assertSee('1.0.4')->assertSee('zoe');

        $bare = $this->device('NOHEALTH-PC');
        $this->assertNull(LogonJobService::healthOf($bare)); // tolerant when the agent sends nothing
        $this->get(route('admin.devices.show', $bare->id))->assertOk()->assertSee('has not reported Windows sign-in health');
    }

    // ---- agent job types ------------------------------------------------------------------------------

    public function test_job_types_are_registered_as_identity_jobs(): void
    {
        foreach (IdentityJobs::logonJobTypes() as $type) {
            $this->assertTrue(IdentityJobs::isIdentityJobType($type));
            $this->assertTrue(IdentityJobs::isLogonJobType($type));
        }
        $this->assertSame(['identity_logon_install', 'identity_logon_configure', 'identity_logon_uninstall', 'identity_logon_status'], IdentityJobs::logonJobTypes());
    }

    public function test_configure_payload_is_built_from_the_settings_and_the_server_address(): void
    {
        [$ldap, $samba] = $this->connectors();
        app(LogonSettings::class)->set(['ldap_connector_id' => $ldap->id, 'samba_connector_id' => $samba->id, 'tile_label' => 'DMS login', 'tile_help' => 'Help me', 'on_bridge_unavailable' => 'deny', 'bridge_timeout_ms' => 2500, 'service_port' => 9443]);
        PkiCertificate::query()->create(['kind' => 'intermediate', 'serial' => 'bb', 'subject' => 'CN=CA', 'fingerprint_sha256' => 'f', 'status' => 'active', 'certificate_pem' => "-----BEGIN CERTIFICATE-----\nCA\n-----END CERTIFICATE-----"]);
        PkiCertificate::query()->create(['kind' => 'root', 'serial' => 'aa', 'subject' => 'CN=Root', 'fingerprint_sha256' => 'r', 'status' => 'active', 'certificate_pem' => "-----BEGIN CERTIFICATE-----\nROOT\n-----END CERTIFICATE-----\n"]);
        $device = $this->device();
        $admin = $this->makeUser(['identity.logon.view', 'identity.logon.manage']);

        $this->actingAs($admin)->post(route('admin.identity.logon.service.deploy'), ['action' => 'configure', 'device_ids' => [$device->id], 'public_base_url' => 'https://dms.school.example'])->assertRedirect()->assertSessionHasNoErrors();
        $job = DmsJob::query()->where('job_type', 'identity_logon_configure')->where('target_id', $device->id)->firstOrFail();
        $this->assertSame([
            // the issuing CA and the root together: the logon service trusts only these, and a chain must end at the self-signed root
            'bridges' => ['https://dms.school.example:9443'], 'bridge_ca_pem' => "-----BEGIN CERTIFICATE-----\nCA\n-----END CERTIFICATE-----\n-----BEGIN CERTIFICATE-----\nROOT\n-----END CERTIFICATE-----\n", 'bridge_timeout_ms' => 2500,
            'on_bridge_unavailable' => 'deny', 'sign_in_availability' => 'deny', 'offline_grace_hours' => 24, 'tile_label' => 'DMS login', 'tile_help' => 'Help me', 'netbios_domain' => 'DMSLAB', 'realm' => 'DMSLAB.EXAMPLE', 'university_only' => false,
        ], $job->payload);
        $this->assertSame('queued', $job->status);
        $this->assertSame(1, JobRun::query()->where('job_id', $job->id)->where('device_id', $device->id)->count());
        // no secret in the signed job payload
        $this->assertStringNotContainsString(self::SEARCH_PASSWORD, json_encode($job->payload));
        $this->assertStringNotContainsString(self::RESET_PASSWORD, json_encode($job->payload));
        $this->assertSame(1, AuditLog::query()->where('action', 'identity.logon.job.queued')->count());

        // Organization sign-in only: off by default, saved from the settings form, then carried in the next configure payload as a bool
        $this->assertFalse(app(LogonSettings::class)->get('university_only'));
        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput(['university_only' => '1']))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(app(LogonSettings::class)->get('university_only'));
        $this->get(route('admin.identity.logon.settings'))->assertOk()->assertSee('Organization sign-in only');
        $this->post(route('admin.identity.logon.service.deploy'), ['action' => 'configure', 'device_ids' => [$device->id], 'public_base_url' => 'https://dms.school.example'])->assertRedirect()->assertSessionHasNoErrors();
        $latest = DmsJob::query()->where('job_type', 'identity_logon_configure')->where('target_id', $device->id)->latest('created_at')->latest('id')->get()->first(fn ($j) => ($j->payload['university_only'] ?? false) === true);
        $this->assertNotNull($latest);
        $this->assertTrue($latest->payload['university_only']);
        // an unchecked box (key absent) turns it off again; a non-boolean value is refused
        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput())->assertRedirect();
        $this->assertFalse(app(LogonSettings::class)->get('university_only'));
        $this->post(route('admin.identity.logon.settings.update'), $this->settingsInput(['university_only' => 'banana']))->assertSessionHasErrors('university_only');

        // a server address the computers cannot reach is refused
        $this->post(route('admin.identity.logon.service.deploy'), ['action' => 'configure', 'device_ids' => [$device->id], 'public_base_url' => 'http://localhost'])->assertSessionHasErrors('directory');
        $this->assertSame(2, DmsJob::query()->where('job_type', 'identity_logon_configure')->count());
    }

    public function test_install_payload_references_the_stored_package_with_a_signed_url_and_hash(): void
    {
        Storage::fake('local');
        $device = $this->device();
        $admin = $this->makeUser(['identity.logon.view', 'identity.logon.manage']);
        $this->actingAs($admin);

        $this->post(route('admin.identity.logon.service.deploy'), ['action' => 'install', 'device_ids' => [$device->id], 'public_base_url' => 'https://dms.school.example'])->assertSessionHasErrors('directory'); // no package yet

        $file = UploadedFile::fake()->createWithContent('dms-logon.zip', 'PK-package-bytes');
        $this->post(route('admin.identity.logon.service.packages.store'), ['package' => $file, 'version' => '1.0.4'])->assertSessionHasNoErrors();
        $this->post(route('admin.identity.logon.service.packages.store'), ['package' => UploadedFile::fake()->create('evil.exe', 1), 'version' => '1'])->assertSessionHasErrors('directory');

        $this->post(route('admin.identity.logon.service.deploy'), ['action' => 'install', 'device_ids' => [$device->id], 'public_base_url' => 'https://dms.school.example'])->assertSessionHasNoErrors();
        $p = DmsJob::query()->where('job_type', 'identity_logon_install')->firstOrFail()->payload;
        $this->assertSame('1.0.4', $p['version']);
        $this->assertSame(hash('sha256', 'PK-package-bytes'), $p['sha256']);
        $this->assertSame(16, $p['size_bytes']);
        $this->assertStringStartsWith('https://dms.school.example/api/v1/identity/logon-packages/', $p['package_url']);
        $this->assertStringContainsString('signature=', $p['package_url']);

        // the signed link downloads the file; a tampered link does not
        $relative = substr($p['package_url'], strlen('https://dms.school.example'));
        $this->get($relative)->assertOk();
        $this->get(str_replace('signature=', 'signature=0', $relative))->assertStatus(403);
        $this->get('/api/v1/identity/logon-packages/'.Str::uuid().'/download')->assertStatus(403);
    }

    public function test_the_join_command_is_shown_on_the_service_page_and_on_a_workgroup_computer(): void
    {
        $viewer = $this->makeUser(['identity.logon.view']);
        $this->actingAs($viewer)->get(route('admin.identity.logon.service'))->assertOk()->assertSee('data-domain-join-card', false)
            ->assertDontSee('data-domain-join-command', false)->assertSee('Choose the Samba AD connection');

        [$ldap, $samba] = $this->connectors(['hosts' => '192.0.2.10, 192.0.2.11']);
        app(LogonSettings::class)->set(['ldap_connector_id' => $ldap->id, 'samba_connector_id' => $samba->id]);
        $command = "Get-NetAdapter | Where-Object Status -eq 'Up' | Set-DnsClientServerAddress -ServerAddresses 192.0.2.10,192.0.2.11; Add-Computer -DomainName dmslab.example -Credential DMSLAB\\Administrator -Restart";
        $this->get(route('admin.identity.logon.service'))->assertOk()->assertSee($command)->assertDontSee(self::RESET_PASSWORD);

        $workgroup = $this->device('CIU');
        $workgroup->forceFill(['tags' => ['inventory' => ['device_identity' => ['domain_joined' => false]]]])->save();
        $joined = $this->device('LAB01-PC02');
        $joined->forceFill(['tags' => ['inventory' => ['device_identity' => ['domain_joined' => true]]]])->save();
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin)->get(route('admin.devices.show', $workgroup->id))->assertOk()->assertSee('data-logon-device-join', false)->assertSee($command);
        $this->get(route('admin.devices.show', $joined->id))->assertOk()->assertDontSee('data-logon-device-join', false);
    }

    public function test_install_is_refused_for_a_computer_the_agent_reports_as_not_domain_joined(): void
    {
        Storage::fake('local');
        $this->actingAs($this->makeUser(['identity.logon.view', 'identity.logon.manage']));
        $this->post(route('admin.identity.logon.service.packages.store'), ['package' => UploadedFile::fake()->createWithContent('dms-logon.zip', 'PK'), 'version' => '1.0.4'])->assertSessionHasNoErrors();

        // Lab regression (CIU): the tile on a workgroup computer took over the sign-in screen and could not sign anyone in.
        $workgroup = $this->device('CIU');
        $workgroup->forceFill(['tags' => ['inventory' => ['device_identity' => ['domain_joined' => false]]]])->save();
        $this->post(route('admin.identity.logon.service.deploy'), ['action' => 'install', 'device_ids' => [$workgroup->id], 'public_base_url' => 'https://dms.school.example'])->assertSessionHasErrors('directory');
        $this->assertFalse(DmsJob::query()->where('job_type', 'identity_logon_install')->exists());
        $this->assertFalse(LogonJobService::domainJoinedOf($workgroup));

        // uninstall still works there, and a joined computer (or one with no inventory yet) installs
        $this->post(route('admin.identity.logon.service.deploy'), ['action' => 'uninstall', 'device_ids' => [$workgroup->id]])->assertSessionHasNoErrors();
        $joined = $this->device('LAB01-PC02');
        $joined->forceFill(['tags' => ['device_identity' => ['domain_joined' => true]]])->save();
        $this->post(route('admin.identity.logon.service.deploy'), ['action' => 'install', 'device_ids' => [$joined->id, $this->device()->id], 'public_base_url' => 'https://dms.school.example'])->assertSessionHasNoErrors();
        $this->assertSame(2, DmsJob::query()->where('job_type', 'identity_logon_install')->count());
    }

    public function test_uninstall_and_status_payloads_and_agent_health_is_stored(): void
    {
        $device = $this->device();
        $this->actingAs($this->makeUser(['identity.logon.view', 'identity.logon.manage']));
        $this->post(route('admin.identity.logon.service.deploy'), ['action' => 'uninstall', 'device_ids' => [$device->id], 'reason' => 'lab finished'])->assertSessionHasNoErrors();
        $this->post(route('admin.identity.logon.service.deploy'), ['action' => 'status', 'device_ids' => [$device->id]])->assertSessionHasNoErrors();
        $this->assertSame(['reason' => 'lab finished'], DmsJob::query()->where('job_type', 'identity_logon_uninstall')->firstOrFail()->payload);
        $status = DmsJob::query()->where('job_type', 'identity_logon_status')->firstOrFail();
        $this->assertSame([], $status->payload);

        $run = JobRun::query()->where('job_id', $status->id)->firstOrFail();
        $run->update(['status' => 'success', 'result_payload' => ['identity_logon' => ['installed' => true, 'version' => '1.0.4', 'service_running' => true]]]);
        $health = LogonJobService::healthOf($device->refresh());
        $this->assertTrue($health['installed']);
        $this->assertSame('1.0.4', $health['version']);
        $this->assertArrayHasKey('reported_at', $health);

        // a result without health leaves the computer untouched
        $other = $this->device('OTHER');
        $job = app(IdentityJobs::class)->queue($other->id, IdentityJobs::LOGON_CONFIGURE, [], null);
        JobRun::query()->where('job_id', $job->id)->firstOrFail()->update(['status' => 'success', 'result_payload' => ['ok' => true]]);
        $this->assertNull(LogonJobService::healthOf($other->refresh()));
    }

    // ---- retention ------------------------------------------------------------------------------------

    public function test_retention_prune_uses_the_setting_and_the_command_option(): void
    {
        $token = $this->token();
        $events = [
            $this->event(['username' => 'fresh']),
            $this->event(['username' => 'month', 'at' => now()->subDays(40)->toIso8601String()]),
            $this->event(['username' => 'ancient', 'at' => now()->subDays(120)->toIso8601String()]),
        ];
        $this->postJson('/api/v1/identity/logon-events', ['events' => $events], $this->auth($token))->assertOk();

        $this->artisan('dms:identity:logon-prune')->expectsOutputToContain('Pruned 1 sign-in event')->assertExitCode(0); // default 90 days
        $this->assertSame(['fresh', 'month'], IdentityLogonEvent::query()->orderBy('username')->pluck('username')->all());

        app(LogonSettings::class)->set(['event_retention_days' => 30]);
        $this->artisan('dms:identity:logon-prune')->assertExitCode(0);
        $this->assertSame(['fresh'], IdentityLogonEvent::query()->pluck('username')->all());

        $this->artisan('dms:identity:logon-prune', ['--days' => 1])->assertExitCode(0);
        $this->assertSame(['fresh'], IdentityLogonEvent::query()->pluck('username')->all());
    }

    public function test_the_prune_command_is_scheduled(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('dms:identity:logon-prune')->assertExitCode(0);
    }
}
