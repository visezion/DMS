<?php

namespace Tests\Feature\Web;

use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Enroll devices: the guided installer keeps the routes, field names and warnings of the classic page. */
class ModernDeskEnrollGuideTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_guide_keeps_the_form_fields_routes_and_hides_the_classic_blocks(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.enroll-devices'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-enroll', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-enroll-classic] { display: none !important; }', $html);
        $this->assertStringContainsString('id="mu-generate-install-script-form" method="POST" action="'.route('admin.agent.releases.generate').'"', $html);
        foreach (['release_id', 'expires_hours', 'api_base_url', 'public_base_url', 'lab_allow_http'] as $field) {
            $this->assertSame(2, substr_count($html, 'name="'.$field.'"'), $field.' in the classic and the modern form');
        }
        $this->assertStringContainsString(str_replace('/', '\/', route('admin.agent.releases.generate-json')), $html);
        foreach (['windows', 'macos', 'linux', 'ios', 'android'] as $os) {
            $this->assertStringContainsString('data-mu-en-os="'.$os.'"', $html);
        }
        $this->assertStringContainsString('data-mu-trust-root', $html, 'no trust root in a fresh database: the banner shows');
    }

    public function test_the_page_is_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.enroll-devices', ['ip' => '10.0.0.5', 'mac' => 'aa-bb-cc-00-00-05']))->assertOk()->getContent();
        $this->assertStringContainsString('Cihazı seçin', $tr);
        $this->assertStringContainsString('İstemci kurulum bağlantısı oluştur', $tr);
        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.enroll-devices', ['ip' => '10.0.0.5', 'mac' => 'aa-bb-cc-00-00-05']))->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')));
    }

    public function test_a_generated_installer_shows_the_commands_copy_buttons_and_certificate_warning(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en', 'agent_generated' => [
            'copy_command' => 'irm https://dms.test/i.ps1 | iex',
            'script_url' => 'https://dms.test/i.ps1',
            'launcher_url' => 'https://dms.test/i.cmd',
            'download_url' => 'https://dms.test/agent.zip',
            'cmd_script' => '@echo off',
            'certificate_warning' => ['host' => 'dms.test', 'covered' => ['other.test']],
        ]])->get(route('admin.enroll-devices'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-en-ready', $html);
        $this->assertStringContainsString('data-mu-copy="mu-agent-enrollment-powershell"', $html);
        $this->assertStringContainsString('data-mu-copy="mu-agent-enrollment-cmd"', $html);
        $this->assertStringContainsString('irm https://dms.test/i.ps1 | iex', $html);
        $this->assertStringContainsString('href="https://dms.test/i.cmd"', $html);
        $this->assertStringContainsString('data-mu-certificate-warning', $html);
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($html, 'tr')));
    }
}
