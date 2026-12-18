<?php

namespace Tests\Feature\Web;

use App\Models\AdminNote;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Admin Notes: the notebook with the contents on the left page and the open note on the right, with the classic page kept underneath. */
class ModernDeskNotesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function makeNote(string $title, string $body, bool $pinned = false): AdminNote
    {
        return AdminNote::query()->create(['id' => (string) Str::uuid(), 'user_id' => auth()->id(), 'title' => $title, 'body' => $body, 'is_pinned' => $pinned]);
    }

    public function test_notes_are_pages_of_a_notebook_whose_forms_use_the_same_routes_as_the_classic_page(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $a = $this->makeNote('Deploy checklist', 'Restart the queue', true);
        $b = $this->makeNote('Lab handover', 'Door code changed');

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.notes'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-notes', $html);
        $this->assertSame(1, preg_match_all('/data-mn-sheet="'.$a->id.'"/', $html));
        $this->assertSame(1, preg_match_all('/data-mn-sheet="'.$b->id.'"/', $html));
        $this->assertStringContainsString('method="POST" action="'.route('admin.notes.update', $a->id).'"', $html);
        $this->assertStringContainsString('<input type="hidden" name="_method" value="PATCH"', $html);
        $this->assertStringContainsString('action="'.route('admin.notes.delete', $a->id).'" data-confirm-message="Delete this note?"', $html);
        $this->assertStringContainsString('method="POST" action="'.route('admin.notes.create').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.notes').'" role="search"', $html);
        // A pinned note also sticks out as a tab on the edge.
        $this->assertSame(1, preg_match_all('/class="mn-tab" data-mn-open="'.$a->id.'"/', $html));
        $this->assertStringNotContainsString('class="mn-tab" data-mn-open="'.$b->id.'"', $html);
        // The classic page stays underneath and is hidden only in the modern view.
        $this->assertStringContainsString('data-notes-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-notes-classic] { display: none !important; }', $html);
    }

    public function test_note_text_is_escaped(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->makeNote('<script>alert(1)</script>', '</textarea><script>alert(2)</script>');

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.notes'))->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<script>alert(2)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_empty_notebook_opens_on_a_fresh_page(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.notes'))->assertOk()->getContent();

        $this->assertStringContainsString('<span>No notes yet</span>', $html);
        $this->assertStringContainsString('data-mn-sheet="new"', $html);
        $this->assertSame(0, preg_match('/data-mn-sheet="new" hidden/', $html));
        $this->assertStringContainsString('placeholder="Write the title here"', $html);
    }

    public function test_the_notebook_is_in_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->makeNote('Deploy checklist', 'Restart the queue', true);

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.notes'))->assertOk()->getContent();

        $this->assertStringContainsString('İçindekiler', $tr);
        $this->assertStringContainsString('Yeni sayfa', $tr);
        $this->assertStringContainsString('Sayfayı yırt', $tr);
        $this->assertStringContainsString('Defterdeki notlar', $tr);
        $this->assertStringContainsString('data-confirm-message="Bu not silinsin mi?"', $tr);

        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.notes'))->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')));
    }
}
