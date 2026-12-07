<?php

namespace Tests\Feature\Branding;

use App\Integrations\Connectors\Transport\SmtpGateway;
use App\Models\ControlPlaneSetting;
use App\Services\Assets\AssetRegistry;
use App\Services\Integrations\ConnectorManager;
use App\Services\Settings\SettingsService;
use App\Services\Setup\SetupWizardService;
use App\Support\Branding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Every page family uses the one branding source (App\Support\Branding). */
class BrandingEverywhereTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private const CUSTOM = 'Northwind Schools';
    private const ACCENT = '#7A1FA2';

    private function brand(array $extra = []): void
    {
        ControlPlaneSetting::query()->updateOrCreate(['key' => 'ui.branding'], ['value' => ['value' => array_merge([
            'project_name' => self::CUSTOM,
            'project_tagline' => 'Learning on every device',
            'primary_color' => self::ACCENT,
            'accent_color' => '#118833',
            'logo_url' => 'https://dms.example.test/uploads/branding/logo.png',
            'favicon_url' => 'https://dms.example.test/uploads/branding/favicon.png',
        ], $extra)]]);
        Branding::flush();
    }

    private function assertBranded(string $html, string $what): void
    {
        $this->assertStringContainsString(self::CUSTOM, $html, "$what shows the brand name");
        $this->assertStringContainsString('--brand-primary:'.self::ACCENT, $html, "$what carries the accent variable");
        $this->assertMatchesRegularExpression('#<title>[^<]*'.preg_quote(self::CUSTOM, '#').'[^<]*</title>#', $html, "$what title has the brand name");
        $this->assertStringNotContainsString('DMS Admin', $html, "$what leaks no default brand");
        $this->assertStringNotContainsString('#0EA5E9', $html, "$what leaks no default accent");
        $this->assertStringContainsString('rel="icon"', $html, "$what has a favicon");
    }

    private function superAdmin(): \App\Models\User
    {
        return app(\App\Services\Setup\InitialSetupService::class)
            ->createAdmin('Ada', 'ada'.Str::lower(Str::random(5)).'@example.test', 'Correct-Horse-Battery-9');
    }

    public function test_custom_branding_on_admin_module_pages(): void
    {
        $this->brand();
        $admin = $this->superAdmin();
        $names = ['admin.protection.overview', 'admin.lockdown.index', 'admin.network.index', 'admin.helpdesk.index', 'admin.classroom.index',
            'admin.patch.index', 'admin.remote.rules', 'admin.integrations.index', 'admin.directory.index', 'admin.relays.index',
            'admin.automation.index', 'admin.backups.index', 'admin.settings.branding'];
        foreach ($names as $name) {
            $response = $this->actingAs($admin)->get(route($name));
            $response->assertOk();
            $html = $response->getContent();
            $this->assertBranded($html, $name);
            // Images DMS serves itself are shown by path, whatever host name the page was opened with.
            $this->assertStringContainsString('src="/uploads/branding/logo.png"', $html, "$name shows the logo");
            $this->assertStringContainsString('href="/uploads/branding/favicon.png"', $html, "$name uses the favicon");
            $this->assertStringContainsString('--brand-primary-strong:', $html);
        }
    }

    public function test_custom_branding_on_login_mfa_signup_and_welcome(): void
    {
        $this->brand();
        $this->assertBranded($this->get(route('admin.login'))->assertOk()->getContent(), 'login');
        $this->assertBranded(view('admin.auth.mfa', ['email' => 'a@example.test', 'hasPasskey' => false])->render(), 'mfa');
        \Illuminate\Support\Facades\Route::post('/admin/signup', fn () => '')->name('admin.signup.submit'); app('router')->getRoutes()->refreshNameLookups(); // signup is not registered in standalone mode
        $this->assertBranded(view('admin.auth.register')->render(), 'register');
        $this->assertBranded(view('welcome')->render(), 'welcome');
    }

    public function test_custom_branding_on_setup_wizard(): void
    {
        $token = app(SetupWizardService::class)->issueToken();
        $this->brand();
        $this->assertBranded($this->get(route('setup.entry'))->assertOk()->getContent(), 'setup unlock');
        $this->post(route('setup.unlock'), ['token' => $token])->assertRedirect();
        $this->assertBranded($this->get(route('setup.step', ['step' => 'organization']))->assertOk()->getContent(), 'setup organization');
    }

    public function test_setup_uses_the_organisation_name_once_it_is_set(): void
    {
        $token = app(SetupWizardService::class)->issueToken();
        $this->post(route('setup.unlock'), ['token' => $token])->assertRedirect();
        $before = $this->get(route('setup.step', ['step' => 'organization']))->assertOk()->getContent();
        $this->assertStringContainsString('<title>Setup · DMS</title>', $before);

        app(SettingsService::class)->set('org.name', 'Contoso Academy');
        Branding::flush();
        $after = $this->get(route('setup.step', ['step' => 'organization']))->getContent();
        $this->assertStringContainsString('<title>Setup · Contoso Academy</title>', $after);
    }

    public function test_custom_branding_on_public_request_form(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $manager = $this->makeUser(['helpdesk.view', 'helpdesk.manage']);
        $this->actingAs($manager)->post(route('admin.helpdesk.settings.self'), ['enabled' => '1']);
        $link = session('self_service_link');
        auth()->logout();
        $this->brand();
        $this->assertBranded($this->get($link)->assertOk()->getContent(), 'public request form');
    }

    public function test_custom_branding_on_every_error_page(): void
    {
        $this->brand();
        foreach ([403, 409, 419, 429, 500, 503] as $code) {
            $this->assertBranded(view('errors.'.$code)->render(), "error $code");
        }
        $this->assertBranded($this->get('/definitely-not-a-page')->assertNotFound()->getContent(), 'error 404 (real request)');
    }

    public function test_error_pages_survive_a_broken_database(): void
    {
        \Illuminate\Support\Facades\Schema::drop('control_plane_settings');
        Branding::flush();
        $html = view('errors.500')->render();
        $this->assertStringContainsString('<title>500 Something went wrong · DMS</title>', $html);
        $this->assertStringContainsString('--brand-primary:#0EA5E9', $html);
    }

    public function test_branded_email_has_html_header_and_plain_text(): void
    {
        $gateway = new class implements SmtpGateway {
            public array $sent = [];

            public function ping(array $settings): void
            {
            }

            public function send(array $settings, array $recipients, string $subject, string $body, ?string $html = null): void
            {
                $this->sent[] = compact('settings', 'subject', 'body', 'html');
            }
        };
        $this->app->instance(SmtpGateway::class, $gateway);
        $this->brand();
        $manager = app(ConnectorManager::class);
        $instance = $manager->create('smtp', 'Mail', [
            'host' => 'mail.example.org', 'port' => '587', 'encryption' => 'starttls', 'username' => 'u', 'password' => 'pw-12345',
            'from_address' => 'dms@example.org', 'recipients' => 'a@example.org',
        ]);
        $this->assertTrue($manager->test($instance)->ok);

        $mail = $gateway->sent[0];
        $this->assertStringContainsString('['.self::CUSTOM.']', $mail['subject']);
        $this->assertSame(self::CUSTOM, $mail['settings']['from_name']);
        $this->assertStringContainsString('Sent by '.self::CUSTOM, $mail['body'], 'plain-text alternative is branded');
        $this->assertStringNotContainsString('<', $mail['body']);
        $this->assertStringContainsString('data-brand-header', $mail['html']);
        // An email needs a full address: built from this server's configured address.
        $this->assertStringContainsString('src="'.url('/uploads/branding/logo.png').'"', $mail['html']);
        $this->assertStringNotContainsString('DMS Admin', $mail['html']);
    }

    public function test_custom_branding_on_label_page(): void
    {
        $this->brand();
        $asset = app(AssetRegistry::class)->create(['name' => 'Label test']);
        $html = $this->actingAs($this->makeUser(['assets.view']))->get(route('admin.assets.register.label', ['assetId' => $asset->id]))->assertOk()->getContent();
        $this->assertStringContainsString('data-brand-name>'.self::CUSTOM, $html);
        $this->assertMatchesRegularExpression('#<title>[^<]*'.preg_quote(self::CUSTOM, '#').'#', $html);
    }

    public function test_defaults_when_nothing_is_configured(): void
    {
        $b = Branding::get();
        $this->assertSame('DMS', $b['name']);
        $this->assertSame(Branding::DEFAULT_PRIMARY, $b['primary']);
        $this->assertSame('', $b['logo_url']);
        $this->assertSame('Sign in · DMS', Branding::title('Sign in'));

        $login = $this->get(route('admin.login'))->assertOk()->getContent();
        $this->assertStringContainsString('<title>Sign in · DMS</title>', $login);
        $this->assertStringContainsString('--brand-primary:#0EA5E9', $login);
        $this->assertStringContainsString('data:image/svg+xml', $login, 'default favicon is bundled inline, never fetched');
        $this->assertStringNotContainsString('DMS Admin', $login);

        $admin = $this->actingAs($this->superAdmin())->get(route('admin.protection.overview'))->assertOk()->getContent();
        $this->assertStringContainsString(' · DMS</title>', $admin);
        $this->assertStringContainsString('ds-brand-mark', $admin, 'default mark replaces a missing logo');
    }

    public function test_an_unreadable_primary_colour_still_yields_readable_tokens_on_a_page(): void
    {
        $this->brand(['primary_color' => '#FFFF00']);
        $html = $this->get(route('admin.login'))->getContent();
        $this->assertSame(1, preg_match('/--brand-primary-strong:(#[0-9A-F]{6})/', $html, $m));
        $this->assertGreaterThanOrEqual(4.5, Branding::contrast($m[1], '#FFFFFF'));
        $this->assertStringContainsString('--brand-primary:#FFFF00', $html);
    }

    public function test_org_name_is_used_when_no_project_name_is_set(): void
    {
        app(SettingsService::class)->set('org.name', 'Fabrikam');
        Branding::flush();
        $this->assertSame('Fabrikam', Branding::get()['name']);
        $this->brand(['project_name' => 'Explicit Name']);
        $this->assertSame('Explicit Name', Branding::get()['name']);
    }
}
