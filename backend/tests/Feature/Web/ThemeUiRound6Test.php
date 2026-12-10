<?php

namespace Tests\Feature\Web;

use App\Http\Middleware\SetPreferredLocale;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ViewErrorBag;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Round 5 re-test findings: Turkish login page, language after sign-out, breadcrumb, button contrast, dark: strategy. */
class ThemeUiRound6Test extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    /** @return list<string> */
    private function loginPhrasesLeftEnglish(string $path): array
    {
        $en = (string) $this->withUnencryptedCookie(SetPreferredLocale::COOKIE, 'en')
            ->get($path)->assertOk()->getContent();

        return app(UiTextLocalizer::class)->untranslated($en, 'tr', ['VS', 'Code', 'M365', 'Windows', 'Linux', 'Android']);
    }

    public function test_the_turkish_login_page_has_no_english_left(): void
    {
        $this->assertSame([], $this->loginPhrasesLeftEnglish(route('admin.login')));

    }

    public function test_the_turkish_login_page_shows_turkish_text(): void
    {
        $html = (string) $this->withUnencryptedCookie(SetPreferredLocale::COOKIE, 'tr')
            ->get(route('admin.login'))->assertOk()->getContent();
        foreach (['>Sign In<', 'Refresh shows', 'Enter captcha text', 'Security Captcha', 'Device Check-in', 'Authorized administrators only'] as $english) {
            $this->assertStringNotContainsString($english, $html);
        }
        $this->assertStringNotContainsString('SECURİTY', mb_strtoupper($html, 'UTF-8'));
    }

    public function test_the_language_chosen_on_the_login_page_stays_through_sign_in_and_sign_out(): void
    {
        $user = $this->makeUser(['patch.view']);
        $switch = $this->post(route('admin.login.language'), ['locale' => 'tr']);
        $switch->assertRedirect(route('admin.login'));
        $this->assertSame('tr', session('locale'));

        // Signed in: the session language (picked on the login page) still wins over the profile.
        $this->actingAs($user)->get(route('admin.dashboard'))->assertOk();
        $this->assertSame('tr', session('locale'));

        $this->post(route('admin.logout'))->assertRedirect(route('admin.login'));
        $page = $this->get(route('admin.login'))->assertOk();
        $this->assertStringContainsString('<html lang="tr">', (string) $page->getContent());
        $this->assertStringContainsString('Oturumunuz kapatıldı.', (string) $page->getContent());
    }

    public function test_the_ticket_breadcrumb_is_translated_but_the_subject_stays_data(): void
    {
        $trail = \App\Support\Navigation\Breadcrumbs::trail([], 'admin.nowhere', 'Some page', '/');
        $this->assertTrue($trail[1]['fallback']);
        $user = $this->makeUser(['helpdesk.view']);
        view()->share('errors', new ViewErrorBag());
        $this->actingAs($user);
        $html = Blade::render('<x-helpdesk.page title="Printer on fire" :title-is-data="true">body</x-helpdesk.page>');
        $this->assertMatchesRegularExpression('/<strong aria-current="page" translate="no">Printer on fire<\/strong>/', $html);
        $this->assertDoesNotMatchRegularExpression('/<strong aria-current="page" translate="no">(?!Printer on fire)/', $html);

        $html = Blade::render('<x-helpdesk.page title="Tickets">body</x-helpdesk.page>');
        $this->assertDoesNotMatchRegularExpression('/<strong aria-current="page" translate="no"/', $html);
    }

    public function test_primary_buttons_use_the_contrast_safe_brand_shade_in_both_themes(): void
    {
        $css = (string) file_get_contents(resource_path('css/app.css'));
        $this->assertMatchesRegularExpression('/\.groups-simple \.primary-btn \{\s*background: var\(--brand-primary-strong[^;]*;\s*color: var\(--brand-primary-on-strong/', $css);
        $this->assertStringContainsString('body.admin-auth-login .auth-brand-btn', $css);
        $this->assertMatchesRegularExpression('/\.package-library \.filter-chip\.is-active \{[^}]*var\(--brand-primary-on-strong/', $css);
        $brand = \App\Support\Branding::css();
        $this->assertStringContainsString('html[data-theme="dark"]{--brand-primary-strong:', $brand);
        foreach (['#0ea5e9', '#0284c7', '#2563eb', '#16a34a'] as $primary) {
            $d = \App\Support\Branding::derive($primary);
            $this->assertGreaterThanOrEqual(4.5, \App\Support\Branding::contrast($d['strong'], $d['on_strong']), $primary);
            $this->assertGreaterThanOrEqual(4.5, \App\Support\Branding::contrast($d['on_dark'], $d['on_on_dark']), $primary);
        }
    }

    public function test_tailwind_dark_utilities_follow_the_theme_toggle_not_the_operating_system(): void
    {
        $config = (string) file_get_contents(base_path('tailwind.config.js'));
        $this->assertStringContainsString("darkMode: ['selector', '[data-theme=\"dark\"]']", $config);
    }
}
