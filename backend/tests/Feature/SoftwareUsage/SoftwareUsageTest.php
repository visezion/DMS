<?php

namespace Tests\Feature\SoftwareUsage;

use App\Models\Device;
use App\Models\SoftwareUsage\LicensedProgram;
use App\Models\SoftwareUsage\SoftwareUsageDaily;
use App\Models\User;
use App\Services\SoftwareUsage\SoftwareUsageReport;
use App\Services\SoftwareUsage\SoftwareUsageSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\SignsDeviceRequests;
use Tests\TestCase;

/** Software usage: the device endpoint, the pages and their numbers, permissions, CSV, retention and Turkish text. */
class SoftwareUsageTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;
    use SignsDeviceRequests;

    private function day(int $ago = 0): string
    {
        return now()->utc()->subDays($ago)->toDateString();
    }

    /** @param list<array<string,mixed>> $programs */
    private function report(Device $device, array $programs, ?string $day = null): array
    {
        return ['schema' => 'dms.usage.v1', 'reports' => [['day' => $day ?? $this->day(), 'programs' => $programs]]];
    }

    private function program(string $exe = 'stats.exe', int $minutes = 42, int $launches = 3, ?string $path = null): array
    {
        return ['exe' => $exe, 'path' => $path ?? 'C:\\Program Files\\IBM\\SPSS\\Statistics\\21\\'.$exe, 'product' => 'IBM SPSS Statistics', 'publisher' => 'IBM Corp.', 'minutes' => $minutes, 'launches' => $launches];
    }

    private function send(Device $device, array $body)
    {
        return $this->postJson('/api/v1/device/usage-report', $body, ['X-DMS-Device-Id' => $device->id]);
    }

    private function row(Device $device, string $day, string $exe = 'stats.exe', int $minutes = 60, int $launches = 1, ?string $path = null, ?string $product = 'IBM SPSS Statistics'): SoftwareUsageDaily
    {
        $path ??= 'C:\\Program Files\\IBM\\SPSS\\'.$exe;

        return SoftwareUsageDaily::query()->create(['device_id' => $device->id, 'day' => $day, 'exe' => $exe, 'path' => $path, 'path_key' => SoftwareUsageDaily::pathKey($path),
            'product' => $product, 'publisher' => 'IBM Corp.', 'minutes' => $minutes, 'launches' => $launches]);
    }

    private function inventory(Device $device, array $names): void
    {
        $device->update(['tags' => ['inventory' => ['installed_software' => array_map(fn ($n) => ['name' => $n, 'publisher' => 'x', 'version' => '1'], $names)]]]);
    }

    private function licensed(array $over = []): LicensedProgram
    {
        return LicensedProgram::query()->create($over + ['name' => 'SPSS', 'match_exe' => ['stats.exe'], 'match_name_contains' => 'SPSS Statistics', 'seats_owned' => 5, 'cost_per_seat' => 100]);
    }

    // ---------------------------------------------------------------- the device endpoint

    public function test_the_endpoint_needs_a_known_device(): void
    {
        $this->postJson('/api/v1/device/usage-report', $this->report($this->makeDevice(), [$this->program()]))->assertStatus(401);
        $this->postJson('/api/v1/device/usage-report', $this->report($this->makeDevice(), [$this->program()]), ['X-DMS-Device-Id' => (string) Str::uuid()])->assertStatus(401);
        $this->assertSame(0, SoftwareUsageDaily::query()->count());
    }

    public function test_a_device_with_a_signing_key_must_sign_and_cannot_report_for_another_device(): void
    {
        $a = $this->makeDevice();
        $b = $this->makeDevice();
        $key = $this->newRequestSigningKeypair();
        \App\Models\DeviceIdentity::query()->create([
            'device_id' => $a->id, 'identity_type' => 'request_signing_ed25519', 'public_key_pem' => $key[0],
            'valid_from' => now()->subDay(), 'valid_to' => now()->addYear(), 'revoked' => false,
        ]);

        // Unsigned: refused. Signed as A: accepted. Signed as A but naming B in the body: refused.
        $this->send($a, $this->report($a, [$this->program()]))->assertStatus(401);
        $this->signedDevicePost('/api/v1/device/usage-report', $this->report($a, [$this->program()]), $a->id, $key[1])->assertOk()->assertJson(['accepted' => 1]);
        $this->signedDevicePost('/api/v1/device/usage-report', $this->report($a, [$this->program()]) + ['device_id' => $b->id], $a->id, $key[1])->assertStatus(401);
        $this->assertSame([$a->id], SoftwareUsageDaily::query()->pluck('device_id')->unique()->values()->all());
    }

    public function test_a_report_is_stored_and_a_later_report_replaces_the_totals(): void
    {
        $pc = $this->makeDevice();
        $this->send($pc, $this->report($pc, [$this->program('stats.exe', 42, 3), $this->program('matlab.exe', 5, 1, 'C:\\MATLAB\\bin\\matlab.exe')]))
            ->assertOk()->assertExactJson(['accepted' => 2]);
        $this->assertSame(2, SoftwareUsageDaily::query()->count());

        // Cumulative totals: the same path (other letter case) replaces the row, a smaller number is also taken as is.
        $again = $this->program('Stats.exe', 90, 4, 'c:\\program files\\ibm\\spss\\statistics\\21\\STATS.EXE');
        $this->send($pc, $this->report($pc, [$again]))->assertOk()->assertJson(['accepted' => 1]);
        $this->assertSame(2, SoftwareUsageDaily::query()->count());
        $row = SoftwareUsageDaily::query()->where('exe', 'Stats.exe')->sole();
        $this->assertSame(90, $row->minutes);
        $this->assertSame(4, $row->launches);
        $this->assertSame(hash('sha256', mb_strtolower($again['path'])), $row->path_key);
        $this->assertSame('c:\\program files\\ibm\\spss\\statistics\\21\\STATS.EXE', $row->path);

        // Another day and another PC are separate rows.
        $this->send($pc, $this->report($pc, [$this->program()], $this->day(1)))->assertOk();
        $other = $this->makeDevice();
        $this->send($other, $this->report($other, [$this->program()]))->assertOk();
        $this->assertSame(4, SoftwareUsageDaily::query()->count());
    }

    public function test_a_report_that_races_with_another_for_the_same_pc_and_day_does_not_fail(): void
    {
        $pc = $this->makeDevice();
        $day = $this->day();
        $program = $this->program('stats.exe', 10, 1, 'C:\Race\stats.exe');
        $raced = false;
        // Another report lands between "look for the row" and "write the row": the unique key must not turn that into a 500.
        DB::listen(function ($q) use (&$raced, $pc, $day, $program): void {
            if (! $raced && str_contains(strtolower($q->sql), 'software_usage_daily') && str_starts_with(strtolower(ltrim($q->sql)), 'select')) {
                $raced = true;
                DB::table('software_usage_daily')->insertOrIgnore(['id' => (string) Str::uuid(), 'tenant_id' => $pc->tenant_id, 'device_id' => $pc->id, 'day' => $day, 'exe' => 'stats.exe',
                    'path' => $program['path'], 'path_key' => SoftwareUsageDaily::pathKey($program['path']), 'minutes' => 5, 'launches' => 1]);
            }
        });

        $this->send($pc, $this->report($pc, [$program]))->assertOk()->assertJson(['accepted' => 1]);

        $this->assertSame(1, SoftwareUsageDaily::query()->count());
        $this->assertSame(10, SoftwareUsageDaily::query()->sole()->minutes);
    }

    public function test_the_installed_names_are_cached_per_organization_for_ten_minutes(): void
    {
        $pc = $this->makeDevice();
        $this->inventory($pc, ['IBM SPSS Statistics 21']);
        $report = app(SoftwareUsageReport::class);
        $this->assertCount(1, $report->inventoryNames());
        $this->inventory($pc, ['IBM SPSS Statistics 21', 'MATLAB']);
        $this->assertSame(['ibm spss statistics 21'], $report->inventoryNames()[(string) $pc->id], 'served from the cache');
        $this->travel(11)->minutes();
        $this->assertCount(2, $report->inventoryNames()[(string) $pc->id]);
    }

    public function test_several_days_in_one_request_and_the_edges_of_the_day_window(): void
    {
        $pc = $this->makeDevice();
        $reports = [];
        foreach ([30, 5, 0, -1] as $ago) {
            $reports[] = ['day' => $this->day($ago), 'programs' => [$this->program()]];
        }
        $this->send($pc, ['schema' => 'dms.usage.v1', 'reports' => $reports])->assertOk()->assertJson(['accepted' => 4]);
        $this->assertSame(4, SoftwareUsageDaily::query()->count());
    }

    public function test_invalid_reports_are_refused_whole_and_nothing_is_stored(): void
    {
        $pc = $this->makeDevice();
        $ok = $this->program();
        $tooMany = array_fill(0, 301, $ok);
        $eightDays = array_map(fn ($i) => ['day' => $this->day($i), 'programs' => [$ok]], range(0, 7));
        $cases = [
            'no reports' => ['schema' => 'dms.usage.v1'],
            'empty reports' => ['schema' => 'dms.usage.v1', 'reports' => []],
            'reports not a list' => ['schema' => 'dms.usage.v1', 'reports' => 'garbage'],
            'wrong schema' => ['schema' => 'other', 'reports' => [['day' => $this->day(), 'programs' => [$ok]]]],
            'more than 7 reports' => ['schema' => 'dms.usage.v1', 'reports' => $eightDays],
            'more than 300 programs' => $this->report($pc, $tooMany),
            'day too old' => $this->report($pc, [$ok], $this->day(31)),
            'day too far ahead' => $this->report($pc, [$ok], $this->day(-2)),
            'day not a date' => $this->report($pc, [$ok], 'yesterday'),
            'minutes over a day' => $this->report($pc, [['minutes' => 1441] + $ok]),
            'negative minutes' => $this->report($pc, [['minutes' => -1] + $ok]),
            'text minutes' => $this->report($pc, [['minutes' => 'lots'] + $ok]),
            'launches too many' => $this->report($pc, [['launches' => 100001] + $ok]),
            'no path' => $this->report($pc, [['path' => null] + $ok]),
            'path too long' => $this->report($pc, [['path' => str_repeat('a', 401)] + $ok]),
            'exe too long' => $this->report($pc, [['exe' => str_repeat('a', 201)] + $ok]),
            'product too long' => $this->report($pc, [['product' => str_repeat('a', 201)] + $ok]),
            'program is text' => $this->report($pc, ['stats.exe']),
        ];
        foreach ($cases as $label => $body) {
            $this->send($pc, $body)->assertStatus(422, $label);
        }
        // One bad report among good ones refuses the batch.
        $this->send($pc, ['schema' => 'dms.usage.v1', 'reports' => [['day' => $this->day(), 'programs' => [$ok]], ['day' => $this->day(40), 'programs' => [$ok]]]])->assertStatus(422);
        $this->assertSame(0, SoftwareUsageDaily::query()->count());

        // The upper bounds themselves are fine.
        $this->send($pc, $this->report($pc, [['minutes' => 1440, 'launches' => 100000] + $ok]))->assertOk();
        $this->send($pc, $this->report($pc, array_fill(0, 300, $ok)))->assertOk()->assertJson(['accepted' => 1]);
    }

    public function test_control_characters_are_removed_and_a_missing_launch_count_is_zero(): void
    {
        $pc = $this->makeDevice();
        $this->send($pc, $this->report($pc, [['exe' => "sta\x00ts.exe", 'path' => "C:\\Apps\\sta\x07ts.exe", 'product' => "IBM\nSPSS", 'minutes' => 3]]))->assertOk();
        $row = SoftwareUsageDaily::query()->sole();
        $this->assertSame('stats.exe', $row->exe);
        $this->assertSame('C:\\Apps\\stats.exe', $row->path);
        $this->assertSame('IBMSPSS', $row->product);
        $this->assertNull($row->publisher);
        $this->assertSame(0, $row->launches);
    }

    public function test_rows_belong_to_the_devices_organization(): void
    {
        $tenantA = \App\Models\Tenant::query()->create(['name' => 'Org A', 'slug' => 'org-a', 'status' => 'active']);
        $tenantB = \App\Models\Tenant::query()->create(['name' => 'Org B', 'slug' => 'org-b', 'status' => 'active']);
        $make = fn ($tenant, $host) => \App\Support\Tenancy::runForTenant($tenant, fn () => Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => $host, 'os_name' => 'Windows 11', 'agent_version' => '1.14.0', 'status' => 'online', 'tags' => [],
        ]));
        $a = $make($tenantA, 'a-pc');
        $b = $make($tenantB, 'b-pc');
        config(['dms.standalone_mode' => false]);

        $this->send($a, $this->report($a, [$this->program()]))->assertOk();
        $this->send($b, $this->report($b, [$this->program('matlab.exe', 5, 1, 'C:\\m\\matlab.exe')]))->assertOk();

        $rows = \App\Support\Tenancy::runAsPlatform(fn () => DB::table('software_usage_daily')->orderBy('exe')->get(['tenant_id', 'device_id', 'exe']));
        $this->assertSame([[$tenantB->id, $b->id, 'matlab.exe'], [$tenantA->id, $a->id, 'stats.exe']], $rows->map(fn ($r) => [$r->tenant_id, $r->device_id, $r->exe])->all());
        // Each organization reads only its own rows.
        $this->assertSame(['stats.exe'], \App\Support\Tenancy::runForTenant($tenantA, fn () => SoftwareUsageDaily::query()->pluck('exe')->all()));
        $this->assertSame(['matlab.exe'], \App\Support\Tenancy::runForTenant($tenantB, fn () => SoftwareUsageDaily::query()->pluck('exe')->all()));
        // A's device cannot write a row under B's device id.
        $this->postJson('/api/v1/device/usage-report', $this->report($a, [$this->program()]) + ['device_id' => $b->id], ['X-DMS-Device-Id' => $a->id])->assertStatus(401);
    }

    // ---------------------------------------------------------------- the numbers

    /** Five PCs; SPSS installed on D1 D2 D3 D5; D1 and D2 used it; D3 and D4 report other programs; D5 does not report at all. */
    private function fixture(): array
    {
        $d = [];
        foreach (['D1', 'D2', 'D3', 'D4', 'D5'] as $name) {
            $d[$name] = $this->makeDevice(['hostname' => $name.'-LAB']);
        }
        foreach (['D1', 'D2', 'D3', 'D5'] as $name) {
            $this->inventory($d[$name], ['Google Chrome', 'IBM SPSS Statistics 21']);
        }
        $this->row($d['D1'], $this->day(1), 'stats.exe', 60, 2);
        $this->row($d['D2'], $this->day(1), 'STATS.EXE', 30, 1, 'D:\\Apps\\SPSS\\STATS.EXE');
        $this->row($d['D2'], $this->day(2), 'stats.exe', 90, 1);
        $this->row($d['D3'], $this->day(1), 'chrome.exe', 200, 5, 'C:\\Chrome\\chrome.exe', 'Google Chrome');
        $this->row($d['D4'], $this->day(1), 'chrome.exe', 100, 2, 'C:\\Chrome\\chrome.exe', 'Google Chrome');
        // Long ago: only the 365 day period sees it.
        $this->row($d['D1'], $this->day(100), 'stats.exe', 120, 1, 'C:\\Old\\stats.exe');

        return $d;
    }

    public function test_the_page_numbers_for_seats_peak_and_installed_but_unused(): void
    {
        $d = $this->fixture();
        $program = $this->licensed();
        $this->actingAs($this->makeSuperAdmin());

        $s = app(SoftwareUsageReport::class)->summaries(30);
        $row = $s['rows'][0];
        $this->assertSame(['enrolled' => 5, 'reporting' => 4], array_intersect_key($s['coverage'], ['enrolled' => 1, 'reporting' => 1]));
        $this->assertSame(2, $row['used_pcs']);
        $this->assertSame(3.0, $row['total_hours']);
        $this->assertSame(2, $row['peak_pcs']);
        $this->assertSame(4, $row['installed_pcs']);
        $this->assertSame(1, $row['unused_installed_pcs']); // D3; D5 has it but does not report, so it is not "unused"
        $this->assertSame(3, $row['suggested_seats']); // ceil(2 * 5 / 4)
        $this->assertSame(2, $row['spare_seats']);
        $this->assertSame(200.0, $row['possible_saving']);

        $html = $this->get(route('admin.software-usage.index'))->assertOk()->assertSee('data-program="'.$program->id.'"', false)->getContent();
        foreach (['seats' => '5', 'installed' => '4', 'used' => '2', 'hours' => '3.0', 'peak' => '2', 'unused' => '1', 'suggested' => '3', 'saving' => '200.00'] as $col => $value) {
            $this->assertMatchesRegularExpression('/data-col="'.$col.'">\s*(<strong[^>]*>|<span[^>]*>)\s*'.preg_quote($value, '/').'\s*</', $html, $col);
        }
        $this->assertStringContainsString('data-coverage', $html);

        // The period decides what counts: 365 days adds the old use of D1 on another path.
        $long = app(SoftwareUsageReport::class)->summaries(365)['rows'][0];
        $this->assertSame(2, $long['used_pcs']);
        $this->assertSame(5.0, $long['total_hours']);
        $this->assertSame(2, $long['peak_pcs']);
        $this->assertSame(['D3-LAB'], collect($this->get(route('admin.software-usage.show', ['programId' => $program->id]))->assertOk()->assertSee('data-unused-pc', false)->original->getData()['hosts'])->only($d['D3']->id)->values()->all());
    }

    public function test_unknown_is_shown_when_installations_cannot_be_matched(): void
    {
        $d = $this->fixture();
        $this->licensed(['name' => 'No name', 'match_name_contains' => null]);
        $this->actingAs($this->makeSuperAdmin());
        $row = app(SoftwareUsageReport::class)->summaries(30)['rows'][0];
        $this->assertNull($row['installed_pcs']);
        $this->assertNull($row['unused_installed_pcs']);
        $this->assertSame(2, $row['used_pcs']);
        $html = $this->get(route('admin.software-usage.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-col="installed">\s*<span[^>]*>Unknown</', $html);
        $this->get(route('admin.software-usage.show', ['programId' => LicensedProgram::query()->sole()->id]))->assertOk()->assertSee('data-unused-unknown', false);

        // No PC has an inventory: unknown as well, even with a name.
        foreach ($d as $device) {
            $device->update(['tags' => []]);
        }
        LicensedProgram::query()->update(['match_name_contains' => 'SPSS']);
        \Illuminate\Support\Facades\Cache::flush(); // the installed names are cached for ten minutes
        $this->assertNull(app(SoftwareUsageReport::class)->summaries(30)['rows'][0]['installed_pcs']);
    }

    public function test_nobody_reporting_gives_no_seat_suggestion_and_a_path_text_narrows_the_match(): void
    {
        $this->makeDevice();
        $this->licensed();
        $row = app(SoftwareUsageReport::class)->summaries(30)['rows'][0];
        $this->assertSame(0, $row['used_pcs']);
        $this->assertNull($row['suggested_seats']);
        $this->assertNull($row['possible_saving']);

        $pc = $this->makeDevice();
        $this->row($pc, $this->day(), 'stats.exe', 60, 1, 'C:\\Program Files\\IBM\\SPSS\\stats.exe');
        $this->row($pc, $this->day(), 'stats.exe', 60, 1, 'C:\\Tools\\Other\\stats.exe');
        LicensedProgram::query()->update(['match_path_contains' => 'ibm\\spss']);
        $row = app(SoftwareUsageReport::class)->summaries(30)['rows'][0];
        $this->assertSame(1.0, $row['total_hours']);
        $this->assertSame(1, $row['used_pcs']);
        // Fully covered (every PC reports): no scaling, the peak is the suggestion.
        $this->makeDevice()->delete();
        $this->assertSame(2, app(SoftwareUsageReport::class)->suggestedSeats(2, ['enrolled' => 3, 'reporting' => 3]));
        $this->assertSame(5, app(SoftwareUsageReport::class)->suggestedSeats(2, ['enrolled' => 10, 'reporting' => 4]));
        $this->assertSame(3, app(SoftwareUsageReport::class)->suggestedSeats(3, ['enrolled' => 3, 'reporting' => 1]));
    }

    public function test_all_programs_tab_lists_top_programs_and_prefills_the_form(): void
    {
        $this->fixture();
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->get(route('admin.software-usage.all'))->assertOk()->getContent();
        $this->assertLessThan(strpos($html, 'data-exe="stats.exe"'), strpos($html, 'data-exe="chrome.exe"'), 'most hours first');
        $this->assertStringContainsString('Track as a licensed program', $html);
        $this->assertStringContainsString(e(route('admin.software-usage.create', ['exe' => 'chrome.exe', 'name' => 'Google Chrome'])), $html);
        $this->get(route('admin.software-usage.all', ['q' => 'spss']))->assertOk()->assertSee('data-exe="stats.exe"', false)->assertDontSee('data-exe="chrome.exe"', false);
        $this->get(route('admin.software-usage.all', ['q' => 'zzzz']))->assertOk()->assertSee('data-no-match', false);

        $this->licensed(['name' => 'Chrome', 'match_exe' => ['chrome.exe']]);
        $this->get(route('admin.software-usage.all'))->assertOk()->assertSee('Tracked as', false);

        $this->get(route('admin.software-usage.create', ['exe' => 'stats.exe', 'name' => 'IBM SPSS Statistics']))->assertOk()
            ->assertSee('value="IBM SPSS Statistics"', false)->assertSee('value="stats.exe"', false);
    }

    public function test_the_device_page_lists_the_ten_programs_used_most_here(): void
    {
        $pc = $this->makeDevice();
        for ($i = 1; $i <= 12; $i++) {
            $this->row($pc, $this->day(1), "prog{$i}.exe", $i * 10, 1, "C:\\P\\prog{$i}.exe", "Product {$i}");
        }
        $this->row($pc, $this->day(45), 'ancient.exe', 1000, 1, 'C:\\P\\ancient.exe', 'Ancient');
        $html = $this->actingAs($this->makeSuperAdmin())->get(route('admin.devices.show', ['deviceId' => $pc->id]))->assertOk()->getContent();
        $this->assertStringContainsString('data-device-software-usage', $html);
        $this->assertStringContainsString('Product 12', $html);
        $this->assertStringContainsString('Product 3<', $html);
        $this->assertStringNotContainsString('Product 2<', $html);
        $this->assertStringNotContainsString('Ancient', $html);

        $limited = $this->makeUser(['devices.read']);
        $this->actingAs($limited)->get(route('admin.devices.show', ['deviceId' => $pc->id]))->assertOk()->assertDontSee('data-device-software-usage', false);
    }

    // ---------------------------------------------------------------- permissions and the form

    public function test_every_page_needs_its_permission(): void
    {
        $program = $this->licensed();
        $none = $this->makeUser(['devices.read']);
        $view = $this->makeUser(['software_usage.view']);
        $manage = $this->makeUser(['software_usage.manage']);
        $pid = ['programId' => $program->id];
        $reads = [route('admin.software-usage.index'), route('admin.software-usage.all'), route('admin.software-usage.show', $pid), route('admin.software-usage.export')];
        $writes = [route('admin.software-usage.create'), route('admin.software-usage.edit', $pid)];
        $posts = [[route('admin.software-usage.store'), ['name' => 'X', 'match_exe' => 'x.exe']], [route('admin.software-usage.update', $pid), ['name' => 'X', 'match_exe' => 'x.exe']],
            [route('admin.software-usage.delete', $pid), []], [route('admin.software-usage.settings'), ['currency' => 'EUR']]];

        foreach ([...$reads, ...$writes] as $url) {
            $this->actingAs($none)->get($url)->assertForbidden();
        }
        foreach ($posts as [$url, $data]) {
            $this->actingAs($none)->post($url, $data)->assertForbidden();
            $this->actingAs($view)->post($url, $data)->assertForbidden();
        }
        foreach ($reads as $url) {
            $this->actingAs($view)->get($url)->assertOk();
            $this->actingAs($manage)->get($url)->assertForbidden();
        }
        foreach ($writes as $url) {
            $this->actingAs($view)->get($url)->assertForbidden();
            $this->actingAs($manage)->get($url)->assertOk();
        }
        // A viewer sees no buttons to change anything.
        $html = $this->actingAs($view)->get(route('admin.software-usage.index'))->getContent();
        $this->assertStringNotContainsString(route('admin.software-usage.create'), $html);
        $this->assertSame(1, LicensedProgram::query()->count());
        $this->get('/logout');
    }

    public function test_adding_changing_and_deleting_a_licensed_program(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin);
        $this->post(route('admin.software-usage.store'), [
            'name' => 'MATLAB', 'match_exe' => 'MATLAB.exe, C:\\Program Files\\MATLAB\\bin\\matlab.exe; Simulink.exe', 'match_path_contains' => 'MATLAB',
            'match_name_contains' => 'MATLAB R2024', 'seats_owned' => '30', 'cost_per_seat' => '119.50', 'notes' => 'Campus licence',
        ])->assertRedirect();
        $p = LicensedProgram::query()->sole();
        $this->assertSame(['MATLAB.exe', 'Simulink.exe'], $p->match_exe);
        $this->assertSame(30, $p->seats_owned);
        $this->assertSame('119.50', $p->cost_per_seat);
        $this->assertSame($admin->id, (int) $p->created_by);
        $this->assertSame(['matlab.exe', 'simulink.exe'], $p->exeNames());

        $this->post(route('admin.software-usage.update', ['programId' => $p->id]), ['name' => 'MATLAB Campus', 'match_exe' => 'matlab.exe', 'seats_owned' => '', 'cost_per_seat' => ''])->assertRedirect();
        $p->refresh();
        $this->assertSame('MATLAB Campus', $p->name);
        $this->assertNull($p->seats_owned);
        $this->assertNull($p->cost_per_seat);
        $this->assertNull($p->match_path_contains);

        $this->post(route('admin.software-usage.delete', ['programId' => $p->id]))->assertRedirect(route('admin.software-usage.index'));
        $this->assertSame(0, LicensedProgram::query()->count());
    }

    public function test_the_form_refuses_bad_input(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->licensed(['name' => 'SPSS']);
        $bad = [
            'no name' => ['match_exe' => 'a.exe'],
            'no exe' => ['name' => 'A'],
            'only separators' => ['name' => 'A', 'match_exe' => ' , ; '],
            'duplicate name' => ['name' => 'SPSS', 'match_exe' => 'a.exe'],
            'negative seats' => ['name' => 'A', 'match_exe' => 'a.exe', 'seats_owned' => '-1'],
            'text seats' => ['name' => 'A', 'match_exe' => 'a.exe', 'seats_owned' => 'many'],
            'negative cost' => ['name' => 'A', 'match_exe' => 'a.exe', 'cost_per_seat' => '-5'],
            'long name' => ['name' => str_repeat('a', 121), 'match_exe' => 'a.exe'],
        ];
        foreach ($bad as $label => $data) {
            $this->post(route('admin.software-usage.store'), $data)->assertSessionHasErrors(null, null, $label);
        }
        $this->assertSame(1, LicensedProgram::query()->count());
    }

    public function test_the_currency_label_is_free_text_and_shown_with_costs(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->assertSame('', app(SoftwareUsageSettings::class)->currency());
        $this->post(route('admin.software-usage.settings'), ['currency' => ' ZZ$ '])->assertRedirect();
        $this->assertSame('ZZ$', app(SoftwareUsageSettings::class)->currency());
        $this->assertStringContainsString('value="ZZ$"', $this->get(route('admin.software-usage.index'))->getContent());

        $pc = $this->makeDevice();
        $this->licensed();
        $this->row($pc, $this->day(), 'stats.exe');
        $this->assertStringContainsString('400.00 ZZ$', $this->get(route('admin.software-usage.index'))->getContent());
        $this->post(route('admin.software-usage.settings'), ['currency' => ''])->assertRedirect();
        $this->assertSame('', app(SoftwareUsageSettings::class)->currency());
    }

    // ---------------------------------------------------------------- CSV and retention

    public function test_the_csv_export_has_one_row_per_licensed_program_and_is_formula_safe(): void
    {
        $this->fixture();
        $this->licensed();
        $this->licensed(['name' => '=cmd|calc', 'match_exe' => ['zzz.exe'], 'match_name_contains' => null, 'seats_owned' => null, 'cost_per_seat' => null]);
        $this->actingAs($this->makeSuperAdmin());
        app(SoftwareUsageSettings::class)->setCurrency('EUR');

        $response = $this->get(route('admin.software-usage.export'))->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $csv = $response->streamedContent();
        $lines = array_values(array_filter(preg_split('/\r?\n/', ltrim($csv, "\xEF\xBB\xBF"))));
        $this->assertCount(3, $lines);
        $this->assertStringStartsWith('program,period_days,seats_owned,installed_pcs,used_pcs,total_hours', $lines[0]);
        $this->assertSame(['SPSS', '30', '5', '4', '2', '3', '2', '1', '3', '2', '100.00', '200', 'EUR'], str_getcsv($lines[2]));
        $this->assertSame("'=cmd|calc", str_getcsv($lines[1])[0]);
        $this->assertSame('unknown', str_getcsv($lines[1])[3]);
    }

    public function test_the_prune_command_keeps_400_days(): void
    {
        $pc = $this->makeDevice();
        $this->row($pc, $this->day(401), 'old.exe', 5, 1, 'C:\\old.exe');
        $this->row($pc, $this->day(399), 'keep.exe', 5, 1, 'C:\\keep.exe');
        $this->row($pc, $this->day(), 'today.exe', 5, 1, 'C:\\today.exe');
        $this->artisan('dms:software-usage:prune')->assertSuccessful();
        $this->assertSame(['keep.exe', 'today.exe'], SoftwareUsageDaily::query()->orderBy('exe')->pluck('exe')->all());

        $this->artisan('dms:software-usage:prune', ['--days' => 10])->assertSuccessful();
        $this->assertSame(['today.exe'], SoftwareUsageDaily::query()->pluck('exe')->all());
        $scheduled = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->contains(fn ($e) => str_contains((string) $e->command, 'dms:software-usage:prune'));
        $this->assertTrue($scheduled);
    }

    // ---------------------------------------------------------------- Turkish

    public function test_every_page_state_is_fully_translated_into_turkish(): void
    {
        $localizer = app(\App\Support\UiTextLocalizer::class);
        $admin = $this->makeSuperAdmin();
        $check = function (string $url) use ($localizer, $admin): array {
            $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();

            return $localizer->untranslated($html, 'tr', []);
        };
        $missing = [];
        $pages = fn (?LicensedProgram $p, ?Device $pc) => array_filter([
            route('admin.software-usage.index'), route('admin.software-usage.all'), route('admin.software-usage.all', ['q' => 'zzzz']), route('admin.software-usage.create'),
            route('admin.software-usage.index', ['days' => 365]),
            $p ? route('admin.software-usage.show', ['programId' => $p->id]) : null, $p ? route('admin.software-usage.edit', ['programId' => $p->id]) : null,
        ]);

        $panel = fn (Device $pc): array => $localizer->untranslated((string) view('admin.software-usage.partials.device-panel', ['device' => $pc])->render(), 'tr', []);
        // Empty: no data, no programs.
        $empty = $this->makeDevice();
        foreach ($pages(null, $empty) as $url) {
            $missing[$url] = $check($url);
        }
        $missing['panel-empty'] = $panel($empty);

        // Filled: partial coverage, a saving, unused PCs, a program that is already tracked.
        $d = $this->fixture();
        $program = $this->licensed();
        $this->licensed(['name' => 'Chrome', 'match_exe' => ['chrome.exe'], 'match_name_contains' => null, 'seats_owned' => null, 'cost_per_seat' => null]);
        app(SoftwareUsageSettings::class)->setCurrency('EUR');
        foreach ($pages($program, $d['D1']) as $url) {
            $missing[$url.'#filled'] = $check($url);
        }
        $missing['panel-filled'] = $panel($d['D1']);
        $this->assertSame([], array_filter($missing), 'Missing Turkish text: '.json_encode(array_filter($missing), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $html = (string) $this->actingAs($admin)->withSession(['locale' => 'tr'])->get(route('admin.software-usage.index'))->getContent();
        $this->assertStringContainsString('Yazılım kullanımı', $html);
    }

    public function test_the_help_texts_and_navigation_are_registered(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        foreach (['index', 'all', 'show', 'create', 'edit'] as $name) {
            $this->assertArrayHasKey('admin.software-usage.'.$name, \App\Support\PageHelp::catalog());
        }
        $this->get(route('admin.software-usage.index'))->assertOk()->assertSee(route('admin.software-usage.index'), false);
        $this->assertNotNull(User::query()->first());
    }
}
