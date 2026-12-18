<?php

namespace Tests\Feature\Web;

use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Settings > General: the mixing desk (meter bridge, rack panels, channel strips) restyles the classic forms in place. */
class ModernDeskSettingsGeneralTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_desk_renders_and_every_classic_form_keeps_its_route_and_fields(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.settings'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-gen', $html);
        $this->assertSame(6, substr_count($html, 'class="mu-gen-meter"'));
        $this->assertStringContainsString('data-gen-desk', $html);
        $this->assertStringContainsString('data-gen-bar', $html);
        foreach ([
            'admin.settings.endpoint-intelligence', 'admin.settings.auth-policy', 'admin.settings.https-app-url',
            'admin.settings.environment-posture', 'admin.ops.update', 'admin.devices.enrollment-token',
        ] as $route) {
            $this->assertStringContainsString('action="'.route($route).'"', $html, $route);
        }
        foreach ([
            'endpoint_intelligence_enabled', 'require_mfa', 'verify_new_context', 'max_login_attempts', 'lockout_minutes', 'app_url', 'enforce_secure_cookie',
            'app_env', 'disable_debug_mode', 'secure_session_cookies', 'max_retries', 'base_backoff_seconds', 'allowed_script_hashes',
            'auto_allow_run_command_hashes', 'delete_cleanup_before_uninstall', 'package_download_url_mode', 'expires_hours',
        ] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html, $field);
        }
        // The kill switch keeps its trigger, phrase and data for the confirmation dialog.
        $this->assertStringContainsString('data-kill-switch-trigger="1"', $html);
        $this->assertStringContainsString('data-kill-switch-phrase="PAUSE DISPATCH"', $html);
        // The classic stat tiles stay underneath and are hidden only in the modern view.
        $this->assertStringContainsString('class="ds-stats" data-gen-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-gen-classic] { display: none !important; }', $html);
    }

    public function test_the_page_is_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.settings'))->assertOk()->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')));

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.settings'))->assertOk()->getContent();
        $this->assertStringContainsString('Duruş göstergeleri', $tr);
        $this->assertStringContainsString('Kaydedilmemiş değişiklikler', $tr);
    }
}
