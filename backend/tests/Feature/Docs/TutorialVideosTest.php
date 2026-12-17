<?php

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Models\User;
use App\Support\Docs\TutorialVideos;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class TutorialVideosTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = storage_path('framework/testing/tutorials-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->folder);
        config(['dms.tutorials_path' => $this->folder]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    private function install(string $id, string $bytes = '0123456789abcdefghij'): void
    {
        file_put_contents($this->folder.DIRECTORY_SEPARATOR.$id.'.mp4', $bytes);
    }

    private function section(string $html): string
    {
        $start = strpos($html, '<section id="video-tutorials"');
        $this->assertNotFalse($start);

        return substr($html, $start, strpos($html, '</section>', $start) - $start);
    }

    public function test_the_catalog_covers_45_videos_and_every_page_route_exists(): void
    {
        $all = TutorialVideos::all();
        $this->assertCount(45, $all);
        $this->assertSame(range(1, 45), array_column($all, 'number'));
        foreach ($all as $video) {
            $this->assertTrue(\Illuminate\Support\Facades\Route::has($video['route']), $video['id'].' starts on '.$video['route']);
            $this->assertFalse($video['installed']);
        }
        $this->assertNull(TutorialVideos::path('../.env'));
        $this->assertNull(TutorialVideos::path('99-nothing'));
    }

    public function test_without_files_the_docs_say_how_to_add_them_and_show_no_player(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $section = $this->section($this->get('/admin/docs')->assertOk()->getContent());
        $this->assertStringContainsString('data-tutorials-missing', $section);
        $this->assertStringContainsString('storage/app/tutorials', $section);
        $this->assertStringNotContainsString('data-tutorial-player', $section);
    }

    public function test_installed_videos_play_and_missing_ones_are_listed_but_disabled(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->install('05-devices-groups');
        $this->install('14-software-packages');

        $html = $this->get('/admin/docs')->assertOk()->getContent();
        $this->assertStringContainsString('href="#video-tutorials"', $html);
        $section = $this->section($html);
        // The first installed video is loaded into the player.
        $this->assertStringContainsString('data-tutorial-player src="'.route('admin.docs.video', '05-devices-groups').'"', $section);
        $this->assertStringContainsString('id="video-14-software-packages"', $section);
        $this->assertStringContainsString('data-page="'.route('admin.packages').'"', $section);
        $this->assertMatchesRegularExpression('/id="video-01-overview"[^>]*data-src=""[^>]*disabled/s', $section);
        $this->assertStringContainsString('43 of 45 videos are not on this server yet.', $section);
        $this->assertStringNotContainsString('data-tutorials-missing', $section);
    }

    public function test_a_video_streams_with_range_support_and_only_for_catalog_ids(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->install('05-devices-groups');

        $full = $this->get(route('admin.docs.video', '05-devices-groups'))->assertOk();
        $this->assertSame('video/mp4', $full->headers->get('Content-Type'));
        $this->assertSame('bytes', $full->headers->get('Accept-Ranges'));
        $this->assertSame('20', $full->headers->get('Content-Length'));

        $part = $this->get(route('admin.docs.video', '05-devices-groups'), ['Range' => 'bytes=0-9']);
        $part->assertStatus(206);
        $this->assertSame('bytes 0-9/20', $part->headers->get('Content-Range'));

        $this->get(route('admin.docs.video', '14-software-packages'))->assertNotFound(); // in the catalog, file missing
        $this->get('/admin/docs/videos/99-not-a-video')->assertNotFound();
        $this->get('/admin/docs/videos/..%2F..%2F.env')->assertNotFound();
    }

    public function test_guests_cannot_watch(): void
    {
        $this->install('05-devices-groups');
        $this->get(route('admin.docs.video', '05-devices-groups'))->assertRedirect();
    }

    public function test_the_page_help_links_to_the_video_of_its_page_when_it_is_installed(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $this->assertStringNotContainsString('data-help-video', $this->get('/admin/groups')->assertOk()->getContent());

        $this->install('05-devices-groups');
        $html = $this->get('/admin/groups')->assertOk()->getContent();
        $this->assertStringContainsString('data-help-video', $html);
        $this->assertStringContainsString(route('admin.docs').'#video-05-devices-groups', $html);
        // A page with no video of its own gets no link.
        $this->assertStringNotContainsString('data-help-video', $this->get('/admin/packages')->assertOk()->getContent());
    }

    public function test_the_video_section_is_fully_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        foreach (TutorialVideos::all() as $i => $video) {
            if ($i % 2 === 0) {
                $this->install($video['id']);
            }
        }

        $section = $this->section($this->get('/admin/docs')->assertOk()->getContent());
        $this->assertSame([], app(UiTextLocalizer::class)->untranslated($section, 'tr', []));

        File::cleanDirectory($this->folder);
        $section = $this->section($this->get('/admin/docs')->assertOk()->getContent());
        $this->assertSame([], app(UiTextLocalizer::class)->untranslated($section, 'tr', []));
    }
}
