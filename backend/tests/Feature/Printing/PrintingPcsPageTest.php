<?php

namespace Tests\Feature\Printing;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Permission;
use App\Models\Printing\PrintDeviceState;
use App\Models\Printing\PrintDeviceSync;
use App\Models\Printing\Printer;
use App\Models\Printing\PrinterAssignment;
use App\Models\Printing\PrintProfile;
use App\Models\Printing\PrintProfileAssignment;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Printing\PrintingSettings;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ForcesMultiTenantMode;
use Tests\TestCase;

/** The PCs behind each number of "PCs by printer sync status": same numbers as the overview, the reason per printer, Turkish, per organization. */
class PrintingPcsPageTest extends TestCase
{
    use ForcesMultiTenantMode;
    use RefreshDatabase;

    private function tenant(string $slug): Tenant
    {
        return Tenant::query()->create(['name' => 'Org '.$slug, 'slug' => $slug, 'status' => 'active']);
    }

    private function user(Tenant $tenant, array $perms = ['printing.view', 'devices.read']): User
    {
        $user = User::query()->create(['name' => 'U', 'email' => Str::lower(Str::random(10)).'@example.com', 'password' => 'password', 'is_active' => true, 'tenant_id' => $tenant->id]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'r'.Str::random(5), 'slug' => 'r-'.Str::lower(Str::random(8))]);
        foreach ($perms as $slug) {
            $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug])->id]);
        }
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    /** One group with a failed PC and a done PC; a printer given to the group. */
    private function filled(Tenant $t, string $suffix = ''): array
    {
        return Tenancy::runForTenant($t, function () use ($suffix) {
            app(PrintingSettings::class)->setEnabled(true);
            $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2'.$suffix]);
            $printer = Printer::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 1'.$suffix, 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/lab1', 'enabled' => true]);
            PrinterAssignment::query()->create(['id' => (string) Str::uuid(), 'printer_id' => $printer->id, 'target_type' => 'group', 'target_id' => $group->id]);
            $pcs = [];
            foreach (['failed' => 'LAB2-PC01', 'applied' => 'LAB2-PC02'] as $status => $host) {
                $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => $host.$suffix, 'os_name' => 'Windows 11', 'agent_version' => '1.13.0', 'status' => 'online', 'last_seen_at' => now()]);
                DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $device->id]);
                PrintDeviceSync::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'dirty' => false, 'status' => $status, 'last_result_at' => now()]);
                PrintDeviceState::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'printer_id' => $printer->id, 'local_name' => 'Lab 1'.$suffix,
                    'status' => $status === 'failed' ? 'failed' : 'installed', 'message' => $status === 'failed' ? 'driver not installed' : null, 'observed_at' => now()]);
                $pcs[$status] = $device;
            }

            return ['group' => $group, 'printer' => $printer, 'pcs' => $pcs];
        });
    }

    public function test_each_number_opens_the_pcs_behind_it_with_the_reason(): void
    {
        $a = $this->tenant('org-a');
        $admin = $this->user($a);
        $this->filled($a);

        $overview = $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk();
        $overview->assertSee(route('admin.printing.pcs', ['status' => 'failed']), false);

        $this->actingAs($admin)->get(route('admin.printing.pcs', ['status' => 'failed']))->assertOk()
            ->assertSee('LAB2-PC01')->assertDontSee('LAB2-PC02')
            ->assertSee('The driver named in DMS is not installed on this PC.', false)
            ->assertSee('<span>Failed</span> <span>(1)</span>', false);
        $this->actingAs($admin)->get(route('admin.printing.pcs', ['status' => 'applied']))->assertOk()
            ->assertSee('LAB2-PC02')->assertDontSee('LAB2-PC01');
        $this->actingAs($admin)->get(route('admin.printing.pcs', ['status' => 'partial']))->assertOk()->assertSee('No PC has this status.');
        $this->actingAs($admin)->get(route('admin.printing.pcs', ['status' => 'bogus']))->assertSessionHasErrors('status');
    }

    public function test_the_list_needs_printing_view_and_stays_in_the_organization(): void
    {
        $a = $this->tenant('org-a');
        $b = $this->tenant('org-b');
        $this->filled($a);
        $this->filled($b, ' of B');

        $this->actingAs($this->user($a, ['devices.read']))->get(route('admin.printing.pcs', ['status' => 'failed']))->assertForbidden();
        $this->actingAs($this->user($a))->get(route('admin.printing.pcs', ['status' => 'failed']))->assertOk()
            ->assertSee('LAB2-PC01')->assertDontSee('LAB2-PC01 of B');
    }

    public function test_a_profile_given_to_a_group_completes_the_assign_step(): void
    {
        $a = $this->tenant('org-a');
        $admin = $this->user($a);
        Tenancy::runForTenant($a, function () {
            $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 9']);
            Printer::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 9', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/lab9', 'enabled' => true]);
            $profile = PrintProfile::query()->create(['id' => (string) Str::uuid(), 'name' => 'Labs', 'priority' => 50, 'enabled' => true, 'default_printer_mode' => 'none', 'papercut_mode' => 'inherit']);
            PrintProfileAssignment::query()->create(['id' => (string) Str::uuid(), 'profile_id' => $profile->id, 'target_type' => 'group', 'target_id' => $group->id]);
        });

        $html = (string) $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-printing-setup-step="assigned" data-done="1"/', $html);
    }

    public function test_the_list_is_fully_turkish(): void
    {
        $a = $this->tenant('org-a');
        $admin = $this->user($a);
        $this->filled($a);
        $localizer = app(\App\Support\UiTextLocalizer::class);
        $missing = [];
        foreach (['failed', 'applied', 'refused', 'idle'] as $status) {
            $url = route('admin.printing.pcs', ['status' => $status]);
            $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
            foreach ($localizer->untranslated($html, 'tr', ['Lab', 'LAB', 'LAB2-PC01', 'LAB2-PC02', 'Org', 'org-a', 'example', 'U']) as $phrase) {
                $missing[$phrase][] = $url;
            }
        }
        $this->assertSame([], $missing);
    }
}
