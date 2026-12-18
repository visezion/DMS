<?php

namespace Tests\Feature\Branding;

use App\Models\ControlPlaneSetting;
use App\Services\Setup\InitialSetupService;
use App\Support\Branding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Settings > Branding, Menus: how the modern view dock and app submenu open, saved once for everyone. */
class BrandingMenusTest extends TestCase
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

    public function test_the_dock_is_icons_only_and_the_submenu_open_by_default(): void
    {
        $admin = $this->admin();
        $page = (string) $this->actingAs($admin)->get(route('admin.devices'))->assertOk()->getContent();

        $this->assertStringContainsString('root.dataset.muDock = "icons";', $page);
        $this->assertStringContainsString('root.dataset.muMenu = "open";', $page);
        // The dock only opens on hover when Branding says so.
        $this->assertStringContainsString('html[data-ui="modern"][data-mu-dock="hover"] body.admin-layout-shell .ds-sidebar:is(:hover, :focus-within)', $page);
        $this->assertStringNotContainsString('html[data-ui="modern"] body.admin-layout-shell .ds-sidebar:is(:hover, :focus-within)', $page);
        $this->assertStringContainsString('[data-mu-menu="icons"], [data-mu-menu="hover"]', $page);

        $branding = (string) $this->actingAs($admin)->get(route('admin.settings.branding'))->assertOk()->getContent();
        $this->assertStringContainsString('id="menus"', $branding);
        $this->assertMatchesRegularExpression('/name="dock_mode" value="icons"[^>]*checked/', $branding);
        $this->assertMatchesRegularExpression('/name="menu_mode" value="open"[^>]*checked/', $branding);
    }

    public function test_the_modes_are_saved_for_everyone_and_reset_with_the_defaults(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.settings.branding.update'), ['dock_mode' => 'hover', 'menu_mode' => 'icons'])
            ->assertRedirect()->assertSessionHasNoErrors();
        Branding::flush();

        $stored = ControlPlaneSetting::query()->find('ui.branding')?->value['value'] ?? [];
        $this->assertSame(['hover', 'icons'], [$stored['dock_mode'] ?? null, $stored['menu_mode'] ?? null]);

        $page = (string) $this->actingAs($admin)->get(route('admin.devices'))->assertOk()->getContent();
        $this->assertStringContainsString('root.dataset.muDock = "hover";', $page);
        $this->assertStringContainsString('root.dataset.muMenu = "icons";', $page);

        $this->actingAs($admin)->post(route('admin.settings.branding.update'), ['menu_mode' => 'hover'])->assertSessionHasNoErrors();
        Branding::flush();
        $this->assertSame('hover', Branding::get()['menu_mode']);

        $this->actingAs($admin)->post(route('admin.settings.branding.update'), ['reset_defaults' => '1'])->assertSessionHasNoErrors();
        Branding::flush();
        $this->assertSame(['icons', 'open'], [Branding::get()['dock_mode'], Branding::get()['menu_mode']]);
    }

    public function test_unknown_modes_are_refused(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.settings.branding.update'), ['dock_mode' => 'open', 'menu_mode' => 'sideways'])
            ->assertSessionHasErrors(['dock_mode', 'menu_mode']);
        Branding::flush();
        $this->assertSame(['icons', 'open'], [Branding::get()['dock_mode'], Branding::get()['menu_mode']]);
    }
}
