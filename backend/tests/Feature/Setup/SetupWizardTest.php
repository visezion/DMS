<?php

namespace Tests\Feature\Setup;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Services\Pki\PkiService;
use App\Services\Settings\SettingsService;
use App\Services\Setup\InitialSetupService;
use App\Services\Setup\SetupWizardService;
use App\Services\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SetupWizardTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Horse-Battery-9';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-setup-test-'.bin2hex(random_bytes(4));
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

    private function token(): string
    {
        return app(SetupWizardService::class)->issueToken();
    }

    private function unlocked(): string
    {
        $token = $this->token();
        $this->post(route('setup.unlock'), ['token' => $token])->assertRedirect();

        return $token;
    }

    private function acceptAnyTotp(): void
    {
        $this->partialMock(TotpService::class, fn ($mock) => $mock->shouldReceive('verifyCodeOnce')->andReturn(time()));
    }

    public function test_wizard_needs_the_token_and_the_page_never_shows_a_form_without_it(): void
    {
        $this->get(route('setup.entry'))->assertOk()->assertSee('Enter the setup token')->assertDontSee('Organization name');

        foreach (['organization', 'admin', 'urls', 'pki', 'summary'] as $step) {
            $this->get(route('setup.step', ['step' => $step]))->assertRedirect(route('setup.entry'));
        }
        $this->post(route('setup.organization.save'), ['name' => 'X', 'timezone' => 'UTC'])->assertRedirect(route('setup.entry'));
        $this->post(route('setup.admin.save'), ['name' => 'A', 'email' => 'a@example.test', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('setup.entry'));
        $this->assertSame(0, User::query()->withoutGlobalScopes()->count());

        $this->post(route('setup.unlock'), ['token' => 'dms-wrong'])->assertSessionHasErrors('token');
        $this->get(route('setup.step', ['step' => 'organization']))->assertRedirect(route('setup.entry'));

        $token = $this->token();
        $this->post(route('setup.unlock'), ['token' => $token])->assertRedirect(route('setup.step', ['step' => 'organization']));
        $this->get(route('setup.step', ['step' => 'organization']))->assertOk()->assertSee('Organization name');
    }

    public function test_the_token_is_stored_only_as_a_hash_and_expires(): void
    {
        $token = $this->token();
        $stored = \App\Models\PlatformSetting::query()->where('key', 'setup.token_hash')->firstOrFail();
        $this->assertTrue((bool) $stored->is_secret);
        $this->assertStringNotContainsString($token, (string) $stored->value);
        $this->assertStringNotContainsString($token, Crypt::decryptString((string) $stored->value));

        $this->travel(3)->hours();
        $this->post(route('setup.unlock'), ['token' => $token])->assertSessionHasErrors('token');
    }

    public function test_reissuing_the_token_invalidates_an_unlocked_session(): void
    {
        $this->unlocked();
        $this->get(route('setup.step', ['step' => 'organization']))->assertOk();
        $this->token(); // a new token replaces the old proof
        $this->get(route('setup.step', ['step' => 'organization']))->assertRedirect(route('setup.entry'));
    }

    public function test_full_wizard_creates_admin_with_mandatory_mfa_ca_and_locks_itself(): void
    {
        $this->acceptAnyTotp();
        $this->unlocked();

        $this->post(route('setup.organization.save'), ['name' => 'Acme School', 'timezone' => 'Africa/Lagos'])->assertRedirect(route('setup.step', ['step' => 'admin']));

        // weak / mismatching passwords are refused and create nothing
        $this->post(route('setup.admin.save'), ['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors('setup');
        $this->post(route('setup.admin.save'), ['name' => 'Ada', 'email' => 'ada@example.test', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD.'x'])
            ->assertSessionHasErrors('setup');
        $this->assertSame(0, User::query()->withoutGlobalScopes()->count());

        $this->post(route('setup.admin.save'), ['name' => 'Ada', 'email' => 'ada@example.test', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('setup.step', ['step' => 'admin']));
        $admin = User::query()->where('email', 'ada@example.test')->firstOrFail();
        $this->assertTrue(Hash::check(self::PASSWORD, $admin->password));
        $this->assertTrue($admin->hasPermission('platform.admin'));
        $this->assertFalse((bool) $admin->mfa_enabled);

        // MFA is mandatory: later steps stay closed until the code is confirmed
        $this->get(route('setup.step', ['step' => 'urls']))->assertRedirect(route('setup.step', ['step' => 'admin']));
        // A QR code to scan, drawn on this server (the otpauth URI holds the secret and never goes to an online QR service)
        $this->get(route('setup.step', ['step' => 'admin']))->assertOk()->assertSee('authenticator')
            ->assertSee('<svg role="img" aria-label="QR code"', false)->assertDontSee('qrserver', false);
        $this->post(route('setup.admin.mfa'), ['code' => 'abc'])->assertSessionHasErrors('code');
        $this->post(route('setup.admin.mfa'), ['code' => '123456'])->assertRedirect(route('setup.step', ['step' => 'admin']));
        $this->assertTrue((bool) $admin->fresh()->mfa_enabled);
        $this->get(route('setup.step', ['step' => 'admin']))->assertOk()->assertSee('recovery codes');

        $this->post(route('setup.urls.save'), ['urls' => 'http://evil@x.test'])->assertSessionHasErrors('setup');
        $this->post(route('setup.urls.save'), ['urls' => "https://dms.acme.test\nhttps://10.0.0.5"])->assertRedirect(route('setup.step', ['step' => 'pki']));
        $settings = app(SettingsService::class);
        $this->assertSame('https://dms.acme.test', $settings->get('app.url'));

        $this->post(route('setup.pki.save'), ['choice' => 'internal'])->assertRedirect(route('setup.step', ['step' => 'summary']));
        $pki = app(PkiService::class);
        $this->assertSame('internal', $settings->get('pki.mode'));
        $this->assertEqualsCanonicalizing(['dms.acme.test', '10.0.0.5'], $pki->serverCertificate()->sans);

        $this->get(route('setup.step', ['step' => 'summary']))->assertOk()->assertSee('Acme School')->assertSee('ada@example.test')->assertSee('will be created when you finish');
        $this->assertNull(app(\App\Services\Trust\TrustRootService::class)->active());
        $this->get(route('pki.root-ca'))->assertOk()->assertHeader('Content-Type', 'application/x-pem-file');

        $this->post(route('setup.complete'))->assertRedirect(route('admin.login'));
        $this->assertNotNull($settings->get('setup.completed_at'));
        $this->assertNull($settings->get('setup.token_hash'));
        // Finishing the setup creates the agent trust root (a new server with no root cannot run any agent job); the offer window stays closed.
        $trust = app(\App\Services\Trust\TrustRootService::class);
        $this->assertNotNull($trust->active());
        $this->assertTrue($trust->isInitialised());
        $this->assertFalse($trust->offerOpen());
        $this->assertContains('trust.root.init.auto', AuditLog::query()->pluck('action')->all());

        // locked for good: even the right (old) token and the unlocked session cannot reopen it
        foreach (['entry', 'unlock'] as $name) {
            $this->assertSame(404, $name === 'entry' ? $this->get(route('setup.entry'))->status() : $this->post(route('setup.unlock'), ['token' => 'x'])->status());
        }
        $this->get(route('setup.step', ['step' => 'admin']))->assertNotFound();
        $this->post(route('setup.admin.save'), ['name' => 'Eve', 'email' => 'eve@example.test', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])->assertNotFound();
        $this->assertSame(1, User::query()->withoutGlobalScopes()->count());
        $this->expectException(\RuntimeException::class);
        app(SetupWizardService::class)->issueToken();
    }

    public function test_every_wizard_step_is_audited(): void
    {
        $this->acceptAnyTotp();
        $this->unlocked();
        $this->post(route('setup.organization.save'), ['name' => 'Acme', 'timezone' => 'UTC']);
        $this->post(route('setup.admin.save'), ['name' => 'Ada', 'email' => 'ada@example.test', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]);
        $this->post(route('setup.admin.mfa'), ['code' => '123456']);
        $this->post(route('setup.urls.save'), ['urls' => 'https://dms.acme.test']);
        $this->post(route('setup.pki.save'), ['choice' => 'acme']);
        $this->post(route('setup.complete'));

        $actions = AuditLog::query()->pluck('action')->all();
        foreach (['setup.organization.saved', 'setup.admin.created', 'setup.admin.mfa.enabled', 'setup.urls.saved', 'setup.pki.acme', 'setup.completed'] as $expected) {
            $this->assertContains($expected, $actions);
        }
        $this->assertNull(app(PkiService::class)->issuingCa()); // ACME mode creates no CA
    }

    public function test_existing_installations_never_get_a_wizard(): void
    {
        app(InitialSetupService::class)->ensureRbac();
        app(InitialSetupService::class)->createAdmin('Old', 'old@example.test', self::PASSWORD);

        $this->get(route('setup.entry'))->assertNotFound();
        $this->post(route('setup.unlock'), ['token' => 'anything'])->assertNotFound();
        $this->artisan('dms:setup', ['--web' => true])->assertExitCode(1);
        $this->assertSame(1, User::query()->withoutGlobalScopes()->count());
    }

    public function test_admin_cannot_be_created_twice_and_a_second_user_closes_the_wizard(): void
    {
        $this->unlocked();
        $this->post(route('setup.organization.save'), ['name' => 'Acme', 'timezone' => 'UTC']);
        $this->post(route('setup.admin.save'), ['name' => 'Ada', 'email' => 'ada@example.test', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]);
        $this->post(route('setup.admin.save'), ['name' => 'Eve', 'email' => 'eve@example.test', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertSessionHasErrors('setup');
        $this->assertFalse(User::query()->where('email', 'eve@example.test')->exists());

        // someone else adds a user behind the wizard's back: the wizard is no longer ours
        User::factory()->create();
        $this->get(route('setup.step', ['step' => 'admin']))->assertNotFound();
    }

    public function test_web_flag_prints_a_token_that_unlocks_the_wizard(): void
    {
        $this->artisan('dms:setup', ['--web' => true])->expectsOutputToContain('/setup')->assertExitCode(0);
        $this->assertSame(0, User::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, Role::query()->count());
    }

    public function test_import_choice_validates_the_ca(): void
    {
        $this->unlocked();
        $this->post(route('setup.organization.save'), ['name' => 'Acme', 'timezone' => 'UTC']);
        $this->post(route('setup.admin.save'), ['name' => 'Ada', 'email' => 'ada@example.test', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]);
        $this->acceptAnyTotp();
        $this->post(route('setup.admin.mfa'), ['code' => '123456']);
        $this->post(route('setup.urls.save'), ['urls' => 'https://dms.acme.test']);
        $this->post(route('setup.pki.save'), ['choice' => 'imported', 'ca_cert' => 'not a cert', 'ca_key' => 'not a key'])->assertSessionHasErrors('setup');
        $this->assertNull(app(SettingsService::class)->get('pki.mode'));
    }
}
