<?php

namespace Tests\Feature\Setup;

use App\Providers\AppServiceProvider;
use App\Services\Settings\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** The time zone chosen at setup or under Settings > Organization becomes the application time zone. */
class OrganizationTimezoneTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private string $originalZone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalZone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->originalZone);
        parent::tearDown();
    }

    private function applyRuntimeSettings(): void
    {
        $method = new \ReflectionMethod(AppServiceProvider::class, 'applyRuntimeSettings');
        $method->invoke(new AppServiceProvider($this->app));
    }

    public function test_the_organization_time_zone_is_applied_at_startup(): void
    {
        app(SettingsService::class)->set('org.timezone', 'Europe/Bucharest');
        $this->applyRuntimeSettings();

        $this->assertSame('Europe/Bucharest', config('app.timezone'));
        $this->assertSame('Europe/Bucharest', date_default_timezone_get());
        $this->assertSame('+02:00', now()->setDate(2026, 12, 4)->format('P'));
    }

    public function test_without_an_organization_time_zone_the_server_default_stays(): void
    {
        $before = config('app.timezone');
        $this->applyRuntimeSettings();

        $this->assertSame($before, config('app.timezone'));
    }

    public function test_the_settings_page_explains_what_the_time_zone_does(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.settings.organization'))->assertOk()
            ->assertSee('data-org-timezone-hint', false)
            ->assertSee('Times already recorded are not converted when you change it');
    }
}
