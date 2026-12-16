<?php

namespace Tests\Feature\Power;

use App\Models\DmsJob;
use App\Models\Power\PowerSchedule;
use App\Models\Power\PowerScheduleRun;
use App\Services\Power\PowerScheduleRunner;
use App\Services\Power\PowerScheduleService;
use App\Support\UiTextLocalizer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** The power schedule pages: permissions, password confirmation, validation, audit and Turkish. */
class PowerSchedulePagesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string,mixed> */
    private function form(array $groupIds, array $over = []): array
    {
        return $over + [
            'name' => 'Lab 1 weekdays', 'group_ids' => $groupIds, 'days' => [1, 2, 3, 4, 5], 'wake_at' => '07:30', 'shutdown_at' => '21:00', 'timezone' => 'Europe/Istanbul',
            'warn_minutes' => 10, 'skip_if_signed_in' => 1, 'enabled' => 1, 'exclude_dates' => "2027-01-01\n2027-04-23", 'confirm_password' => 'password',
        ];
    }

    private function existing(array $deviceIds): PowerSchedule
    {
        $svc = app(PowerScheduleService::class);

        return $svc->create($svc->validated([
            'name' => 'Existing '.Str::random(4), 'days' => [1, 2, 3, 4, 5], 'wake_at' => '07:30', 'shutdown_at' => '21:00', 'timezone' => 'UTC', 'skip_if_signed_in' => true,
            'warn_minutes' => 10, 'enabled' => true, 'group_ids' => [$this->makeGroup($deviceIds)->id], 'exclude_dates' => ['2027-01-01'],
        ]), null);
    }

    public function test_pages_need_the_right_permission(): void
    {
        $s = $this->existing([$this->makeDevice()->id]);
        $nobody = $this->makeUser(['devices.read']);
        $viewer = $this->makeUser(['power.view']);

        $this->actingAs($nobody)->get(route('admin.power.index'))->assertForbidden();
        $this->actingAs($viewer)->get(route('admin.power.index'))->assertOk();
        $this->actingAs($viewer)->get(route('admin.power.show', $s->id))->assertOk();
        $this->actingAs($viewer)->get(route('admin.power.create'))->assertForbidden();
        $this->actingAs($viewer)->get(route('admin.power.edit', $s->id))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.power.store'), $this->form([]))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.power.update', $s->id), $this->form([]))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.power.toggle', $s->id), ['confirm_password' => 'password'])->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.power.delete', $s->id))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.power.run', [$s->id, 'shutdown']), ['confirm_password' => 'password'])->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.power.settings'), ['watts_per_pc' => 80])->assertForbidden();
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_creating_a_schedule_needs_the_admins_password_and_is_audited(): void
    {
        $admin = $this->makeSuperAdmin();
        $group = $this->makeGroup([$this->makeDevice()->id]);

        $this->actingAs($admin)->post(route('admin.power.store'), $this->form([$group->id], ['confirm_password' => '']))->assertSessionHasErrors('confirm_password');
        $this->actingAs($admin)->post(route('admin.power.store'), $this->form([$group->id], ['confirm_password' => 'wrong-password']))->assertSessionHasErrors('confirm_password');
        $this->assertSame(0, PowerSchedule::query()->count());

        $this->actingAs($admin)->post(route('admin.power.store'), $this->form([$group->id]))->assertSessionHasNoErrors()->assertRedirect();
        $s = PowerSchedule::query()->firstOrFail();
        $this->assertTrue($s->enabled);
        $this->assertSame([1, 2, 3, 4, 5], $s->dayList());
        $this->assertSame(['2027-01-01', '2027-04-23'], $s->excludedDates());
        $this->assertTrue($s->skip_if_signed_in);
        $this->assertDatabaseHas('audit_logs', ['action' => 'power.schedule.create']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'power.schedule.create.confirmed']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'power.schedule.create.denied']);
    }

    public function test_the_form_is_validated(): void
    {
        $admin = $this->makeSuperAdmin();
        $group = $this->makeGroup([$this->makeDevice()->id]);
        $bad = [
            'no times' => $this->form([$group->id], ['wake_at' => '', 'shutdown_at' => '']),
            'no days' => $this->form([$group->id], ['days' => []]),
            'bad time zone' => $this->form([$group->id], ['timezone' => 'Mars/Base']),
            'bad time' => $this->form([$group->id], ['shutdown_at' => '25:99']),
            'warning too long' => $this->form([$group->id], ['warn_minutes' => 45]),
            'bad holiday' => $this->form([$group->id], ['exclude_dates' => 'tomorrow']),
            'no targets' => $this->form([]),
            'sign out not confirmed' => $this->form([$group->id], ['skip_if_signed_in' => null]),
        ];
        foreach ($bad as $label => $data) {
            $this->actingAs($admin)->post(route('admin.power.store'), $data)->assertSessionHasErrors();
            $this->assertSame(0, PowerSchedule::query()->count(), $label);
        }
        // Unticking the box is allowed once it is explicitly confirmed.
        $this->actingAs($admin)->post(route('admin.power.store'), $this->form([$group->id], ['skip_if_signed_in' => null, 'confirm_sign_out' => 1]))->assertSessionHasNoErrors();
        $this->assertFalse(PowerSchedule::query()->firstOrFail()->skip_if_signed_in);
    }

    public function test_run_now_and_enabling_need_the_password_and_run_the_same_safeguards(): void
    {
        $admin = $this->makeSuperAdmin();
        $a = $this->makeDevice();
        $s = $this->existing([$a->id]);
        $s->forceFill(['enabled' => false])->save();

        $this->actingAs($admin)->post(route('admin.power.run', [$s->id, 'shutdown']), [])->assertSessionHasErrors('confirm_password');
        $this->actingAs($admin)->post(route('admin.power.run', [$s->id, 'shutdown']), ['confirm_password' => 'nope'])->assertSessionHasErrors('confirm_password');
        $this->assertSame(0, DmsJob::query()->count());
        $this->actingAs($admin)->post(route('admin.power.toggle', $s->id), [])->assertSessionHasErrors('confirm_password');
        $this->assertFalse($s->refresh()->enabled);

        $this->actingAs($admin)->post(route('admin.power.run', [$s->id, 'shutdown']), ['confirm_password' => 'password'])->assertSessionHasNoErrors();
        $job = DmsJob::query()->where('job_type', 'power_action')->firstOrFail();
        $this->assertTrue($job->payload['only_if_no_users']);
        $this->assertSame('manual', PowerScheduleRun::query()->firstOrFail()->trigger);
        $this->assertDatabaseHas('audit_logs', ['action' => 'power.run.shutdown']);

        // The same action started again within a minute is refused with a friendly message.
        $this->actingAs($admin)->post(route('admin.power.run', [$s->id, 'shutdown']), ['confirm_password' => 'password'])->assertSessionHasErrors('run');
        $this->assertSame(1, PowerScheduleRun::query()->count());

        $this->actingAs($admin)->post(route('admin.power.toggle', $s->id), ['confirm_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertTrue($s->refresh()->enabled);
        $this->actingAs($admin)->post(route('admin.power.toggle', $s->id))->assertSessionHasNoErrors(); // turning off needs no password
        $this->assertFalse($s->refresh()->enabled);
    }

    public function test_settings_are_saved_and_the_energy_note_says_it_is_an_estimate(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin)->post(route('admin.power.settings'), ['watts_per_pc' => 80, 'price_per_kwh' => '0.25', 'currency' => 'EUR'])->assertSessionHasNoErrors();
        $html = $this->actingAs($admin)->get(route('admin.power.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Estimated energy saved (last 30 days)', $html);
        $this->assertStringContainsString('This is an estimate, not a measurement', $html);
        $this->assertStringContainsString('value="80"', $html);
        $this->actingAs($admin)->post(route('admin.power.settings'), ['watts_per_pc' => 0])->assertSessionHasErrors('watts_per_pc');
    }

    public function test_the_list_shows_one_table_row_per_schedule_with_the_day_count_and_a_menu(): void
    {
        $s = $this->existing([$this->makeDevice()->id]);
        $admin = $this->makeSuperAdmin();
        $html = $this->actingAs($admin)->get(route('admin.power.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-power-list', $html);
        $this->assertStringContainsString('data-schedule="'.$s->id.'"', $html);
        $this->assertMatchesRegularExpression('/data-power-days.*?<span translate="no">5<\/span> <span>days<\/span>/s', $html);
        $this->assertStringContainsString('pw-time pw-time--wake" translate="no">07:30', $html);
        $this->assertStringContainsString(route('admin.power.edit', $s->id), $html);
        $this->assertStringNotContainsString('data-power-today', $html);

        // Someone who may only look gets Open in the menu, not Edit, and no energy settings form.
        $viewer = $this->makeUser(['power.view']);
        $html = $this->actingAs($viewer)->get(route('admin.power.index'))->assertOk()->getContent();
        $this->assertStringContainsString(route('admin.power.show', $s->id), $html);
        $this->assertStringNotContainsString(route('admin.power.edit', $s->id), $html);
        $this->assertStringNotContainsString('data-power-settings', $html);
    }

    public function test_a_pc_kept_on_as_wake_relay_is_counted_on_the_list_and_the_schedule_page(): void
    {
        $a = $this->makeDevice(['hostname' => 'LAB1-PC01']);
        $s = $this->existing([$a->id]);
        PowerScheduleRun::query()->create([
            'schedule_id' => $s->id, 'action' => 'shutdown', 'trigger' => 'schedule', 'scheduled_for' => now()->subHour(),
            'details' => [$a->id => ['hostname' => 'LAB1-PC01', 'outcome' => 'kept_on_relay', 'reason' => 'Kept on to send the wake-up signal.']],
        ]);
        $admin = $this->makeSuperAdmin();

        foreach ([route('admin.power.index'), route('admin.power.show', $s->id)] as $url) {
            $html = $this->actingAs($admin)->get($url)->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/data-run-relay><span translate="no">1<\/span> <span>kept on as wake relay<\/span>/', $html, $url);
        }
    }

    public function test_the_group_page_hook_finds_schedules_covering_a_group_or_pc(): void
    {
        $a = $this->makeDevice();
        $s = $this->existing([$a->id]);
        $groupId = \App\Models\Power\PowerScheduleTarget::query()->where('schedule_id', $s->id)->value('target_id');
        $targets = app(\App\Services\Power\PowerTargets::class);
        $this->assertSame([$s->id], $targets->schedulesCovering('group', $groupId)->pluck('id')->all());
        $this->assertSame([$s->id], $targets->schedulesCovering('device', $a->id)->pluck('id')->all());
        $this->assertCount(0, $targets->schedulesCovering('device', $this->makeDevice()->id));
    }

    public function test_pages_are_fully_turkish(): void
    {
        $admin = $this->makeSuperAdmin();
        $a = $this->makeDevice(['hostname' => 'LAB1-PC01']);
        $b = $this->makeDevice(['hostname' => 'LAB1-PC02', 'last_seen_at' => now()->subDay()]);
        $s = $this->existing([$a->id, $b->id]);
        $this->existing([$a->id]); // overlap
        Carbon::setTestNow(CarbonImmutable::parse('2027-03-01 21:00:30 UTC'));
        app(PowerScheduleRunner::class)->start($s, 'shutdown', Carbon::now()->startOfSecond(), 'manual', $admin->id);
        $a->forceFill(['last_seen_at' => now()])->save();
        $run = PowerScheduleRun::query()->firstOrFail();
        $entries = $run->entries();
        $entries[$a->id]['outcome'] = 'confirmed';
        $run->forceFill(['details' => $entries + ['x' => ['hostname' => 'LAB1-PC09', 'outcome' => 'skipped_signed_in', 'reason' => 'Someone is signed in, so the PC was left on.']]])->save();

        $localizer = app(UiTextLocalizer::class);
        $missing = [];
        foreach ([
            route('admin.power.index'), route('admin.power.create'), route('admin.power.edit', $s->id), route('admin.power.show', $s->id),
        ] as $url) {
            $html = (string) $this->actingAs($admin)->get($url)->assertOk()->getContent();
            foreach ($localizer->untranslated($html, 'tr', ['DMS', 'PC', 'PCs', 'kWh']) as $text) {
                $missing[] = $text;
            }
        }
        $this->assertSame([], array_values(array_unique($missing)), "Untranslated:
".implode("
", array_unique($missing)));
    }
}
