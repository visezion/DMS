<?php

namespace Tests\Feature\Web;

use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Windows sign-in: Authentication activity (console), Settings (settings app) and Service (mission control). */
class ModernDeskLogonServiceTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function page(string $route, string $locale = 'en'): string
    {
        return (string) $this->withSession(['locale' => $locale])->get(route($route))->assertOk()->getContent();
    }

    public function test_activity_has_the_console_with_the_same_filter_form_and_the_classic_page_underneath(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->page('admin.identity.logon.activity');

        $this->assertStringContainsString('mu-only mud mud-act', $html);
        $this->assertStringContainsString('method="GET" action="'.route('admin.identity.logon.activity').'"', $html);
        foreach (['window', 'result', 'user', 'computer', 'from', 'to'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html);
        }
        $this->assertStringContainsString('data-activity-chart', $html);
        $this->assertStringContainsString('data-logon-activity', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-dir-classic] { display: none !important; }', $html);
    }

    public function test_settings_keeps_every_field_and_the_save_button_only_for_managers(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->page('admin.identity.logon.settings');

        $this->assertStringContainsString('mu-only mud mud-set', $html);
        $this->assertStringContainsString('action="'.route('admin.identity.logon.settings.update').'"', $html);
        foreach (['service_enabled', 'service_port', 'ldap_connector_id', 'samba_connector_id', 'username_attribute', 'attribute_map', 'auto_provisioning', 'rate_limit_user_per_min', 'rate_limit_device_per_min', 'bridge_timeout_ms', 'on_bridge_unavailable', 'offline_grace_hours', 'confirm_insecure_native', 'tile_label', 'tile_help', 'event_retention_days', 'university_only'] as $field) {
            $this->assertGreaterThanOrEqual(2, substr_count($html, 'name="'.$field.'"'), $field);
        }
        $this->assertStringContainsString('name="_token"', $html);
        $this->assertStringContainsString('<span>Save settings</span>', $html);
    }

    public function test_service_keeps_every_action_route_and_confirmation(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->page('admin.identity.logon.service');

        $this->assertStringContainsString('mu-only mud mud-svc', $html);
        foreach (['deploy', 'rotate', 'revoke', 'packages.store'] as $r) {
            $this->assertStringContainsString('action="'.route('admin.identity.logon.service.'.$r).'"', $html, $r);
        }
        $this->assertStringContainsString('Stop delivering settings to the sign-in service now?', $html);
        $this->assertStringContainsString('name="device_ids[]"', $html);
    }

    public function test_the_pages_are_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        foreach (['admin.identity.logon.activity', 'admin.identity.logon.settings', 'admin.identity.logon.service'] as $route) {
            $en = $this->page($route);
            $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')), $route);
        }
    }
}
