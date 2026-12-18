<?php

namespace Tests\Feature\Web;

use App\Services\Pki\PkiService;
use App\Services\Settings\SettingsService;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/**
 * Modern view, Certificates and trust: the keyring vault over the same certificates, forms and password confirmations.
 */
class ModernDeskCertificatesTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-cert-modern-'.bin2hex(random_bytes(4));
        config(['dms.pki.dir' => $this->dir.'/keys', 'dms.pki.deploy_dir' => $this->dir.'/deploy', 'dms.trust.ca_certificate_path' => null]);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->dir.'/*/*') ?: [], glob($this->dir.'/*') ?: []) as $path) {
            is_file($path) ? @unlink($path) : @rmdir($path);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function admin()
    {
        return app(\App\Services\Setup\InitialSetupService::class)->createAdmin('Ada', 'ada'.Str::lower(Str::random(5)).'@example.test', 'Correct-Horse-Battery-9');
    }

    private function bootPki(): void
    {
        $pki = app(PkiService::class);
        $pki->initialiseCa('Acme');
        $pki->issueServerCertificate(['dms.acme.test']);
        app(SettingsService::class)->set('pki.mode', 'internal');
    }

    public function test_the_keyring_shows_every_certificate_and_the_forms_keep_their_routes(): void
    {
        $this->bootPki();
        $this->actingAs($this->admin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.settings.certificates.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-desk="certificates"', $html);
        $this->assertStringContainsString('mu-cert-gauge__arc', $html);
        foreach (['trust', 'sign', 'root', 'issuing', 'server', 'mtls'] as $key) {
            $this->assertStringContainsString('data-key="'.$key.'"', $html);
        }
        $this->assertStringContainsString('mu-cert-engrave', $html);
        $this->assertStringContainsString('Browsers and devices', $html);
        $this->assertStringContainsString('prefers-reduced-motion', $html);
        // The classic drawers, forms and download link stay.
        $this->assertStringContainsString(route('admin.settings.certificates.root'), $html);
        $this->assertStringContainsString('action="'.route('admin.settings.certificates.renew').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.settings.certificates.mtls').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.settings.certificates.rotate').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.settings.certificates.code-signing.rotate').'"', $html);
        $this->assertStringContainsString('name="confirm_password"', $html);
        $this->assertStringContainsString('id="trust-root"', $html);
        $this->assertStringContainsString('id="code-signing"', $html);
        // No private key material is printed.
        $this->assertStringNotContainsString('PRIVATE KEY', $html);
    }

    public function test_an_empty_install_shows_missing_keys_and_the_create_form(): void
    {
        $this->actingAs($this->admin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.settings.certificates.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-desk="certificates"', $html);
        $this->assertStringContainsString('data-tone="bad" data-key="trust"', $html);
        $this->assertStringContainsString('action="'.route('admin.settings.certificates.trust-root').'"', $html);
        $this->assertStringNotContainsString('Download the root CA (PEM)</span>', $html);
    }

    public function test_the_keyring_is_translated_to_turkish(): void
    {
        $this->bootPki();
        $this->actingAs($this->admin());

        $html = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.settings.certificates.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Güven kasası', $html);
        $this->assertStringContainsString('Kök CA&#039;yı (PEM) indir', $html);
        $this->assertStringContainsString('Tarayıcılar ve cihazlar', $html);
        $this->assertStringContainsString('gün kaldı', $html);
        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.settings.certificates.index'))->getContent();
        preg_match('#<section class="mu-only mu-desk-cert".*?</section>#s', $en, $m);
        $this->assertNotEmpty($m);
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($m[0], 'tr', [])));
    }
}
