<?php

namespace Tests\Feature\Web;

use App\Models\Backup\BackupRun;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Modern view, Backups and recovery: the time machine over the same backups, forms and confirmations.
 */
class ModernDeskBackupsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function seedRuns(): BackupRun
    {
        BackupRun::query()->create(['status' => 'failed', 'error' => 'disk full <b>x</b>', 'created_at' => now()->subDays(3), 'finished_at' => now()->subDays(3)]);
        BackupRun::query()->create(['status' => 'success', 'file_name' => 'dms-backup-old.dmsb', 'size_bytes' => 2048, 'encryption' => 'age', 'key_id' => 'k1', 'sha256' => str_repeat('a', 64), 'finished_at' => now()->subDays(2), 'verify_status' => 'ok', 'verify_level' => 'structure']);

        return BackupRun::query()->create(['status' => 'success', 'file_name' => 'dms-backup-new.dmsb', 'size_bytes' => 5 * 1024 * 1024, 'encryption' => 'age', 'key_id' => 'k1', 'sha256' => str_repeat('b', 64), 'finished_at' => now()->subHour(), 'drill_status' => 'ok', 'drill_at' => now()]);
    }

    public function test_the_time_machine_stacks_the_real_backups_and_the_forms_stay(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $newest = $this->seedRuns();

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.backups.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-desk="backups"', $html);
        $this->assertSame(3, substr_count($html, 'data-snap-id="'));
        $this->assertStringContainsString('href="#backup-run-'.$newest->id.'"', $html);
        $this->assertStringContainsString('id="backup-run-'.$newest->id.'"', $html);
        $this->assertStringContainsString('dms-backup-new.dmsb', $html);
        $this->assertStringContainsString('mu-bk-dial', $html);
        $this->assertStringContainsString('prefers-reduced-motion', $html);
        // The classic table keeps every action with its own routes and secret fields.
        $this->assertStringContainsString('action="'.route('admin.backups.verify', ['id' => $newest->id]).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.backups.drill', ['id' => $newest->id]).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.backups.settings').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.backups.key').'"', $html);
        $this->assertStringContainsString('name="keep_last"', $html);
        // User data is escaped.
        $this->assertStringNotContainsString('<b>x</b>', $html);
    }

    public function test_an_empty_install_shows_ghost_snapshots(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.backups.index'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-bk-snap--ghost', $html);
        $this->assertStringContainsString('Set an encryption key first.', $html);
        $this->assertSame(0, substr_count($html, 'data-snap-id="'));
    }

    public function test_the_time_machine_is_translated_to_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->seedRuns();

        $html = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.backups.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Zaman makinesi', $html);
        $this->assertStringContainsString('Doğrulandı', $html);
        $this->assertStringContainsString('Tatbikat geçti', $html);

        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.backups.index'))->getContent();
        preg_match('#<section class="mu-only mu-desk-bk".*?</section>#s', $en, $m);
        $this->assertNotEmpty($m);
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($m[0], 'tr', [])));
    }
}
