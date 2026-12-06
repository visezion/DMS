<?php

namespace Tests\Feature\Security;

use App\Models\ControlPlaneSetting;
use App\Models\User;
use App\Services\MfaService;
use App\Services\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/**
 * S-2 / S-16 / S-18: API login enforces MFA, tokens expire, scoped tokens are limited, passwords revoke tokens,
 * TOTP codes cannot be replayed and an undecodable secret never matches "000000".
 */
class ApiAuthHardeningTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private const PASSWORD = 'Correct-Horse-Battery-9';

    public function test_login_without_mfa_still_works_for_users_without_it_and_issues_an_expiring_token(): void
    {
        $user = $this->makeUser();

        $response = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertOk();

        $token = PersonalAccessToken::findToken((string) $response->json('token'));
        $this->assertNotNull($token->expires_at);
        $this->assertTrue($token->expires_at->between(now()->addMinutes(470), now()->addMinutes(490)));
        $this->assertSame(['*'], $token->abilities);
    }

    public function test_mfa_users_cannot_log_in_with_the_password_alone(): void
    {
        $user = $this->makeUser(mfa: true);

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertStatus(401)
            ->assertJsonPath('mfa_required', true)
            ->assertJsonMissingPath('token');
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD, 'mfa_code' => '000000'])
            ->assertStatus(401)
            ->assertJsonMissingPath('token');
        $this->assertSame(0, $user->tokens()->count());

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD, 'mfa_code' => $this->currentCode()])
            ->assertOk()
            ->assertJsonStructure(['token', 'expires_at']);
    }

    public function test_a_totp_code_cannot_be_replayed(): void
    {
        $user = $this->makeUser(mfa: true);
        $code = $this->currentCode();

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD, 'mfa_code' => $code])->assertOk();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD, 'mfa_code' => $code])
            ->assertStatus(401)
            ->assertJsonPath('mfa_required', true);
    }

    public function test_an_older_step_than_the_last_used_one_is_refused(): void
    {
        $user = $this->makeUser(mfa: true);
        $totp = app(TotpService::class);
        $now = $totp->verifyCodeOnce(self::SECRET, $this->currentCode(), null);
        $this->assertNotNull($now);

        $this->assertNull($totp->verifyCodeOnce(self::SECRET, $this->codeAt(time() - 30), $now));
        $this->assertNull($totp->verifyCodeOnce(self::SECRET, $this->currentCode(), $now));
        $this->assertNotNull($totp->verifyCodeOnce(self::SECRET, $this->codeAt(time() + 30), $now));
    }

    public function test_an_undecodable_secret_never_accepts_000000(): void
    {
        $totp = app(TotpService::class);

        $this->assertFalse($totp->verifyCode('!!!!', '000000'));
        $this->assertFalse($totp->verifyCode('', '000000'));
        $this->assertNull($totp->verifyCodeOnce('1', '000000', null));

        $user = $this->makeUser(mfa: true);
        $user->forceFill(['mfa_secret' => Crypt::encryptString('!!!!')])->save();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD, 'mfa_code' => '000000'])
            ->assertStatus(401)
            ->assertJsonMissingPath('token');
    }

    public function test_recovery_codes_work_once(): void
    {
        $user = $this->makeUser(mfa: true);
        $codes = app(MfaService::class)->generateRecoveryCodes($user);
        $this->assertCount(MfaService::RECOVERY_CODE_COUNT, $codes);
        $this->assertStringNotContainsString($codes[0], (string) \DB::table('users')->where('id', $user->id)->value('mfa_recovery_codes'));

        $login = ['email' => $user->email, 'password' => self::PASSWORD, 'mfa_code' => $codes[0]];
        $this->postJson('/api/v1/auth/login', $login)->assertOk();
        $this->postJson('/api/v1/auth/login', $login)->assertStatus(401);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD, 'mfa_code' => $codes[1]])->assertOk();
        $this->assertSame(MfaService::RECOVERY_CODE_COUNT - 2, app(MfaService::class)->remainingRecoveryCodes($user));
    }

    public function test_when_the_organisation_requires_mfa_unenrolled_users_get_no_token(): void
    {
        ControlPlaneSetting::query()->create(['key' => 'auth.require_mfa', 'value' => ['value' => true]]);
        $user = $this->makeUser();

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertStatus(403)
            ->assertJsonPath('mfa_enrollment_required', true)
            ->assertJsonMissingPath('token');
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_interactive_tokens_stop_working_after_they_expire(): void
    {
        $user = $this->makeUser();
        $token = (string) $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])->json('token');

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();

        $this->travelTo(now()->addMinutes(481));
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_the_interactive_ttl_is_configurable_through_the_auth_setting(): void
    {
        ControlPlaneSetting::query()->create(['key' => 'auth.token_ttl_minutes', 'value' => ['value' => 30]]);
        $user = $this->makeUser();

        $response = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertOk();

        $expires = PersonalAccessToken::findToken((string) $response->json('token'))->expires_at;
        $this->assertTrue($expires->between(now()->addMinutes(28), now()->addMinutes(32)));
    }

    public function test_named_api_tokens_are_scoped_and_bounded(): void
    {
        $user = $this->makeUser();
        $session = (string) $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])->json('token');

        // Requires the password again.
        $this->withToken($session)->postJson('/api/v1/auth/tokens', ['name' => 'ci', 'abilities' => ['devices.read'], 'password' => 'wrong'])->assertStatus(403);
        // Platform abilities can never be delegated.
        $this->withToken($session)->postJson('/api/v1/auth/tokens', ['name' => 'ci', 'abilities' => ['platform.admin'], 'password' => self::PASSWORD])->assertStatus(422);

        $created = $this->withToken($session)->postJson('/api/v1/auth/tokens', [
            'name' => 'ci',
            'abilities' => ['devices.read'],
            'expires_in_days' => 99999,
            'password' => self::PASSWORD,
        ])->assertStatus(201);
        $this->assertTrue(PersonalAccessToken::findToken((string) $created->json('token'))->expires_at->lte(now()->addDays(366)));

        $scoped = (string) $created->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($scoped)->getJson('/api/v1/admin/devices')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($scoped)->getJson('/api/v1/admin/groups')->assertStatus(403);
        $this->app['auth']->forgetGuards();
        $this->withToken($scoped)->getJson('/api/v1/admin/jobs')->assertStatus(403);
    }

    public function test_changing_the_password_revokes_every_token(): void
    {
        $user = $this->makeUser();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertOk();
        $user->createToken('second');
        $this->assertSame(2, $user->tokens()->count());

        $user->password = 'A-Brand-New-Password-7';
        $user->save();

        $this->assertSame(0, $user->tokens()->count());
        $this->assertNotNull($user->fresh()->password_changed_at);
    }

    public function test_logout_all_revokes_every_token(): void
    {
        $user = $this->makeUser();
        $token = (string) $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])->json('token');
        $user->createToken('other');

        $this->withToken($token)->postJson('/api/v1/auth/logout-all')->assertOk();

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_login_is_rate_limited_per_ip(): void
    {
        RateLimiter::clear('admin-login');
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => "nobody{$i}@example.test", 'password' => 'x'])->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/login', ['email' => 'nobody-final@example.test', 'password' => 'x'])->assertStatus(429);
    }

    private function makeUser(bool $mfa = false): User
    {
        $user = User::factory()->create([
            'email' => 'api-user-'.uniqid().'@example.test',
            'password' => self::PASSWORD,
            'is_active' => true,
            'mfa_enabled' => $mfa,
            'mfa_secret' => $mfa ? Crypt::encryptString(self::SECRET) : null,
        ]);

        return $this->grantSuperAdmin($user);
    }

    private function currentCode(): string
    {
        return $this->codeAt(time());
    }

    private function codeAt(int $timestamp): string
    {
        $key = $this->base32Decode(self::SECRET);
        $hash = hash_hmac('sha1', pack('N*', 0, intdiv($timestamp, 30)), $key, true);
        $offset = ord(substr($hash, -1)) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    private function base32Decode(string $input): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($input) as $char) {
            $bits .= str_pad(decbin((int) strpos($alphabet, $char)), 5, '0', STR_PAD_LEFT);
        }
        $binary = '';
        for ($i = 0; $i + 8 <= strlen($bits); $i += 8) {
            $binary .= chr(bindec(substr($bits, $i, 8)));
        }

        return $binary;
    }
}
