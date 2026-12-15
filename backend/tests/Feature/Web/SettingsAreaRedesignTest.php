<?php

namespace Tests\Feature\Web;

use App\Models\AdminNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** The redesigned settings, records and recovery pages render for a super admin, with and without data, and keep their hooks. */
class SettingsAreaRedesignTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_every_page_of_the_area_renders(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        foreach ([
            'admin.settings', 'admin.settings.all', 'admin.settings.branding', 'admin.settings.organization',
            'admin.integrations.index', 'admin.backups.index', 'admin.backups.endpoints', 'admin.config-history.index', 'admin.audit', 'admin.notes', 'admin.docs',
        ] as $name) {
            $this->assertSame(200, $this->get(route($name))->getStatusCode(), $name);
        }
    }

    public function test_summaries_and_hooks_are_present(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.settings'))->assertSee('data-posture', false)->assertSee('data-kill-switch-trigger', false)->assertSee('id="settings-emergency"', false);
        $this->get(route('admin.settings.branding'))->assertSee('data-brand-swatches', false)->assertSee('name="primary_color"', false);
        $this->get(route('admin.settings.organization'))->assertSee('name="org_name"', false)->assertSee('data-org-timezone-hint', false);
        $this->get(route('admin.backups.index'))->assertSee('data-backup-hero', false)->assertSee('data-backup-steps', false)->assertSee('data-backups-page', false);
        $this->get(route('admin.backups.endpoints'))->assertSee('data-endpoint-policy-form', false)->assertSee('name="restic_sha256"', false);
        $this->get(route('admin.integrations.index'))->assertSee('id="available-connectors"', false)->assertSee('id="notification-routing"', false)->assertSee('id="delivery-log"', false);
        $this->get(route('admin.config-history.index'))->assertSee('data-config-history-page', false);
        $this->get(route('admin.docs'))->assertSee('data-docs-start', false)->assertSee('data-docs-nav', false);
    }

    public function test_notes_show_pinned_state_with_words_and_an_empty_state_that_offers_the_action(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin);
        $this->get(route('admin.notes'))->assertOk()->assertSee('No notes yet')->assertSee('data-empty', false);

        AdminNote::query()->create(['id' => (string) Str::uuid(), 'user_id' => $admin->id, 'title' => 'Handover', 'body' => 'Check the backups', 'is_pinned' => true]);
        $this->get(route('admin.notes'))->assertOk()->assertSee('Handover')->assertSee('Pinned');
    }

    public function test_error_pages_stay_self_contained_and_get_an_icon_and_a_way_back(): void
    {
        $this->get('/no-such-page-anywhere')->assertNotFound()->assertSee('data-error-code', false)->assertSee('Go back')->assertSee('<svg', false);
    }

    public function test_every_new_turkish_string_file_is_valid(): void
    {
        $strings = require base_path('lang/tr/runtime/redesign-settings.php');
        $this->assertIsArray($strings);
        foreach ($strings as $english => $turkish) {
            $this->assertNotSame('', trim((string) $turkish), $english);
            $this->assertStringNotContainsString('#', (string) $english, 'No # character in UI strings: '.$english);
        }
    }
}
