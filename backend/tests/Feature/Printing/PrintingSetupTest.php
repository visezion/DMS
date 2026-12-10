<?php

namespace Tests\Feature\Printing;

use App\Integrations\Support\SafeUrl;
use App\Models\AuditLog;
use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Permission;
use App\Models\Printing\Printer;
use App\Models\Printing\PrinterAssignment;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Printing\PrintingSetupChecklist;
use App\Services\Printing\Server\PrintServerRunner;
use App\Services\Printing\Server\PrintServerSetupScript;
use App\Services\Printing\Server\PrintServerValidation;
use App\Services\Printing\PrintingRules;
use App\Services\Printing\PrintingSettings;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\FakePrintServerRunner;
use Tests\Support\ForcesMultiTenantMode;
use Tests\TestCase;

/** The setup checklist, the PaperCut card routes, queue management, and the print server setup helper. */
class PrintingSetupTest extends TestCase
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

    private function user(?Tenant $tenant, array $permissions): User
    {
        $user = User::query()->create(['name' => 'U', 'email' => Str::lower(Str::random(10)).'@example.com', 'password' => self::PASSWORD, 'is_active' => true, 'tenant_id' => $tenant?->id]);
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

    private function cups(Tenant $t, array $config = [], array $secrets = [], string $connector = 'cups'): ConnectorInstance
    {
        return Tenancy::runForTenant($t, function () use ($t, $config, $secrets, $connector) {
            $i = new ConnectorInstance([
                'id' => (string) Str::uuid(), 'connector' => $connector, 'name' => 'Lab CUPS '.$t->slug, 'enabled' => true,
                'config' => $config + ['host' => 'print.example.org', 'ipp_port' => 631, 'use_tls' => true], 'secrets' => $secrets, 'scope' => 'tenant',
            ]);
            $i->state = ConnectorInstance::STATE_ENABLED;
            $i->save();

            return $i;
        });
    }

    /** @return array<string,mixed> a CUPS connector that can be managed over SSH */
    private function sshConfig(): array
    {
        return ['ssh_enabled' => true, 'ssh_user' => 'dms-print', 'ssh_host_key_sha256' => str_repeat('ab', 32)];
    }

    // ------------------------------------------------------------ checklist

    public function test_checklist_follows_the_real_state(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, self::ALL);

        $steps = Tenancy::runForTenant($t, fn () => collect(app(PrintingSetupChecklist::class)->build()['steps'])->keyBy('key'));
        $this->assertFalse($steps['enabled']['done']);
        $this->assertFalse($steps['server']['done']);
        $this->assertFalse($steps['printers']['done']);
        $this->assertTrue($steps['papercut']['optional']);

        $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk()
            ->assertSee('data-printing-setup', false)->assertSee('data-printing-setup-step="server"', false)->assertSee('I only use direct network printers');

        Tenancy::runForTenant($t, function () use ($t) {
            app(PrintingSettings::class)->setEnabled(true);
            $cups = $this->cups($t);
            Printer::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 1', 'kind' => 'ipp', 'connector_instance_id' => $cups->id, 'queue_name' => 'lab1', 'enabled' => true]);
            $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2']);
            PrinterAssignment::query()->create(['id' => (string) Str::uuid(), 'printer_id' => Printer::query()->first()->id, 'target_type' => 'group', 'target_id' => $group->id]);
            Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB-PC1', 'os_name' => 'Windows 11', 'agent_version' => '1.10.0', 'status' => 'online', 'tags' => []]);
            $old = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB-PC2', 'os_name' => 'Windows 10', 'agent_version' => '1.8.0', 'status' => 'online', 'tags' => []]);
            \Illuminate\Support\Facades\DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $old->id]);
            // An old-agent PC that no printer is meant for is not refused; it only waits for a newer agent.
            Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'OFFICE-PC3', 'os_name' => 'Windows 10', 'agent_version' => '1.8.0', 'status' => 'online', 'tags' => []]);
        });
        app()->forgetScopedInstances(); // the fleet scan is cached per request; this test changes the fleet within one
        $built = Tenancy::runForTenant($t, fn () => app(PrintingSetupChecklist::class)->build());
        $steps = collect($built['steps'])->keyBy('key');
        foreach (['enabled', 'server', 'reachable', 'printers', 'assigned'] as $k) {
            $this->assertTrue($steps[$k]['done'], $k);
        }
        // The PC with the old agent counts as refused at once, even though no sync has run for it yet.
        $this->assertFalse($steps['pcs']['done']);
        $this->assertStringContainsString('1 of 3 Windows PC(s)', $steps['pcs']['detail']);
        $this->assertStringContainsString('1 PC(s) were refused', $steps['pcs']['detail']);
        $this->assertSame('pcs', $built['summary']['next']['key']);

        // The overview agrees: 1 refused (the PC in the group), the other old PC is only waiting for the agent.
        $summary = Tenancy::runForTenant($t, fn () => app(\App\Services\Printing\PrintingOverview::class)->summary());
        $this->assertSame(1, $summary['refused_total']);
        $this->assertSame(1, $summary['agent_old_waiting']);
        $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk()->assertSee('data-agent-old-waiting', false)->assertSee('before they can get printers');
    }

    public function test_pcs_with_old_agents_are_not_refused_when_nothing_is_meant_for_them(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, self::ALL);
        Tenancy::runForTenant($t, function () {
            app(PrintingSettings::class)->setEnabled(true);
            Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'OLD-1', 'os_name' => 'Windows 10', 'agent_version' => '1.8.0', 'status' => 'online', 'tags' => []]);
        });
        app()->forgetScopedInstances();
        $summary = Tenancy::runForTenant($t, fn () => app(\App\Services\Printing\PrintingOverview::class)->summary());
        $this->assertSame(0, $summary['refused_total']);
        $this->assertSame([], $summary['refused']);
        $this->assertSame(1, $summary['agent_old_waiting']);
        $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk()->assertSee('No PC has been refused.');
    }

    public function test_the_subnet_error_is_a_full_sentence(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, self::ALL);
        $cups = $this->cups($t, [], ['ssh_private_key' => PrintServerSetupScript::newKeyPair()['private']]);
        $this->actingAs($admin)->from(route('admin.printing.servers'))->followingRedirects()
            ->post(route('admin.printing.servers.setup.script', ['serverId' => $cups->id]), ['ssh_user' => 'dms-print', 'subnet' => '192.168.10.5/24'])
            ->assertSee('The subnet must be a network address like 192.168.10.0/24');
    }

    public function test_an_unreachable_print_server_is_shown_with_a_scrubbed_reason(): void
    {
        $t = $this->tenant('org-a');
        $cups = $this->cups($t, [], ['ssh_private_key' => 'TOPSECRETKEY-77']);
        $cups->forceFill(['state' => ConnectorInstance::STATE_DEGRADED, 'last_error' => 'refused by TOPSECRETKEY-77'])->save();
        $step = Tenancy::runForTenant($t, fn () => collect(app(PrintingSetupChecklist::class)->build()['steps'])->keyBy('key')['reachable']);
        $this->assertFalse($step['done']);
        $this->assertStringNotContainsString('TOPSECRETKEY-77', $step['detail']);
    }

    public function test_an_unreachable_print_server_is_explained_in_turkish_on_the_overview(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, self::ALL);
        $cups = $this->cups($t);
        $cups->forceFill(['state' => ConnectorInstance::STATE_DEGRADED, 'last_error' => 'Could not connect to 203.0.113.10 on port 8631.'])->save();
        Tenancy::runForTenant($t, fn () => app(PrintingSettings::class)->setEnabled(true));
        $html = (string) $this->actingAs($admin)->withSession(['locale' => 'tr'])->get(route('admin.printing.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Sunucuya ulaşılamadı', $html);
        $this->assertStringNotContainsString('Could not connect', $html);
        $this->assertStringNotContainsString('does not answer', $html);
    }

    public function test_no_print_server_choice_completes_the_server_steps_and_needs_manage(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, self::ALL);
        $viewer = $this->user($t, ['printing.view']);
        $this->actingAs($viewer)->post(route('admin.printing.servers.no-server'), ['value' => 1])->assertForbidden();
        $this->actingAs($admin)->post(route('admin.printing.servers.no-server'), ['value' => 1])->assertRedirect();
        $steps = Tenancy::runForTenant($t, fn () => collect(app(PrintingSetupChecklist::class)->build()['steps'])->keyBy('key'));
        $this->assertTrue($steps['server']['done']);
        $this->assertTrue($steps['reachable']['done']);
        $this->actingAs($admin)->post(route('admin.printing.servers.no-server'), ['value' => 0])->assertRedirect();
        $this->assertFalse(Tenancy::runForTenant($t, fn () => collect(app(PrintingSetupChecklist::class)->build()['steps'])->keyBy('key')['server']['done']));
    }

    // ------------------------------------------------------------ PaperCut

    private function papercut(Tenant $t, bool $enabled = true): ConnectorInstance
    {
        return Tenancy::runForTenant($t, function () use ($enabled) {
            $i = new ConnectorInstance(['id' => (string) Str::uuid(), 'connector' => 'papercut', 'name' => 'PaperCut', 'enabled' => $enabled, 'scope' => 'tenant',
                'config' => ['server_host' => 'pc.example.org', 'allow_private_network' => true, 'licence_confirmed' => true],
                'secrets' => ['xmlrpc_token' => 'xr-token-SECRET-1', 'health_key' => 'health-key-SECRET-2']]);
            $i->state = $enabled ? ConnectorInstance::STATE_ENABLED : ConnectorInstance::STATE_DISABLED;
            $i->save();

            return $i;
        });
    }

    private function fakePaperCut(bool $userExists = true): void
    {
        Http::fake([
            '*/api/health/printers*' => Http::response(['printers' => ['total' => 4, 'inError' => 1]], 200),
            '*/api/health/*' => Http::response(['status' => 'ok'], 200),
            '*/rpc/api/xmlrpc*' => function ($request) use ($userExists) {
                $isUser = str_contains($request->body(), 'api.isUserExists');

                return Http::response('<?xml version="1.0"?><methodResponse><params><param><value>'.($isUser ? '<boolean>'.($userExists ? '1' : '0').'</boolean>' : '<int>42</int>').'</value></param></params></methodResponse>', 200);
            },
        ]);
    }

    public function test_papercut_card_refresh_and_username_check(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, self::ALL);
        $viewer = $this->user($t, ['printing.view']);
        $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk()->assertSee('data-papercut-card', false)->assertSee('Connect PaperCut');

        $this->actingAs($admin)->post(route('admin.printing.papercut.refresh'))->assertSessionHas('printing_error');
        $this->papercut($t);
        $this->fakePaperCut();
        $this->actingAs($viewer)->post(route('admin.printing.papercut.refresh'))->assertForbidden();
        $this->actingAs($admin)->post(route('admin.printing.papercut.refresh'))->assertSessionHas('status');
        $page = $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk();
        $page->assertSee('data-papercut-status', false)->assertSee('42');
        $this->assertStringNotContainsString('xr-token-SECRET-1', $page->getContent());
        $this->assertStringNotContainsString('health-key-SECRET-2', $page->getContent());

        $this->actingAs($admin)->post(route('admin.printing.papercut.check-user'), ['username' => 'jsmith'])->assertSessionHas('papercut_check', ['username' => 'jsmith', 'exists' => true]);
        $this->actingAs($admin)->post(route('admin.printing.papercut.check-user'), ['username' => "a'; drop"])->assertSessionHasErrors('username');
        $this->actingAs($viewer)->post(route('admin.printing.papercut.check-user'), ['username' => 'jsmith'])->assertForbidden();
    }

    public function test_papercut_failure_is_shown_without_secrets(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, self::ALL);
        $this->papercut($t);
        Http::fake(['*' => Http::response('boom xr-token-SECRET-1', 500)]);
        $this->actingAs($admin)->post(route('admin.printing.papercut.refresh'))->assertSessionHas('printing_error');
        $page = $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk()->assertSee('data-papercut-error', false);
        $this->assertStringNotContainsString('xr-token-SECRET-1', $page->getContent());
    }

    public function test_papercut_routes_do_not_cross_organizations(): void
    {
        $a = $this->tenant('org-a');
        $b = $this->tenant('org-b');
        $this->papercut($b);
        $this->fakePaperCut();
        $adminA = $this->user($a, self::ALL);
        $this->actingAs($adminA)->post(route('admin.printing.papercut.refresh'))->assertSessionHas('printing_error');
        $this->actingAs($adminA)->post(route('admin.printing.papercut.check-user'), ['username' => 'jsmith'])->assertSessionHas('printing_error');
        Http::assertNothingSent();
    }

    public function test_the_tick_refreshes_the_papercut_status_of_each_organization(): void
    {
        $t = $this->tenant('org-a');
        $this->papercut($t);
        $this->fakePaperCut();
        $this->artisan('dms:printing:tick')->assertSuccessful();
        $status = Tenancy::runForTenant($t, fn () => app(\App\Services\Printing\PaperCutStatus::class)->get($t->id));
        $this->assertNotNull($status);
        $this->assertTrue($status['ok']);
        $this->assertSame(42, $status['total_users']);
    }

    // ------------------------------------------------------------ queues

    public function test_import_lists_queues_and_adds_them_as_printers(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, self::ALL);
        $cups = $this->cups($t, $this->sshConfig(), ['ssh_private_key' => 'PRIVKEY-XYZ-123']);
        FakePrintServerRunner::$stdout['list_devices'] = "device for lab1: ipps://u:pw@print.example.org/printers/lab1\ndevice for lab2: socket://10.0.0.9:9100\n";

        $this->actingAs($admin)->post(route('admin.printing.servers.queues.import', ['serverId' => $cups->id]))->assertRedirect()->assertSessionHas('queues_import');
        $page = $this->actingAs($admin)->withSession(['queues_import' => ['server' => $cups->id, 'queues' => ['lab1' => 'ipps://***@print.example.org/printers/lab1', 'lab2' => 'socket://10.0.0.9:9100']]])->get(route('admin.printing.servers'))->assertOk();
        $page->assertSee('data-queue="lab1"', false)->assertSee('Add as printer')->assertDontSee('pw@')->assertDontSee('PRIVKEY-XYZ-123');

        $this->actingAs($admin)->post(route('admin.printing.servers.queues.add', ['serverId' => $cups->id]), ['queues' => ['lab1', 'not-on-server']])->assertSessionHas('status');
        $p = Tenancy::runForTenant($t, fn () => Printer::query()->get());
        $this->assertCount(1, $p);
        $this->assertSame('ipp', $p[0]->kind);
        $this->assertSame('lab1', $p[0]->queue_name);
        $this->assertSame($cups->id, $p[0]->connector_instance_id);

        // Bulk add skips what already is a printer.
        $this->actingAs($admin)->post(route('admin.printing.servers.queues.add', ['serverId' => $cups->id]), ['all' => 1])->assertSessionHas('status');
        $this->assertSame(2, Tenancy::runForTenant($t, fn () => Printer::query()->count()));
        $this->actingAs($admin)->post(route('admin.printing.servers.queues.add', ['serverId' => $cups->id]), ['all' => 1])->assertSessionHas('printing_error');
        $this->assertSame(2, Tenancy::runForTenant($t, fn () => Printer::query()->count()));
    }

    public function test_samba_print_server_queues_become_smb_printers(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, self::ALL);
        $smb = $this->cups($t, $this->sshConfig() + ['cups_backend' => true], ['ssh_private_key' => 'PRIVKEY-XYZ-123'], 'smb_print_server');
        FakePrintServerRunner::$stdout['list_devices'] = "device for office: ipp://10.0.0.5/ipp/print\n";
        $this->actingAs($admin)->post(route('admin.printing.servers.queues.add', ['serverId' => $smb->id]), ['queues' => ['office']])->assertSessionHas('status');
        $printer = Tenancy::runForTenant($t, fn () => Printer::query()->first());
        $this->assertSame('smb', $printer->kind);
        $this->assertSame('office', $printer->queue_name);
    }

    public function test_queue_routes_need_permission_and_stay_inside_the_organization(): void
    {
        $a = $this->tenant('org-a');
        $b = $this->tenant('org-b');
        $adminA = $this->user($a, self::ALL);
        $viewer = $this->user($a, ['printing.view']);
        $cupsA = $this->cups($a, $this->sshConfig(), ['ssh_private_key' => 'K-A-123456']);
        $cupsB = $this->cups($b, $this->sshConfig(), ['ssh_private_key' => 'K-B-123456']);

        foreach (['import', 'add', 'create', 'remove'] as $r) {
            $this->actingAs($viewer)->post(route('admin.printing.servers.queues.'.$r, ['serverId' => $cupsA->id]), ['queue' => 'x', 'device_uri' => 'ipp://h/x', 'admin_password' => self::PASSWORD])->assertForbidden();
            $this->actingAs($adminA)->post(route('admin.printing.servers.queues.'.$r, ['serverId' => $cupsB->id]), ['queue' => 'x', 'device_uri' => 'ipp://h/x', 'admin_password' => self::PASSWORD])->assertNotFound();
        }
        $this->assertSame([], FakePrintServerRunner::$calls);
    }

    public function test_create_and_remove_queue_need_the_password_and_are_recorded(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, self::ALL);
        $cups = $this->cups($t, $this->sshConfig(), ['ssh_private_key' => 'PRIVKEY-XYZ-123']);
        $create = ['queue' => 'lab3', 'device_uri' => 'ipp://192.168.10.50/ipp/print', 'description' => 'Lab three', 'location' => 'Room 3'];

        $this->actingAs($admin)->post(route('admin.printing.servers.queues.create', ['serverId' => $cups->id]), $create + ['admin_password' => 'wrong'])->assertSessionHasErrors('queue_create');
        $this->assertSame([], FakePrintServerRunner::$calls);

        $this->actingAs($admin)->post(route('admin.printing.servers.queues.create', ['serverId' => $cups->id]), $create + ['admin_password' => self::PASSWORD])->assertSessionHas('status');
        $this->assertSame('create_queue', FakePrintServerRunner::$calls[0]['action']);
        $this->assertSame(1, DB::table('print_server_changes')->where('action', 'create_queue')->where('queue_name', 'lab3')->where('status', 'ok')->count());

        $hostile = ['queue' => 'x; rm -rf /', 'device_uri' => 'ipp://h/x', 'admin_password' => self::PASSWORD];
        $this->actingAs($admin)->post(route('admin.printing.servers.queues.create', ['serverId' => $cups->id]), $hostile)->assertSessionHasErrors('queue_create');
        $this->actingAs($admin)->post(route('admin.printing.servers.queues.create', ['serverId' => $cups->id]), ['queue' => 'ok1', 'device_uri' => 'ipp://u:p@h/x', 'admin_password' => self::PASSWORD])->assertSessionHasErrors('queue_create');

        $calls = count(FakePrintServerRunner::$calls);
        $this->actingAs($admin)->post(route('admin.printing.servers.queues.remove', ['serverId' => $cups->id]), ['queue' => 'lab3', 'admin_password' => 'wrong'])->assertSessionHasErrors('queue_remove');
        $this->assertCount($calls, FakePrintServerRunner::$calls);

        // A DMS printer still on this queue blocks the removal.
        Tenancy::runForTenant($t, fn () => Printer::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 3', 'kind' => 'ipp', 'connector_instance_id' => $cups->id, 'queue_name' => 'lab3', 'enabled' => true]));
        $this->actingAs($admin)->post(route('admin.printing.servers.queues.remove', ['serverId' => $cups->id]), ['queue' => 'lab3', 'admin_password' => self::PASSWORD])->assertSessionHasErrors('queue_remove');
        $this->assertCount($calls, FakePrintServerRunner::$calls);

        $this->actingAs($admin)->post(route('admin.printing.servers.queues.remove', ['serverId' => $cups->id]), ['queue' => 'spare', 'admin_password' => self::PASSWORD])->assertSessionHas('status');
        $this->assertSame(1, DB::table('print_server_changes')->where('action', 'remove_queue')->where('queue_name', 'spare')->count());

        $page = $this->actingAs($admin)->get(route('admin.printing.servers'))->assertOk()->assertSee('data-queue-changes', false);
        $this->assertStringNotContainsString('PRIVKEY-XYZ-123', $page->getContent());
    }

    public function test_a_failed_validation_never_flashes_the_admin_password(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, self::ALL);
        $cups = $this->cups($t, $this->sshConfig(), ['ssh_private_key' => 'PRIVKEY-XYZ-123']);

        // queue is 100 characters (max 80): validate() redirects back with the old input.
        $this->actingAs($admin)->post(route('admin.printing.servers.queues.create', ['serverId' => $cups->id]), ['queue' => str_repeat('q', 100), 'device_uri' => 'ipp://h/x', 'admin_password' => self::PASSWORD])
            ->assertSessionHasErrors('queue');
        $this->assertArrayNotHasKey('admin_password', (array) session('_old_input', []));
        $this->actingAs($admin)->post(route('admin.printing.servers.queues.remove', ['serverId' => $cups->id]), ['queue' => str_repeat('q', 100), 'admin_password' => self::PASSWORD])
            ->assertSessionHasErrors('queue');
        $this->assertArrayNotHasKey('admin_password', (array) session('_old_input', []));
    }

    public function test_the_servers_page_shows_whether_a_server_answers_and_the_checklist_links_to_it(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, self::ALL);
        $cups = $this->cups($t, [], ['ssh_private_key' => 'TOPSECRETKEY-77']);
        $cups->forceFill(['enabled' => true, 'state' => ConnectorInstance::STATE_DEGRADED, 'last_error' => 'refused by TOPSECRETKEY-77'])->save();
        $page = $this->actingAs($admin)->get(route('admin.printing.servers'))->assertOk();
        $page->assertSee('Does not answer')->assertSee('Test the connection')->assertDontSee('TOPSECRETKEY-77');
        $step = Tenancy::runForTenant($t, fn () => collect(app(PrintingSetupChecklist::class)->build()['steps'])->keyBy('key'));
        $this->assertStringContainsString('#server-'.$cups->id, $step['reachable']['url']);
        $this->assertSame(route('admin.enroll-devices'), $step['pcs']['url']); // no Windows PC yet
    }

    public function test_the_script_allows_the_dms_server_and_prints_the_cups_certificate(): void
    {
        $pair = PrintServerSetupScript::newKeyPair();
        $base = ['user' => 'dms-print', 'subnet' => '10.20.30.0/24', 'public_key' => $pair['public'], 'samba' => false];
        $with = PrintServerSetupScript::build($base + ['dms_host' => '192.168.1.5']);
        $this->assertStringContainsString("DMS_HOST='192.168.1.5'", $with);
        $this->assertStringContainsString('ufw allow from "$DMS_HOST" to any port 22', $with);
        $this->assertStringContainsString('/etc/cups/ssl/', $with);
        $this->assertStringContainsString("DMS_HOST=''", PrintServerSetupScript::build($base));
        foreach (['192.168.1.5; id', '1.2.3.4/24', 'host.example', '$(id)'] as $bad) {
            try {
                PrintServerSetupScript::build($base + ['dms_host' => $bad]);
                $this->fail('accepted '.$bad);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ------------------------------------------------------------ key and script

    public function test_generating_a_key_never_exposes_the_private_key(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, self::ALL);
        $noIntegrations = $this->user($t, ['printing.view', 'printing.manage']);
        $cups = $this->cups($t);
        $url = route('admin.printing.servers.setup.key', ['serverId' => $cups->id]);

        $this->actingAs($noIntegrations)->post($url, ['ssh_user' => 'dms-print', 'admin_password' => self::PASSWORD])->assertForbidden();
        $this->actingAs($admin)->post($url, ['ssh_user' => 'dms-print', 'admin_password' => 'nope'])->assertSessionHasErrors('setup_key');
        $this->actingAs($admin)->post($url, ['ssh_user' => 'root', 'admin_password' => self::PASSWORD])->assertSessionHasErrors('setup_key');
        $this->actingAs($admin)->post($url, ['ssh_user' => "a'; id #", 'admin_password' => self::PASSWORD])->assertSessionHasErrors('setup_key');
        $this->assertEmpty($cups->fresh()->secrets['ssh_private_key'] ?? null);

        $response = $this->actingAs($admin)->post($url, ['ssh_user' => 'dms-print', 'admin_password' => self::PASSWORD]);
        $response->assertRedirect()->assertSessionHas('setup_public_key');
        $stored = (string) $cups->fresh()->secrets['ssh_private_key'];
        $this->assertStringContainsString('BEGIN OPENSSH PRIVATE KEY', $stored);
        $this->assertTrue((bool) ($cups->fresh()->config['ssh_enabled'] ?? false));
        $this->assertSame('dms-print', $cups->fresh()->config['ssh_user']);

        $session = json_encode(session()->all());
        $this->assertStringNotContainsString('PRIVATE KEY', (string) $session);
        $page = $this->actingAs($admin)->get(route('admin.printing.servers'))->assertOk()->assertSee('ssh-ed25519');
        $body = $page->getContent();
        $this->assertStringNotContainsString('PRIVATE KEY', $body);
        $this->assertStringNotContainsString(substr($stored, 40, 30), $body);
        foreach (Tenancy::runForTenant($t, fn () => AuditLog::query()->get()) as $row) {
            $this->assertStringNotContainsString('PRIVATE KEY', json_encode([$row->before, $row->after]));
        }
        $this->assertTrue(Tenancy::runForTenant($t, fn () => AuditLog::query()->where('action', 'integration.secret_set')->exists()));

        // A second key needs an explicit replace.
        $this->actingAs($admin)->post($url, ['ssh_user' => 'dms-print', 'admin_password' => self::PASSWORD])->assertSessionHasErrors('setup_key');
        $this->actingAs($admin)->post($url, ['ssh_user' => 'dms-print', 'admin_password' => self::PASSWORD, 'replace' => 1])->assertSessionHas('setup_public_key');
        $this->assertNotSame($stored, (string) $cups->fresh()->secrets['ssh_private_key']);
    }

    public function test_the_script_is_built_from_the_stored_key_and_validated_input(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, self::ALL);
        $pair = PrintServerSetupScript::newKeyPair();
        $cups = $this->cups($t, [], ['ssh_private_key' => $pair['private']]);
        $url = route('admin.printing.servers.setup.script', ['serverId' => $cups->id]);

        foreach ([['ssh_user' => "x'; rm -rf / #", 'subnet' => '10.0.0.0/24'], ['ssh_user' => 'dms-print', 'subnet' => '10.0.0.0/24; reboot'], ['ssh_user' => 'dms-print', 'subnet' => '0.0.0.0/0'], ['ssh_user' => 'dms-print', 'subnet' => '10.0.0.0/24$(id)'], ['ssh_user' => 'sudo', 'subnet' => '10.0.0.0/24']] as $bad) {
            $this->actingAs($admin)->post($url, $bad)->assertSessionHasErrors('setup_script')->assertSessionMissing('setup_script');
        }
        $this->actingAs($admin)->post($url, ['ssh_user' => 'dms-print', 'subnet' => '192.168.10.0/24', 'samba' => 1])->assertSessionHas('setup_script');
        $page = $this->actingAs($admin)->withSession(['setup_script' => ['server' => $cups->id, 'script' => PrintServerSetupScript::build(['user' => 'dms-print', 'subnet' => '192.168.10.0/24', 'public_key' => $pair['public'], 'samba' => true]), 'public_key' => $pair['public']]])->get(route('admin.printing.servers'))->assertOk();
        $page->assertSee('data-setup-script', false)->assertSee('DMS_USER=', false)->assertDontSee('PRIVATE KEY');

        $no = $this->actingAs($admin)->post(route('admin.printing.servers.setup.script', ['serverId' => $this->cups($t)->id]), ['ssh_user' => 'dms-print', 'subnet' => '192.168.10.0/24']);
        $no->assertSessionHasErrors('setup_script');
    }

    public function test_script_escapes_values_and_refuses_hostile_input(): void
    {
        $pair = PrintServerSetupScript::newKeyPair();
        $base = ['user' => 'dms-print', 'subnet' => '10.20.30.0/24', 'public_key' => $pair['public'], 'samba' => false];
        $script = PrintServerSetupScript::build($base);
        $this->assertStringContainsString("DMS_USER='dms-print'", $script);
        $this->assertStringContainsString("DMS_SUBNET='10.20.30.0/24'", $script);
        $this->assertStringContainsString("restrict {$pair['public']}", $script);
        $this->assertStringContainsString('usermod -aG lpadmin', $script);
        $this->assertStringContainsString('ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub', $script);
        $this->assertStringNotContainsString('NOPASSWD', $script);
        $this->assertStringNotContainsString('usermod -aG sudo', $script);
        $this->assertStringNotContainsString('named pipe', strtolower($script));
        $this->assertStringNotContainsString('smbd', $script); // Samba only when asked

        $withSamba = PrintServerSetupScript::build(array_merge($base, ['samba' => true]));
        $this->assertStringContainsString('load printers = yes', $withSamba);
        $this->assertStringContainsString('[printers]', $withSamba);
        $this->assertStringContainsString('rpc_daemon:spoolssd = fork', $withSamba);
        $this->assertStringNotContainsString('rpc_server:spoolss = embedded', $withSamba);
        $this->assertStringNotContainsString('named pipe', strtolower($withSamba));

        foreach (["x'; touch /tmp/pwn; '", 'a b', '$(id)', '`id`', 'Root', '-rf', '', str_repeat('a', 40), "dms\nroot", 'root', 'admin'] as $user) {
            $this->assertFalse(PrintServerSetupScript::validUser($user), $user);
        }
        foreach (["x'; touch /tmp/pwn; '", 'a b', '$(id)', '`id`', 'Root', '-rf', '', str_repeat('a', 40), "dms\nroot", 'root'] as $user) {
            try {
                PrintServerSetupScript::build(['user' => $user] + $base);
                $this->fail('accepted '.$user);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach (['10.0.0.0/24; id', '10.0.0.0/0', '10.0.0.0/7', '10.0.0.256/24', '010.0.0.0/24', '10.0.0.0', '$(id)', '10.0.0.0/24`id`', '::1/64'] as $subnet) {
            try {
                PrintServerSetupScript::build(['subnet' => $subnet] + $base);
                $this->fail('accepted '.$subnet);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach (['', 'ssh-rsa AAAA', "ssh-ed25519 AAAA'; id #", $pair['public']."\ncommand=\"id\" ssh-ed25519 AAAA", 'ssh-ed25519 '.str_repeat('A', 60).' evil;id'] as $key) {
            try {
                PrintServerSetupScript::build(['public_key' => $key] + $base);
                $this->fail('accepted a bad key');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame("'a'\\''b'", PrintServerSetupScript::quote("a'b"));
        $this->assertSame("'\$(id)'", PrintServerSetupScript::quote('$(id)'));
    }

    public function test_generated_script_is_valid_bash(): void
    {
        exec('bash --version', $ignored, $has);
        if ($has !== 0) {
            $this->markTestSkipped('bash is not installed here.');
        }
        $pair = PrintServerSetupScript::newKeyPair();
        foreach ([false, true] as $samba) {
            $file = tempnam(sys_get_temp_dir(), 'dmsps');
            file_put_contents($file, PrintServerSetupScript::build(['user' => 'dms-print', 'subnet' => '10.0.0.0/8', 'public_key' => $pair['public'], 'samba' => $samba]));
            $out = [];
            exec('bash -n '.escapeshellarg($file).' 2>&1', $out, $code);
            @unlink($file);
            $this->assertSame(0, $code, implode("\n", $out));
        }
    }

    public function test_key_pair_and_public_key_derivation(): void
    {
        $pair = PrintServerSetupScript::newKeyPair();
        $this->assertStringStartsWith('ssh-ed25519 ', $pair['public']);
        $this->assertStringContainsString('BEGIN OPENSSH PRIVATE KEY', $pair['private']);
        $this->assertSame($pair['public'], PrintServerSetupScript::publicKeyOf($pair['private']));
        $this->assertNull(PrintServerSetupScript::publicKeyOf('not a key'));
        $this->assertTrue(PrintServerSetupScript::validPublicKey($pair['public']));
    }

    public function test_fingerprint_can_be_pinned_and_is_validated(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, self::ALL);
        $cups = $this->cups($t);
        $url = route('admin.printing.servers.setup.fingerprint', ['serverId' => $cups->id]);
        $this->actingAs($admin)->post($url, ['fingerprint' => "SHA256:abc'; id"])->assertSessionHasErrors('setup_fingerprint');
        $good = 'SHA256:'.str_repeat('A', 43);
        $this->actingAs($admin)->post($url, ['fingerprint' => $good])->assertSessionHas('status');
        $this->assertSame($good, $cups->fresh()->config['ssh_host_key_sha256']);
    }

    public function test_setup_routes_do_not_cross_organizations(): void
    {
        $a = $this->tenant('org-a');
        $b = $this->tenant('org-b');
        $adminA = $this->user($a, self::ALL);
        $cupsB = $this->cups($b);
        foreach (['key' => ['ssh_user' => 'dms-print', 'admin_password' => self::PASSWORD], 'script' => ['ssh_user' => 'dms-print', 'subnet' => '10.0.0.0/24'], 'fingerprint' => ['fingerprint' => 'SHA256:'.str_repeat('A', 43)]] as $r => $body) {
            $this->actingAs($adminA)->post(route('admin.printing.servers.setup.'.$r, ['serverId' => $cupsB->id]), $body)->assertNotFound();
        }
        $this->assertEmpty($cupsB->fresh()->secrets['ssh_private_key'] ?? null);
    }

    // ------------------------------------------------------------ validation and manager

    public function test_print_server_validation_delegates_to_the_shared_rules(): void
    {
        foreach (['print.example.org', '10.0.0.1', 'a', '-bad', 'a..b', 'host name', "host\n", str_repeat('a', 64)] as $h) {
            $this->assertSame(PrintingRules::host($h), PrintServerValidation::host($h), $h);
        }
        foreach (['lab1', 'Lab_1.x-2', '-lab', 'a b', "lab\n", str_repeat('a', 81)] as $q) {
            $this->assertSame(PrintingRules::queue($q), PrintServerValidation::queue($q), $q);
        }
        $this->assertTrue(PrintServerValidation::deviceUri('ipp://10.0.0.5/ipp/print'));
        $this->assertTrue(PrintServerValidation::deviceUri('ipps://p.example.org:631/printers/a'));
        $this->assertTrue(PrintServerValidation::deviceUri('ipp://p.example.org'));
        $this->assertTrue(PrintServerValidation::deviceUri('socket://10.0.0.9:9100'));
        $this->assertFalse(PrintServerValidation::deviceUri('socket://10.0.0.9'));
        $this->assertFalse(PrintServerValidation::deviceUri('ipp://u:p@h/x'));
        $this->assertFalse(PrintServerValidation::deviceUri('ipp://h:99999/x'));
        $this->assertFalse(PrintServerValidation::deviceUri('http://h/x'));
        $this->assertFalse(PrintServerValidation::deviceUri('ipp://h/x?a=b'));
    }

    public function test_one_papercut_connector_per_organization_and_store_secret_is_audited_without_the_value(): void
    {
        $t = $this->tenant('org-a');
        $manager = app(\App\Services\Integrations\ConnectorManager::class);
        $input = ['server_host' => 'pc.example.org', 'licence_confirmed' => true, 'xmlrpc_token' => 'tok-1234', 'health_key' => 'key-1234'];
        Tenancy::runForTenant($t, function () use ($manager, $input) {
            $manager->create('papercut', 'PaperCut', $input);
            try {
                $manager->create('papercut', 'PaperCut 2', $input);
                $this->fail('a second PaperCut connector was created');
            } catch (\Illuminate\Validation\ValidationException) {
                $this->addToAssertionCount(1);
            }
            $this->assertSame(1, ConnectorInstance::query()->where('connector', 'papercut')->count());
        });
        $cups = $this->cups($t);
        Tenancy::runForTenant($t, fn () => $manager->storeSecret($cups->fresh(), 'ssh_private_key', 'SECRET-KEY-VALUE-9'));
        $this->assertStringNotContainsString('SECRET-KEY-VALUE-9', json_encode(Tenancy::runForTenant($t, fn () => AuditLog::query()->get()->map(fn ($r) => [$r->before, $r->after]))));
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        Tenancy::runForTenant($t, fn () => $manager->storeSecret($cups->fresh(), 'host', 'x'));
    }
}
