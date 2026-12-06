<?php

namespace Tests\Feature\Identity;

use App\Integrations\Connectors\Ldap\LdapAdapter;
use App\Models\AuditLog;
use App\Models\Identity\IdentityLogonService;
use App\Services\Identity\Logon\LogonServiceManager;
use App\Services\Identity\Logon\LogonSettings;
use App\Services\Identity\Logon\SealedSecrets;
use App\Services\Integrations\ConnectorManager;
use App\Support\OpenSslKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use OpenSSLAsymmetricKey;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\FakeLdapAdapter as F;
use Tests\TestCase;

/**
 * Sealed secret delivery to the DMS Authentication Service: sealed answers, signed and replay-protected requests, key registration and
 * rotation, token rotation with a grace window, revocation, the legacy switch, and the shared cross-language test vector.
 */
class SealedSecretDeliveryTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private const SEARCH_PASSWORD = 'search-pass-4242-xyz';
    private const RESET_PASSWORD = 'reset-pass-9191-abc';
    private const CONFIG = '/api/v1/identity/service/config';
    private const REGISTER = '/api/v1/identity/service/register-key';

    private string $tokenDir;

    protected function setUp(): void
    {
        parent::setUp();
        F::reset();
        $this->app->bind(LdapAdapter::class, F::class);
        Cache::flush();
        $this->tokenDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-sealed-token-'.bin2hex(random_bytes(4));
        config(['dms.identity_token_dir' => $this->tokenDir]);
        $m = app(ConnectorManager::class);
        $ldap = $m->create('ldap', 'OpenLDAP', ['host' => 'ldap.example.org', 'encryption' => 'ldaps', 'base_dn' => 'dc=example,dc=org', 'bind_dn' => 'cn=search,dc=example,dc=org', 'bind_password' => self::SEARCH_PASSWORD, 'attr_username' => 'uid']);
        $samba = $m->create('samba_ad', 'Samba AD', ['hosts' => 'dc1.dmslab.example', 'bind_dn' => 'cn=dms-logon,ou=Service,dc=dmslab,dc=example', 'bind_password' => self::RESET_PASSWORD, 'base_dn' => 'dc=dmslab,dc=example', 'managed_ou' => 'ou=DMS Users,dc=dmslab,dc=example', 'realm' => 'dmslab.example', 'netbios_domain' => 'dmslab']);
        app(LogonSettings::class)->set(['ldap_connector_id' => $ldap->id, 'samba_connector_id' => $samba->id]);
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

    private function token(): string
    {
        return trim((string) file_get_contents($this->manager()->tokenPath()));
    }

    private function service(): IdentityLogonService
    {
        return IdentityLogonService::query()->firstOrFail();
    }

    /** A new install: enabled service with a token and no key. @return string the token */
    private function enable(): string
    {
        $this->manager()->enable(null);

        return $this->token();
    }

    /** @return array{0:OpenSSLAsymmetricKey,1:string} private key and SPKI DER */
    private function newKey(): array
    {
        $key = OpenSslKeys::generateEc();

        return [$key, OpenSslKeys::pemToDer(OpenSslKeys::publicPem($key))];
    }

    /**
     * A request signed like the .NET service signs it.
     *
     * @param  array{0:OpenSSLAsymmetricKey,1:string}  $key
     * @param  array<string,string>  $over  header overrides (X-Dms-*, Authorization, If-None-Match)
     */
    private function signed(string $method, string $uri, string $token, array $key, string $body = '', array $over = []): \Illuminate\Testing\TestResponse
    {
        $kid = SealedSecrets::keyId($key[1]);
        $ts = (string) now()->timestamp;
        $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        $this->lastNonce = $nonce;
        openssl_sign(SealedSecrets::canonicalRequest($method, $uri, $ts, $nonce, $body, $kid), $sig, $key[0], OPENSSL_ALGO_SHA256);
        $headers = $over + ['Authorization' => 'Bearer '.$token, 'X-Dms-Key-Id' => $kid, 'X-Dms-Timestamp' => $ts, 'X-Dms-Nonce' => $nonce, 'X-Dms-Signature' => base64_encode($sig)];

        return $this->unsigned($method, $uri, $headers, $body);
    }

    /** @param array<string,string> $headers */
    private function unsigned(string $method, string $uri, array $headers, string $body = ''): \Illuminate\Testing\TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call($method, $uri, [], [], [], $server, $body);
    }

    /** Registers a fresh key the way the service does (first registration). @return array{0:OpenSSLAsymmetricKey,1:string} */
    private function register(string $token): array
    {
        $key = $this->newKey();
        $body = json_encode(['public_key' => base64_encode($key[1])]);
        $this->signed('POST', self::REGISTER, $token, $key, $body)->assertOk()->assertJsonPath('status', 'registered')->assertJsonPath('service_id', $this->service()->id);

        return $key;
    }

    // ---- sealed answer -----------------------------------------------------------------------------------

    public function test_a_sealed_answer_contains_no_plaintext_secret_and_opens_only_with_the_service_key_and_request_nonce(): void
    {
        $token = $this->enable();
        $key = $this->register($token);

        $res = $this->signed('GET', self::CONFIG, $token, $key)->assertOk();
        $raw = $res->getContent();
        $this->assertStringNotContainsString(self::SEARCH_PASSWORD, $raw);
        $this->assertStringNotContainsString(self::RESET_PASSWORD, $raw);
        $this->assertStringNotContainsString(base64_encode(self::SEARCH_PASSWORD), $raw);
        $res->assertJsonMissingPath('openldap.search_password')->assertJsonMissingPath('samba.reset_password');
        $res->assertJsonPath('openldap.hosts', ['ldap.example.org'])->assertJsonPath('samba.realm', 'DMSLAB.EXAMPLE')->assertJsonPath('service_id', $this->service()->id);
        $res->assertHeader('X-Dms-Delivery', 'sealed');

        $envelope = $res->json('sealed');
        $this->assertSame(SealedSecrets::keyId($key[1]), $envelope['kid']);
        $this->assertSame(['openldap.search_password', 'samba.reset_password'], array_keys($envelope['fields']));
        $nonce = $this->lastNonce();
        $this->assertSame(self::SEARCH_PASSWORD, SealedSecrets::open($key[0], $envelope, 'openldap.search_password', $this->service()->id, $nonce));
        $this->assertSame(self::RESET_PASSWORD, SealedSecrets::open($key[0], $envelope, 'samba.reset_password', $this->service()->id, $nonce));

        // wrong key, wrong request nonce, wrong service id, tampered ciphertext: all refused
        [$other] = $this->newKey();
        foreach ([fn () => SealedSecrets::open($other, $envelope, 'openldap.search_password', $this->service()->id, $nonce),
            fn () => SealedSecrets::open($key[0], $envelope, 'openldap.search_password', $this->service()->id, 'a-different-request-nonce'),
            fn () => SealedSecrets::open($key[0], $envelope, 'openldap.search_password', 'another-service', $nonce),
            // a value moved to another field name
            fn () => SealedSecrets::open($key[0], array_replace_recursive($envelope, ['fields' => ['openldap.search_password' => $envelope['fields']['samba.reset_password']]]), 'openldap.search_password', $this->service()->id, $nonce),
            function () use ($key, $envelope, $nonce) {
                $raw = base64_decode($envelope['fields']['openldap.search_password']);
                $raw[15] = chr(ord($raw[15]) ^ 1);
                $envelope['fields']['openldap.search_password'] = base64_encode($raw);

                return SealedSecrets::open($key[0], $envelope, 'openldap.search_password', $this->service()->id, $nonce);
            }] as $attempt) {
            try {
                $attempt();
                $this->fail('an invalid open must throw');
            } catch (\RuntimeException $e) {
                $this->assertStringNotContainsString(self::SEARCH_PASSWORD, $e->getMessage());
            }
        }
    }

    public function test_the_etag_is_stable_while_nothing_changes_and_a_matching_one_gets_304_without_secrets(): void
    {
        $token = $this->enable();
        $key = $this->register($token);

        $first = $this->signed('GET', self::CONFIG, $token, $key)->assertOk();
        $etag = $first->headers->get('ETag');
        $this->assertNotEmpty($etag);
        $second = $this->signed('GET', self::CONFIG, $token, $key)->assertOk();
        $this->assertSame($etag, $second->headers->get('ETag'));
        $this->assertNotSame($first->json('sealed.fields')['openldap.search_password'], $second->json('sealed.fields')['openldap.search_password'], 'every answer is sealed afresh');

        $this->signed('GET', self::CONFIG, $token, $key, '', ['If-None-Match' => $etag])->assertStatus(304);
        app(LogonSettings::class)->set(['service_port' => 10443]);
        $this->signed('GET', self::CONFIG, $token, $key, '', ['If-None-Match' => $etag])->assertOk()->assertJsonPath('policy.service_port', 10443);
    }

    // ---- signatures and replay ----------------------------------------------------------------------------

    public function test_a_service_with_a_registered_key_must_sign_every_request(): void
    {
        $token = $this->enable();
        $key = $this->register($token);

        $this->unsigned('GET', self::CONFIG, ['Authorization' => 'Bearer '.$token])->assertStatus(401)->assertJsonPath('reason', 'signature_required');
        $this->unsigned('POST', '/api/v1/identity/service/health', ['Authorization' => 'Bearer '.$token], '{"version":"1"}')->assertStatus(401)->assertJsonPath('reason', 'signature_required');
        $this->signed('POST', '/api/v1/identity/service/health', $token, $key, '{"version":"1"}')->assertOk();

        // a signature of a different key, of another method/path/body, with a damaged value, or with a foreign key id
        [$stranger] = $this->newKey();
        $this->signed('GET', self::CONFIG, $token, [$stranger, $key[1]])->assertStatus(401)->assertJsonPath('reason', 'bad_signature');
        $good = $this->signed('GET', self::CONFIG, $token, $key);
        $good->assertOk();
        $this->signed('GET', self::CONFIG, $token, $key, '', ['X-Dms-Signature' => base64_encode('not a signature')])->assertStatus(401)->assertJsonPath('reason', 'bad_signature');
        $this->signed('GET', self::CONFIG, $token, $key, '', ['X-Dms-Key-Id' => str_repeat('0', 64)])->assertStatus(401)->assertJsonPath('reason', 'unknown_key');
        // a body signed for one content cannot carry another
        $sig = $this->signHeaders('POST', '/api/v1/identity/service/health', $key, '{"version":"1"}');
        $this->unsigned('POST', '/api/v1/identity/service/health', $sig + ['Authorization' => 'Bearer '.$token], '{"version":"2"}')->assertStatus(401)->assertJsonPath('reason', 'bad_signature');
        // the bearer token is still required
        $this->signed('GET', self::CONFIG, 'dmsls_'.str_repeat('b', 64), $key)->assertStatus(401)->assertJsonPath('reason', 'invalid_token');
    }

    public function test_a_replayed_request_a_stale_timestamp_and_a_reused_nonce_are_refused(): void
    {
        $token = $this->enable();
        $key = $this->register($token);

        $headers = $this->signHeaders('GET', self::CONFIG, $key, '') + ['Authorization' => 'Bearer '.$token];
        $this->unsigned('GET', self::CONFIG, $headers)->assertOk();
        $this->unsigned('GET', self::CONFIG, $headers)->assertStatus(401)->assertJsonPath('reason', 'replayed_nonce');

        foreach ([-301, 301, -3600] as $skew) {
            $stale = $this->signHeaders('GET', self::CONFIG, $key, '', now()->timestamp + $skew) + ['Authorization' => 'Bearer '.$token];
            $this->unsigned('GET', self::CONFIG, $stale)->assertStatus(401)->assertJsonPath('reason', 'stale_timestamp');
        }
        $edge = $this->signHeaders('GET', self::CONFIG, $key, '', now()->timestamp - 290) + ['Authorization' => 'Bearer '.$token];
        $this->unsigned('GET', self::CONFIG, $edge)->assertOk();
    }

    /** @return array<string,string> */
    private function signHeaders(string $method, string $uri, array $key, string $body, ?int $time = null): array
    {
        $kid = SealedSecrets::keyId($key[1]);
        $ts = (string) ($time ?? now()->timestamp);
        $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        openssl_sign(SealedSecrets::canonicalRequest($method, $uri, $ts, $nonce, $body, $kid), $sig, $key[0], OPENSSL_ALGO_SHA256);

        return ['X-Dms-Key-Id' => $kid, 'X-Dms-Timestamp' => $ts, 'X-Dms-Nonce' => $nonce, 'X-Dms-Signature' => base64_encode($sig)];
    }

    private function lastNonce(): string
    {
        return (string) $this->lastNonce;
    }

    private ?string $lastNonce = null;

    // ---- key registration and rotation ---------------------------------------------------------------------

    public function test_registration_is_first_come_proven_by_the_new_key_and_cannot_be_overwritten_with_a_leaked_token(): void
    {
        $token = $this->enable();
        $key = $this->newKey();
        $body = json_encode(['public_key' => base64_encode($key[1])]);

        // the proof of possession: a registration signed by another key is refused, a malformed key is invalid
        [$stranger] = $this->newKey();
        $this->signed('POST', self::REGISTER, $token, [$stranger, $key[1]], $body)->assertStatus(401);
        $this->signed('POST', self::REGISTER, $token, $key, json_encode(['public_key' => base64_encode('junk')]))->assertStatus(422)->assertJsonPath('reason', 'invalid_key');
        $this->assertNull($this->service()->key_id);

        $this->signed('POST', self::REGISTER, $token, $key, $body)->assertOk()->assertJsonPath('status', 'registered')->assertJsonPath('confirmed', false);
        $this->assertSame(SealedSecrets::keyId($key[1]), $this->service()->key_id);
        // the same key again is harmless; another key (a leaked token) is refused
        $this->signed('POST', self::REGISTER, $token, $key, $body)->assertOk()->assertJsonPath('status', 'unchanged');
        $attacker = $this->newKey();
        $this->signed('POST', self::REGISTER, $token, $attacker, json_encode(['public_key' => base64_encode($attacker[1])]))->assertStatus(409)->assertJsonPath('reason', 'key_already_registered');
        $this->assertSame(SealedSecrets::keyId($key[1]), $this->service()->key_id);
        $this->assertTrue(AuditLog::query()->where('action', 'identity.logon.service.key_registered')->exists());
    }

    public function test_key_rotation_has_a_grace_window_and_the_answer_is_sealed_to_the_key_that_signed(): void
    {
        $admin = $this->makeUser(['identity.logon.view', 'identity.logon.manage']);
        $token = $this->enable();
        $old = $this->register($token);
        $this->signed('GET', self::CONFIG, $token, $old)->assertOk()->assertJsonPath('key_rotation', false);

        $this->actingAs($admin)->post(route('admin.identity.logon.service.rotate'), ['what' => 'key'])->assertRedirect();
        $this->assertTrue(AuditLog::query()->where('action', 'identity.logon.service.key_rotation_opened')->exists());
        $this->signed('GET', self::CONFIG, $token, $old)->assertOk()->assertJsonPath('key_rotation', true);

        $new = $this->newKey();
        $this->signed('POST', self::REGISTER, $token, $new, json_encode(['public_key' => base64_encode($new[1])]))->assertOk()->assertJsonPath('status', 'registered');
        $this->assertTrue(AuditLog::query()->where('action', 'identity.logon.service.key_rotated')->exists());

        // both keys work during the grace window and each gets an answer it can open
        $viaNew = $this->signed('GET', self::CONFIG, $token, $new)->assertOk()->assertJsonPath('key_rotation', false);
        $viaOld = $this->signed('GET', self::CONFIG, $token, $old)->assertOk();
        $this->assertSame(SealedSecrets::keyId($new[1]), $viaNew->json('sealed.kid'));
        $this->assertSame(SealedSecrets::keyId($old[1]), $viaOld->json('sealed.kid'));

        $this->travel(LogonServiceManager::graceSeconds() + 5)->seconds();
        $this->signed('GET', self::CONFIG, $token, $old)->assertStatus(401)->assertJsonPath('reason', 'unknown_key');
        $this->signed('GET', self::CONFIG, $token, $new)->assertOk();
        // and once the window is closed nobody can register yet another key
        $third = $this->newKey();
        $this->signed('POST', self::REGISTER, $token, $third, json_encode(['public_key' => base64_encode($third[1])]))->assertStatus(409);
    }

    public function test_an_administrator_can_confirm_the_key_fingerprint(): void
    {
        $admin = $this->makeUser(['identity.logon.view', 'identity.logon.manage']);
        $token = $this->enable();
        $key = $this->register($token);

        $page = $this->actingAs($admin)->get(route('admin.identity.logon.service'))->assertOk()->assertSee('data-key-fingerprint', false)->assertSee('Not confirmed yet');
        $page->assertSee(trim(chunk_split(strtoupper(substr(SealedSecrets::keyId($key[1]), 0, 32)), 4, ' ')), false);
        $this->post(route('admin.identity.logon.service.key.confirm'))->assertRedirect();
        $this->assertNotNull($this->service()->key_confirmed_at);
        $this->assertTrue(AuditLog::query()->where('action', 'identity.logon.service.key_confirmed')->exists());
        $this->get(route('admin.identity.logon.service'))->assertSee('Fingerprint confirmed');
    }

    // ---- token rotation and revocation ----------------------------------------------------------------------

    public function test_token_rotation_keeps_the_old_token_for_the_grace_window_then_stops_it(): void
    {
        $admin = $this->makeUser(['identity.logon.view', 'identity.logon.manage']);
        $old = $this->enable();
        $key = $this->register($old);

        $this->actingAs($admin)->post(route('admin.identity.logon.service.rotate'), ['what' => 'token'])->assertRedirect();
        $new = $this->token();
        $this->assertNotSame($old, $new);
        $this->signed('GET', self::CONFIG, $new, $key)->assertOk();
        $this->signed('GET', self::CONFIG, $old, $key)->assertOk(); // grace: the running service has not re-read the file yet

        $this->travel(LogonServiceManager::graceSeconds() + 5)->seconds();
        $this->signed('GET', self::CONFIG, $old, $key)->assertStatus(401);
        $this->signed('GET', self::CONFIG, $new, $key)->assertOk();

        // a second rotation: the token that was already replaced does not come back
        $this->actingAs($admin)->post(route('admin.identity.logon.service.rotate'), ['what' => 'both'])->assertRedirect();
        $this->signed('GET', self::CONFIG, $old, $key)->assertStatus(401);
        $audit = AuditLog::query()->where('action', 'identity.logon.service.token_rotated')->get();
        $this->assertCount(2, $audit);
        $this->assertSame(LogonServiceManager::graceSeconds(), $audit->first()->after['grace_seconds']);
    }

    public function test_revoking_stops_delivery_at_once_and_wipes_token_and_key(): void
    {
        $admin = $this->makeUser(['identity.logon.view', 'identity.logon.manage']);
        $token = $this->enable();
        $key = $this->register($token);
        $this->actingAs($admin)->post(route('admin.identity.logon.service.rotate'), ['what' => 'token'])->assertRedirect(); // a previous token is in its grace window
        $this->signed('GET', self::CONFIG, $this->token(), $key)->assertOk();

        $this->post(route('admin.identity.logon.service.revoke'))->assertRedirect();

        $svc = $this->service();
        $this->assertSame('disabled', $svc->status);
        $this->assertNotNull($svc->revoked_at);
        $this->assertNull($svc->key_id);
        $this->assertNull($svc->token_hash);
        $this->assertNull($svc->prev_token_hash);
        $this->assertFileDoesNotExist($this->manager()->tokenPath());
        $this->signed('GET', self::CONFIG, $token, $key)->assertStatus(401); // even the token still inside its grace window
        $audit = AuditLog::query()->where('action', 'identity.logon.service.revoked')->first();
        $this->assertNotNull($audit);

        // turning the service on again is a fresh enrolment: new token, key must be registered again
        $this->manager()->enable($admin->id);
        $this->assertNull($this->service()->revoked_at);
        $fresh = $this->token();
        $this->assertNotSame($token, $fresh);
        $this->signed('GET', self::CONFIG, $fresh, $key)->assertStatus(403)->assertJsonPath('reason', 'key_registration_required');
        $this->register($fresh);
    }

    public function test_rotation_revocation_and_the_legacy_switch_need_the_manage_permission_and_are_audited(): void
    {
        $view = $this->makeUser(['identity.logon.view']);
        $this->enable();
        foreach (['admin.identity.logon.service.rotate', 'admin.identity.logon.service.revoke', 'admin.identity.logon.service.key.confirm', 'admin.identity.logon.service.legacy'] as $route) {
            $this->actingAs($view)->post(route($route), ['allow' => 1, 'what' => 'token'])->assertForbidden();
        }
        $this->assertSame(0, AuditLog::query()->where('action', 'like', 'identity.logon.service.%')->where('action', '!=', 'identity.logon.service.enabled')->count());
    }

    // ---- legacy switch and compatibility ---------------------------------------------------------------------

    public function test_new_installs_start_with_legacy_off_and_a_keyless_service_gets_no_secrets(): void
    {
        $token = $this->enable();
        $this->assertFalse($this->service()->allow_legacy_unsealed);

        $this->getJson(self::CONFIG, ['Authorization' => 'Bearer '.$token])->assertStatus(403)->assertJsonPath('reason', 'key_registration_required');
        // health and events carry no secrets: an old service keeps reporting
        $this->postJson('/api/v1/identity/service/health', ['version' => '1'], ['Authorization' => 'Bearer '.$token])->assertOk();
    }

    public function test_with_legacy_on_an_old_service_still_gets_the_old_format_and_the_dashboard_warns(): void
    {
        $admin = $this->makeUser(['identity.logon.view', 'identity.logon.manage']);
        $token = $this->enable();

        $this->actingAs($admin)->post(route('admin.identity.logon.service.legacy'), ['allow' => 1])->assertRedirect();
        $this->assertTrue($this->service()->allow_legacy_unsealed);
        $this->assertTrue(AuditLog::query()->where('action', 'identity.logon.service.legacy_delivery')->exists());
        $this->get(route('admin.identity.logon.service'))->assertOk()->assertSee('data-legacy-warning', false)->assertSee('Legacy unsealed delivery is on');

        $res = $this->getJson(self::CONFIG, ['Authorization' => 'Bearer '.$token])->assertOk();
        $res->assertJsonPath('openldap.search_password', self::SEARCH_PASSWORD)->assertJsonPath('samba.reset_password', self::RESET_PASSWORD)->assertJsonMissingPath('sealed');
        $res->assertHeader('X-Dms-Delivery', 'legacy');
        $this->assertNotNull($this->service()->legacy_last_served_at);

        // once a key is registered the service gets sealed answers even though the switch is still on
        $key = $this->register($token);
        $sealed = $this->signed('GET', self::CONFIG, $token, $key)->assertOk();
        $this->assertStringNotContainsString(self::SEARCH_PASSWORD, $sealed->getContent());
        $this->getJson(self::CONFIG, ['Authorization' => 'Bearer '.$token])->assertStatus(401)->assertJsonPath('reason', 'signature_required');
    }

    public function test_a_keyed_service_never_gets_the_unsealed_form_even_with_legacy_on(): void
    {
        $token = $this->enable();
        $this->manager()->setAllowLegacy($this->service(), true, null);
        $key = $this->register($token);

        $this->getJson(self::CONFIG, ['Authorization' => 'Bearer '.$token])->assertStatus(401)->assertJsonPath('reason', 'signature_required');
        $this->signed('GET', self::CONFIG, $token, $key)->assertOk()->assertJsonMissingPath('openldap.search_password');
    }

    public function test_switching_legacy_off_stops_the_old_format_and_the_warning_goes_away(): void
    {
        $admin = $this->makeUser(['identity.logon.view', 'identity.logon.manage']);
        $token = $this->enable();
        $this->manager()->setAllowLegacy($this->service(), true, null);
        $this->getJson(self::CONFIG, ['Authorization' => 'Bearer '.$token])->assertOk();

        $this->actingAs($admin)->post(route('admin.identity.logon.service.legacy'), ['allow' => 0])->assertRedirect();
        $this->getJson(self::CONFIG, ['Authorization' => 'Bearer '.$token])->assertStatus(403);
        $this->get(route('admin.identity.logon.service'))->assertOk()->assertDontSee('data-legacy-warning', false);
    }

    // ---- hygiene -----------------------------------------------------------------------------------------------

    public function test_secrets_tokens_and_private_material_never_reach_audit_records_error_bodies_or_the_log(): void
    {
        $admin = $this->makeUser(['identity.logon.view', 'identity.logon.manage']);
        $token = $this->enable();
        $key = $this->register($token);
        $bodies = [];
        $bodies[] = $this->signed('GET', self::CONFIG, $token, $key)->getContent();
        $bodies[] = $this->unsigned('GET', self::CONFIG, ['Authorization' => 'Bearer '.$token])->getContent();
        $bodies[] = $this->signed('GET', self::CONFIG, $token, [OpenSslKeys::generateEc(), $key[1]])->getContent();
        $bodies[] = $this->signed('POST', self::REGISTER, $token, $key, '{"public_key":"x"}')->getContent();
        $bodies[] = $this->getJson(self::CONFIG, ['Authorization' => 'Bearer dmsls_'.str_repeat('c', 64)])->getContent();
        $this->actingAs($admin)->post(route('admin.identity.logon.service.rotate'), ['what' => 'both'])->assertRedirect();
        $this->post(route('admin.identity.logon.service.legacy'), ['allow' => 1])->assertRedirect();
        $this->post(route('admin.identity.logon.service.revoke'))->assertRedirect();
        $this->getJson(self::CONFIG, ['Authorization' => 'Bearer '.$token])->assertStatus(401);

        $audit = json_encode(AuditLog::query()->get()->map->getAttributes()->all());
        $privatePem = OpenSslKeys::privatePem($key[0]);
        foreach ([self::SEARCH_PASSWORD, self::RESET_PASSWORD, $token, 'dmsls_', 'PRIVATE KEY', base64_encode(self::SEARCH_PASSWORD)] as $secret) {
            $this->assertFalse(str_contains($audit, $secret), 'a secret reached the audit log: '.$secret);
        }
        $this->assertFalse(str_contains($audit, trim(preg_replace('/-----[A-Z ]+-----|\s+/', '', $privatePem))));
        foreach ($bodies as $body) {
            foreach ([self::SEARCH_PASSWORD, self::RESET_PASSWORD, $token] as $secret) {
                $this->assertFalse(str_contains($body, $secret), 'a secret reached an API body');
            }
        }
        $log = storage_path('logs/laravel.log');
        if (is_file($log)) {
            $h = fopen($log, 'rb');
            fseek($h, max(0, (int) filesize($log) - 1048576));
            $tail = (string) stream_get_contents($h);
            fclose($h);
            foreach ([self::SEARCH_PASSWORD, self::RESET_PASSWORD, $token] as $secret) {
                $this->assertFalse(str_contains($tail, $secret), 'a secret reached the log');
            }
        }
        // the model never serialises the token hashes
        $this->assertArrayNotHasKey('prev_token_hash', $this->service()->toArray());
    }

    // ---- cross-language vector --------------------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function vector(): array
    {
        $path = base_path('../identity/auth-service/src/Dms.Identity.AuthService.Tests/TestVectors/sealed-v1.json');
        $this->assertFileExists($path);

        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_vector_dotnet_sealed_values_open_in_php_and_php_reproduces_them_exactly(): void
    {
        $v = $this->vector();
        $service = openssl_pkey_get_private($v['service_private_pem']);
        $spki = base64_decode($v['service_public_spki_b64']);
        $this->assertSame($v['key_id'], SealedSecrets::keyId($spki));
        $ctx = $v['context'];

        foreach (['dotnet', 'php'] as $half) {
            $h = $v[$half];
            $this->assertArrayHasKey('envelope', $h, $half.' half of the vector is missing its envelope');
            foreach ($v['plaintexts'] as $field => $expected) {
                $this->assertSame($expected, SealedSecrets::open($service, $h['envelope'], $field, $ctx['service_id'], $ctx['request_nonce']), $half.' '.$field);
            }
            // the same fixed inputs must give the same bytes in PHP as the other language produced
            $eph = openssl_pkey_get_private($h['ephemeral_private_pem']);
            $nonces = array_map('hex2bin', $h['nonces_hex']);
            $again = SealedSecrets::seal($spki, $v['plaintexts'], $ctx['service_id'], $ctx['version'], $ctx['request_nonce'], $eph, hex2bin($h['salt_hex']), fn ($f) => $nonces[$f]);
            $this->assertSame($h['envelope'], $again, $half.' envelope must be reproducible byte for byte');
        }
    }

    public function test_vector_request_signatures_cross_verify_and_canonical_strings_match(): void
    {
        $v = $this->vector();
        $spki = base64_decode($v['service_public_spki_b64']);
        foreach (['php', 'dotnet'] as $half) {
            $r = $v[$half]['request'];
            $canonical = SealedSecrets::canonicalRequest($r['method'], $r['uri'], $r['timestamp'], $r['nonce'], $r['body'], $v['key_id']);
            $this->assertSame($v[$half]['canonical'], $canonical, $half);
            $this->assertTrue(SealedSecrets::verify($spki, $canonical, base64_decode($v[$half]['signature_b64'])), $half.' signature must verify');
            $this->assertFalse(SealedSecrets::verify($spki, $canonical.'x', base64_decode($v[$half]['signature_b64'])));
        }
    }
}
