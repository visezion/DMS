<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Records and help > Documentation: the docs reader (contents, article, on this page, search palette), in English and Turkish. */
class ModernDeskDocsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_docs_page_renders_the_reader_hooks_and_keeps_the_classic_markup(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.docs'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only dkm-host', $html);
        foreach (['data-dkm-pal', 'data-dkm-input', 'data-dkm-list', 'data-dkm-bar', 'data-dkm-toast', 'data-dkm-words'] as $hook) {
            $this->assertStringContainsString($hook, $html);
        }
        $this->assertStringContainsString("document.documentElement.dataset.ui !== 'modern'", $html);
        $this->assertStringContainsString('IntersectionObserver', $html);
        $this->assertStringContainsString('html[data-ui="modern"] .dkm-outline', $html);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $html);
        // The existing page the reader enhances is still there.
        $this->assertStringContainsString('data-docs-root', $html);
        $this->assertStringContainsString('data-docs-section', $html);
        $this->assertStringContainsString('data-docs-search', $html);
        $this->assertStringContainsString('id="quick-start"', $html);
    }

    public function test_the_reader_words_are_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.docs'))->assertOk()->getContent();

        $this->assertStringContainsString('<span data-k="Previous">Önceki</span>', $tr);
        $this->assertStringContainsString('<span data-k="Nothing found">Sonuç bulunamadı</span>', $tr);
        $this->assertStringContainsString('<span>gezinmek için</span>', $tr);
        $this->assertStringContainsString('placeholder="El kitabında ara"', $tr);
    }
}
