<?php

namespace Tests\Feature\Identity;

use App\Integrations\Connectors\Oidc\OidcTransport;
use App\Integrations\Support\SafeUrl;
use App\Models\AuditLog;
use App\Models\ConnectorInstance;
use App\Models\ControlPlaneSetting;
use App\Models\Identity\ConsoleIdentityLink;
use App\Models\Identity\WebauthnCredential;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Identity\Sso\JwtVerifier;
use App\Services\Identity\Sso\SsoException;
use App\Services\Integrations\ConnectorManager;
use App\Services\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\Support\FakeIdp;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

class OidcSsoTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private FakeIdp $idp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->idp = FakeIdp::boot();
        $this->app->instance(OidcTransport::class, $this->idp);
        SafeUrl::useResolver(fn () => ['93.184.216.34']);
        Role::query()->firstOrCreate(['slug' => 'super-admin', 'tenant_id' => null], ['id' => (string) Str::uuid(), 'name' => 'Super Admin']);
        Role::query()->firstOrCreate(['slug' => 'helpdesk', 'tenant_id' => null], ['id' => (string) Str::uuid(), 'name' => 'Helpdesk']);
    }

    protected function tearDown(): void
    {
        SafeUrl::useResolver(null);
        parent::tearDown();
    }

    private function oidc(array $over = []): ConnectorInstance
    {
        $mgr = app(ConnectorManager::class);
        $i = $mgr->create('oidc', 'Keycloak', $over + [
            'issuer' => FakeIdp::ISSUER, 'client_id' => 'dms-console', 'client_secret' => 'client-secret-xyz',
            'role_map' => "dms-admins = super-admin\nhelp = helpdesk", 'jit' => true, 'trust_idp_mfa' => true,
        ]);

        return $mgr->setEnabled($i, true);
    }

    /** Starts the flow, lets the fake IdP answer with these claims and calls back. */
    private function signIn(ConnectorInstance $i, array $claims = [], ?callable $mutate = null)
    {
        $start = $this->get('/admin/sso/'.$i->id.'/start');
        $start->assertRedirect();
        $url = $start->headers->get('Location');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->idp->nextClaims = $this->idp->claims($q['nonce'], $claims);
        if ($mutate) {
            $mutate($this->idp, $q);
        }

        return $this->get('/admin/sso/callback?code=abc&state='.($q['state'] ?? ''));
    }

    // ---- JWT verification ---------------------------------------------------------------------------

    public function test_jwt_accepts_rs256_and_es256_and_checks_every_claim(): void
    {
        $v = new JwtVerifier();
        $jwks = $this->idp->jwks();
        $ok = fn (string $alg) => $v->verify($this->idp->sign($this->idp->claims('n1'), $alg), $jwks, FakeIdp::ISSUER, 'dms-console', 'n1');
        $this->assertSame('alice@example.org', $ok('RS256')['email']);
        $this->assertSame('alice@example.org', $ok('ES256')['email']);

        $bad = [
            'issuer' => fn () => $v->verify($this->idp->sign($this->idp->claims('n1', ['iss' => 'https://evil.example'])), $jwks, FakeIdp::ISSUER, 'dms-console', 'n1'),
            'audience' => fn () => $v->verify($this->idp->sign($this->idp->claims('n1', ['aud' => 'other'])), $jwks, FakeIdp::ISSUER, 'dms-console', 'n1'),
            'expired' => fn () => $v->verify($this->idp->sign($this->idp->claims('n1', ['exp' => time() - 3600])), $jwks, FakeIdp::ISSUER, 'dms-console', 'n1'),
            'nonce' => fn () => $v->verify($this->idp->sign($this->idp->claims('n1')), $jwks, FakeIdp::ISSUER, 'dms-console', 'different'),
            'azp' => fn () => $v->verify($this->idp->sign($this->idp->claims('n1', ['aud' => ['dms-console', 'x']])), $jwks, FakeIdp::ISSUER, 'dms-console', 'n1'),
            'none' => fn () => $v->verify($this->idp->sign($this->idp->claims('n1'), 'none'), $jwks, FakeIdp::ISSUER, 'dms-console', 'n1'),
            'hmac' => fn () => $v->verify($this->idp->sign($this->idp->claims('n1'), 'HS256'), $jwks, FakeIdp::ISSUER, 'dms-console', 'n1'),
            'unknown kid' => fn () => $v->verify($this->idp->sign($this->idp->claims('n1'), 'RS256', ['kid' => 'nope']), $jwks, FakeIdp::ISSUER, 'dms-console', 'n1'),
        ];
        foreach ($bad as $name => $call) {
            try {
                $call();
                $this->fail("{$name} was accepted");
            } catch (SsoException) {
                $this->addToAssertionCount(1);
            }
        }

        // tampered payload and a token signed by a different key
        [$h, $p, $s] = explode('.', $this->idp->sign($this->idp->claims('n1')));
        $forged = $h.'.'.FakeIdp::b64u((string) json_encode($this->idp->claims('n1', ['email' => 'root@example.org']))).'.'.$s;
        $this->expectException(SsoException::class);
        $v->verify($forged, $jwks, FakeIdp::ISSUER, 'dms-console', 'n1');
    }

    public function test_jwt_signed_with_a_foreign_key_is_refused(): void
    {
        $this->idp->signWith = \App\Support\OpenSslKeys::generate(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->expectException(SsoException::class);
        (new JwtVerifier())->verify($this->idp->sign($this->idp->claims('n')), $this->idp->jwks(), FakeIdp::ISSUER, 'dms-console', 'n');
    }

    // ---- flow ---------------------------------------------------------------------------------------

    public function test_authorization_code_flow_uses_pkce_state_nonce_and_creates_a_mapped_admin(): void
    {
        $i = $this->oidc();
        $start = $this->get('/admin/sso/'.$i->id.'/start');
        $url = $start->headers->get('Location');
        $this->assertStringStartsWith(FakeIdp::ISSUER.'/protocol/openid-connect/auth?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame('dms-console', $q['client_id']);
        $this->assertNotEmpty($q['state']);
        $this->assertNotEmpty($q['nonce']);
        $this->assertStringEndsWith('/admin/sso/callback', $q['redirect_uri']);

        $this->idp->nextClaims = $this->idp->claims($q['nonce']);
        $cb = $this->get('/admin/sso/callback?code=abc&state='.$q['state']);
        $cb->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticated();

        // PKCE: the verifier sent to the token endpoint hashes to the challenge in the authorization request
        $req = $this->idp->tokenRequests[0];
        $this->assertSame($q['code_challenge'], FakeIdp::b64u(hash('sha256', $req['form']['code_verifier'], true)));
        $this->assertSame('abc', $req['form']['code']);
        $this->assertStringStartsWith('Basic ', $req['headers']['Authorization']);

        $user = User::query()->where('email', 'alice@example.org')->first();
        $this->assertNotNull($user);
        $this->assertTrue($user->roles()->where('slug', 'super-admin')->exists());
        $this->assertTrue(ConsoleIdentityLink::query()->where('user_id', $user->id)->where('jit_created', true)->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'sso.jit_created')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'sso.login')->exists());
    }

    public function test_nobody_is_created_or_signed_in_without_a_mapped_role(): void
    {
        $i = $this->oidc();
        $r = $this->signIn($i, ['groups' => ['everyone', 'students']]);
        $r->assertRedirect(route('admin.login'));
        $r->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame(0, User::query()->where('email', 'alice@example.org')->count());
        $this->assertTrue(AuditLog::query()->where('action', 'sso.denied')->exists());

        $j = $this->oidc(['jit' => false]);
        $this->signIn($j)->assertSessionHasErrors('email');
        $this->assertSame(0, User::query()->where('email', 'alice@example.org')->count());
    }

    public function test_role_sync_adds_and_removes_only_mapped_roles(): void
    {
        $i = $this->oidc();
        $this->signIn($i)->assertRedirect(route('admin.dashboard'));
        $user = User::query()->where('email', 'alice@example.org')->first();
        $custom = Role::query()->firstOrCreate(['slug' => 'custom', 'tenant_id' => null], ['id' => (string) Str::uuid(), 'name' => 'Custom']);
        $user->roles()->attach($custom->id);
        auth()->logout();

        $this->signIn($i, ['groups' => ['help']])->assertRedirect(route('admin.dashboard'));
        $slugs = $user->fresh()->roles()->pluck('slug')->all();
        $this->assertContains('helpdesk', $slugs);
        $this->assertContains('custom', $slugs);          // not managed by the map: untouched
        $this->assertNotContains('super-admin', $slugs);  // dropped from the IdP group: revoked
    }

    public function test_bad_state_nonce_signature_audience_and_expiry_are_refused(): void
    {
        $i = $this->oidc();
        $this->get('/admin/sso/'.$i->id.'/start');
        $this->get('/admin/sso/callback?code=abc&state=wrong')->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->get('/admin/sso/callback?code=abc&state=anything')->assertSessionHasErrors('email'); // no flow in session any more

        $cases = [
            'nonce' => fn ($idp, $q) => $idp->nextClaims['nonce'] = 'replayed',
            'audience' => fn ($idp) => $idp->nextClaims['aud'] = 'someone-else',
            'expiry' => fn ($idp) => $idp->nextClaims['exp'] = time() - 600,
            'issuer' => fn ($idp) => $idp->nextClaims['iss'] = 'https://evil.example',
            'signature' => fn ($idp) => $idp->signWith = \App\Support\OpenSslKeys::generate(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]),
        ];
        foreach ($cases as $name => $mutate) {
            $this->idp->signWith = null;
            $r = $this->signIn($i, [], $mutate);
            $r->assertSessionHasErrors('email');
            $this->assertGuest(); // case: {$name}
        }
        $this->idp->signWith = null;
        $this->idp->tokenError = true;
        $this->signIn($i)->assertSessionHasErrors('email');
        $this->assertSame(0, User::query()->where('email', 'alice@example.org')->count());
    }

    public function test_discovery_for_another_issuer_is_refused(): void
    {
        $this->idp->discoveryOverride = ['issuer' => 'https://other.example.org'];
        $i = $this->oidc();
        $this->get('/admin/sso/'.$i->id.'/start')->assertRedirect(route('admin.login'));
        $this->assertFalse(app(ConnectorManager::class)->checkHealth($i)->ok);
    }

    public function test_health_passes_with_a_working_provider(): void
    {
        $this->assertTrue(app(ConnectorManager::class)->checkHealth($this->oidc())->ok);
    }

    // ---- MFA interplay ------------------------------------------------------------------------------

    public function test_idp_asserted_mfa_is_accepted_even_when_dms_requires_mfa(): void
    {
        ControlPlaneSetting::query()->updateOrCreate(['key' => 'auth.require_mfa'], ['value' => ['value' => true]]);
        $i = $this->oidc();
        $this->signIn($i, ['amr' => ['pwd', 'mfa']])->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticated();
    }

    public function test_without_amr_dms_asks_for_its_own_factor_or_refuses_when_there_is_none(): void
    {
        ControlPlaneSetting::query()->updateOrCreate(['key' => 'auth.require_mfa'], ['value' => ['value' => true]]);
        $i = $this->oidc();
        // no second factor anywhere: refused
        $this->signIn($i)->assertSessionHasErrors('email');
        $this->assertGuest();

        // the account exists (mapped, just-in-time) but nobody is signed in without a second factor.
        // An account with TOTP is sent to the MFA step, not logged in
        $user = User::query()->where('email', 'alice@example.org')->first();
        ConsoleIdentityLink::query()->where('user_id', $user->id)->delete();
        $secret = app(TotpService::class)->generateSecret();
        $user->forceFill(['mfa_enabled' => true, 'mfa_secret' => Crypt::encryptString($secret)])->save();
        ConsoleIdentityLink::query()->create(['user_id' => $user->id, 'source' => 'oidc:'.$i->id, 'subject' => 'sub-1', 'jit_created' => false]);
        $r = $this->signIn($i, ['groups' => ['dms-admins']]);
        $r->assertRedirect(route('admin.login.mfa.form'));
        $this->assertGuest();
        $r->assertSessionHas('admin_mfa_user_id', $user->id);

        // a security key alone also counts as a second factor
        $user->forceFill(['mfa_enabled' => false, 'mfa_secret' => null])->save();
        WebauthnCredential::query()->create(['user_id' => $user->id, 'name' => 'k', 'credential_id' => 'cid-1', 'public_key' => 'x', 'cose_alg' => -7]);
        $this->signIn($i, ['groups' => ['dms-admins']])->assertRedirect(route('admin.login.mfa.form'));
    }

    // ---- linking, break-glass ----------------------------------------------------------------------

    public function test_linking_by_email_needs_a_verified_email_and_never_touches_platform_admins(): void
    {
        $i = $this->oidc(['link_by_email' => true]);
        $existing = User::factory()->create(['email' => 'alice@example.org']);
        $this->signIn($i, ['email_verified' => false])->assertSessionHasErrors('email');
        $this->assertSame(0, ConsoleIdentityLink::query()->count());

        $this->signIn($i)->assertRedirect(route('admin.dashboard'));
        $this->assertSame($existing->id, ConsoleIdentityLink::query()->first()->user_id);
        auth()->logout();
        ConsoleIdentityLink::query()->delete();

        // now the account is a break-glass platform admin: SSO may not take it over
        $perm = Permission::query()->firstOrCreate(['slug' => 'platform.admin'], ['name' => 'platform.admin']);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'slug' => 'platform-admin', 'name' => 'Platform admin', 'tenant_id' => null]);
        $role->permissions()->attach($perm->id);
        $existing->roles()->attach($role->id);
        $r = $this->signIn($i);
        $r->assertSessionHasErrors('email');
        $this->assertStringContainsString('break-glass', session('errors')->first('email'));
        $this->assertSame(0, ConsoleIdentityLink::query()->count());
        $this->assertGuest();
    }

    public function test_a_role_with_platform_admin_can_not_be_granted_through_the_map(): void
    {
        $perm = Permission::query()->firstOrCreate(['slug' => 'platform.admin'], ['name' => 'platform.admin']);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'slug' => 'platform-admin', 'name' => 'Platform admin', 'tenant_id' => null]);
        $role->permissions()->attach($perm->id);
        $i = $this->oidc(['role_map' => "boss = platform-admin\ndms-admins = helpdesk"]);
        $this->signIn($i, ['groups' => ['boss', 'dms-admins']])->assertRedirect(route('admin.dashboard'));
        $slugs = User::query()->where('email', 'alice@example.org')->first()->roles()->pluck('slug')->all();
        $this->assertSame(['helpdesk'], $slugs);
    }

    public function test_domain_allow_list(): void
    {
        $i = $this->oidc(['allowed_email_domains' => 'school.example']);
        $this->signIn($i)->assertSessionHasErrors('email');
        $this->assertSame(0, User::query()->count());
    }

    public function test_sign_in_page_shows_sso_button_and_local_login_remains(): void
    {
        $this->get('/admin/login')->assertOk()->assertDontSee('data-sso-buttons', false);
        $i = $this->oidc(['button_label' => 'Sign in with School SSO']);
        $this->get('/admin/login')->assertOk()->assertSee('Sign in with School SSO')->assertSee('/admin/sso/'.$i->id.'/start', false)->assertSee('Sign In');
    }

    public function test_local_login_switch_keeps_break_glass_for_platform_admins_with_mfa(): void
    {
        app(\App\Services\Identity\IdentitySettings::class)->set('auth.local_login_enabled', false);
        $normal = User::factory()->create(['email' => 'norm@example.org', 'password' => 'Passw0rd!long']);
        $this->post('/admin/login', ['email' => 'norm@example.org', 'password' => 'Passw0rd!long', 'captcha_answer' => 'abc'], [])
            ->assertSessionHasErrors('email'); // captcha not primed: stays a login error either way

        $post = fn (string $email) => $this->withSession(['admin_login_captcha_code' => 'abc'])->post('/admin/login', ['email' => $email, 'password' => 'Passw0rd!long', 'captcha_answer' => 'abc']);
        $r = $post('norm@example.org');
        $this->assertStringContainsString('Local sign-in is turned off', session('errors')->first('email'));
        $this->assertGuest();

        $perm = Permission::query()->firstOrCreate(['slug' => 'platform.admin'], ['name' => 'platform.admin']);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'slug' => 'platform-admin', 'name' => 'Platform admin', 'tenant_id' => null]);
        $role->permissions()->attach($perm->id);
        $glass = User::factory()->create(['email' => 'glass@example.org', 'password' => 'Passw0rd!long', 'tenant_id' => null]);
        $glass->roles()->attach($role->id);

        // break-glass without MFA is also refused...
        $post('glass@example.org');
        $this->assertStringContainsString('Local sign-in is turned off', session('errors')->first('email'));

        // ...with MFA it is allowed (goes to the MFA step)
        $glass->forceFill(['mfa_enabled' => true, 'mfa_secret' => Crypt::encryptString(app(TotpService::class)->generateSecret())])->save();
        $post('glass@example.org')->assertRedirect(route('admin.login.mfa.form'));
    }
}
