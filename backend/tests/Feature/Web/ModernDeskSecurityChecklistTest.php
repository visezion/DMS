<?php

namespace Tests\Feature\Web;

use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Security hardening: the control list (inset grouped lists) next to the radar, with the same controls and links as the classic checklist. */
class ModernDeskSecurityChecklistTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_every_control_is_a_row_with_its_action_link(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.security-hardening'))->assertOk()->getContent();

        $controls = app(\App\Services\Security\HardeningControls::class)->controls();
        $this->assertStringContainsString('mu-only gl-app gl-ctl', $html);
        $this->assertSame(count($controls), substr_count($html, 'data-gl-control'));
        foreach ($controls as $control) {
            $this->assertStringContainsString('href="'.$control['action_route'].'"', $html);
        }
        $this->assertStringContainsString('html[data-ui="modern"] [data-gl-classic] { display: none !important; }', $html);
        // The classic checklist and the radar stay.
        $this->assertStringContainsString('Checklist', $html);
        $this->assertStringContainsString('mu-desk-security', $html);
    }

    public function test_the_list_is_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.security-hardening'))->assertOk()->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')));
    }
}
