<?php

namespace Tests\Feature\Protection\Web;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

class ProtectionWebAccessTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    /**
     * Every page that needs protection.view, built from real records (so ids in the URLs exist).
     *
     * @return array<string,string>
     */
    private function viewPages(User $actor): array
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $group = $this->makeGroup([$device->id], 'Lab 1');
        $schedule = $this->makeSchedule($group->id, $actor->id);
        $batch = $this->makeBatch([$device->id], $actor);

        return [
            'overview' => route('admin.protection.overview'),
            'devices' => route('admin.protection.devices'),
            'device detail' => route('admin.protection.devices.show', $device->id),
            'groups' => route('admin.protection.groups'),
            'group detail' => route('admin.protection.groups.show', $group->id),
            'policies' => route('admin.protection.policies'),
            'volumes' => route('admin.protection.volumes'),
            'persistent storage' => route('admin.protection.storage'),
            'schedules' => route('admin.protection.schedules'),
            'schedule history' => route('admin.protection.schedules', ['tab' => 'history']),
            'schedule blackouts' => route('admin.protection.schedules', ['tab' => 'blackouts']),
            'schedule now' => route('admin.protection.schedules', ['tab' => 'now']),
            'schedule detail' => route('admin.protection.schedules.show', $schedule->id),
            'events' => route('admin.protection.events'),
            'recovery' => route('admin.protection.recovery'),
            'releases' => route('admin.protection.releases'),
            'reports' => route('admin.protection.reports'),
            'settings' => route('admin.protection.settings'),
            'batch' => route('admin.protection.batches.show', $batch),
        ];
    }

    public function test_every_page_renders_for_a_user_with_the_view_permission(): void
    {
        $viewer = $this->makeUser(['protection.view']);
        $this->actingAs($viewer);

        foreach ($this->viewPages($viewer) as $label => $url) {
            $this->get($url)->assertOk("The $label page did not render for a viewer.");
        }
    }

    public function test_every_page_is_forbidden_without_the_view_permission(): void
    {
        $outsider = $this->makeUser(['devices.read', 'protection.operate']); // other permissions, not the page slug
        $pages = $this->viewPages($this->makeSuperAdmin());
        $schedule = \App\Models\MaintenanceSchedule::query()->firstOrFail();
        $pages['schedule create'] = route('admin.protection.schedules.create');
        $pages['schedule edit'] = route('admin.protection.schedules.edit', $schedule->id);

        $this->actingAs($outsider);
        foreach ($pages as $label => $url) {
            $this->get($url)->assertForbidden("The $label page must be forbidden without protection.view.");
        }
    }

    public function test_guests_are_sent_to_the_login(): void
    {
        $viewer = $this->makeUser(['protection.view']);
        $pages = $this->viewPages($viewer);

        foreach ($pages as $label => $url) {
            $this->get($url)->assertRedirect(route('login'));
        }
        $this->post(route('admin.protection.actions.start'), [])->assertRedirect(route('login'));
    }

    public function test_the_schedule_form_pages_need_the_manage_permission(): void
    {
        $viewer = $this->makeUser(['protection.view']);
        $manager = $this->makeUser(['protection.view', 'protection.manage']);
        $this->actingAs($viewer);
        $pages = $this->viewPages($viewer);
        $schedule = \App\Models\MaintenanceSchedule::query()->firstOrFail();

        $this->get(route('admin.protection.schedules.create'))->assertForbidden();
        $this->get(route('admin.protection.schedules.edit', $schedule->id))->assertForbidden();

        $this->actingAs($manager);
        $this->get(route('admin.protection.schedules.create'))->assertOk();
        $this->get(route('admin.protection.schedules.edit', $schedule->id))->assertOk();
        $this->assertNotEmpty($pages);
    }

    public function test_every_protection_route_carries_the_expected_permission_slug(): void
    {
        $expected = [
            'admin.protection.policies.validate' => 'protection.manage',
            'admin.protection.schedules.create' => 'protection.manage',
            'admin.protection.schedules.store' => 'protection.manage',
            'admin.protection.schedules.preview' => 'protection.manage',
            'admin.protection.schedules.edit' => 'protection.manage',
            'admin.protection.schedules.update' => 'protection.manage',
            'admin.protection.schedules.toggle' => 'protection.manage',
            'admin.protection.schedules.destroy' => 'protection.manage',
            'admin.protection.blackouts.store' => 'protection.manage',
            'admin.protection.blackouts.update' => 'protection.manage',
            'admin.protection.blackouts.destroy' => 'protection.manage',
            'admin.protection.recovery.respond' => 'protection.recovery',
            'admin.protection.devices.recovery-key.forget' => 'protection.recovery',
            'admin.protection.releases.store' => 'protection.releases',
            'admin.protection.releases.update' => 'protection.releases',
            'admin.protection.releases.activate' => 'protection.releases',
            'admin.protection.releases.retire' => 'protection.releases',
            'admin.protection.releases.destroy' => 'protection.releases',
            'admin.protection.settings.update' => 'protection.manage',
            'admin.protection.settings.password' => 'protection.manage',
            'admin.protection.settings.password.clear' => 'protection.manage',
        ];

        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with((string) $route->getName(), 'admin.protection.'));
        $this->assertGreaterThanOrEqual(40, $routes->count());

        foreach ($routes as $route) {
            $slugs = collect($route->gatherMiddleware())
                ->filter(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'permission:'))
                ->map(fn (string $middleware) => substr($middleware, strlen('permission:')))
                ->values();
            $this->assertCount(1, $slugs, $route->getName().' must carry exactly one permission slug.');
            $this->assertStringStartsWith('protection.', $slugs->first());
            $this->assertSame($expected[$route->getName()] ?? 'protection.view', $slugs->first(), $route->getName());
        }
    }

    public function test_the_sidebar_section_appears_only_with_the_view_permission_on_desktop_and_mobile(): void
    {
        $this->actingAs($this->makeUser(['protection.view']));
        $html = $this->get(route('admin.protection.overview'))->assertOk()->getContent();

        // Desktop and mobile navigation both carry the section with its twelve links.
        $this->assertSame(2, substr_count($html, 'data-protection-nav'));
        foreach (['Overview', 'Protected Devices', 'Groups', 'Policies', 'Volume Management', 'Persistent Storage', 'Maintenance Schedules', 'Protection Events', 'Recovery Management', 'Engine &amp; Driver Releases', 'Reports &amp; Analytics', 'Protection Settings'] as $label) {
            $this->assertGreaterThanOrEqual(2, substr_count($html, '<span>'.$label.'</span>'), $label.' is missing from the sidebars');
        }
        $this->assertStringContainsString("'Workstation Protection':", $html, 'the icon map has no entry for the section');

        $this->actingAs($this->makeUser(['devices.read']));
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-protection-nav', false);
    }

    public function test_the_active_page_is_highlighted_in_the_sidebar(): void
    {
        $this->actingAs($this->makeUser(['protection.view']));
        $html = $this->get(route('admin.protection.devices'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<summary[^>]*bg-skyline text-white[^>]*>\s*<span>Workstation Protection<\/span>/', $html, 'the section header is not highlighted');
        $this->assertMatchesRegularExpression('/<a class="nav-link[^"]*bg-skyline text-white[^"]*" href="[^"]*\/admin\/protection\/devices" data-iconized="1">/', $html);
    }
}
