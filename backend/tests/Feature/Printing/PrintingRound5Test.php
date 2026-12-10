<?php

namespace Tests\Feature\Printing;

use App\Integrations\Support\SchemaValidator;
use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\Permission;
use App\Models\Printing\Printer;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Printing\PrintingRules;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ForcesMultiTenantMode;
use App\Services\Printing\PrintStatusText;
use Tests\TestCase;

/** Fifth GUI round: connector host validation and the default print server names. */
class PrintingRound5Test extends TestCase
{
    use ForcesMultiTenantMode;
    use RefreshDatabase;

    public function test_connector_host_schemas_refuse_an_octet_above_255(): void
    {
        foreach (['cups' => 'host', 'smb_print_server' => 'host', 'papercut' => 'server_host'] as $id => $field) {
            $class = ['cups' => \App\Integrations\Connectors\CupsConnector::class, 'smb_print_server' => \App\Integrations\Connectors\SmbPrintServerConnector::class, 'papercut' => \App\Integrations\Connectors\PaperCutConnector::class][$id];
            $schema = $class::manifest()->schema;
            $v = new SchemaValidator;
            foreach (['999.1.1.1', '300.2.2.2', '1.2.3.256'] as $bad) {
                $this->assertArrayHasKey($field, $v->validate($schema, [$field => $bad, 'licence_confirmed' => true]), "$id $bad");
            }
            foreach (['10.0.0.5', '255.255.255.255', 'print.example.org', 'srv1'] as $ok) {
                $this->assertArrayNotHasKey($field, $v->validate($schema, [$field => $ok, 'licence_confirmed' => true]), "$id $ok");
            }
        }
    }

    public function test_the_strict_host_pattern_matches_the_host_rule(): void
    {
        foreach (['999.1.1.1', '1.2.3.4', 'a.b', 'bad host!', '10.0.0'] as $h) {
            $this->assertSame(PrintingRules::host($h), preg_match('~'.PrintingRules::HOST_STRICT.'~', $h) === 1, $h);
        }
    }

    public function test_a_default_name_saved_in_turkish_shows_as_the_english_default(): void
    {
        $this->assertSame('CUPS print server', PrintStatusText::serverName('CUPS yazdırma sunucusu'));
        $this->assertTrue(PrintStatusText::isDefaultServerName('SMB yazdırma sunucusu (Samba veya Windows)'));
        $this->assertSame('Front desk CUPS', PrintStatusText::serverName('Front desk CUPS'));
        $this->assertFalse(PrintStatusText::isDefaultServerName('Front desk CUPS'));
    }

    private function admin(Tenant $t): User
    {
        $user = User::query()->create(['name' => 'U', 'email' => Str::lower(Str::random(10)).'@example.com', 'password' => 'password', 'is_active' => true, 'tenant_id' => $t->id]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $t->id, 'name' => 'r'.Str::random(5), 'slug' => 'r-'.Str::lower(Str::random(8))]);
        foreach (['printing.view', 'printing.manage', 'printing.deploy', 'settings.manage', 'devices.read', 'groups.read'] as $slug) {
            $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug])->id]);
        }
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    private function tenant(): Tenant
    {
        return Tenant::query()->create(['name' => 'Org r5', 'slug' => 'org-r5', 'status' => 'active']);
    }

    private function papercut(Tenant $t, bool $enabled): void
    {
        Tenancy::runForTenant($t, function () use ($enabled) {
            $i = new ConnectorInstance(['id' => (string) Str::uuid(), 'connector' => 'papercut', 'name' => 'PaperCut', 'enabled' => $enabled, 'scope' => 'tenant',
                'config' => ['server_host' => 'pc.example.org', 'allow_private_network' => true, 'licence_confirmed' => true], 'secrets' => ['xmlrpc_token' => 'x', 'health_key' => 'y']]);
            $i->state = $enabled ? ConnectorInstance::STATE_ENABLED : ConnectorInstance::STATE_DISABLED;
            $i->save();
        });
    }

    public function test_the_overview_waiting_note_follows_the_printer_authority(): void
    {
        $t = $this->tenant();
        $admin = $this->admin($t);
        Tenancy::runForTenant($t, fn () => Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'OLD-PC', 'os_name' => 'Windows 11', 'agent_version' => '1.0.0', 'status' => 'online', 'last_seen_at' => now()]));
        $this->actingAs($admin)->post(route('admin.printing.settings.update'), ['enabled' => '1', 'printer_authority' => 'dms'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk()->assertSee('data-agent-old-waiting', false)
            ->assertSee('No printer is assigned to these PCs')->assertDontSee('DMS has nothing to send them yet');

        $this->papercut($t, false);
        $this->actingAs($admin)->post(route('admin.printing.settings.update'), ['enabled' => '1', 'printer_authority' => 'papercut_print_deploy']);
        $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk()
            ->assertSee('DMS has nothing to send them yet')->assertDontSee('No printer is assigned to these PCs');
    }

    public function test_papercut_actions_are_hidden_while_the_connector_is_off(): void
    {
        $t = $this->tenant();
        $admin = $this->admin($t);
        $this->papercut($t, false);
        $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk()
            ->assertSee('data-papercut-actions-off', false)->assertDontSee('data-papercut-check', false)->assertDontSee(route('admin.printing.papercut.refresh'), false);

        Tenancy::runForTenant($t, fn () => ConnectorInstance::query()->where('connector', 'papercut')->update(['enabled' => true, 'state' => ConnectorInstance::STATE_ENABLED]));
        $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk()
            ->assertDontSee('data-papercut-actions-off', false)->assertSee('data-papercut-check', false);
    }

    public function test_server_setup_validation_names_the_field_label_not_the_key(): void
    {
        $t = $this->tenant();
        $admin = $this->admin($t);
        $cups = Tenancy::runForTenant($t, fn () => ConnectorInstance::query()->create(['id' => (string) Str::uuid(), 'connector' => 'cups', 'name' => 'C', 'enabled' => true, 'config' => ['host' => 'print.example.org', 'ipp_port' => 631, 'use_tls' => true], 'secrets' => []]));
        $response = $this->actingAs($admin)->post(route('admin.printing.servers.setup.script', ['serverId' => $cups->id]), []);
        $errors = $response->assertSessionHasErrors(['ssh_user', 'subnet'])->baseResponse->getSession()->get('errors')->getBag('default');
        $this->assertStringNotContainsString('ssh_user', $errors->first('ssh_user'));
        $this->assertStringContainsString('SSH user', $errors->first('ssh_user'));
        $this->assertStringContainsString('may print from this subnet', $errors->first('subnet'));
    }

    public function test_the_edit_page_states_how_many_pcs_a_printer_reaches_once(): void
    {
        $t = $this->tenant();
        $admin = $this->admin($t);
        $printer = Tenancy::runForTenant($t, fn () => Printer::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 1', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/lab1', 'enabled' => true]));
        $edit = $this->actingAs($admin)->get(route('admin.printing.printers.edit', ['printerId' => $printer->id]))->assertOk();
        $this->assertSame(1, substr_count($edit->getContent(), 'This printer reaches'));
        $edit->assertDontSee('data-preview-reach', false);
        $this->actingAs($admin)->get(route('admin.printing.printers.create'))->assertOk()->assertSee('data-preview-reach', false);
    }
}
