<?php

namespace Tests\Feature\Identity;

use App\Models\AuditLog;
use App\Models\Identity\WebauthnCredential;
use App\Models\User;
use App\Services\Identity\Webauthn\Cbor;
use App\Services\Identity\Webauthn\WebauthnException;
use App\Services\Identity\Webauthn\WebauthnService;
use App\Services\MfaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\GrantsAdminRole;
use Tests\Support\SoftwareAuthenticator;
use Tests\TestCase;

class WebauthnTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private const PASSWORD = 'Passw0rd!long';

    private function admin(): User
    {
        return $this->grantSuperAdmin(User::factory()->create(['password' => self::PASSWORD]));
    }

    /** Registers $auth for $user through the HTTP endpoints, exactly as the page's script does. */
    private function register(User $user, SoftwareAuthenticator $auth, string $name = 'Key', ?string $password = self::PASSWORD)
    {
        $opts = $this->actingAs($user)->postJson('/admin/account/security-keys/options')->assertOk()->json();

        return $this->actingAs($user)->postJson('/admin/account/security-keys', $auth->create($opts['challenge']) + ['name' => $name, 'current_password' => $password]);
    }

    // ---- CBOR vectors (RFC 8949 appendix A) -------------------------------------------------------

    public function test_cbor_decodes_the_rfc_vectors_and_refuses_what_webauthn_does_not_use(): void
    {
        $this->assertSame(1000, Cbor::decode(hex2bin('1903e8')));
        $this->assertSame(0, Cbor::decode(hex2bin('00')));
        $this->assertSame(24, Cbor::decode(hex2bin('1818')));
        $this->assertSame(-1, Cbor::decode(hex2bin('20')));
        $this->assertSame(-1000, Cbor::decode(hex2bin('3903e7')));
        $this->assertSame("\x01\x02\x03\x04", Cbor::decode(hex2bin('4401020304')));
        $this->assertSame('IETF', Cbor::decode(hex2bin('6449455446')));
        $this->assertSame([1, 2, 3], Cbor::decode(hex2bin('83010203')));
        $this->assertSame([1 => 2, 3 => 4], Cbor::decode(hex2bin('a201020304')));
        $this->assertSame(['a' => 1, 'b' => [2, 3]], Cbor::decode(hex2bin('a26161016162820203')));
        $this->assertFalse(Cbor::decode(hex2bin('f4')));
        $this->assertNull(Cbor::decode(hex2bin('f6')));
        [$v, $used] = Cbor::decodeFirst(hex2bin('83010203ffff'));
        $this->assertSame([1, 2, 3], $v);
        $this->assertSame(4, $used);

        foreach (['f90000' /* float */, '9fff' /* indefinite */, 'c074323031332d30332d32315432303a30343a30305a' /* tag */, '4401' /* truncated */, '83' /* truncated array */] as $hex) {
            try {
                Cbor::decode(hex2bin($hex));
                $this->fail("{$hex} accepted");
            } catch (WebauthnException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---- registration and assertion --------------------------------------------------------------

    public function test_register_es256_and_rs256_keys_and_list_them(): void
    {
        $user = $this->admin();
        $es = new SoftwareAuthenticator('ES256');
        $rs = new SoftwareAuthenticator('RS256');
        $r1 = $this->register($user, $es, 'Office key')->assertOk();
        $this->assertNotEmpty($r1->json('recovery_codes')); // first key: recovery codes are created
        $r2 = $this->register($user, $rs, 'Phone passkey')->assertOk();
        $this->assertNull($r2->json('recovery_codes'));

        $this->assertSame(2, WebauthnCredential::query()->where('user_id', $user->id)->count());
        $this->assertEqualsCanonicalizing([-7, -257], WebauthnCredential::query()->pluck('cose_alg')->all());
        $this->actingAs($user)->get('/admin/account/security-keys')->assertOk()->assertSee('Office key')->assertSee('Phone passkey');
        $this->assertTrue(app(MfaService::class)->userHasAnyMfa($user));
        $this->assertTrue(AuditLog::query()->where('action', 'mfa.passkey_registered')->exists());
    }

    public function test_registration_needs_the_password_and_a_valid_ceremony(): void
    {
        $user = $this->admin();
        $auth = new SoftwareAuthenticator('ES256');
        $this->register($user, $auth, 'k', 'wrong-password')->assertStatus(422);
        $this->assertSame(0, WebauthnCredential::query()->count());

        $opts = $this->actingAs($user)->postJson('/admin/account/security-keys/options')->json();
        $cases = [
            'wrong origin' => $auth->create($opts['challenge'], 'https://evil.example'),
            'wrong challenge' => $auth->create('AAAA'),
            'no user presence' => $auth->create($opts['challenge'], null, 0x40),
        ];
        foreach ($cases as $name => $payload) {
            // each attempt consumes the challenge; ask for a fresh one
            $fresh = $this->actingAs($user)->postJson('/admin/account/security-keys/options')->json();
            if ($name === 'no user presence') {
                $payload = $auth->create($fresh['challenge'], null, 0x40);
            } elseif ($name === 'wrong origin') {
                $payload = $auth->create($fresh['challenge'], 'https://evil.example');
            }
            $this->actingAs($user)->postJson('/admin/account/security-keys', $payload + ['name' => 'k', 'current_password' => self::PASSWORD])->assertStatus(422);
        }
        $this->assertSame(0, WebauthnCredential::query()->count());

        $wrongRp = new SoftwareAuthenticator('ES256', 'attacker.example');
        $fresh = $this->actingAs($user)->postJson('/admin/account/security-keys/options')->json();
        $this->actingAs($user)->postJson('/admin/account/security-keys', $wrongRp->create($fresh['challenge']) + ['name' => 'k', 'current_password' => self::PASSWORD])->assertStatus(422);

        // the same key twice
        $this->register($user, $auth)->assertOk();
        $this->register($user, $auth)->assertStatus(422);
    }

    public function test_assertion_checks_signature_counter_origin_rp_challenge_and_owner(): void
    {
        $user = $this->admin();
        $other = $this->admin();
        $auth = new SoftwareAuthenticator('ES256');
        $this->register($user, $auth)->assertOk();
        $svc = app(WebauthnService::class);
        $request = \Illuminate\Http\Request::create('/', 'POST');
        $session = $this->app['session.store'];

        $try = function (callable $make, ?User $who = null) use ($svc, $user, $request, $session) {
            $who ??= $user;
            $opts = $svc->assertionOptions($who, $session, $request);

            return $svc->assert($who, $make($opts['challenge']), $session, $request);
        };

        // happy path with an increasing counter
        $this->assertSame($auth->id(), $try(fn ($c) => $auth->get($c))->credential_id);
        $this->assertSame(1, WebauthnCredential::query()->first()->sign_count);

        $fails = [
            'counter replay' => fn ($c) => $auth->get($c, null, 0x05, 1),
            'counter regression' => fn ($c) => $auth->get($c, null, 0x05, 0),
            'wrong origin' => fn ($c) => $auth->get($c, 'https://evil.example', 0x05, 5),
            'wrong rp' => fn ($c) => $auth->get($c, null, 0x05, 6, 'evil.example'),
            'no presence' => fn ($c) => $auth->get($c, null, 0x00, 7),
            'wrong challenge' => fn ($c) => $auth->get('AAAA', null, 0x05, 8),
            'tampered signature' => function ($c) use ($auth) {
                $r = $auth->get($c, null, 0x05, 9);
                $r['signature'] = SoftwareAuthenticator::b64u(str_repeat("\x01", 70));

                return $r;
            },
        ];
        foreach ($fails as $name => $make) {
            try {
                $try($make);
                $this->fail("{$name} accepted");
            } catch (WebauthnException) {
                $this->addToAssertionCount(1);
            }
        }
        // another user cannot present this user's key
        try {
            $try(fn ($c) => $auth->get($c, null, 0x05, 20), $other);
            $this->fail('foreign key accepted');
        } catch (WebauthnException) {
            $this->addToAssertionCount(1);
        }
        // and a challenge is single use
        $opts = $svc->assertionOptions($user, $session, $request);
        $good = $auth->get($opts['challenge'], null, 0x05, 30);
        $svc->assert($user, $good, $session, $request);
        $this->expectException(WebauthnException::class);
        $svc->assert($user, $good, $session, $request);
    }

    // ---- sign-in ---------------------------------------------------------------------------------

    private function passwordStep(User $user)
    {
        return $this->withSession(['admin_login_captcha_code' => 'abc'])->post('/admin/login', ['email' => $user->email, 'password' => self::PASSWORD, 'captcha_answer' => 'abc']);
    }

    public function test_passkey_only_account_signs_in_with_password_then_key(): void
    {
        $user = $this->admin();
        $keyA = new SoftwareAuthenticator('ES256');
        $keyB = new SoftwareAuthenticator('RS256');
        $this->register($user, $keyA)->assertOk();
        $this->register($user, $keyB)->assertOk();
        auth()->logout();

        $this->passwordStep($user)->assertRedirect(route('admin.login.mfa.form'));
        $this->assertGuest();
        $this->get('/admin/login/mfa')->assertOk()->assertSee('security key or passkey');

        foreach ([$keyA, $keyB] as $key) {
            $opts = $this->postJson('/admin/login/mfa/webauthn/options')->assertOk()->json();
            $this->assertCount(2, $opts['allowCredentials']);
            $this->postJson('/admin/login/mfa/webauthn', $key->get($opts['challenge']))->assertOk()->assertJson(['redirect' => route('admin.dashboard')]);
            $this->assertAuthenticatedAs($user);
            auth()->logout();
            $this->passwordStep($user)->assertRedirect(route('admin.login.mfa.form'));
        }
    }

    public function test_key_step_without_the_password_step_and_with_a_bad_key_is_refused(): void
    {
        $user = $this->admin();
        $key = new SoftwareAuthenticator('ES256');
        $this->register($user, $key)->assertOk();
        auth()->logout();

        $this->postJson('/admin/login/mfa/webauthn/options')->assertStatus(401);
        $this->postJson('/admin/login/mfa/webauthn', ['id' => $key->id()])->assertStatus(401);

        $this->passwordStep($user);
        $opts = $this->postJson('/admin/login/mfa/webauthn/options')->json();
        $stranger = new SoftwareAuthenticator('ES256');
        $this->postJson('/admin/login/mfa/webauthn', $stranger->get($opts['challenge']))->assertStatus(422);
        $this->assertGuest();
    }

    public function test_recovery_code_still_works_and_is_single_use_for_a_passkey_only_account(): void
    {
        $user = $this->admin();
        $key = new SoftwareAuthenticator('ES256');
        $codes = $this->register($user, $key)->assertOk()->json('recovery_codes');
        auth()->logout();

        $this->passwordStep($user)->assertRedirect(route('admin.login.mfa.form'));
        $this->post('/admin/login/mfa', ['code' => 'wrong-code-1'])->assertSessionHasErrors('code');
        $this->post('/admin/login/mfa', ['code' => $codes[0]])->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($user);
        auth()->logout();

        $this->passwordStep($user);
        $this->post('/admin/login/mfa', ['code' => $codes[0]])->assertSessionHasErrors('code'); // spent
        $this->post('/admin/login/mfa', ['code' => $codes[1]])->assertRedirect(route('admin.dashboard'));
    }

    public function test_removing_a_key_and_regenerating_recovery_codes_need_the_password(): void
    {
        $user = $this->admin();
        $key = new SoftwareAuthenticator('ES256');
        $this->register($user, $key)->assertOk();
        $cred = WebauthnCredential::query()->first();

        $this->actingAs($user)->post('/admin/account/security-keys/'.$cred->id.'/delete', ['current_password' => 'nope'])->assertSessionHasErrors('keys');
        $this->assertSame(1, WebauthnCredential::query()->count());
        $this->actingAs($user)->post('/admin/account/recovery-codes', ['current_password' => 'nope'])->assertSessionHasErrors('keys');

        $r = $this->actingAs($user)->post('/admin/account/recovery-codes', ['current_password' => self::PASSWORD])->assertOk()->assertSee('Your recovery codes');
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->actingAs($user)->post('/admin/account/security-keys/'.$cred->id.'/delete', ['current_password' => self::PASSWORD])->assertRedirect();
        $this->assertSame(0, WebauthnCredential::query()->count());
        $this->assertFalse(app(MfaService::class)->userHasAnyMfa($user->fresh()));

        // another person's key cannot be removed
        $other = $this->admin();
        $this->register($other, new SoftwareAuthenticator('ES256'))->assertOk();
        $this->actingAs($user)->post('/admin/account/security-keys/'.WebauthnCredential::query()->first()->id.'/delete', ['current_password' => self::PASSWORD])->assertNotFound();
    }
}
