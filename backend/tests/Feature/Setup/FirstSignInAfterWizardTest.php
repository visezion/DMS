<?php

namespace Tests\Feature\Setup;

use App\Models\User;
use App\Services\Setup\SetupWizardService;
use App\Services\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * The path of the first real installation, end to end and without mocks: the wizard with an internal CA and a real
 * authenticator code, sign-out, password sign-in, a real MFA code, the dashboard. Runs on SQLite and on PostgreSQL in CI.
 */
class FirstSignInAfterWizardTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Horse-Battery-9';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-first-signin-'.bin2hex(random_bytes(4));
        config(['dms.pki.dir' => $this->dir.'/keys', 'dms.pki.deploy_dir' => $this->dir.'/deploy', 'dms.trust.key_dir' => $this->dir.'/trust']);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->dir.'/*/*') ?: [], glob($this->dir.'/*') ?: []) as $path) {
            is_file($path) ? @unlink($path) : @rmdir($path);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** The code an authenticator app shows for $secret, $offset time steps from now. */
    private function code(string $secret, int $offset = 0): string
    {
        $totp = new \ReflectionMethod(TotpService::class, 'totp');

        return (string) $totp->invoke(app(TotpService::class), $secret, intdiv(time(), 30) + $offset, 6);
    }

    public function test_the_first_administrator_signs_in_with_mfa_after_the_wizard(): void
    {
        $token = app(SetupWizardService::class)->issueToken();
        $this->post(route('setup.unlock'), ['token' => $token])->assertRedirect();
        $this->post(route('setup.organization.save'), ['name' => 'CIU', 'timezone' => 'Europe/Istanbul'])->assertRedirect();
        $this->post(route('setup.admin.save'), ['name' => 'Victor', 'email' => 'admin@example.test', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect();

        $admin = User::query()->withoutGlobalScopes()->where('email', 'admin@example.test')->firstOrFail();
        $secret = Crypt::decryptString((string) $admin->mfa_secret);
        $this->post(route('setup.admin.mfa'), ['code' => $this->code($secret)])->assertSessionHasNoErrors();
        $this->assertTrue((bool) $admin->fresh()->mfa_enabled);

        $this->post(route('setup.urls.save'), ['urls' => 'http://192.0.2.10'])->assertSessionHasNoErrors();
        $this->post(route('setup.pki.save'), ['choice' => 'internal'])->assertSessionHasNoErrors();
        $this->post(route('setup.complete'))->assertRedirect();
        $this->assertGuest();

        // Sign in with the password: the MFA step follows.
        $this->get(route('admin.login'))->assertOk();
        $this->withSession(['admin_login_captcha_code' => 'abc'])
            ->post(route('admin.login.submit'), ['email' => 'admin@example.test', 'password' => self::PASSWORD, 'captcha_answer' => 'abc'])
            ->assertRedirect(route('admin.login.mfa.form'));
        $this->get(route('admin.login.mfa.form'))->assertOk()->assertSee('admin@example.test');

        // The next code (the wizard used the current one; a code is never accepted twice). Computed once: computing it again after a
        // 30-second boundary gave a different, valid code and the replay check below failed now and then.
        $next = $this->code($secret, 1);
        $this->post(route('admin.login.mfa.verify'), ['code' => $next])->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($admin->fresh());
        $this->get(route('admin.dashboard'))->assertOk();

        // The same code a second time is refused (replay protection), without an error.
        $this->post(route('admin.logout'));
        $this->withSession(['admin_login_captcha_code' => 'abc'])
            ->post(route('admin.login.submit'), ['email' => 'admin@example.test', 'password' => self::PASSWORD, 'captcha_answer' => 'abc'])
            ->assertRedirect(route('admin.login.mfa.form'));
        $this->from(route('admin.login.mfa.form'))->post(route('admin.login.mfa.verify'), ['code' => $next])
            ->assertRedirect(route('admin.login.mfa.form'))->assertSessionHasErrors('code');
        $this->assertGuest();
    }
}
