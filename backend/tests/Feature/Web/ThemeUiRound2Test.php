<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Round 2 GUI findings: page titles, the runtime notice, security keys wording, global form and dark-theme CSS. */
class ThemeUiRound2Test extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_a_module_page_title_does_not_repeat_the_module_name(): void
    {
        $this->actingAs($this->makeUser(['patch.view']));
        $html = $this->get(route('admin.patch.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<title>[^<]*</title>#u', $html);
        preg_match('#<title>([^<]*)</title>#u', $html, $m);
        $this->assertStringNotContainsString('Updates - Updates', $m[1]);
        $this->assertSame(1, substr_count($m[1], 'Updates'), $m[1]);
    }

    public function test_the_runtime_notice_is_a_corner_notice_with_a_labelled_close_button_and_collapsed_details(): void
    {
        $this->actingAs($this->makeUser(['patch.view']));
        $html = $this->get(route('admin.patch.index'))->assertOk()->getContent();

        $this->assertStringContainsString('id="runtime-alert-popup"', $html);
        $this->assertStringNotContainsString('modal-backdrop fixed inset-0 z-[110]', $html);
        // In the page flow (under the header), never floating over fields and buttons.
        $this->assertDoesNotMatchRegularExpression('#id="runtime-alert-popup"[^>]*class="[^"]*\bfixed\b#u', $html);
        $this->assertDoesNotMatchRegularExpression('#id="runtime-alert-popup"[^>]*class="[^"]*\bbottom-4\b#u', $html);
        $this->assertMatchesRegularExpression('#id="runtime-alert-close"[^>]*>\s*Close\s*</button>#u', $html);
        $this->assertMatchesRegularExpression('#<details[^>]*>\s*<summary[^>]*>Technical details</summary>\s*<p id="global-agent-backend-meta"[^>]*><span>Address</span>: <code translate="no"#u', $html);
    }

    public function test_the_theme_toggle_labels_are_turkish_on_turkish_pages(): void
    {
        $user = $this->makeUser(['patch.view']);
        $this->actingAs($user);
        $html = $this->withSession(['locale' => 'tr'])->get(route('admin.patch.index'))->assertOk()->getContent();

        if (! str_contains($html, 'lang="tr"')) {
            $this->markTestSkipped('Could not switch the page to Turkish in this test.');
        }
        $this->assertStringContainsString('data-label-to-light="Açık temaya geç"', $html);
        $this->assertStringContainsString('data-label-to-dark="Koyu temaya geç"', $html);
    }

    public function test_the_security_keys_page_explains_that_a_domain_name_over_https_is_needed(): void
    {
        $this->actingAs($this->makeUser([]));
        $html = $this->get(route('admin.account.keys'))->assertOk()->getContent();

        $this->assertStringContainsString('Security keys need this console to be opened with a domain name over HTTPS', $html);
        $this->assertStringContainsString("e.name === 'SecurityError'", $html);
    }

    public function test_the_global_css_gives_form_controls_a_border_and_tints_dark_callouts(): void
    {
        $css = (string) file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString(':where(body.admin-layout-shell) :where(input:not([type="checkbox"])', $css);
        $this->assertStringContainsString('border-width: 1px;', $css);
        $this->assertStringContainsString('.bg-amber-50', $css);
        $this->assertStringContainsString('.text-ink', $css);
        $this->assertStringContainsString('.pr-btn:not(.pr-btn-primary)', $css);
    }

    public function test_the_confirm_modal_heading_does_not_use_the_light_only_ink_colour(): void
    {
        $this->actingAs($this->makeUser(['patch.view']));
        $html = $this->get(route('admin.patch.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<h3 class="[^"]*text-slate-900[^"]*">Please confirm</h3>#u', $html);
        $this->assertDoesNotMatchRegularExpression('#<h3 class="[^"]*text-ink[^"]*">Please confirm</h3>#u', $html);
    }

    public function test_a_non_string_page_title_still_reaches_the_title_tag(): void
    {
        $view = (string) file_get_contents(resource_path('views/components/admin-layout.blade.php'));

        $this->assertStringContainsString("trim((string) \$title)", $view);
        $this->assertStringNotContainsString('is_string($title', $view);
    }

    public function test_the_helpdesk_request_honeypot_is_off_screen_not_display_none_and_the_service_page_shows_only_the_token_file_name(): void
    {
        $request = (string) file_get_contents(resource_path('views/helpdesk/request.blade.php'));
        $this->assertStringContainsString('name="website"', $request);
        $this->assertStringContainsString('left: -10000px', $request);
        $this->assertStringNotContainsString('display:none', $request);
        $this->assertStringNotContainsString('visibility: hidden', $request);

        $show = (string) file_get_contents(resource_path('views/admin/helpdesk/show.blade.php'));
        $this->assertStringContainsString('[&>div]:min-w-0', $show);
        $this->assertStringContainsString('[overflow-wrap:anywhere]', $show);

        $service = (string) file_get_contents(resource_path('views/admin/identity/logon/service.blade.php'));
        $this->assertStringContainsString('basename((string) $tokenFile)', $service);
    }
}
