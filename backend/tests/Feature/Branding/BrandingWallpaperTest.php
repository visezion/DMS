<?php

namespace Tests\Feature\Branding;

use App\Models\ControlPlaneSetting;
use App\Services\Setup\InitialSetupService;
use App\Support\Branding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The wallpaper of Settings > Branding: one choice saved on the server, drawn on modern pages, the Command Center and sign-in. */
class BrandingWallpaperTest extends TestCase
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

    private function stored(): array
    {
        $row = ControlPlaneSetting::query()->find('ui.branding');

        return is_array($row?->value['value'] ?? null) ? $row->value['value'] : [];
    }

    private function file(string $url): string
    {
        $path = storage_path('app/uploads/branding/'.basename($url));
        $this->files[] = $path;

        return $path;
    }

    public function test_a_built_in_wallpaper_is_saved_once_for_everyone_and_shown_on_sign_in(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.settings.branding'))->assertOk()->assertSee('id="wallpaper"', false);

        $this->actingAs($admin)->post(route('admin.settings.branding.update'), ['wallpaper' => 'lake'])->assertRedirect()->assertSessionHasNoErrors();
        Branding::flush();

        $this->assertSame('lake', $this->stored()['wallpaper']);
        $this->assertSame('lake', Branding::get()['wallpaper']);
        $this->assertStringContainsString('{"name":"lake","url":"","w":0,"h":0}', (string) $this->actingAs($admin)->get(route('admin.devices'))->getContent());

        auth()->logout();
        $login = (string) $this->get(route('admin.login'))->assertOk()->getContent();
        $this->assertStringContainsString('{"name":"lake","url":"","w":0,"h":0}', $login);
    }

    public function test_an_uploaded_picture_is_kept_as_is_replaced_cleanly_and_removed_back_to_the_painting(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.settings.branding.update'), [
            'wallpaper_file' => UploadedFile::fake()->image('harbor.jpg', 3000, 2000),
        ])->assertRedirect()->assertSessionHasNoErrors();
        Branding::flush();
        $first = $this->stored();
        $this->assertSame('custom', $first['wallpaper']);
        $this->assertMatchesRegularExpression('#^/uploads/branding/wallpaper-[a-z0-9-]+\.jpg$#', (string) $first['wallpaper_url']);
        $this->assertSame([3000, 2000], [$first['wallpaper_width'], $first['wallpaper_height']]);
        $this->assertFileExists($this->file($first['wallpaper_url']));
        $this->get($first['wallpaper_url'])->assertOk();

        auth()->logout();
        $this->assertStringContainsString('"url":"'.str_replace('/', '\/', $first['wallpaper_url']).'","w":3000,"h":2000', (string) $this->get(route('admin.login'))->getContent());

        // A new picture replaces the old file.
        $this->actingAs($admin)->post(route('admin.settings.branding.update'), [
            'wallpaper_file' => UploadedFile::fake()->image('dunes.png', 1200, 800),
        ])->assertRedirect()->assertSessionHasNoErrors();
        Branding::flush();
        $second = $this->stored();
        $this->assertNotSame($first['wallpaper_url'], $second['wallpaper_url']);
        $this->assertFileDoesNotExist(storage_path('app/uploads/branding/'.basename($first['wallpaper_url'])));
        $this->assertFileExists($this->file($second['wallpaper_url']));

        // Removing it goes back to the painting and deletes the file.
        $this->actingAs($admin)->post(route('admin.settings.branding.update'), ['remove_wallpaper' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        Branding::flush();
        $this->assertSame('painting', $this->stored()['wallpaper']);
        $this->assertNull($this->stored()['wallpaper_url']);
        $this->assertFileDoesNotExist(storage_path('app/uploads/branding/'.basename($second['wallpaper_url'])));
        $this->assertSame('painting', Branding::get()['wallpaper']);
    }

    public function test_wrong_pictures_and_a_picture_choice_without_a_picture_are_refused(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.settings.branding.update'), [
            'wallpaper_file' => UploadedFile::fake()->image('anim.gif', 100, 100),
        ])->assertSessionHasErrors('wallpaper_file');
        $this->actingAs($admin)->post(route('admin.settings.branding.update'), [
            'wallpaper_file' => UploadedFile::fake()->create('huge.jpg', 26 * 1024, 'image/jpeg'),
        ])->assertSessionHasErrors('wallpaper_file');
        $this->actingAs($admin)->post(route('admin.settings.branding.update'), ['wallpaper' => 'custom'])->assertSessionHasErrors('wallpaper_file');
        $this->actingAs($admin)->post(route('admin.settings.branding.update'), ['wallpaper' => 'sunset'])->assertSessionHasErrors('wallpaper');

        Branding::flush();
        $this->assertSame('painting', Branding::get()['wallpaper']);
    }
}
