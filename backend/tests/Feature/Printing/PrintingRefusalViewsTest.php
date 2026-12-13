<?php

namespace Tests\Feature\Printing;

use App\Integrations\Connectors\PaperCut\PaperCutApi;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Permission;
use App\Models\Printing\PrintDeviceSync;
use App\Models\Printing\Printer;
use App\Models\Role;
use App\Models\User;
use App\Services\Printing\PrintingOverview;
use App\Services\Printing\PrintingRules;
use App\Services\Printing\PrintingSetupChecklist;
use App\Services\Printing\Server\PrintServerSetupScript;
use App\Services\Printing\Server\SshPrintServerRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** PCs with a too old agent are refused the same way on every page (no scheduler run needed), plus the small wording and form fixes of the second GUI round. */
class PrintingRefusalViewsTest extends TestCase
{
    use PrintingSyncFixtures;
    use RefreshDatabase;

    private const ALL = ['printing.view', 'printing.manage', 'printing.deploy', 'settings.manage', 'devices.read', 'groups.read'];

    private function admin(): User
    {
        $user = User::query()->create(['name' => 'U', 'email' => Str::lower(Str::random(10)).'@example.com', 'password' => 'password', 'is_active' => true]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'r'.Str::random(5), 'slug' => 'r-'.Str::lower(Str::random(8))]);
        foreach (self::ALL as $slug) {
            $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug])->id]);
        }
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    public function test_old_agents_are_refused_everywhere_before_any_sync_ran(): void
    {
        $this->printingOn();
        $old1 = $this->makeDevice(['hostname' => 'OLD-PC1', 'agent_version' => '1.9.6']);
        $old2 = $this->makeDevice(['hostname' => 'OLD-PC2', 'agent_version' => '1.9.6']);
        $new = $this->makeDevice(['hostname' => 'NEW-PC1', 'agent_version' => '1.10.0']);
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 1']);
        foreach ([$old1, $old2, $new] as $d) {
            DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $d->id]);
            PrintDeviceSync::query()->create(['id' => (string) Str::uuid(), 'device_id' => $d->id, 'dirty' => true, 'status' => 'idle']); // the state before the scheduler ran
        }
        $printer = $this->ippPrinter('Lab laser');
        $this->assign($printer, 'group', $group->id);

        $summary = app(PrintingOverview::class)->summary();
        $this->assertSame(2, $summary['by_status']['refused']);
        $this->assertSame(1, $summary['by_status']['idle']);
        $this->assertSame(2, $summary['refused_total']);
        $this->assertEqualsCanonicalizing(['OLD-PC1', 'OLD-PC2'], array_column($summary['refused'], 'hostname'));

        $steps = collect(app(PrintingSetupChecklist::class)->build()['steps'])->keyBy('key');
        $this->assertStringContainsString('1 of 3 Windows PC(s)', $steps['pcs']['detail']);
        $this->assertStringContainsString('2 PC(s) were refused', $steps['pcs']['detail']);

        $admin = $this->admin();
        $page = $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk();
        $page->assertSee('OLD-PC1')->assertDontSee('No PC has been refused');
        $page->assertSee(route('admin.agent'), false);

        $edit = $this->actingAs($admin)->get(route('admin.printing.printers.edit', ['printerId' => $printer->id]))->assertOk();
        $edit->assertSee('This printer reaches 3 PC(s) now.')->assertSee('Of these, 2 cannot get it yet');

        $device = $this->actingAs($admin)->get(route('admin.devices.show', ['deviceId' => $old1->id]))->assertOk();
        $device->assertSee('The agent on this PC is too old for printing.')->assertSee('Sync status:')->assertSee('Refused')->assertDontSee('Sync printers now');
        $device->assertSee(route('admin.agent'), false);
        $this->actingAs($admin)->get(route('admin.devices.show', ['deviceId' => $new->id]))->assertOk()->assertSee('Sync printers now');
    }

    public function test_pcs_without_any_printer_are_not_counted_as_waiting(): void
    {
        $this->printingOn();
        $pc = $this->makeDevice(['agent_version' => '1.10.0']);
        PrintDeviceSync::query()->create(['id' => (string) Str::uuid(), 'device_id' => $pc->id, 'dirty' => false, 'status' => 'idle']);

        $this->assertSame([], app(PrintingOverview::class)->summary()['by_status']);

        $this->assign($this->ippPrinter('Lab laser'), 'device', $pc->id);
        $this->assertSame(['idle' => 1], app(PrintingOverview::class)->summary()['by_status']);
    }

    public function test_a_pc_that_was_updated_is_no_longer_shown_as_refused(): void
    {
        $this->printingOn();
        $pc = $this->makeDevice(['agent_version' => '1.10.0']);
        PrintDeviceSync::query()->create(['id' => (string) Str::uuid(), 'device_id' => $pc->id, 'dirty' => false, 'status' => 'refused', 'refusal' => $pc->hostname.' runs agent 1.9.6. Printing needs agent 1.10.0 or newer.']);
        $this->assign($this->ippPrinter('Lab laser'), 'device', $pc->id);

        $summary = app(PrintingOverview::class)->summary();
        $this->assertArrayNotHasKey('refused', $summary['by_status']);
        $this->assertSame(0, $summary['refused_total']);
    }

    public function test_the_group_page_does_not_contradict_itself_and_names_the_pcs_that_cannot_print(): void
    {
        $this->printingOn();
        $admin = $this->admin();
        $empty = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2']);
        $old = $this->makeDevice(['agent_version' => '1.9.0']);
        DB::table('device_group_memberships')->insert(['device_group_id' => $empty->id, 'device_id' => $old->id]);

        $page = $this->actingAs($admin)->get(route('admin.groups.show', ['groupId' => $empty->id]))->assertOk();
        $page->assertSee('No printers are assigned to this group.')->assertDontSee('Each printer reaches the PCs of this group');

        $this->assign($this->ippPrinter('Lab laser'), 'group', $empty->id);
        $this->actingAs($admin)->get(route('admin.groups.show', ['groupId' => $empty->id]))->assertOk()
            ->assertSee('Each printer reaches the PCs of this group')->assertSeeInOrder(['of which', '<strong>1</strong>', 'cannot get printers yet'], false);
    }

    public function test_assigning_twice_says_so_and_a_used_group_is_not_offered_again(): void
    {
        $this->printingOn();
        $admin = $this->admin();
        $printer = $this->ippPrinter('Lab laser');
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 3']);
        $url = route('admin.printing.printers.assign', ['printerId' => $printer->id]);

        $this->actingAs($admin)->post($url, ['target_type' => 'group', 'target_id' => $group->id])->assertSessionHas('status', fn ($s) => str_contains($s, 'Printer assigned'));
        $this->actingAs($admin)->post($url, ['target_type' => 'group', 'target_id' => $group->id])->assertSessionHas('status', fn ($s) => str_contains($s, 'already assigned'));
        $this->actingAs($admin)->get(route('admin.printing.printers.edit', ['printerId' => $printer->id]))->assertOk()
            ->assertDontSee('data-assign-group', false)->assertSee('Every group already gets this printer.')
            ->assertSee("confirm('Delete this printer? It is removed from 0 PC(s) that have it.')", false);
    }

    public function test_an_empty_printer_name_gets_a_plain_message(): void
    {
        $errors = PrintingRules::printerErrors(['name' => '  ', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/lab1']);
        $this->assertSame('Give the printer a name.', $errors['name']);
        $this->assertStringStartsWith('Use 1-64', PrintingRules::printerErrors(['name' => '$bad', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/lab1'])['name']);
    }

    public function test_ipv4_hosts_need_octets_up_to_255_and_names_stay_ascii(): void
    {
        $this->assertFalse(PrintingRules::host('999.1.1.1'));
        $this->assertFalse(PrintingRules::host('10.0.0.256'));
        $this->assertTrue(PrintingRules::host('10.0.0.255'));
        $this->assertTrue(PrintingRules::host('printer-1.lab.local'));
        $this->assertFalse(PrintingRules::name('Lab Yazıcı 1'));
        $this->assertStringContainsString('English letters', PrintingRules::printerErrors(['name' => 'Müdür', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/lab1'])['name']);
        $this->assertArrayHasKey('host', PrintingRules::printerErrors(['name' => 'Lab', 'kind' => 'tcpip', 'host' => '999.1.1.1', 'port' => 9100, 'protocol' => 'raw', 'driver_name' => 'X']));
    }

    public function test_the_empty_printer_list_points_to_the_next_step(): void
    {
        $this->printingOn();
        $this->actingAs($this->admin())->get(route('admin.printing.printers.index'))->assertOk()
            ->assertSee('data-no-printers', false)->assertSee('import the queues your print server already has')->assertSee(route('admin.printing.servers'), false);
    }

    public function test_turn_it_on_opens_settings_with_the_box_ticked_but_not_saved(): void
    {
        $admin = $this->admin();
        $page = $this->actingAs($admin)->get(route('admin.printing.settings', ['enable' => 1]))->assertOk();
        $page->assertSee('data-enable-pending', false);
        $this->assertFalse(app(\App\Services\Printing\PrintingSettings::class)->enabled());
        $this->actingAs($admin)->get(route('admin.printing.settings'))->assertOk()->assertDontSee('data-enable-pending', false);
    }

    public function test_papercut_print_deploy_is_announced_on_every_printing_page(): void
    {
        $this->printingOn('papercut_print_deploy');
        $admin = $this->admin();
        $printer = $this->ippPrinter('Lab laser');
        foreach ([route('admin.printing.printers.index'), route('admin.printing.printers.edit', ['printerId' => $printer->id]), route('admin.printing.servers')] as $url) {
            $this->actingAs($admin)->get($url)->assertOk()->assertSee('data-papercut-authority', false);
        }
        $steps = collect(app(PrintingSetupChecklist::class)->build()['steps'])->keyBy('key');
        $this->assertTrue($steps['assigned']['optional']);
        $this->assertStringContainsString('PaperCut Print Deploy manages the printers', $steps['assigned']['detail']);
    }

    public function test_the_overview_tiles_are_hidden_under_papercut_print_deploy_and_shown_otherwise(): void
    {
        $admin = $this->admin();
        $this->printingOn('papercut_print_deploy');
        $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk()->assertDontSee('PCs refused')->assertDontSee('Assignments');
        $this->printingOn('dms');
        $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk()->assertSee('PCs refused')->assertSee('Assignments');
    }

    public function test_the_papercut_link_says_set_up_until_the_client_is_uploaded(): void
    {
        $this->printingOn();
        $this->connector('papercut', ['host' => 'print.example.org', 'api_port' => 9192]);
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.printing.settings'))->assertOk();
        $page = $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk();
        $page->assertSee('Set up the PaperCut client')->assertSee('The PaperCut client is not uploaded yet.')->assertDontSee('Open the PaperCut client page');
        $tr = $this->actingAs($admin)->withSession(['locale' => 'tr'])->get(route('admin.printing.index'))->assertOk();
        $tr->assertSee('PaperCut istemcisini kurun');
    }

    public function test_a_key_without_a_pinned_host_key_is_not_shown_as_ssh_on(): void
    {
        $this->printingOn();
        $cups = $this->connector('cups', ['host' => 'print.example.org', 'ssh_enabled' => true, 'ssh_user' => 'dms-print']);
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.printing.servers'))->assertOk()->assertSee('Waiting for the host key')->assertDontSee('SSH on')->assertDontSee('data-queues-server', false);

        $cups->update(['config' => ['host' => 'print.example.org', 'ssh_enabled' => true, 'ssh_user' => 'dms-print', 'ssh_host_key_sha256' => 'SHA256:'.str_repeat('A', 43)]]);
        $this->actingAs($admin)->get(route('admin.printing.servers'))->assertOk()->assertSee('Can import queues')->assertSee('data-queues-server', false);
    }

    public function test_the_setup_subnet_must_be_a_network_address(): void
    {
        $this->assertSame('192.168.10.0/24', PrintServerSetupScript::normaliseSubnet('192.168.10.0/24'));
        foreach (['192.168.10.5/24', '0.0.0.0/8', '127.0.0.0/8', '224.0.0.0/8', '10.0.0.1/8'] as $bad) {
            $this->assertNull(PrintServerSetupScript::normaliseSubnet($bad), $bad);
        }
    }

    public function test_connection_errors_are_plain_words_without_library_text_or_urls(): void
    {
        $raw = 'cURL error 28: Failed to connect to 203.0.113.10 port 9192 after 8001 ms: Timeout was reached (see https://curl.se/libcurl/c/libcurl-errors.html) for https://203.0.113.10:9192/api/health/application-s';
        $plain = PaperCutApi::plainReachError($raw);
        $this->assertSame('PaperCut did not answer in time. Check the address, the API port and the firewall.', $plain);
        $this->assertStringNotContainsString('cURL', $plain);
        $this->assertStringNotContainsString('http', $plain);
        $this->assertStringStartsWith('The certificate of the PaperCut server', PaperCutApi::plainReachError('cURL error 60: SSL certificate problem'));
        $this->assertStringStartsWith('DMS could not connect', PaperCutApi::plainReachError('cURL error 7: Failed to connect'));

        $ssh = SshPrintServerRunner::plainSshError('The SSH host key of 172.16.43.124 does not match the pinned fingerprint. The host presented SHA256:abc. Check it on the host (ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub) before pinning it.');
        $this->assertStringNotContainsString('172.16', $ssh);
        $this->assertStringNotContainsString('SHA256:abc', $ssh);
        $this->assertStringStartsWith('The SSH host key of the print server does not match', $ssh);
    }

    public function test_the_new_texts_have_turkish_and_the_guide_reads_naturally(): void
    {
        $tr = app(\App\Support\UiTextLocalizer::class);
        foreach ([
            'Open the Printing page in the console.' => 'Konsolda Yazdırma sayfasını açın.',
            'Turn printing on.' => 'Yazdırmayı açın.',
            'PaperCut did not answer in time. Check the address, the API port and the firewall.' => 'PaperCut zamanında yanıt vermedi.',
            'The SSH host key of the print server does not match the pinned fingerprint. Check it on the server before pinning it.' => 'eşleşmiyor',
        ] as $en => $contains) {
            $this->assertStringContainsString($contains, $tr->translateHtml('<p>'.$en.'</p>', 'tr'));
        }
        $this->assertSame([], $tr->untranslated('<p>Printer kinds.</p><p>Agent version.</p><p>Turn printing on.</p>', 'tr'));
    }
}
