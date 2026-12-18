<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\Health\HealthCheckRun;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Health check: the vital-signs monitor with the same run and test PC forms as the classic page. */
class ModernDeskHealthCheckTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function makeRun(array $results, string $status): HealthCheckRun
    {
        return HealthCheckRun::query()->create([
            'id' => (string) Str::uuid(), 'trigger' => 'manual', 'status' => $status, 'results' => $results, 'started_at' => now(), 'finished_at' => now(),
        ]);
    }

    private function row(string $key, string $label, string $status, string $detail, ?string $value = null): array
    {
        return ['key' => $key, 'label' => $label, 'status' => $status, 'detail' => $detail, 'value' => $value, 'scope' => 'server'];
    }

    public function test_the_monitor_shows_a_channel_per_check_and_keeps_the_classic_forms(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB-PC-01', 'os_name' => 'Windows', 'agent_version' => '1.7.0', 'status' => 'online']);
        $this->makeRun([
            $this->row('db', 'Database connection', 'pass', 'The database answers.', '3 ms'),
            $this->row('disk', 'Free disk space', 'warn', 'Less than 20 percent is free.', '14 GB'),
            $this->row('backup', 'Latest backup', 'fail', 'No backup in a week.', '9 days'),
        ], 'failed');

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.health-check'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-health', $html);
        $this->assertStringContainsString('data-state="failed"', $html);
        foreach (['db' => 'pass', 'disk' => 'warn', 'backup' => 'fail'] as $key => $status) {
            $this->assertStringContainsString('data-hm-check="'.$key.'" data-hm-status="'.$status.'"', $html);
        }
        $this->assertStringContainsString('method="POST" action="'.route('admin.health-check.run').'" class="hm-run"', $html);
        $this->assertStringContainsString('method="POST" action="'.route('admin.health-check.settings').'" class="hm-probe__form"', $html);
        $this->assertStringContainsString('<select name="test_device_id">', $html);
        $this->assertStringContainsString('value="'.$device->id.'"', $html);
        $this->assertStringContainsString('data-hm-run', $html);
        // The classic page stays underneath and is hidden only in the modern view.
        $this->assertStringContainsString('data-health-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-health-classic] { display: none !important; }', $html);
    }

    public function test_the_rhythm_follows_the_overall_result_and_a_page_without_runs_is_a_flat_line(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $empty = (string) $this->withSession(['locale' => 'en'])->get(route('admin.health-check'))->assertOk()->getContent();
        $this->assertStringContainsString('data-state="idle"', $empty);
        $this->assertStringContainsString('No signal', $empty);

        $this->makeRun([$this->row('db', 'Database connection', 'pass', 'Fine.', '3 ms')], 'passed');
        $ok = (string) $this->withSession(['locale' => 'en'])->get(route('admin.health-check'))->assertOk()->getContent();
        $this->assertStringContainsString('data-state="passed"', $ok);
        $this->assertStringContainsString('Steady rhythm', $ok);
    }

    public function test_check_text_is_escaped(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->makeRun([$this->row('x', '<script>alert(1)</script>', 'warn', '<script>alert(2)</script>', '<b>9</b>')], 'warning');

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.health-check'))->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<script>alert(2)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_the_monitor_is_in_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->makeRun([
            $this->row('db', 'Database connection', 'pass', 'The database answers.', '3 ms'),
            $this->row('disk', 'Free disk space', 'warn', 'Less than 20 percent is free.', '14 GB'),
        ], 'warning');

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.health-check'))->assertOk()->getContent();
        $this->assertStringContainsString('Düzensiz ritim', $tr);
        $this->assertStringContainsString('Geçen kontroller', $tr);

        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.health-check'))->getContent();
        $missing = array_values(array_diff(app(UiTextLocalizer::class)->untranslated($en, 'tr'), ['Database connection', 'The database answers.', 'Free disk space', 'Less than 20 percent is free.']));
        $this->assertSame([], $missing);

        HealthCheckRun::query()->delete();
        $enEmpty = (string) $this->withSession(['locale' => 'en'])->get(route('admin.health-check'))->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($enEmpty, 'tr')));
    }
}
