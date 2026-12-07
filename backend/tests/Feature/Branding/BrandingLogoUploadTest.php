<?php

namespace Tests\Feature\Branding;

use App\Models\ControlPlaneSetting;
use App\Services\Setup\InitialSetupService;
use App\Support\Branding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Logo and favicon upload end to end: stored, shown on admin and sign-in pages, served, and kept working across host names. */
class BrandingLogoUploadTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            @unlink($path);
        }
        Branding::flush();
        parent::tearDown();
    }

    private function admin(): \App\Models\User
    {
        return app(InitialSetupService::class)->createAdmin('Ada', 'ada'.Str::lower(Str::random(5)).'@example.test', 'Correct-Horse-Battery-9');
    }

    private function storedBranding(): array
    {
        $row = ControlPlaneSetting::query()->find('ui.branding');

        return is_array($row?->value['value'] ?? null) ? $row->value['value'] : [];
    }

    public function test_an_uploaded_logo_and_favicon_are_stored_shown_and_served(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.settings.branding'))->assertOk();

        $this->actingAs($admin)->post(route('admin.settings.branding.update'), [
            'project_name' => 'CIU',
            'primary_color' => '#1D4ED8',
            'accent_color' => '#0F766E',
            'logo' => UploadedFile::fake()->image('ciu-logo.png', 240, 80),
            'favicon' => UploadedFile::fake()->image('ciu-icon.png', 64, 64),
        ])->assertRedirect()->assertSessionHasNoErrors();
        Branding::flush();

        $stored = $this->storedBranding();
        foreach (['logo_url', 'favicon_url'] as $key) {
            // A path on this server, not an address built from the request: it keeps working under another host name or https.
            $this->assertMatchesRegularExpression('#^/uploads/branding/[a-z0-9-]+\.png$#', (string) ($stored[$key] ?? ''), $key);
            $this->files[] = storage_path('app/uploads/branding/'.basename((string) $stored[$key]));
        }

        foreach ([route('admin.dashboard'), route('admin.settings.branding')] as $page) {
            $this->actingAs($admin)->get($page)->assertOk()->assertSee($stored['logo_url'], false)->assertSee($stored['favicon_url'], false);
        }
        auth()->logout();
        $this->get(route('admin.login'))->assertOk()->assertSee($stored['logo_url'], false);

        $image = $this->get($stored['logo_url']);
        $image->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(file_get_contents(storage_path('app/uploads/branding/'.basename($stored['logo_url']))), $image->streamedContent());

        // The same page opened by name over https still shows the logo from this server.
        $this->get('https://dms.example.test/admin/login')->assertOk()->assertSee($stored['logo_url'], false);
    }

    public function test_only_images_up_to_two_megabytes_are_accepted_and_the_logo_can_be_removed(): void
    {
        $admin = $this->admin();
        $base = ['project_name' => 'CIU', 'primary_color' => '#1D4ED8', 'accent_color' => '#0F766E'];

        $this->actingAs($admin)->post(route('admin.settings.branding.update'), $base + ['logo' => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml')])
            ->assertSessionHasErrors('logo');
        $this->actingAs($admin)->post(route('admin.settings.branding.update'), $base + ['logo' => UploadedFile::fake()->image('big.png')->size(3000)])
            ->assertSessionHasErrors('logo');
        $this->assertSame('', (string) ($this->storedBranding()['logo_url'] ?? ''));

        $this->actingAs($admin)->post(route('admin.settings.branding.update'), $base + ['logo' => UploadedFile::fake()->image('ok.png', 120, 40)])->assertSessionHasNoErrors();
        $this->files[] = storage_path('app/uploads/branding/'.basename((string) $this->storedBranding()['logo_url']));
        $this->actingAs($admin)->post(route('admin.settings.branding.update'), $base + ['remove_logo' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('', (string) ($this->storedBranding()['logo_url'] ?? ''));
    }

    public function test_logos_stored_as_full_addresses_by_older_versions_still_show(): void
    {
        ControlPlaneSetting::query()->updateOrCreate(['key' => 'ui.branding'], ['value' => ['value' => [
            'project_name' => 'CIU', 'logo_url' => 'http://localhost/uploads/branding/logo-old.png',
        ]]]);
        Branding::flush();

        $this->get('https://dms.example.test/admin/login')->assertOk()
            ->assertSee('"/uploads/branding/logo-old.png"', false)
            ->assertDontSee('http://localhost/uploads', false);
    }
}
