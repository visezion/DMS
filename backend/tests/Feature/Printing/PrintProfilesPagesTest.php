<?php

namespace Tests\Feature\Printing;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\Permission;
use App\Models\Printing\PrintCapture;
use App\Models\Printing\PrintDeviceState;
use App\Models\Printing\Printer;
use App\Models\Printing\PrintProfile;
use App\Models\Printing\PrintProfileAssignment;
use App\Models\Printing\PrintTicket;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Printing\PrintingSettings;
use App\Services\Printing\PrintTicketXml;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ForcesMultiTenantMode;
use Tests\TestCase;

/** The print profile pages filled with data: fully Turkish, and nothing crosses organizations. */
class PrintProfilesPagesTest extends TestCase
{
    use ForcesMultiTenantMode;
    use RefreshDatabase;

    private const ALL = ['printing.view', 'printing.manage', 'printing.deploy', 'settings.manage', 'devices.read', 'groups.read'];

    private const PSK = 'http://schemas.microsoft.com/windows/2003/08/printing/printschemakeywords';

    private function tenant(string $slug): Tenant
    {
        return Tenant::query()->create(['name' => 'Org '.$slug, 'slug' => $slug, 'status' => 'active']);
    }

    private function user(Tenant $tenant): User
    {
        $user = User::query()->create(['name' => 'U', 'email' => Str::lower(Str::random(10)).'@example.com', 'password' => 'password', 'is_active' => true, 'tenant_id' => $tenant->id]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'r'.Str::random(5), 'slug' => 'r-'.Str::lower(Str::random(8))]);
        foreach (self::ALL as $slug) {
            $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug])->id]);
        }
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    /** A filled organization: a group with a PC, a printer, a capture with trays and a vendor option, a ticket and a profile. */
    private function filled(Tenant $t, string $suffix = ''): array
    {
        return Tenancy::runForTenant($t, function () use ($t, $suffix) {
            app(PrintingSettings::class)->setEnabled(true);
            $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2'.$suffix]);
            $device = Device::query()->create([
                'id' => (string) Str::uuid(), 'hostname' => 'LAB2-PC07'.$suffix, 'os_name' => 'Windows 11', 'agent_version' => '1.13.0', 'status' => 'online', 'last_seen_at' => now(),
                'tags' => ['inventory' => ['printers' => ['printers' => ['Lab 1'.$suffix]]]],
            ]);
            DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $device->id]);
            $printer = Printer::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 1'.$suffix, 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/lab1', 'enabled' => true]);
            $other = Printer::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 3'.$suffix, 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/lab3', 'enabled' => true]);
            $xml = PrintTicketXml::clean('<?xml version="1.0"?><psf:PrintTicket xmlns:psf="http://schemas.microsoft.com/windows/2003/08/printing/printschemaframework" xmlns:psk="'.self::PSK.'" version="1"><psf:Feature name="psk:PageOutputColor"><psf:Option name="psk:Monochrome" /></psf:Feature></psf:PrintTicket>');
            $ticket = PrintTicket::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab settings', 'source' => 'captured', 'xml' => $xml, 'sha256' => hash('sha256', $xml)]);
            $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'print_capture', 'target_type' => 'device', 'target_id' => $device->id, 'payload' => ['printer_name' => 'Lab 1'], 'status' => 'completed', 'priority' => 60]);
            PrintCapture::query()->create([
                'id' => (string) Str::uuid(), 'device_id' => $device->id, 'printer_name' => 'Lab 1'.$suffix, 'job_id' => $job->id, 'status' => 'done', 'driver' => 'Xerox GPD PCL6',
                'capabilities' => [
                    ['ns' => self::PSK, 'name' => 'PageInputBin', 'display' => 'Paper Source', 'options' => [['ns' => self::PSK, 'name' => 'AutoSelect', 'display' => 'Auto Select'], ['ns' => 'http://schemas.example.org/xrx', 'name' => 'Tray1', 'display' => 'Tray 1']]],
                    ['ns' => 'http://schemas.example.org/xrx', 'name' => 'PageXrxHalftone', 'display' => 'Halftone', 'options' => [['ns' => 'http://schemas.example.org/xrx', 'name' => 'Fine', 'display' => 'Fine']]],
                ],
                'current' => ['color' => 'mono'], 'print_ticket_id' => $ticket->id,
            ]);
            $profile = PrintProfile::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab profile'.$suffix, 'priority' => 60, 'enabled' => true, 'default_printer_id' => $printer->id, 'default_printer_mode' => 'set_once', 'papercut_mode' => 'inherit']);
            \App\Models\Printing\PrintProfilePrinter::query()->create(['id' => (string) Str::uuid(), 'profile_id' => $profile->id, 'printer_id' => $printer->id, 'sort' => 0,
                'settings' => ['color' => 'mono', 'duplex' => 'long_edge', 'paper_size' => 'ISOA4', 'pages_per_sheet' => 2, 'collate' => true, 'input_bin' => ['ns' => 'http://schemas.example.org/xrx', 'name' => 'Tray1'],
                    'vendor' => [['feature' => ['ns' => 'http://schemas.example.org/xrx', 'name' => 'PageXrxHalftone'], 'option' => ['ns' => 'http://schemas.example.org/xrx', 'name' => 'Fine']]]],
                'print_ticket_id' => $ticket->id]);
            $loser = PrintProfile::query()->create(['id' => (string) Str::uuid(), 'name' => 'Loser profile'.$suffix, 'priority' => 10, 'enabled' => true, 'default_printer_mode' => 'none', 'papercut_mode' => 'inherit']);
            \App\Models\Printing\PrintProfilePrinter::query()->create(['id' => (string) Str::uuid(), 'profile_id' => $loser->id, 'printer_id' => $printer->id, 'sort' => 0, 'settings' => ['color' => 'color']]);
            foreach ([$profile, $loser] as $p) {
                PrintProfileAssignment::query()->create(['id' => (string) Str::uuid(), 'profile_id' => $p->id, 'target_type' => 'group', 'target_id' => $group->id]);
            }
            PrintDeviceState::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'printer_id' => $printer->id, 'local_name' => 'Lab 1'.$suffix, 'status' => 'installed', 'settings_status' => 'partial', 'settings_message' => 'Not offered by this printer: paper tray.', 'observed_at' => now()]);

            return compact('group', 'device', 'printer', 'other', 'profile', 'loser', 'ticket');
        });
    }

    public function test_the_profile_pages_with_data_are_fully_turkish(): void
    {
        $a = $this->tenant('org-a');
        $admin = $this->user($a);
        $d = $this->filled($a);

        $localizer = app(\App\Support\UiTextLocalizer::class);
        $missing = [];
        foreach ([
            route('admin.printing.profiles.index'), route('admin.printing.profiles.create'),
            route('admin.printing.profiles.show', ['profileId' => $d['profile']->id]), route('admin.printing.profiles.show', ['profileId' => $d['loser']->id]),
            route('admin.groups.show', ['groupId' => $d['group']->id]), route('admin.devices.show', ['deviceId' => $d['device']->id]),
        ] as $url) {
            $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
            foreach ($localizer->untranslated($html, 'tr', ['Lab', 'LAB', 'LAB2-PC07', 'Org', 'org-a', 'CUPS', 'example', 'Super', 'Admin', 'Loser', 'Xerox', 'Tray', 'Fine', 'Halftone', 'Auto Select']) as $phrase) {
                $missing[$phrase][] = $url;
            }
        }
        $this->assertSame([], $missing);
    }

    public function test_the_profile_page_shows_the_conflict_and_the_reports(): void
    {
        $a = $this->tenant('org-a');
        $admin = $this->user($a);
        $d = $this->filled($a);

        $this->actingAs($admin)->get(route('admin.printing.profiles.show', ['profileId' => $d['loser']->id]))->assertOk()
            ->assertSee('wins for')->assertSee('Lab profile');
        $this->actingAs($admin)->get(route('admin.printing.profiles.show', ['profileId' => $d['profile']->id]))->assertOk()
            ->assertSee('Partly applied')->assertSee('Tray 1')->assertSee('Halftone')->assertSee('Lab settings');
    }

    public function test_nothing_crosses_organizations(): void
    {
        $a = $this->tenant('org-a');
        $b = $this->tenant('org-b');
        $adminA = $this->user($a);
        $da = $this->filled($a);
        $db = $this->filled($b, ' of B');

        $this->actingAs($adminA)->get(route('admin.printing.profiles.index'))->assertOk()->assertDontSee('Lab profile of B');
        $this->actingAs($adminA)->get(route('admin.printing.profiles.create'))->assertOk()->assertDontSee('Lab 1 of B')->assertDontSee('LAB2-PC07 of B');
        $this->actingAs($adminA)->get(route('admin.printing.profiles.show', ['profileId' => $db['profile']->id]))->assertNotFound();
        $this->actingAs($adminA)->post(route('admin.printing.profiles.update', ['profileId' => $db['profile']->id]), ['name' => 'Hacked'])->assertNotFound();
        $this->actingAs($adminA)->post(route('admin.printing.profiles.delete', ['profileId' => $db['profile']->id]))->assertNotFound();
        $this->actingAs($adminA)->get(route('admin.printing.profiles.export', ['profileId' => $db['profile']->id]))->assertNotFound();
        $this->actingAs($adminA)->post(route('admin.printing.profiles.assign', ['profileId' => $da['profile']->id]), ['target_type' => 'group', 'target_id' => $db['group']->id])->assertSessionHasErrors('target_id');
        $this->actingAs($adminA)->post(route('admin.printing.profiles.assign', ['profileId' => $da['profile']->id]), ['target_type' => 'device', 'target_id' => $db['device']->id])->assertSessionHasErrors('target_id');
        $this->actingAs($adminA)->post(route('admin.printing.profiles.store'), [
            'name' => 'Steal', 'printers' => [$db['printer']->id => ['include' => '1']], 'default_printer_mode' => 'none', 'papercut_mode' => 'inherit',
        ])->assertSessionHasErrors();
        $this->actingAs($adminA)->post(route('admin.printing.profiles.store'), [
            'name' => 'Steal ticket', 'printers' => [$da['printer']->id => ['include' => '1', 'print_ticket_id' => $db['ticket']->id]], 'default_printer_mode' => 'none', 'papercut_mode' => 'inherit',
        ])->assertSessionHasErrors();
        $this->actingAs($adminA)->post(route('admin.printing.profiles.capture'), ['device_id' => $db['device']->id, 'printer_name' => 'Lab 1'])->assertSessionHasErrors();
        $this->assertSame(1, Tenancy::runForTenant($b, fn () => PrintCapture::query()->count()));
        $this->assertSame(2, Tenancy::runForTenant($a, fn () => PrintProfile::query()->count()));
        $this->assertSame(2, Tenancy::runForTenant($b, fn () => PrintProfileAssignment::query()->count()));
    }
}
