<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Enroll devices: the motion partial is on the page, scoped to the modern view, and off for reduced motion. */
class ModernDeskEnrollMotionTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_enroll_page_includes_the_modern_motion_and_respects_reduced_motion(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.enroll-devices'))->assertOk()->getContent();

        $this->assertStringContainsString('@keyframes mu-enroll-rise', $html);
        $this->assertStringContainsString('html[data-ui="modern"] .enroll-feature-panel > .grid > div', $html);
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $html);
        $this->assertStringContainsString("document.documentElement.dataset.ui !== 'modern'", $html);
        // The classic markup is still there.
        $this->assertStringContainsString('enroll-feature-panel', $html);
    }
}
