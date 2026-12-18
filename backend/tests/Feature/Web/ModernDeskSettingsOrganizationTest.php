<?php

namespace Tests\Feature\Web;

use App\Services\Settings\SettingsService;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Settings > Organization: the passport data page beside the classic form, restyled as passport pages. */
class ModernDeskSettingsOrganizationTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_passport_shows_the_saved_values_escaped_and_the_form_keeps_its_route_and_fields(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $settings = app(SettingsService::class);
        $settings->set('org.name', 'Acme <b>Lab</b> & Co');
        $settings->set('org.timezone', 'Europe/Istanbul');
        $settings->set('network.preset_dns_primary', '10.0.0.53');

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.settings.organization'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-org-card', $html);
        $this->assertStringContainsString('data-org-stage', $html);
        $this->assertStringContainsString('Acme &lt;b&gt;Lab&lt;/b&gt; &amp; Co', $html);
        $this->assertStringNotContainsString('Acme <b>Lab</b>', $html);
        $this->assertStringContainsString('<strong translate="no">10.0.0.53</strong>', $html);
        $this->assertStringContainsString('data-org-stamp="preset_dns_primary"', $html);
        $this->assertStringContainsString('action="'.route('admin.settings.organization.update').'"', $html);
        foreach (['org_name', 'org_support_contact', 'org_timezone', 'org_locale', 'preset_dns_primary', 'preset_dns_secondary', 'preset_address', 'preset_gateway'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html, $field);
        }
        $this->assertStringContainsString('data-org-timezone-hint', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-org-classic] { display: none !important; }', $html);
        $this->assertStringContainsString('data-org-classic', $html);
    }

    public function test_an_empty_organization_shows_the_placeholders_and_the_page_is_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.settings.organization'))->assertOk()->getContent();
        $this->assertStringContainsString('Organization name not set', $en);
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')));

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.settings.organization'))->assertOk()->getContent();
        $this->assertStringContainsString('Kuruluş pasaportu', $tr);
    }
}
