<?php

namespace Tests\Feature\Printing;

use App\Integrations\Support\SafeUrl;
use App\Models\ConnectorInstance;
use App\Models\Permission;
use App\Models\Printing\Printer;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Integrations\ConnectorManager;
use App\Services\Printing\Server\PrintServerException;
use App\Services\Printing\Server\SmbClientRunner;
use App\Services\Printing\Server\SmbShareLister;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ForcesMultiTenantMode;
use Tests\TestCase;

/** Listing the shared printers of a Windows or Samba print server (smbclient -g, read only) and adding them as printers. */
class WindowsSharesTest extends TestCase
{
    use ForcesMultiTenantMode;
    use RefreshDatabase;

    private const PASSWORD = 'S3cret-Pw-77';

    private const WINDOWS = "Disk|C\$|Default share\nIPC|IPC\$|Remote IPC\nPrinter|print\$|Printer Drivers\nPrinter|HP-LaserJet|Floor 1\nPrinter|Lab1|Lab one\nDisk|Docs|Files\nPrinter|bad;name|x\nPrinter|Front\"Desk|x\nPrinter|Hidden\$|x\nWorkgroup|WORKGROUP|SRV\n";

    protected function tearDown(): void
    {
        SafeUrl::useResolver(null);
        parent::tearDown();
    }

    private function tenant(string $slug): Tenant
    {
        return Tenant::query()->create(['name' => 'Org '.$slug, 'slug' => $slug, 'status' => 'active']);
    }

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

    private function smb(Tenant $t, array $config = [], array $secrets = []): ConnectorInstance
    {
        return Tenancy::runForTenant($t, fn () => ConnectorInstance::query()->create([
            'id' => (string) Str::uuid(), 'connector' => 'smb_print_server', 'name' => 'Windows print '.$t->slug, 'enabled' => true,
            'config' => array_merge(['host' => 'print.example.org', 'cups_backend' => false, 'allow_private_network' => true], $config), 'secrets' => $secrets,
        ]));
    }

    private function fake(array $result): object
    {
        $fake = new class implements SmbClientRunner {
            public array $calls = [];
            public array $authFiles = [];
            public array $result = [];

            public function run(array $command, int $timeoutSeconds): array
            {
                $this->calls[] = [$command, $timeoutSeconds];
                $i = array_search('-A', $command, true);
                if ($i !== false) {
                    $this->authFiles[] = ['path' => $command[$i + 1], 'body' => (string) file_get_contents($command[$i + 1]), 'mode' => fileperms($command[$i + 1]) & 0777];
                }

                return $this->result;
            }
        };
        $fake->result = $result;
        SafeUrl::useResolver(fn () => ['10.1.2.3']);

        return $fake;
    }

    private function lister(object $fake): SmbShareLister
    {
        return new SmbShareLister(app(ConnectorManager::class), $fake);
    }

    public function test_the_parser_keeps_only_usable_printer_shares(): void
    {
        $r = SmbShareLister::parse(self::WINDOWS);
        $this->assertSame([['name' => 'HP-LaserJet', 'comment' => 'Floor 1'], ['name' => 'Lab1', 'comment' => 'Lab one']], $r['shares']);
        $this->assertSame(4, $r['dropped']);
        // Visible printer shares DMS cannot use are named (so the page can say what to do); hidden ones ($) are not.
        $this->assertSame(['bad;name', 'Front"Desk'], $r['unusable']);
    }

    public function test_a_share_name_with_single_spaces_is_listed(): void
    {
        $r = SmbShareLister::parse("Printer|Front Desk|x\nPrinter|Bad  |x\nPrinter| Lead|y\n");
        $this->assertSame(['Front Desk', 'Bad', 'Lead'], array_column($r['shares'], 'name'));
        $this->assertSame([], $r['unusable']);
    }

    public function test_the_parser_handles_samba_output_and_limits(): void
    {
        $samba = "Disk|print\$|Printer Drivers\nPrinter|Office-Laser|Samba printer\nPrinter|office-laser|dup\nIPC|IPC\$|IPC Service\nPrinter|Second_Floor.2|\n";
        $r = SmbShareLister::parse($samba);
        $this->assertSame(['Office-Laser', 'Second_Floor.2'], array_column($r['shares'], 'name'));
        $this->assertSame(1, $r['dropped']);

        $many = '';
        for ($i = 0; $i < 600; $i++) {
            $many .= "Printer|p{$i}|c\n";
        }
        $this->assertCount(500, SmbShareLister::parse($many)['shares']);
    }

    public function test_the_password_is_in_a_0600_auth_file_never_on_the_command_line_and_the_file_is_removed(): void
    {
        $t = $this->tenant('org-a');
        $server = $this->smb($t, ['smb_user' => 'CORP\\svc-print'], ['smb_password' => self::PASSWORD]);
        $fake = $this->fake(['exit' => 0, 'stdout' => self::WINDOWS, 'stderr' => '']);

        $out = Tenancy::runForTenant($t, fn () => $this->lister($fake)->list($server));

        $this->assertSame(['HP-LaserJet', 'Lab1'], array_column($out['shares'], 'name'));
        [$command, $timeout] = $fake->calls[0];
        $this->assertSame(['smbclient', '-g', '-L', '10.1.2.3', '-A'], array_slice($command, 0, 5));
        $this->assertStringNotContainsString(self::PASSWORD, implode(' ', $command));
        $this->assertStringNotContainsString('svc-print', implode(' ', $command));
        $this->assertSame(SmbShareLister::TIMEOUT, $timeout);
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame(0600, $fake->authFiles[0]['mode']);
        }
        $this->assertSame("username=svc-print\npassword=".self::PASSWORD."\ndomain=CORP\n", $fake->authFiles[0]['body']);
        $this->assertFileDoesNotExist($fake->authFiles[0]['path']);
    }

    public function test_without_an_account_it_tries_anonymously(): void
    {
        $t = $this->tenant('org-a');
        $fake = $this->fake(['exit' => 0, 'stdout' => self::WINDOWS, 'stderr' => '']);
        Tenancy::runForTenant($t, fn () => $this->lister($fake)->list($this->smb($t)));
        $this->assertSame(['smbclient', '-g', '-L', '10.1.2.3', '-N'], $fake->calls[0][0]);
    }

    public function test_access_denied_says_to_add_an_account_and_never_leaks_the_password(): void
    {
        $t = $this->tenant('org-a');
        $fake = $this->fake(['exit' => 1, 'stdout' => '', 'stderr' => 'session setup failed: NT_STATUS_ACCESS_DENIED']);
        try {
            Tenancy::runForTenant($t, fn () => $this->lister($fake)->list($this->smb($t)));
            $this->fail('expected an exception');
        } catch (PrintServerException $e) {
            $this->assertSame('The print server does not list its printers without signing in. Add a username and password in the server settings.', $e->getMessage());
        }

        $fake = $this->fake(['exit' => 1, 'stdout' => '', 'stderr' => 'tree connect failed: NT_STATUS_LOGON_FAILURE for '.self::PASSWORD]);
        try {
            Tenancy::runForTenant($t, fn () => $this->lister($fake)->list($this->smb($t, ['smb_user' => 'u'], ['smb_password' => self::PASSWORD])));
            $this->fail('expected an exception');
        } catch (PrintServerException $e) {
            $this->assertStringContainsString('refused the user name or password', $e->getMessage());
            $this->assertStringNotContainsString(self::PASSWORD, $e->getMessage());
        }
    }

    public function test_unreachable_missing_tool_and_timeout_have_plain_messages(): void
    {
        $t = $this->tenant('org-a');
        foreach ([[1, 'Connection to 10.1.2.3 failed (Error NT_STATUS_HOST_UNREACHABLE)', 'could not reach'], [127, 'smbclient: not found', 'not installed'], [124, 'timed out', 'did not answer in time']] as [$exit, $err, $expect]) {
            $fake = $this->fake(['exit' => $exit, 'stdout' => '', 'stderr' => $err]);
            try {
                Tenancy::runForTenant($t, fn () => $this->lister($fake)->list($this->smb($t)));
                $this->fail('expected an exception');
            } catch (PrintServerException $e) {
                $this->assertStringContainsString($expect, $e->getMessage());
            }
        }
    }

    public function test_a_host_that_is_not_allowed_never_reaches_the_tool(): void
    {
        $t = $this->tenant('org-a');
        $fake = $this->fake(['exit' => 0, 'stdout' => self::WINDOWS, 'stderr' => '']);
        SafeUrl::useResolver(fn () => ['127.0.0.1']);
        try {
            Tenancy::runForTenant($t, fn () => $this->lister($fake)->list($this->smb($t)));
            $this->fail('expected an exception');
        } catch (PrintServerException) {
            $this->assertSame([], $fake->calls);
        }
    }

    public function test_the_page_lists_shares_and_add_creates_smb_printers_and_skips_existing(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, ['printing.view', 'printing.manage']);
        $server = $this->smb($t);
        $fake = $this->fake(['exit' => 0, 'stdout' => self::WINDOWS, 'stderr' => '']);
        $this->app->instance(SmbShareLister::class, $this->lister($fake));
        Tenancy::runForTenant($t, fn () => Printer::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab1', 'kind' => 'smb', 'connector_instance_id' => $server->id, 'queue_name' => 'Lab1', 'enabled' => true]));

        $this->actingAs($admin)->get(route('admin.printing.windows-shares', ['serverId' => $server->id]))->assertOk()
            ->assertSee('HP-LaserJet')->assertDontSee('print$')->assertDontSee('IPC$')->assertDontSee('Docs')->assertSee('data-share="Lab1"', false)
            // Nothing is ticked for the person: with a hundred shares, ticked-by-default added every one of them on the test bed.
            ->assertSee('value="HP-LaserJet" aria-label="HP-LaserJet" data-pick>', false)->assertDontSee(' checked>', false)
            ->assertSee('data-select-all', false)->assertSee('data-shares-count', false);
        $this->actingAs($admin)->get(route('admin.printing.servers'))->assertOk()->assertSee('List shared printers');

        $this->actingAs($admin)->post(route('admin.printing.windows-shares.add', ['serverId' => $server->id]), ['shares' => ['HP-LaserJet', 'Lab1', 'Docs', 'Nope']])
            ->assertRedirect(route('admin.printing.printers.index'))->assertSessionHas('status', '1 printer added. Choose who gets it.');
        $rows = Tenancy::runForTenant($t, fn () => Printer::query()->orderBy('name')->get());
        $this->assertSame(['HP-LaserJet', 'Lab1'], $rows->pluck('name')->all());
        $this->assertSame('smb', $rows->first()->kind);
        $this->assertSame($server->id, $rows->first()->connector_instance_id);

        $this->actingAs($admin)->post(route('admin.printing.windows-shares.add', ['serverId' => $server->id]), ['shares' => ['HP-LaserJet']])
            ->assertSessionHas('printing_error');
    }

    public function test_a_failed_listing_returns_to_the_servers_page_with_the_message(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, ['printing.view', 'printing.manage']);
        $server = $this->smb($t);
        $this->app->instance(SmbShareLister::class, $this->lister($this->fake(['exit' => 1, 'stdout' => '', 'stderr' => 'NT_STATUS_LOGON_FAILURE'])));
        $this->actingAs($admin)->get(route('admin.printing.windows-shares', ['serverId' => $server->id]))
            ->assertRedirect(route('admin.printing.servers'))->assertSessionHas('printing_error');
    }

    public function test_it_needs_printing_manage_and_refuses_another_organizations_server(): void
    {
        $a = $this->tenant('org-a');
        $b = $this->tenant('org-b');
        $serverB = $this->smb($b);
        $this->app->instance(SmbShareLister::class, $this->lister($this->fake(['exit' => 0, 'stdout' => self::WINDOWS, 'stderr' => ''])));
        $viewer = $this->user($a, ['printing.view']);
        $admin = $this->user($a, ['printing.view', 'printing.manage']);

        $this->actingAs($viewer)->get(route('admin.printing.windows-shares', ['serverId' => $serverB->id]))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.printing.windows-shares.add', ['serverId' => $serverB->id]), ['shares' => ['Lab1']])->assertForbidden();
        $this->actingAs($admin)->get(route('admin.printing.windows-shares', ['serverId' => $serverB->id]))->assertNotFound();
        $this->actingAs($admin)->post(route('admin.printing.windows-shares.add', ['serverId' => $serverB->id]), ['shares' => ['Lab1']])->assertNotFound();
        $this->assertSame(0, Printer::query()->withoutGlobalScopes()->count());
    }

    public function test_the_list_page_and_the_servers_card_are_turkish(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t, ['printing.view', 'printing.manage', 'settings.manage']);
        $server = $this->smb($t);
        $this->app->instance(SmbShareLister::class, $this->lister($this->fake(['exit' => 0, 'stdout' => self::WINDOWS, 'stderr' => ''])));
        $localizer = app(\App\Support\UiTextLocalizer::class);
        $missing = [];
        foreach ([route('admin.printing.windows-shares', ['serverId' => $server->id]), route('admin.printing.servers')] as $url) {
            $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
            foreach ($localizer->untranslated($html, 'tr', ['Lab', 'LaserJet', 'HP', 'Windows', 'org-a', 'Org', 'example', 'Floor', 'Lab1', 'Lab one', 'Samba', 'CUPS', 'Super', 'Admin']) as $phrase) {
                $missing[$phrase][] = $url;
            }
        }
        // The servers page also holds text of other parts that is checked by their own tests: only this card is checked here.
        $mine = array_filter($missing, fn ($urls, $phrase) => $phrase === 'HP-LaserJet' ? false : (str_contains($phrase, 'hared printer') || str_contains($phrase, 'Windows and Samba')) || in_array('list', array_map(fn ($u) => str_contains($u, 'windows-shares') ? 'list' : 'servers', $urls), true), ARRAY_FILTER_USE_BOTH);
        $this->assertSame([], $mine);
    }

    public function test_the_connector_has_an_optional_account_and_the_password_is_a_secret(): void
    {
        $schema = \App\Integrations\Connectors\SmbPrintServerConnector::manifest()->schema;
        $this->assertTrue($schema['properties']['smb_password']['x-secret']);
        $this->assertArrayNotHasKey('x-secret', $schema['properties']['smb_user']);
        $this->assertNotContains('smb_user', $schema['required']);
        $this->assertNotContains('smb_password', $schema['required']);
    }
}
