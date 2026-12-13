<?php

namespace Tests\Feature\Printing;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Printing\PrintProfileTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Browser re-test round 9: the import preview, the PaperCut server form. */
class PrintingRound9Test extends TestCase
{
    use PrintingSyncFixtures;
    use RefreshDatabase;

    private function admin(): User
    {
        $user = User::query()->create(['name' => 'U', 'email' => Str::lower(Str::random(10)).'@example.com', 'password' => 'password', 'is_active' => true]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'r'.Str::random(5), 'slug' => 'r-'.Str::lower(Str::random(8))]);
        foreach (['printing.view', 'printing.manage', 'printing.deploy', 'settings.manage', 'devices.read', 'groups.read', 'packages.write'] as $slug) {
            $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug])->id]);
        }
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    private function importJson(array $profile, array $printers): string
    {
        return (string) json_encode(['format' => 'dms.print-profile.v1', 'profile' => $profile + ['name' => 'Imported'], 'printers' => $printers]);
    }

    public function test_a_printer_with_a_problem_is_not_also_listed_as_a_new_printer(): void
    {
        $plan = app(PrintProfileTransfer::class)->plan($this->importJson(['priority' => 5000, 'default_printer_mode' => 'bogus', 'papercut_mode' => 'maybe'], [
            ['name' => 'Good', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org/printers/a'],
            ['name' => 'Wrong url', 'kind' => 'ipp', 'ipp_url' => 'ftp://print.example.org/x'],
        ]));
        $actions = array_column($plan['printers'], 'action', 'name');
        $this->assertSame('create', $actions['Good']);
        $this->assertSame('error', $actions['Wrong url']);
        $text = implode("\n", $plan['errors']);
        $this->assertStringContainsString('the file has "5000"', $text);
        $this->assertStringContainsString('the file has "bogus"', $text);
        $this->assertStringContainsString('the file has "maybe"', $text);
    }

    public function test_the_preview_page_shows_a_problem_printer_only_with_its_problem_and_escapes_the_value(): void
    {
        $admin = $this->admin();
        $json = $this->importJson(['default_printer_mode' => '<b>x</b>'], [['name' => 'Wrong url', 'kind' => 'ipp', 'ipp_url' => 'ftp://print.example.org/x']]);
        $page = $this->actingAs($admin)->followingRedirects()->post(route('admin.printing.profiles.import.preview'), ['file' => UploadedFile::fake()->createWithContent('p.json', $json)])->assertOk();
        $html = $page->getContent();
        $this->assertStringContainsString('cannot be imported', $html);
        $this->assertStringNotContainsString('is added as a new printer', $html);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
    }

    public function test_the_papercut_server_form_shows_every_error_at_once(): void
    {
        $admin = $this->admin();
        $errors = fn ($r) => $r->baseResponse->getSession()->get('errors')->getBag('default');

        $both = $this->actingAs($admin)->post(route('admin.printing.papercut-client.server'), ['server_ip' => '999.1.1.1', 'server_port' => 0]);
        $this->assertTrue($errors($both)->has('server_port'));
        $this->assertTrue($errors($both)->has('server_ip'));

        $ipOnly = $this->actingAs($admin)->post(route('admin.printing.papercut-client.server'), ['server_ip' => '999.1.1.1', 'server_port' => 9191]);
        $this->assertTrue($errors($ipOnly)->has('server_ip'));
        $this->assertFalse($errors($ipOnly)->has('server_port'));

        $ok = $this->actingAs($admin)->post(route('admin.printing.papercut-client.server'), ['server_ip' => '10.0.0.10', 'server_port' => 9191]);
        $ok->assertSessionHasNoErrors();
    }
}
