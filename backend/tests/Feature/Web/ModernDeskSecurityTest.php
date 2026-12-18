<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Modern view, Security hardening: the Radar SOC (score, blips, terminal feed) over the same checklist.
 */
class ModernDeskSecurityTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_radar_and_the_feed_show_the_real_controls(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.security-hardening'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-desk-security', $html);
        $this->assertStringContainsString('data-mu-desk="security"', $html);
        $this->assertStringContainsString('mu-security-sweep', $html);
        $this->assertStringContainsString('$ dms security --audit', $html);
        $this->assertStringContainsString('Critical open', $html);
        $this->assertStringContainsString('mu-security-line__tag', $html);
        $this->assertStringContainsString('Enforce admin MFA', $html);
        $this->assertStringContainsString('prefers-reduced-motion', $html);
        // The classic checklist stays for the full details.
        $this->assertStringContainsString('Checklist', $html);
        // One feed line per control, plus the blips for open critical and high controls.
        $controls = app(\App\Services\Security\HardeningControls::class)->controls();
        $this->assertSame(count($controls), substr_count($html, 'class="mu-security-line"'));
        $open = collect($controls)->filter(fn ($c) => $c['status'] === 'warning' && in_array($c['priority'], ['critical', 'high'], true))->count();
        $this->assertSame($open, substr_count($html, 'class="mu-security-blip"'));
    }

    public function test_the_radar_is_translated_to_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.security-hardening'))->assertOk()->getContent();

        $this->assertStringContainsString('Açık kritik', $html);
        $this->assertStringContainsString('Açık yüksek', $html);
        $this->assertStringContainsString('KRİT', $html);
    }
}
