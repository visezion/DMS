<?php

namespace Tests\Feature\Imaging;

use App\Services\Imaging\ImagingSetupGuide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** The setup checklist on the Images page: ordered steps, the next one, and the scheduler heartbeat of dms:imaging:tick. */
class ImagingSetupGuideTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_an_empty_library_starts_at_the_boot_environment_and_the_page_shows_the_checklist(): void
    {
        $guide = app(ImagingSetupGuide::class);
        $steps = $guide->steps();
        $summary = $guide->summary($steps);

        $this->assertSame('boot', $summary['next']['key']);
        $this->assertFalse(collect($steps)->firstWhere('key', 'boot')['done']);
        $this->assertTrue(collect($steps)->firstWhere('key', 'domain')['optional']);
        $this->assertSame(['boot', 'image', 'approve', 'pcs', 'pilot', 'domain', 'scheduler', 'space', 'https', 'wimlib'], array_column($steps, 'key'));

        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.imaging.index'))->assertOk()
            ->assertSee('data-imaging-setup', false)
            ->assertSee('Next: Activate a boot environment (WinPE).')
            ->assertSee('id="create-image"', false);
    }

    public function test_the_scheduler_step_turns_green_after_the_tick_ran(): void
    {
        $scheduler = fn () => collect(app(ImagingSetupGuide::class)->steps())->firstWhere('key', 'scheduler');
        Cache::forget(ImagingSetupGuide::TICK_CACHE_KEY);
        $this->assertFalse($scheduler()['done']);

        $this->artisan('dms:imaging:tick')->assertSuccessful();

        $this->assertTrue($scheduler()['done']);
    }
}
