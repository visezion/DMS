<?php

namespace Tests\Feature\Backup;

use App\Models\Backup\BackupRun;
use App\Services\Backup\BackupCrypto;
use App\Services\Backup\BackupService;
use App\Services\Backup\BackupSettings;
use App\Support\Navigation\AdminNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class BackupAdminTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-bka-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        Config::set('backup.dir', $this->dir);
    }

    protected function tearDown(): void
    {
        app(BackupService::class)->removeTree($this->dir);
        parent::tearDown();
    }

    public function test_the_page_needs_a_backup_permission_and_viewers_cannot_change_anything(): void
    {
        $this->actingAs($this->makeUser(['devices.read']))->get(route('admin.backups.index'))->assertForbidden();
        $this->actingAs($this->makeUser(['backup.view']))->get(route('admin.backups.index'))->assertOk()->assertSee('data-backups-page', false)->assertDontSee('data-backup-run', false);

        $viewer = $this->makeUser(['backup.view']);
        $this->actingAs($viewer)->post(route('admin.backups.run'))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.backups.key'), ['passphrase' => 'long enough passphrase', 'passphrase_confirmation' => 'long enough passphrase'])->assertForbidden();
        $this->assertSame('', app(BackupSettings::class)->get('recipient'));
        $this->actingAs($this->makeUser(['backup.manage']))->get(route('admin.backups.index'))->assertOk()->assertSee('data-backup-run', false);
    }

    public function test_a_manager_sets_a_passphrase_key_that_keeps_only_the_public_half_and_runs_a_backup(): void
    {
        $manager = $this->makeUser(['backup.manage']);
        $pass = 'a long enough passphrase';

        $this->actingAs($manager)->post(route('admin.backups.key'), ['passphrase' => $pass, 'passphrase_confirmation' => $pass])->assertSessionHasNoErrors();
        $stored = (string) app(BackupSettings::class)->get('recipient');
        $this->assertStringStartsWith('dmsr1:', $stored);
        foreach (\App\Models\PlatformSetting::query()->get() as $row) {
            $this->assertStringNotContainsString($pass, (string) $row->value);
        }

        $this->actingAs($manager)->post(route('admin.backups.run'))->assertSessionHas('status');
        $run = BackupRun::query()->firstOrFail();
        $this->assertSame('success', $run->status, (string) $run->error);
        $this->actingAs($manager)->get(route('admin.backups.index'))->assertSee($run->file_name);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.key.set']);

        // verify through the page, with the passphrase typed in (never stored)
        $this->actingAs($manager)->post(route('admin.backups.verify', ['id' => $run->id]), ['secret' => $pass])->assertSessionHas('status');
        $this->assertSame('full', $run->refresh()->verify_level);
    }

    public function test_enabling_the_schedule_without_a_key_is_refused(): void
    {
        $this->actingAs($this->makeUser(['backup.manage']))->post(route('admin.backups.settings'), [
            'enabled' => 1, 'frequency' => 'daily', 'time' => '02:30', 'keep_last' => 5, 'keep_days' => 10,
        ])->assertSessionHasErrors('backup');
        $this->assertFalse((bool) app(BackupSettings::class)->get('enabled'));
    }

    public function test_download_needs_platform_admin_and_the_password_and_is_audited(): void
    {
        $key = BackupCrypto::generateKeyPair();
        app(BackupSettings::class)->set(['recipient' => $key['recipient'], 'key_id' => $key['key_id']]);
        $run = app(BackupService::class)->run('manual');
        $this->assertSame('success', $run->status);

        $manager = $this->makeUser(['backup.manage']);
        $this->actingAs($manager)->post(route('admin.backups.download', ['id' => $run->id]), ['confirm_password' => 'password'])->assertForbidden();

        $admin = $this->makeUser(['backup.view', 'platform.admin']);
        $this->actingAs($admin)->post(route('admin.backups.download', ['id' => $run->id]), ['confirm_password' => 'wrong'])->assertSessionHasErrors('backup');
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.download.denied']);

        $response = $this->actingAs($admin)->post(route('admin.backups.download', ['id' => $run->id]), ['confirm_password' => 'password']);
        $response->assertOk()->assertDownload($run->file_name);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.download']);
    }

    public function test_there_is_no_web_route_that_restores_anything(): void
    {
        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            if (str_starts_with($name, 'admin.backups.') || str_starts_with($name, 'admin.config-history.')) {
                $this->assertStringNotContainsStringIgnoringCase('restore', $name.' '.$route->uri());
            }
        }
        $this->assertTrue(true);
    }

    public function test_the_navigation_lists_backups_for_those_who_may_view_them(): void
    {
        $labels = collect(AdminNavigation::definition())->flatMap(fn ($g) => collect($g['items'] ?? [])->pluck('label'))->all();
        $this->assertContains('Backups and recovery', $labels);
        $this->assertContains('Configuration history', $labels);
    }

    public function test_back_up_now_is_disabled_with_a_hint_and_refused_in_page_wording_without_a_key(): void
    {
        $manager = $this->makeUser(['backup.manage']);
        $html = $this->actingAs($manager)->get(route('admin.backups.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<button[^>]*data-backup-run[^>]*disabled|<button[^>]*disabled[^>]*data-backup-run/', $html);
        $this->assertStringContainsString('Set a backup passphrase first', $html);
        $this->assertStringNotContainsString('or Download above', $html);

        $this->actingAs($manager)->post(route('admin.backups.run'))->assertSessionHasErrors('backup');
        $this->assertSame(0, BackupRun::query()->count());
        $this->assertStringContainsString('Set a backup passphrase first', (string) session('errors')->first('backup'));
    }
}
