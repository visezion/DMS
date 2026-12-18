<?php

namespace Tests\Feature\Web;

use App\Services\Setup\InitialSetupService;
use App\Support\Branding;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Modern view, Settings > Branding: the design studio stage around the one classic form. */
class ModernDeskBrandingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Branding::flush();
        parent::tearDown();
    }

    private function admin(): \App\Models\User
    {
        return app(InitialSetupService::class)->createAdmin('Ada', 'ada'.Str::lower(Str::random(5)).'@example.test', 'Correct-Horse-Battery-9');
    }

    public function test_the_studio_renders_inside_the_one_form_with_the_same_fields(): void
    {
        $html = (string) $this->actingAs($this->admin())->withSession(['locale' => 'en'])->get(route('admin.settings.branding'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-branding', $html);
        $this->assertMatchesRegularExpression('/<form method="POST" action="[^"]*"[^>]*data-brand-form>\s*<input type="hidden" name="_token"[^>]*>\s*<section class="mu-only mu-desk-branding"/', $html);
        $this->assertStringContainsString('action="'.route('admin.settings.branding.update').'"', $html);
        $this->assertStringContainsString('enctype="multipart/form-data"', $html);
        $this->assertStringContainsString('name="_token"', $html);
        foreach (['project_name', 'project_tagline', 'logo', 'favicon', 'remove_logo', 'remove_favicon', 'primary_color', 'accent_color', 'background_color', 'sidebar_tint', 'border_radius_px', 'wallpaper', 'wallpaper_file', 'remove_wallpaper', 'dock_mode', 'menu_mode', 'reset_defaults'] as $name) {
            if ($name === 'remove_wallpaper') {
                continue; // only shown while a picture is uploaded
            }
            $this->assertStringContainsString('name="'.$name.'"', $html, $name);
        }
        // The stage draws only; it holds no field of its own.
        $stage = substr($html, (int) strpos($html, 'data-mu-desk="branding"'));
        $stage = substr($stage, 0, (int) strpos($stage, '</section>'));
        $this->assertStringNotContainsString('<input', $stage);
        $this->assertStringNotContainsString('name="', $stage);
        // The classic header, hero and assets card stay in the markup and are hidden only in the modern view.
        $this->assertStringContainsString('data-brand-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-brand-classic],', $html);
        $this->assertStringContainsString('data-brand-swatches', $html);
    }

    public function test_user_text_is_escaped(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('admin.settings.branding.update'), ['project_name' => '<script>alert(1)</script>', 'project_tagline' => '<img src=x onerror=alert(2)>'])->assertSessionHasNoErrors();
        Branding::flush();

        $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route('admin.settings.branding'))->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<img src=x onerror=alert(2)>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_the_studio_shows_the_saved_modes_and_wallpaper(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('admin.settings.branding.update'), ['wallpaper' => 'lake', 'dock_mode' => 'hover', 'menu_mode' => 'icons'])->assertSessionHasNoErrors();
        Branding::flush();

        $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route('admin.settings.branding'))->assertOk()->getContent();

        $this->assertStringContainsString('data-wall="lake" data-dock="hover" data-menu="icons"', $html);
    }

    public function test_the_studio_is_in_turkish(): void
    {
        $admin = $this->admin();

        $tr = (string) $this->actingAs($admin)->withSession(['locale' => 'tr'])->get(route('admin.settings.branding'))->assertOk()->getContent();

        $this->assertStringContainsString('Tasarım stüdyosu', $tr);
        $this->assertStringContainsString('Oturum açma ekranı', $tr);
        $this->assertStringContainsString('Renk paleti', $tr);

        $en = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route('admin.settings.branding'))->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')));
    }
}
