<?php

namespace Tests\Feature\Web;

use App\Services\Power\PowerScheduleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Power schedules: the day dial with one ring per schedule, in English and Turkish, with the classic page kept underneath. */
class ModernDeskPowerTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function schedule(string $name, array $over = [])
    {
        $svc = app(PowerScheduleService::class);

        return $svc->create($svc->validated($over + [
            'name' => $name, 'days' => [1, 2, 3, 4, 5], 'wake_at' => '07:30', 'shutdown_at' => '21:00', 'timezone' => 'UTC', 'skip_if_signed_in' => true,
            'warn_minutes' => 10, 'enabled' => true, 'group_ids' => [$this->makeGroup([$this->makeDevice()->id])->id], 'exclude_dates' => [],
        ]), null);
    }

    public function test_each_schedule_is_a_ring_on_the_dial_with_a_card_and_a_paused_one_is_marked(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $a = $this->schedule('Dial Lab');
        $b = $this->schedule('Night Owls', ['wake_at' => '20:00', 'shutdown_at' => '02:00', 'enabled' => false]);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.power.index'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-power', $html);
        $this->assertSame(2, substr_count($html, 'data-mu-pw-ring="'));
        $this->assertSame(2, substr_count($html, 'data-mu-pw-card="'));
        $this->assertStringContainsString('data-mu-pw-ring="'.$a->id.'" data-on="1"', $html);
        $this->assertStringContainsString('data-mu-pw-ring="'.$b->id.'" data-on="0"', $html);
        $this->assertSame(7, substr_count($html, 'data-mu-pw-day="'));
        $this->assertStringContainsString('data-mu-pw-hand', $html);
        $this->assertStringContainsString('<strong translate="no">07:30</strong>', $html);
        // Open and Edit use the classic pages.
        $this->assertStringContainsString('href="'.route('admin.power.show', ['scheduleId' => $a->id]).'"', $html);
        $this->assertStringContainsString('href="'.route('admin.power.edit', ['scheduleId' => $a->id]).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.power.settings').'"', $html);
        // The classic page stays underneath and is hidden only in the modern view.
        $this->assertStringContainsString('data-power-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-power-classic] { display: none !important; }', $html);
        $this->assertStringContainsString('data-power-list', $html);

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.power.index'))->assertOk()->getContent();
        $this->assertStringContainsString('24 saatlik kadranda bir halkadır', $tr);
        $this->assertStringContainsString('Enerji ve ayarlar', $tr);
        $this->assertStringContainsString('Şimdi', $tr);
    }

    public function test_a_viewer_gets_no_create_edit_or_settings_controls(): void
    {
        $s = $this->schedule('Read Only');
        $this->actingAs($this->makeUser(['power.view']));

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.power.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-pw-ring="'.$s->id.'"', $html);
        $this->assertStringNotContainsString('class="mu-pw-cta"', $html);
        $this->assertStringNotContainsString('mu-pw-edit', explode('<style>', explode('mu-only mu-desk-power', $html, 2)[1])[0]);
        $this->assertStringNotContainsString('name="watts_per_pc"', explode('<style>', explode('mu-only mu-desk-power', $html, 2)[1])[0]);
    }

    public function test_no_schedules_shows_the_empty_dial_and_new_schedule(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.power.index'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-pw-stage--empty', $html);
        $this->assertStringContainsString('<h3>No power schedules yet.</h3>', $html);
        $this->assertStringContainsString(route('admin.power.create'), $html);
        $this->assertSame(0, substr_count($html, 'data-mu-pw-ring="'));

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.power.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Şimdi', $tr);
    }
}
