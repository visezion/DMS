<?php

namespace Tests\Feature\Web;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** The Turkish copies of the embedded docs (<name>.tr.md) must follow their English documents. */
class DocsTranslationSyncTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private const DOCS = [
        'runbooks/operations.md',
        'FUNCTIONS_GUIDE.md',
        'architecture/architecture.md',
        'DOCS_MAINTENANCE_POLICY.md',
    ];

    private function docsPath(string $relative): string
    {
        return dirname(base_path()).DIRECTORY_SEPARATOR.'docs'.DIRECTORY_SEPARATOR.$relative;
    }

    private static function turkishName(string $relative): string
    {
        return (string) preg_replace('/\.md$/', '.tr.md', $relative);
    }

    /** @return array{headings: array<int,int>, code: list<string>} */
    private function structure(string $markdown): array
    {
        $headings = [];
        $code = [];
        $block = null;
        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            if (preg_match('/^\s*(```|~~~)/', $line)) {
                if ($block === null) {
                    $block = [];
                } else {
                    $code[] = implode("\n", $block);
                    $block = null;
                }

                continue;
            }
            if ($block !== null) {
                $block[] = rtrim($line);

                continue;
            }
            if (preg_match('/^(#{1,6})\s+\S/', $line, $m)) {
                $headings[strlen($m[1])] = ($headings[strlen($m[1])] ?? 0) + 1;
            }
        }
        ksort($headings);

        return ['headings' => $headings, 'code' => $code];
    }

    public function test_each_turkish_copy_matches_its_english_document(): void
    {
        $checked = 0;
        foreach (self::DOCS as $relative) {
            $turkishPath = $this->docsPath(self::turkishName($relative));
            if (! is_file($turkishPath)) {
                continue;
            }
            $checked++;
            $en = $this->structure((string) file_get_contents($this->docsPath($relative)));
            $tr = $this->structure((string) file_get_contents($turkishPath));

            $this->assertSame($en['headings'], $tr['headings'], "Heading counts differ between {$relative} and its .tr.md copy; update the Turkish copy.");
            $this->assertSame($en['code'], $tr['code'], "Fenced code blocks differ between {$relative} and its .tr.md copy; update the Turkish copy.");
        }
        if ($checked === 0) {
            $this->markTestSkipped('No Turkish document copies exist yet.');
        }
    }

    public function test_every_document_the_docs_page_reads_is_whitelisted_for_docker(): void
    {
        $ignore = str_replace("\r\n", "\n", (string) file_get_contents(dirname(base_path()).DIRECTORY_SEPARATOR.'.dockerignore'));
        foreach (self::DOCS as $relative) {
            foreach ([$relative, self::turkishName($relative)] as $file) {
                $this->assertStringContainsString("\n!docs/{$file}\n", "\n".$ignore, "docs/{$file} must be whitelisted in .dockerignore.");
            }
        }
    }

    public function test_docs_page_shows_turkish_runbook_text_in_turkish_and_english_in_english(): void
    {
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));

        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.docs'))->assertOk();
        $en = $this->withSession(['locale' => 'en'])->get(route('admin.docs'))->assertOk();
        $en->assertSee('<h1>Operations Runbook</h1>', false)->assertSee('lang="en"', false);

        if (is_file($this->docsPath('runbooks/operations.tr.md'))) {
            $tr->assertSee('lang="tr"', false)->assertSee('<h1>İşletim Kılavuzu</h1>', false)
                ->assertDontSee('<h1>Operations Runbook</h1>', false);
        }
        if (is_file($this->docsPath('DOCS_MAINTENANCE_POLICY.tr.md'))) {
            $tr->assertSee('<h1>Belge Bakım İlkesi</h1>', false);
            $en->assertSee('<h1>Documentation Maintenance Policy</h1>', false);
        }
        // Every document Turkish: no English reference notice. Otherwise it stays.
        $allTurkish = collect(self::DOCS)->every(fn ($d) => is_file($this->docsPath(self::turkishName($d))));
        $allTurkish ? $tr->assertDontSee('data-runbooks-english-only', false) : $tr->assertSee('data-runbooks-english-only', false);
    }
}
