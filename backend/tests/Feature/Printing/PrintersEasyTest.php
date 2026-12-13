<?php

namespace Tests\Feature\Printing;

use App\Integrations\Support\SafeUrl;
use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Permission;
use App\Models\Printing\Printer;
use App\Models\Printing\PrinterAssignment;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Printing\PrinterService;
use App\Services\Printing\PrintingSettings;
use App\Services\Printing\Server\PrintServerRunner;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakePrintServerRunner;
use Tests\Support\ForcesMultiTenantMode;
use Tests\TestCase;

/** Printers made easy: give many printers to a group, add by address, import into a group, queue names, why a server cannot import. */
class PrintersEasyTest extends TestCase
{
    use ForcesMultiTenantMode;
    use RefreshDatabase;

    private const ALL = ['printing.view', 'printing.manage', 'printing.deploy', 'settings.manage', 'devices.read', 'groups.read'];
    private const PASSWORD = 'password';

    protected function setUp(): void
    {
        parent::setUp();
        FakePrintServerRunner::reset();
        $this->app->bind(PrintServerRunner::class, FakePrintServerRunner::class);
        SafeUrl::useResolver(fn (string $host): array => ['10.1.1.10']);
    }

    protected function tearDown(): void
    {
        SafeUrl::useResolver(null);
        parent::tearDown();
    }

    private function tenant(string $slug): Tenant
    {
        return Tenant::query()->create(['name' => 'Org '.$slug, 'slug' => $slug, 'status' => 'active']);
    }

    private function user(Tenant $tenant, array $permissions = self::ALL): User
    {
        $user = User::query()->create(['name' => 'U', 'email' => Str::lower(Str::random(10)).'@example.com', 'password' => self::PASSWORD, 'is_active' => true, 'tenant_id' => $tenant->id]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'r'.Str::random(5), 'slug' => 'r-'.Str::lower(Str::random(8))]);
        foreach ($permissions as $slug) {
            $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug])->id]);
        }
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    private function group(Tenant $t, string $name = 'Lab 2', int $pcs = 1): DeviceGroup
    {
        return Tenancy::runForTenant($t, function () use ($name, $pcs) {
            app(PrintingSettings::class)->setEnabled(true);
            $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => $name]);
            for ($i = 0; $i < $pcs; $i++) {
                $d = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'PC-'.Str::lower(Str::random(6)), 'os_name' => 'Windows 11', 'agent_version' => '1.13.0', 'status' => 'online', 'last_seen_at' => now()]);
                DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $d->id]);
            }

            return $group;
        });
    }

    private function printer(Tenant $t, string $name): Printer
    {
        return Tenancy::runForTenant($t, fn () => Printer::query()->create(['id' => (string) Str::uuid(), 'name' => $name, 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/'.Str::slug($name), 'enabled' => true]));
    }

    private function server(Tenant $t, array $config = [], string $connector = 'cups'): ConnectorInstance
    {
        return Tenancy::runForTenant($t, function () use ($t, $config, $connector) {
            $i = new ConnectorInstance([
                'id' => (string) Str::uuid(), 'connector' => $connector, 'name' => 'Lab CUPS '.$t->slug, 'enabled' => true,
                'config' => $config + ['host' => 'print.example.org', 'ipp_port' => 631, 'use_tls' => true], 'secrets' => [], 'scope' => 'tenant',
            ]);
            $i->state = ConnectorInstance::STATE_ENABLED;
            $i->save();

            return $i;
        });
    }

    private function sshOn(): array
    {
        return ['ssh_enabled' => true, 'ssh_user' => 'dms-print', 'ssh_host_key_sha256' => str_repeat('ab', 32)];
    }

    // ------------------------------------------------------------ give to a group

    public function test_ticked_printers_are_given_to_a_group_and_the_second_time_they_are_skipped(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t);
        $group = $this->group($t);
        $p1 = $this->printer($t, 'Lab 1');
        $p2 = $this->printer($t, 'Lab 3');

        $this->actingAs($admin)->post(route('admin.printing.printers.assign-bulk'), ['printer_ids' => [$p1->id, $p2->id], 'group_id' => $group->id])
            ->assertRedirect()->assertSessionHas('status', fn ($s) => str_contains($s, '2 printer(s) given to "Lab 2".') && ! str_contains($s, 'skipped'));
        $this->assertSame(2, Tenancy::runForTenant($t, fn () => PrinterAssignment::query()->where('target_id', $group->id)->count()));

        $p3 = $this->printer($t, 'Lab 4');
        $this->actingAs($admin)->post(route('admin.printing.printers.assign-bulk'), ['printer_ids' => [$p1->id, $p3->id], 'group_id' => $group->id])
            ->assertSessionHas('status', fn ($s) => str_contains($s, '1 printer(s) given to "Lab 2".') && str_contains($s, '1 skipped'));
        $this->assertSame(3, Tenancy::runForTenant($t, fn () => PrinterAssignment::query()->count()));
    }

    public function test_giving_printers_needs_the_deploy_permission_and_valid_ids(): void
    {
        $t = $this->tenant('org-a');
        $group = $this->group($t);
        $p1 = $this->printer($t, 'Lab 1');
        $viewer = $this->user($t, ['printing.view', 'printing.manage']);

        $this->actingAs($viewer)->post(route('admin.printing.printers.assign-bulk'), ['printer_ids' => [$p1->id], 'group_id' => $group->id])->assertForbidden();
        $this->assertSame(0, Tenancy::runForTenant($t, fn () => PrinterAssignment::query()->count()));

        $admin = $this->user($t);
        $this->actingAs($admin)->post(route('admin.printing.printers.assign-bulk'), ['printer_ids' => ['x'], 'group_id' => $group->id])->assertSessionHasErrors('printer_ids.0');
        $this->actingAs($admin)->post(route('admin.printing.printers.assign-bulk'), ['group_id' => $group->id])->assertSessionHasErrors('printer_ids');
    }

    public function test_another_organizations_group_and_printers_are_refused(): void
    {
        $a = $this->tenant('org-a');
        $b = $this->tenant('org-b');
        $admin = $this->user($a);
        $groupA = $this->group($a);
        $groupB = $this->group($b, 'Other lab');
        $pa = $this->printer($a, 'Lab 1');
        $pb = $this->printer($b, 'Lab B');

        $this->actingAs($admin)->post(route('admin.printing.printers.assign-bulk'), ['printer_ids' => [$pa->id], 'group_id' => $groupB->id])->assertSessionHasErrors('target_id');
        $this->actingAs($admin)->post(route('admin.printing.printers.assign-bulk'), ['printer_ids' => [$pb->id], 'group_id' => $groupA->id])->assertSessionHas('status', fn ($s) => str_contains($s, '0 printer(s) given'));
        $this->assertSame(0, PrinterAssignment::query()->withoutGlobalScopes()->count());
    }

    public function test_a_big_group_asks_for_the_password(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t);
        $big = $this->group($t, 'Everyone', PrinterService::BIG_REACH + 1);
        $p1 = $this->printer($t, 'Lab 1');

        $this->actingAs($admin)->post(route('admin.printing.printers.assign-bulk'), ['printer_ids' => [$p1->id], 'group_id' => $big->id])->assertSessionHasErrors('admin_password');
        $this->actingAs($admin)->post(route('admin.printing.printers.assign-bulk'), ['printer_ids' => [$p1->id], 'group_id' => $big->id, 'admin_password' => 'wrong'])->assertSessionHasErrors('admin_password');
        $this->assertSame(0, Tenancy::runForTenant($t, fn () => PrinterAssignment::query()->count()));
        $this->actingAs($admin)->post(route('admin.printing.printers.assign-bulk'), ['printer_ids' => [$p1->id], 'group_id' => $big->id, 'admin_password' => self::PASSWORD])->assertSessionHasNoErrors();
        $this->assertSame(1, Tenancy::runForTenant($t, fn () => PrinterAssignment::query()->count()));
    }

    public function test_the_list_shows_up_to_three_names_and_a_count_of_the_rest(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t);
        $printer = $this->printer($t, 'Lab 1');
        $none = $this->printer($t, 'Lab 3');
        foreach (['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon'] as $name) {
            $g = $this->group($t, $name);
            $this->actingAs($admin)->post(route('admin.printing.printers.assign-bulk'), ['printer_ids' => [$printer->id], 'group_id' => $g->id])->assertSessionHasNoErrors();
        }

        $page = $this->actingAs($admin)->get(route('admin.printing.printers.index'))->assertOk();
        $page->assertSee('Alpha, Beta, Delta')->assertSee('and 2 more')->assertSee('Nobody yet')->assertSee('data-bulk-bar', false)->assertSee('Give to group');
        $this->assertNotNull($none);
    }

    // ------------------------------------------------------------ add by address

    public function test_a_pasted_ipp_address_makes_a_printer_and_opens_who_gets_it(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t);

        $response = $this->actingAs($admin)->post(route('admin.printing.printers.by-address'), ['address' => 'http://print.example.org:631/printers/lab1']);
        $printer = Tenancy::runForTenant($t, fn () => Printer::query()->first());
        $this->assertSame('ipp', $printer->kind);
        $this->assertSame('ipp://print.example.org:631/printers/lab1', $printer->ipp_url);
        $response->assertRedirect(route('admin.printing.printers.edit', ['printerId' => $printer->id]).'#who-gets-it')->assertSessionHas('status');

        $again = $this->actingAs($admin)->post(route('admin.printing.printers.by-address'), ['address' => 'http://print.example.org:631/printers/lab1']);
        $again->assertRedirect();
        $this->assertSame(1, Tenancy::runForTenant($t, fn () => Printer::query()->count()));
    }

    public function test_a_pasted_shared_address_needs_a_connected_server_and_a_bad_address_says_why(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t);

        $this->actingAs($admin)->post(route('admin.printing.printers.by-address'), ['address' => '\\\\print.example.org\\office'])->assertSessionHasErrors('address');
        $this->server($t, [], 'smb_print_server');
        $this->actingAs($admin)->post(route('admin.printing.printers.by-address'), ['address' => '\\\\print.example.org\\office', 'printer_name' => 'Office'])->assertSessionHasNoErrors()->assertRedirect();
        $printer = Tenancy::runForTenant($t, fn () => Printer::query()->first());
        $this->assertSame('smb', $printer->kind);
        $this->assertSame('office', $printer->queue_name);

        $this->actingAs($admin)->post(route('admin.printing.printers.by-address'), ['address' => 'not an address'])->assertSessionHasErrors('address');
        $this->actingAs($admin)->post(route('admin.printing.printers.by-address'), ['address' => ''])->assertSessionHasErrors('address');
        $this->assertSame(1, Tenancy::runForTenant($t, fn () => Printer::query()->count()));

        $viewer = $this->user($t, ['printing.view']);
        $this->actingAs($viewer)->post(route('admin.printing.printers.by-address'), ['address' => 'http://print.example.org:631/printers/lab9'])->assertForbidden();
    }

    // ------------------------------------------------------------ import into a group

    public function test_import_can_give_the_new_printers_to_a_group_and_lands_on_the_list(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t);
        $group = $this->group($t);
        $cups = $this->server($t, $this->sshOn());
        FakePrintServerRunner::$stdout['list_devices'] = "device for lab1: ipps://print.example.org/printers/lab1\ndevice for lab2: socket://10.0.0.9:9100\n";

        $this->actingAs($admin)->post(route('admin.printing.servers.queues.add', ['serverId' => $cups->id]), ['all' => 1, 'group_id' => $group->id])
            ->assertRedirect(route('admin.printing.printers.index'))
            ->assertSessionHas('status', fn ($s) => str_contains($s, '2 printer(s) added and given to "Lab 2"'))->assertSessionHas('printers_new');
        $this->assertSame(2, Tenancy::runForTenant($t, fn () => PrinterAssignment::query()->where('target_type', 'group')->where('target_id', $group->id)->count()));

        $page = $this->actingAs($admin)->withSession(['printers_new' => Tenancy::runForTenant($t, fn () => Printer::query()->pluck('id')->all())])->get(route('admin.printing.printers.index'))->assertOk();
        $page->assertSee('data-printer-new', false);
    }

    public function test_import_with_a_group_needs_the_deploy_permission_and_creates_nothing_without_it(): void
    {
        $t = $this->tenant('org-a');
        $manager = $this->user($t, array_values(array_diff(self::ALL, ['printing.deploy'])));
        $group = $this->group($t);
        $cups = $this->server($t, $this->sshOn());
        FakePrintServerRunner::$stdout['list_devices'] = "device for lab1: ipps://print.example.org/printers/lab1\n";

        $this->actingAs($manager)->post(route('admin.printing.servers.queues.add', ['serverId' => $cups->id]), ['all' => 1, 'group_id' => $group->id])->assertForbidden();
        $this->assertSame(0, Tenancy::runForTenant($t, fn () => Printer::query()->count()));
        // Without a group the same person may still import.
        $this->actingAs($manager)->post(route('admin.printing.servers.queues.add', ['serverId' => $cups->id]), ['all' => 1])->assertRedirect(route('admin.printing.printers.index'));
        $this->assertSame(1, Tenancy::runForTenant($t, fn () => Printer::query()->count()));
    }

    public function test_import_without_a_group_points_to_give_to_group_and_a_foreign_group_creates_nothing(): void
    {
        $a = $this->tenant('org-a');
        $b = $this->tenant('org-b');
        $admin = $this->user($a);
        $other = $this->group($b, 'Other lab');
        $cups = $this->server($a, $this->sshOn());
        FakePrintServerRunner::$stdout['list_devices'] = "device for lab1: ipps://print.example.org/printers/lab1\n";

        $this->actingAs($admin)->post(route('admin.printing.servers.queues.add', ['serverId' => $cups->id]), ['all' => 1, 'group_id' => $other->id])->assertSessionHasErrors('target_id');
        $this->assertSame(0, Tenancy::runForTenant($a, fn () => Printer::query()->count()));

        $this->actingAs($admin)->post(route('admin.printing.servers.queues.add', ['serverId' => $cups->id]), ['all' => 1])
            ->assertRedirect(route('admin.printing.printers.index'))->assertSessionHas('status', fn ($s) => str_contains($s, 'Give to group'));
    }

    // ------------------------------------------------------------ queue names and the servers table

    public function test_queue_names_load_for_a_server_that_can_import_and_are_remembered_for_the_form(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t);
        $cups = $this->server($t, $this->sshOn());
        $off = $this->server($t, []);
        FakePrintServerRunner::$stdout['list_devices'] = "device for lab1: ipps://print.example.org/printers/lab1\ndevice for lab2: socket://10.0.0.9:9100\n";

        $this->actingAs($admin)->get(route('admin.printing.printers.create'))->assertOk()->assertDontSee('lab2');
        $this->actingAs($admin)->postJson(route('admin.printing.printers.queue-names'), ['server_id' => $off->id])->assertStatus(422)->assertJsonStructure(['error']);
        $this->actingAs($admin)->postJson(route('admin.printing.printers.queue-names'), ['server_id' => 'nope'])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('admin.printing.printers.queue-names'), ['server_id' => $cups->id])->assertOk()->assertJson(['queues' => ['lab1', 'lab2']]);

        $page = $this->actingAs($admin)->get(route('admin.printing.printers.create'))->assertOk();
        $page->assertSee('Load queue names')->assertSee('queue-names-list', false)->assertSee('lab2')->assertSee('Share name')->assertDontSee('Queue name on the CUPS server');
    }

    public function test_the_servers_table_says_why_queues_can_or_cannot_be_imported_and_how_to_fix_it(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t);
        $this->group($t);
        $ok = $this->server($t, $this->sshOn());
        $off = $this->server($t, []);
        $waiting = $this->server($t, ['ssh_enabled' => true, 'ssh_user' => 'dms-print']);
        $windows = $this->server($t, ['cups_backend' => false], 'smb_print_server');

        $page = $this->actingAs($admin)->withSession(['queues_import' => ['server' => $ok->id, 'queues' => ['lab1' => 'ipps://print.example.org/printers/lab1']]])->get(route('admin.printing.servers'))->assertOk();
        $page->assertSee('Can import queues')->assertSee('Turn on SSH in the server settings')->assertSee('Confirm the host key')
            ->assertSee('Windows print server: DMS lists its shared printers below')
            ->assertSee('data-queue-reason="ok"', false)->assertSee('data-queue-reason="ssh_off"', false)->assertSee('data-queue-reason="host_key"', false)->assertSee('data-queue-reason="windows"', false)
            ->assertSee(route('admin.integrations.edit', ['id' => $off->id]), false)->assertSee('#setup-'.$waiting->id, false)
            ->assertSee('data-queues-cannot-server="'.$off->id.'"', false)->assertSee('data-queues-cannot-server="'.$windows->id.'"', false)
            ->assertSee('data-queues-server="'.$ok->id.'"', false)->assertSee('data-import-group', false)->assertDontSee('data-queues-cannot-server="'.$ok->id.'"', false);
    }

    // ------------------------------------------------------------ Turkish

    public function test_the_printers_and_servers_pages_are_fully_turkish(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t);
        $group = $this->group($t);
        $printer = $this->printer($t, 'Lab 1');
        $this->printer($t, 'Lab 3');
        $ok = $this->server($t, $this->sshOn());
        $this->server($t, []);
        $this->server($t, ['ssh_enabled' => true]);
        $this->server($t, ['cups_backend' => false], 'smb_print_server');
        $this->actingAs($admin)->post(route('admin.printing.printers.assign-bulk'), ['printer_ids' => [$printer->id], 'group_id' => $group->id]);

        $localizer = app(\App\Support\UiTextLocalizer::class);
        $missing = [];
        foreach ([route('admin.printing.printers.index'), route('admin.printing.printers.create'), route('admin.printing.printers.edit', ['printerId' => $printer->id]), route('admin.printing.servers')] as $url) {
            $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en', 'queues_import' => ['server' => $ok->id, 'queues' => ['lab1' => 'ipps://print.example.org/printers/lab1']]])->get($url)->assertOk()->getContent();
            foreach ($localizer->untranslated($html, 'tr', ['Lab', 'LAB', 'Org', 'org-a', 'CUPS', 'example', 'Super', 'Admin', 'Samba', 'lab1']) as $phrase) {
                $missing[$phrase][] = $url;
            }
        }
        // Text another part of the servers page owns (the Windows shared printers card) is checked by its own test.
        $missing = array_filter($missing, fn ($urls, $phrase) => ! str_contains($phrase, 'hared printer') && ! str_contains($phrase, 'Windows and Samba'), ARRAY_FILTER_USE_BOTH);
        $this->assertSame([], $missing);

        $tr = $this->actingAs($admin)->withSession(['locale' => 'tr'])->get(route('admin.printing.printers.index'))->assertOk();
        $tr->assertSee('Yazıcı adresi yapıştırın')->assertSee('Gruba ver')->assertSee('Henüz kimse yok')->assertDontSee('Paste a printer address');
        $this->actingAs($admin)->withSession(['locale' => 'tr'])->get(route('admin.printing.servers'))->assertOk()->assertSee('Kuyrukları içe aktarabilir')->assertSee('Sunucu ayarlarında SSH');
    }
}
