<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Devices desk: the Fleet wall (tiles, status ring, filter capsules) over the unchanged device list. */
class ModernDeskDevicesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_fleet_wall_shows_a_tile_per_device_and_keeps_the_list(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice();

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.devices'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-desk="devices"', $html);
        $this->assertStringContainsString('class="mu-only mu-desk-devices"', $html);
        $this->assertStringContainsString('Fleet wall', $html);
        $this->assertStringContainsString('mu-devices-tile', $html);
        $this->assertStringContainsString(route('admin.devices.show', $device->id), $html);
        $this->assertStringContainsString(route('admin.devices', ['status' => 'quarantined']), $html);
        // The classic list, search and pagination stay.
        $this->assertStringContainsString('data-devices-cards', $html);
        $this->assertStringContainsString('device-toolbar-form', $html);
        // Every rule is scoped to the modern view and no CSS comment is sent.
        $from = (int) strpos($html, 'mu-devices-head');
        $mine = substr($html, $from, (int) strpos($html, '</style>', $from) - $from);
        $this->assertStringNotContainsString('/*', $mine);
    }

    public function test_the_wall_is_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->makeDevice();

        $html = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.devices'))->assertOk()->getContent();

        $this->assertStringContainsString('Filo duvarı', $html);
        $this->assertStringContainsString('Durum filtreleri', $html);
        $this->assertStringContainsString('Bu sayfada', $html);
    }
}
