<?php

namespace Tests\Feature\Printing;

use App\Models\Device;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Printing\PrintingOverview;
use App\Services\Printing\PrintStatusText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Sixth GUI round: a PC nothing is meant for is not "refused", and the print server choices show their address. */
class PrintingRound6Test extends TestCase
{
    use PrintingSyncFixtures;
    use RefreshDatabase;

    private function admin(): User
    {
        $user = User::query()->create(['name' => 'U', 'email' => Str::lower(Str::random(10)).'@example.com', 'password' => 'password', 'is_active' => true]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'r'.Str::random(5), 'slug' => 'r-'.Str::lower(Str::random(8))]);
        foreach (['printing.view', 'printing.manage', 'printing.deploy', 'settings.manage', 'devices.read', 'groups.read'] as $slug) {
            $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug])->id]);
        }
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    public function test_a_pc_with_no_printer_and_an_old_agent_is_not_shown_as_refused(): void
    {
        $this->printingOn();
        $assigned = $this->makeDevice(['agent_version' => '1.9.6']);
        $other = $this->makeDevice(['agent_version' => '1.9.6']);
        $this->assign($this->ippPrinter('Lab laser'), 'device', $assigned->id);

        $a = app(PrintingOverview::class)->forDevice($assigned);
        $b = app(PrintingOverview::class)->forDevice($other);
        $this->assertSame('refused', $a['sync_status']);
        $this->assertNotSame('refused', $b['sync_status']);

        $page = $this->actingAs($this->admin())->get(route('admin.devices.show', ['deviceId' => $other->id]))->assertOk();
        $page->assertSee('No printers are assigned to this PC.')->assertDontSee('<strong>Refused</strong>', false);
        $this->assertSame(1, app(PrintingOverview::class)->summary()['refused_total']);
    }

    public function test_the_server_choice_names_the_address(): void
    {
        $this->assertSame('CUPS print server (172.16.43.124)', PrintStatusText::serverChoice('CUPS print server', '172.16.43.124'));
        $this->assertSame('Front desk', PrintStatusText::serverChoice('Front desk', ''));
    }

    public function test_the_other_pcs_note_appears_next_to_the_refused_list(): void
    {
        $this->printingOn();
        $in = $this->makeDevice(['agent_version' => '1.9.6']);
        $this->makeDevice(['agent_version' => '1.9.6']);
        $this->assign($this->ippPrinter('Lab laser'), 'device', $in->id);
        $this->actingAs($this->admin())->get(route('admin.printing.index'))->assertOk()->assertSee('other PC(s) need agent');
    }

    public function test_setup_validation_uses_short_names(): void
    {
        $this->printingOn();
        $cups = \App\Models\ConnectorInstance::query()->create(['id' => (string) Str::uuid(), 'connector' => 'cups', 'name' => 'C', 'enabled' => true, 'config' => ['host' => 'print.example.org'], 'secrets' => []]);
        $admin = $this->admin();
        $errors = $this->actingAs($admin)->post(route('admin.printing.servers.setup.key', ['serverId' => $cups->id]), ['ssh_user' => 'dms'])->assertSessionHasErrors(['admin_password'])->baseResponse->getSession()->get('errors')->getBag('default');
        $this->assertSame('The admin password field is required.', $errors->first('admin_password'));
        $errors = $this->actingAs($admin)->post(route('admin.printing.servers.setup.script', ['serverId' => $cups->id]), ['ssh_user' => 'dms'])->assertSessionHasErrors(['subnet'])->baseResponse->getSession()->get('errors')->getBag('default');
        $this->assertSame('The subnet field is required.', $errors->first('subnet'));
    }
}
