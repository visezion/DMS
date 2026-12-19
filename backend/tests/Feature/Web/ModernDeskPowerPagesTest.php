<?php

namespace Tests\Feature\Web;

use App\Services\Power\PowerScheduleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Power schedules > new, edit and one schedule: the live ticket and the flight deck, with the classic forms kept intact. */
class ModernDeskPowerPagesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function schedule()
    {
        $svc = app(PowerScheduleService::class);

        return $svc->create($svc->validated([
            'name' => 'Deck Lab', 'days' => [1, 2, 3, 4, 5], 'wake_at' => '07:30', 'shutdown_at' => '21:00', 'timezone' => 'UTC', 'skip_if_signed_in' => true,
            'warn_minutes' => 10, 'enabled' => true, 'group_ids' => [$this->makeGroup([$this->makeDevice()->id])->id], 'exclude_dates' => [],
        ]), null);
    }

    public function test_the_form_has_the_live_ticket_and_keeps_every_field_route_and_the_password(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $s = $this->schedule();

        foreach ([route('admin.power.create') => route('admin.power.store'), route('admin.power.edit', ['scheduleId' => $s->id]) => route('admin.power.update', ['scheduleId' => $s->id])] as $url => $action) {
            $html = (string) $this->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('mu-only mu-pwf-ticket', $html);
            $this->assertStringContainsString('action="'.$action.'"', $html);
            foreach (['name="name"', 'name="group_ids[]"', 'name="device_ids[]"', 'name="days[]"', 'name="wake_at"', 'name="shutdown_at"', 'name="timezone"', 'name="skip_if_signed_in"', 'name="keep_relay"', 'name="exclude_dates"', 'name="enabled"', 'name="confirm_password"'] as $field) {
                $this->assertStringContainsString($field, $html, $field);
            }
            $this->assertSame(7, substr_count($html, 'data-mu-pwf-day="'));
        }
    }

    public function test_the_schedule_page_has_the_hero_dock_and_keeps_the_forms(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $s = $this->schedule();

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.power.show', ['scheduleId' => $s->id]))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-pws', $html);
        $this->assertStringContainsString('href="'.route('admin.power.edit', ['scheduleId' => $s->id]).'"', $html);
        foreach (['pw-actions', 'pw-readiness', 'pw-runs', 'pw-danger'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html);
            $this->assertStringContainsString('href="#'.$id.'"', $html);
        }
        $this->assertStringContainsString('action="'.route('admin.power.run', ['scheduleId' => $s->id, 'action' => 'shutdown']).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.power.delete', ['scheduleId' => $s->id]).'"', $html);
        $this->assertStringContainsString('data-power-summary', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-power-summary] { display: none !important; }', $html);
    }

    public function test_a_viewer_gets_no_edit_or_test_links_in_the_hero(): void
    {
        $s = $this->schedule();
        $html = (string) $this->actingAs($this->makeUser(['power.view']))->withSession(['locale' => 'en'])->get(route('admin.power.show', ['scheduleId' => $s->id]))->assertOk()->getContent();

        $hero = explode('<style>', explode('mu-only mu-pws', $html, 2)[1])[0];
        $this->assertStringNotContainsString('admin/power-schedules/'.$s->id.'/edit', $hero);
        $this->assertStringNotContainsString('href="#pw-actions"', $hero);
        $this->assertStringNotContainsString('href="#pw-danger"', $hero);
        $this->assertStringContainsString('href="#pw-runs"', $hero);
    }
}
