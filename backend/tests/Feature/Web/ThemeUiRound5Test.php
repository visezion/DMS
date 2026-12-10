<?php

namespace Tests\Feature\Web;

use App\Http\Middleware\SetPreferredLocale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Round 4 re-test findings: 404 language, sign-in language switch, disclosure words, muted text contrast. */
class ThemeUiRound5Test extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_an_unknown_admin_address_is_turkish_after_switching_the_language(): void
    {
        $this->actingAs($this->makeUser(['patch.view']));
        $switch = $this->post(route('admin.locale.update'), ['locale' => 'tr']);
        $cookie = $switch->getCookie(SetPreferredLocale::COOKIE, false);
        $this->assertNotNull($cookie, 'the language switch must set the language cookie');
        $this->assertSame('tr', $cookie->getValue());

        $page = $this->withUnencryptedCookie(SetPreferredLocale::COOKIE, $cookie->getValue())->get('/admin/printing/does-not-exist');
        $page->assertNotFound();
        $html = (string) $page->getContent();
        $this->assertStringContainsString('<html lang="tr">', $html);
        $this->assertStringContainsString('Sayfa bulunamadı', $html);
        $this->assertStringNotContainsString('Page not found', $html);
    }

    public function test_the_login_page_has_a_language_switch_that_survives_sign_out(): void
    {
        $en = $this->get(route('admin.login'))->assertOk();
        $this->assertStringContainsString('data-login-language', (string) $en->getContent());

        $tr = $this->post(route('admin.login.language'), ['locale' => 'tr']);
        $tr->assertRedirect(route('admin.login'));
        $this->assertSame('tr', $tr->getCookie(SetPreferredLocale::COOKIE, false)?->getValue());
        $page = $this->withUnencryptedCookie(SetPreferredLocale::COOKIE, 'tr')->get(route('admin.login'))->assertOk();
        $this->assertStringContainsString('<html lang="tr">', (string) $page->getContent());

        $this->post(route('admin.login.language'), ['locale' => 'xx'])->assertSessionHasErrors('locale');

        $this->actingAs($this->makeUser(['patch.view']));
        $this->withSession(['locale' => 'tr'])->post(route('admin.logout'))->assertRedirect(route('admin.login'));
        $after = $this->get(route('admin.login'))->assertOk();
        $this->assertStringContainsString('<html lang="tr">', (string) $after->getContent());
        $this->assertStringContainsString('Oturumunuz kapatıldı.', (string) $after->getContent());
    }

    public function test_the_disclosure_cue_words_come_from_the_page_not_from_fixed_css(): void
    {
        $this->actingAs($this->makeUser(['patch.view']));
        $en = $this->get(route('admin.patch.index'))->assertOk()->getContent();
        $this->assertStringContainsString('--ui-details-show: "Show"', $en);
        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.patch.index'))->assertOk()->getContent();
        $this->assertStringContainsString('--ui-details-show: "Göster"', $tr);
        $this->assertStringContainsString('--ui-details-hide: "Gizle"', $tr);
    }

    public function test_muted_slate_text_is_darkened_in_the_light_theme(): void
    {
        $css = (string) file_get_contents(resource_path('css/app.css'));
        $this->assertStringContainsString('html:not([data-theme="dark"]) body.admin-layout-shell .text-slate-400:not(', $css);
    }
}
