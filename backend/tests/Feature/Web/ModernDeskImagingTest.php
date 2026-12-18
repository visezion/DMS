<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\Imaging\GoldenImage;
use App\Models\Imaging\ImageDeployment;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Imaging: the image shelf, the departures board, the flight tracker and the gauge, with the classic pages kept underneath. */
class ModernDeskImagingTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function deployment(string $status, array $extra = []): ImageDeployment
    {
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB2-PC07', 'os_name' => 'Windows 11', 'status' => 'online', 'last_seen_at' => now(), 'agent_version' => '1.8.0']);

        return ImageDeployment::query()->create(array_merge([
            'id' => (string) Str::uuid(), 'kind' => 'capture', 'device_id' => $device->id, 'status' => $status, 'reason' => 'Test', 'computer_name' => 'LAB2-PC07',
        ], $extra));
    }

    public function test_the_image_shelf_keeps_the_setup_steps_the_create_form_and_hides_the_classic_blocks(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        GoldenImage::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2 image', 'architecture' => 'amd64']);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.imaging.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-img-modern="index"', $html);
        $this->assertStringContainsString('data-mi-pipe', $html);
        $this->assertStringContainsString('data-imaging-setup-step="boot"', $html);
        $this->assertStringContainsString('class="mi-disc mu-lg"', $html);
        $this->assertStringContainsString('Lab 2 image', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.store').'"', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-img-classic] { display: none !important; }', $html);
        $this->assertStringContainsString('data-img-classic', $html);
        // The thick colored strip is gone from the modern view: the next step is a small mark, not an amber block.
        $this->assertStringContainsString('mi-dot--warn mi-dot--pulse', $html);
    }

    public function test_the_departures_board_and_the_flight_tracker_keep_their_routes_and_confirmations(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $deployment = $this->deployment('queued');

        $board = (string) $this->withSession(['locale' => 'en'])->get(route('admin.imaging.deployments'))->assertOk()->getContent();
        $this->assertStringContainsString('data-img-modern="deployments"', $board);
        $this->assertStringContainsString('href="'.route('admin.imaging.deployments.show', $deployment).'"', $board);
        $this->assertStringContainsString('href="'.route('admin.imaging.deployments', ['status' => 'failed']).'"', $board);
        $this->assertSame(1, substr_count($board, '<i class="is-on'));

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.imaging.deployments.show', $deployment))->assertOk()->getContent();
        $this->assertStringContainsString('data-img-modern="deployment"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.deployments.cancel', $deployment).'"', $html);
        $this->assertStringContainsString("return confirm('Cancel this deployment?", $html);
        $this->assertSame(5, substr_count($html, 'class="mi-leg '));
    }

    public function test_the_gauge_lists_every_criterion(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.imaging.readiness'))->assertOk()->getContent();
        $this->assertStringContainsString('data-img-modern="readiness"', $html);
        $this->assertStringContainsString('class="mi-ring"', $html);
        $this->assertStringContainsString('data-readiness-criterion=', $html);
    }

    public function test_every_imaging_page_has_the_glass_head_and_is_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $deployment = $this->deployment('done', ['created_at' => now(), 'finished_at' => now()]);

        foreach (['admin.imaging.index', 'admin.imaging.deployments', 'admin.imaging.readiness', 'admin.imaging.assignments', 'admin.imaging.kits', 'admin.imaging.sealed', 'admin.imaging.boot', 'admin.imaging.drivers'] as $name) {
            $en = (string) $this->withSession(['locale' => 'en'])->get(route($name))->assertOk()->getContent();
            $this->assertStringContainsString('data-img-head', $en, $name);
            $this->assertStringContainsString('data-img-page', $en, $name);
            $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')), $name);
        }

        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.imaging.deployments.show', $deployment))->assertOk()->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')));
    }
}
