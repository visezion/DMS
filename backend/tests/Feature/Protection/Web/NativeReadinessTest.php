<?php

namespace Tests\Feature\Protection\Web;

use App\Models\Device;
use App\Services\Protection\NativeReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** The readiness page reports evidence; with nothing done, Native Protection stays experimental. */
class NativeReadinessTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_a_fresh_installation_meets_almost_nothing_and_says_so(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.protection.readiness'))->assertOk()
            ->assertSee('data-readiness-summary', false)
            ->assertSee('stays experimental')
            ->assertSee('data-readiness-criterion="uninstall" data-ok="0"', false)
            ->assertSee('data-readiness-criterion="errors" data-ok="1"', false);
    }

    public function test_virtual_machines_are_told_apart_from_physical_pcs(): void
    {
        $vm = new Device(['tags' => ['inventory' => ['device_identity' => ['manufacturer' => 'Microsoft Corporation', 'model' => 'Virtual Machine']]]]);
        $pc = new Device(['tags' => ['inventory' => ['device_identity' => ['manufacturer' => 'Shuttle Inc.', 'model' => 'DS81D']]]]);
        $this->assertTrue(NativeReadiness::isVirtual($vm));
        $this->assertFalse(NativeReadiness::isVirtual($pc));
    }

    public function test_the_page_needs_the_protection_view_permission(): void
    {
        $this->actingAs($this->makeUser(['devices.read']));
        $this->get(route('admin.protection.readiness'))->assertForbidden();
    }
}
