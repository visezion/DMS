<?php

namespace Tests\Feature\Printing;

use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Permission;
use App\Models\Printing\Printer;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ForcesMultiTenantMode;
use Tests\TestCase;

/** The Printing pages: render for an admin, 403 without the permission, and nothing crosses organizations. */
class PrintingPagesTest extends TestCase
{
    use ForcesMultiTenantMode;
    use RefreshDatabase;

    private const ALL = ['printing.view', 'printing.manage', 'printing.deploy', 'settings.manage', 'devices.read', 'groups.read'];

    private function user(?Tenant $tenant, array $permissions): User
    {
        $user = User::query()->create(['name' => 'U', 'email' => Str::lower(Str::random(10)).'@example.com', 'password' => 'password', 'is_active' => true, 'tenant_id' => $tenant?->id]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $tenant?->id, 'name' => 'r'.Str::random(5), 'slug' => 'r-'.Str::lower(Str::random(8))]);
        foreach ($permissions as $slug) {
            $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug])->id]);
        }
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    private function tenant(string $slug): Tenant
    {
        return Tenant::query()->create(['name' => 'Org '.$slug, 'slug' => $slug, 'status' => 'active']);
    }

    private function cups(Tenant $t, array $secrets = []): ConnectorInstance
    {
        return Tenancy::runForTenant($t, fn () => ConnectorInstance::query()->create([
            'id' => (string) Str::uuid(), 'connector' => 'cups', 'name' => 'Lab CUPS '.$t->slug, 'enabled' => true,
            'config' => ['host' => 'print.example.org', 'ipp_port' => 631, 'use_tls' => true], 'secrets' => $secrets,
        ]));
    }

    private function printer(Tenant $t, string $name = 'Lab 1'): Printer
    {
        return Tenancy::runForTenant($t, fn () => Printer::query()->create(['id' => (string) Str::uuid(), 'name' => $name, 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/lab1', 'enabled' => true]));
    }

    public function test_every_page_renders_for_an_admin_and_is_forbidden_without_permission(): void
    {
        $a = $this->tenant('org-a');
        $this->cups($a, ['ssh_private_key' => 'SECRETKEYVALUE-123']);
        $printer = $this->printer($a);
        $admin = $this->user($a, self::ALL);
        $nobody = $this->user($a, []);
        $viewer = $this->user($a, ['printing.view']);

        $pages = [
            route('admin.printing.index'), route('admin.printing.servers'), route('admin.printing.settings'), route('admin.printing.printers.index'),
            route('admin.printing.printers.create'), route('admin.printing.printers.edit', ['printerId' => $printer->id]),
        ];
        foreach ($pages as $url) {
            $this->actingAs($admin)->get($url)->assertOk()->assertDontSee('SECRETKEYVALUE');
            $this->actingAs($nobody)->get($url)->assertForbidden();
        }
        $this->actingAs($viewer)->get(route('admin.printing.index'))->assertOk();
        $this->actingAs($viewer)->get(route('admin.printing.printers.create'))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.printing.settings.update'), ['printer_authority' => 'dms'])->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.printing.printers.assign', ['printerId' => $printer->id]), ['target_type' => 'device', 'target_id' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($this->user($a, ['printing.view', 'printing.manage']))->post(route('admin.printing.printers.assign', ['printerId' => $printer->id]), ['target_type' => 'device', 'target_id' => (string) Str::uuid()])->assertForbidden();
    }

    public function test_a_printer_can_be_created_assigned_and_deleted_from_the_pages(): void
    {
        $a = $this->tenant('org-a');
        $admin = $this->user($a, self::ALL);
        $cups = $this->cups($a);
        $group = Tenancy::runForTenant($a, fn () => DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2']));

        $this->actingAs($admin)->post(route('admin.printing.settings.update'), ['enabled' => '1', 'printer_authority' => 'dms'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.printing.printers.store'), ['name' => 'Lab 1', 'kind' => 'ipp', 'connector_instance_id' => $cups->id, 'queue_name' => 'lab1', 'enabled' => '1'])->assertRedirect();
        $printer = Tenancy::runForTenant($a, fn () => Printer::query()->firstOrFail());
        $this->assertSame('ipps://print.example.org:631/printers/lab1', $printer->ipp_url);

        $this->actingAs($admin)->post(route('admin.printing.printers.assign', ['printerId' => $printer->id]), ['target_type' => 'group', 'target_id' => $group->id])->assertSessionHasNoErrors();
        $this->actingAs($admin)->get(route('admin.printing.printers.edit', ['printerId' => $printer->id]))->assertOk()->assertSee('Lab 2');
        $this->actingAs($admin)->get(route('admin.groups.show', ['groupId' => $group->id]))->assertOk()->assertSee('data-group-printing', false)->assertSee('Lab 1');

        $this->actingAs($admin)->post(route('admin.printing.printers.store'), ['name' => 'x; rm -rf', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org/x'])->assertSessionHasErrors('name');
        $this->actingAs($admin)->post(route('admin.printing.printers.delete', ['printerId' => $printer->id]))->assertRedirect(route('admin.printing.printers.index'));
        $this->assertSame(0, Tenancy::runForTenant($a, fn () => Printer::query()->count()));
    }

    public function test_the_device_page_shows_the_printing_panel(): void
    {
        $a = $this->tenant('org-a');
        $admin = $this->user($a, self::ALL);
        $device = Tenancy::runForTenant($a, fn () => Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => 'LAB2-PC07', 'os_name' => 'Windows 11', 'agent_version' => '1.10.0', 'status' => 'online', 'last_seen_at' => now(),
            'tags' => ['inventory' => ['printers' => ['printers' => [], 'point_and_print' => ['restrict_driver_installation_to_administrators' => 0], 'weak_point_and_print' => true, 'wpp_enabled' => false]]],
        ]));
        $response = $this->actingAs($admin)->get(route('admin.devices.show', ['deviceId' => $device->id]));
        $response->assertOk()->assertSee('data-device-printing', false)->assertSee('data-weak-point-and-print', false);
        $this->actingAs($this->user($a, ['devices.read']))->get(route('admin.devices.show', ['deviceId' => $device->id]))->assertDontSee('data-device-printing', false);
    }

    public function test_the_pages_with_data_are_fully_turkish(): void
    {
        $a = $this->tenant('org-a');
        $admin = $this->user($a, self::ALL);
        $cups = $this->cups($a);
        $group = Tenancy::runForTenant($a, fn () => DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2']));
        $this->actingAs($admin)->post(route('admin.printing.settings.update'), ['enabled' => '1', 'printer_authority' => 'dms']);
        $this->actingAs($admin)->post(route('admin.printing.printers.store'), ['name' => 'Lab 1', 'kind' => 'ipp', 'connector_instance_id' => $cups->id, 'queue_name' => 'lab1', 'enabled' => '1']);
        $printer = Tenancy::runForTenant($a, fn () => Printer::query()->firstOrFail());
        $this->actingAs($admin)->post(route('admin.printing.printers.assign', ['printerId' => $printer->id]), ['target_type' => 'group', 'target_id' => $group->id]);
        $device = Tenancy::runForTenant($a, fn () => Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => 'LAB2-PC07', 'os_name' => 'Windows 11', 'agent_version' => '1.10.0', 'status' => 'online', 'last_seen_at' => now(),
            'tags' => ['inventory' => ['printers' => ['printers' => [], 'point_and_print' => ['restrict_driver_installation_to_administrators' => 0, 'rpc_use_named_pipe_protocol' => 1], 'weak_point_and_print' => true, 'wpp_enabled' => true]]],
        ]));
        \Illuminate\Support\Facades\DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $device->id]);

        $localizer = app(\App\Support\UiTextLocalizer::class);
        $missing = [];
        foreach ([
            route('admin.printing.index'), route('admin.printing.servers'), route('admin.printing.settings'), route('admin.printing.printers.index'),
            route('admin.printing.printers.edit', ['printerId' => $printer->id]), route('admin.groups.show', ['groupId' => $group->id]), route('admin.devices.show', ['deviceId' => $device->id]),
        ] as $url) {
            $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
            foreach ($localizer->untranslated($html, 'tr', ['Lab', 'LAB', 'LAB2-PC07', 'Org', 'org-a', 'CUPS', 'example', 'Super', 'Admin']) as $phrase) {
                $missing[$phrase][] = $url;
            }
        }
        $this->assertSame([], $missing);
    }

    public function test_nothing_crosses_organizations(): void
    {
        $a = $this->tenant('org-a');
        $b = $this->tenant('org-b');
        $printerB = $this->printer($b, 'Secret Printer B');
        $cupsB = $this->cups($b, ['ssh_private_key' => 'SECRETKEYVALUE-B']);
        $groupB = Tenancy::runForTenant($b, fn () => DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Group of B']));
        $deviceB = Tenancy::runForTenant($b, fn () => Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'B-PC', 'os_name' => 'Windows 11', 'agent_version' => '1.10.0', 'status' => 'online', 'tags' => []]));
        $adminA = $this->user($a, self::ALL);
        $printerA = $this->printer($a, 'Printer A');

        $this->actingAs($adminA)->get(route('admin.printing.printers.index'))->assertOk()->assertDontSee('Secret Printer B');
        $this->actingAs($adminA)->get(route('admin.printing.servers'))->assertOk()->assertDontSee('Lab CUPS org-b')->assertDontSee('SECRETKEYVALUE');
        $this->actingAs($adminA)->get(route('admin.printing.printers.edit', ['printerId' => $printerB->id]))->assertNotFound();
        $this->actingAs($adminA)->post(route('admin.printing.printers.update', ['printerId' => $printerB->id]), ['name' => 'Hacked'])->assertNotFound();
        $this->actingAs($adminA)->post(route('admin.printing.printers.delete', ['printerId' => $printerB->id]))->assertNotFound();
        $this->actingAs($adminA)->post(route('admin.printing.printers.assign', ['printerId' => $printerB->id]), ['target_type' => 'group', 'target_id' => $groupB->id])->assertNotFound();
        $this->actingAs($adminA)->post(route('admin.printing.devices.sync', ['deviceId' => $deviceB->id]))->assertNotFound();

        $this->actingAs($adminA)->post(route('admin.printing.printers.assign', ['printerId' => $printerA->id]), ['target_type' => 'group', 'target_id' => $groupB->id])->assertSessionHasErrors('target_id');
        $this->actingAs($adminA)->post(route('admin.printing.printers.assign', ['printerId' => $printerA->id]), ['target_type' => 'device', 'target_id' => $deviceB->id])->assertSessionHasErrors('target_id');
        $this->actingAs($adminA)->post(route('admin.printing.printers.store'), ['name' => 'Via B', 'kind' => 'ipp', 'connector_instance_id' => $cupsB->id, 'queue_name' => 'lab1'])->assertSessionHasErrors('connector_instance_id');
        $this->assertSame(1, Tenancy::runForTenant($a, fn () => Printer::query()->count()));
        $this->assertSame(0, Tenancy::runForTenant($b, fn () => \App\Models\Printing\PrinterAssignment::query()->count()));
    }
}
