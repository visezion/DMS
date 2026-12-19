<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Modern view, Workstation Protection: the Vault carries the same counts, links and actions as the classic boxes.
 */
class ModernDeskProtectionTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_vault_shows_the_group_counts_links_and_actions(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.protection.overview'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-desk-protection', $html);
        $this->assertStringContainsString('data-mu-desk="protection"', $html);
        $this->assertStringContainsString('Protection vault', $html);
        $this->assertStringContainsString('Select a ring or a count to see which computers.', $html);
        foreach (['protected', 'maintenance', 'attention', 'offline'] as $group) {
            $this->assertStringContainsString('data-count-group="'.$group.'"', $html);
            $this->assertStringContainsString('data-mu-ring="'.$group.'"', $html);
        }
        $this->assertStringContainsString('data-mu-desk="protection-admin"', $html);
        $this->assertStringContainsString('Next maintenance window', $html);
        $this->assertStringContainsString('mu-protection-control', $html);
        $this->assertStringContainsString('Restart PCs', $html);
        $this->assertStringContainsString('Get a recovery code', $html);
        $this->assertStringContainsString('data-experimental-line', $html);
        $this->assertStringContainsString('prefers-reduced-motion', $html);
        $style = (string) strstr((string) strstr($html, '.protection-shell section[aria-label'), '</style>', true);
        $this->assertNotSame('', $style);
        $this->assertStringNotContainsString('/*', $style);
    }

    public function test_the_vault_is_translated_to_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.protection.overview'))->assertOk()->getContent();

        $this->assertStringContainsString('Koruma kasası', $html);
        $this->assertStringContainsString('Hangi bilgisayarlar olduğunu görmek için bir halkayı ya da sayıyı seçin.', $html);
        $this->assertStringContainsString('Korumalı', $html);
    }
}
