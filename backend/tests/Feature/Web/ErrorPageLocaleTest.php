<?php

namespace Tests\Feature\Web;

use App\Http\Middleware\SetPreferredLocale;
use Tests\TestCase;

class ErrorPageLocaleTest extends TestCase
{
    public function test_unknown_address_uses_the_cookie_language_in_html_lang(): void
    {
        $tr = $this->withUnencryptedCookie(SetPreferredLocale::COOKIE, 'tr')->get('/this-page-does-not-exist');
        $tr->assertNotFound();
        $this->assertStringContainsString('<html lang="tr">', (string) $tr->getContent());

        $en = $this->withUnencryptedCookie(SetPreferredLocale::COOKIE, 'en')->get('/this-page-does-not-exist');
        $this->assertStringContainsString('<html lang="en">', (string) $en->getContent());
    }

    public function test_contrast_rules_exist_for_brand_buttons_and_code_blocks(): void
    {
        $css = (string) file_get_contents(resource_path('css/app.css'));
        $this->assertStringContainsString('.bg-skyline:not(aside nav *)', $css);
        $this->assertStringContainsString('var(--brand-primary-on-strong)', $css);
        $this->assertStringContainsString('html:not([data-theme="dark"]) .device-detail-shell .device-detail-code', $css);
    }
}
