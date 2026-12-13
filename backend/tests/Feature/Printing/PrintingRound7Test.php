<?php

namespace Tests\Feature\Printing;

use App\Models\AuditLog;
use App\Models\ConnectorInstance;
use App\Models\DeviceGroup;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\Permission;
use App\Models\Printing\Printer;
use App\Models\Printing\PrintDeviceSync;
use App\Models\Printing\PrintProfile;
use App\Models\Printing\PrintProfilePrinter;
use App\Models\Printing\PrintTicket;
use App\Models\Role;
use App\Models\User;
use App\Services\Printing\PrinterService;
use App\Services\Printing\PrintingSetupChecklist;
use App\Services\Printing\PrintProfileService;
use App\Services\Printing\PrintProfileTransfer;
use App\Services\Printing\PrintTicketXml;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Browser test round after 0.13: printer names, import checks, notices, PrintTickets list, inline errors and the print server forms. */
class PrintingRound7Test extends TestCase
{
    use PrintingSyncFixtures;
    use RefreshDatabase;

    private const PSF = 'http://schemas.microsoft.com/windows/2003/08/printing/printschemaframework';

    private function admin(array $extra = []): User
    {
        $user = User::query()->create(['name' => 'U', 'email' => Str::lower(Str::random(10)).'@example.com', 'password' => 'password', 'is_active' => true]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'r'.Str::random(5), 'slug' => 'r-'.Str::lower(Str::random(8))]);
        foreach (array_merge(['printing.view', 'printing.manage', 'printing.deploy', 'settings.manage', 'devices.read', 'groups.read', 'packages.write'], $extra) as $slug) {
            $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug])->id]);
        }
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    private function profile(string $name, array $printers = [], array $extra = []): PrintProfile
    {
        return app(PrintProfileService::class)->create($extra + ['name' => $name, 'printers' => array_map(fn ($p) => ['printer_id' => $p->id], $printers)]);
    }

    private function ticket(string $name = 'Lab settings'): PrintTicket
    {
        $xml = PrintTicketXml::clean('<?xml version="1.0"?><psf:PrintTicket xmlns:psf="'.self::PSF.'" version="1"><psf:Feature name="psk:PageOutputColor"/></psf:PrintTicket>');

        return PrintTicket::query()->create(['id' => (string) Str::uuid(), 'name' => $name, 'source' => 'upload', 'xml' => $xml, 'sha256' => hash('sha256', $xml)]);
    }

    private function importJson(array $profile = [], array $printers = [], array $top = []): string
    {
        return (string) json_encode($top + ['format' => 'dms.print-profile.v1', 'profile' => $profile + ['name' => 'Imported'], 'printers' => $printers]);
    }

    private function upload(string $json): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('profile.json', $json);
    }

    // 1 -----------------------------------------------------------------------------------------------------------------------

    public function test_the_default_mode_radio_stays_on_none_after_a_validation_error(): void
    {
        $this->printingOn();
        $this->ippPrinter('Lab 1');
        $admin = $this->admin();
        $page = $this->actingAs($admin)->from(route('admin.printing.profiles.create'))->followingRedirects()->post(route('admin.printing.profiles.store'), [
            'name' => '', 'priority' => 50, 'default_printer_mode' => 'none', 'default_printer_id' => '', 'papercut_mode' => 'inherit',
        ])->assertOk();
        $html = $page->getContent();
        $this->assertMatchesRegularExpression('/name="default_printer_mode" value="none"\s+checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="default_printer_mode" value="set_once"\s+checked/', $html);

        // The next submit with no default printer and mode none is valid.
        $this->actingAs($admin)->post(route('admin.printing.profiles.store'), [
            'name' => 'No default', 'priority' => 50, 'default_printer_mode' => 'none', 'default_printer_id' => null, 'papercut_mode' => 'inherit',
        ])->assertSessionHasNoErrors();
        $this->assertSame('none', PrintProfile::query()->where('name', 'No default')->firstOrFail()->default_printer_mode);
    }

    // 2 -----------------------------------------------------------------------------------------------------------------------

    public function test_printer_names_are_unique_ignoring_case_everywhere(): void
    {
        $service = app(PrinterService::class);
        $service->create(['kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org/printers/a', 'name' => 'Lab One', 'enabled' => true]);

        try {
            $service->create(['kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org/printers/b', 'name' => 'lab one', 'enabled' => true]);
            $this->fail('A name that differs only in case was accepted.');
        } catch (ValidationException $e) {
            $this->assertSame('A printer with this name already exists.', $e->errors()['name'][0]);
        }

        $other = $service->create(['kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org/printers/c', 'name' => 'Lab Two', 'enabled' => true]);
        try {
            $service->update($other, ['name' => 'LAB ONE']);
            $this->fail('Renaming to an existing name in other case was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
        }
        $service->update($other, ['name' => 'LAB TWO']); // its own name in other case is fine

        // By address: the free name is made from the queue; "lab one" as the wanted name gets a number.
        $made = $service->createFromAddress('http://print.example.org:631/printers/x', 'LAB ONE');
        $this->assertSame('LAB ONE 2', $made->name);
    }

    public function test_an_import_reuses_a_printer_whose_name_differs_only_in_case_and_refuses_two_such_names(): void
    {
        $this->ippPrinter('Lab One', 'lab1');
        $plan = app(PrintProfileTransfer::class)->plan($this->importJson([], [
            ['name' => 'LAB ONE', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/lab1'],
        ]));
        $this->assertSame([], $plan['errors']);
        $this->assertSame('reuse', $plan['printers'][0]['action']);

        $plan = app(PrintProfileTransfer::class)->plan($this->importJson([], [
            ['name' => 'Same', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org/printers/a'],
            ['name' => 'SAME', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org/printers/b'],
        ]));
        $this->assertNotEmpty(array_filter($plan['errors'], fn ($e) => str_contains($e, 'two printers in the file have this name')));
    }

    // 3 & 4 -------------------------------------------------------------------------------------------------------------------

    public function test_the_import_preview_checks_every_part_and_says_why(): void
    {
        $plan = app(PrintProfileTransfer::class)->plan($this->importJson(
            ['name' => "Bad\x01name", 'priority' => 5000, 'default_printer_mode' => 'sometimes', 'papercut_mode' => 'maybe'],
            [
                ['name' => 'Ünicode printer', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org/printers/a'],
                ['name' => 'Odd', 'kind' => 'fax', 'ipp_url' => 'ipps://print.example.org/printers/b'],
                ['name' => 'Direct', 'kind' => 'tcpip', 'host' => 'not a host', 'port' => 99999],
                ['name' => 'Wrong url', 'kind' => 'ipp', 'ipp_url' => 'ftp://print.example.org/x'],
            ],
        ));
        $text = implode("\n", $plan['errors']);
        $this->assertStringContainsString('control characters', $text);
        $this->assertStringContainsString('priority must be a whole number', $text);
        $this->assertStringContainsString('default printer mode must be none, set_once or always', $text);
        $this->assertStringContainsString('PaperCut mode must be inherit, on or off', $text);
        $this->assertStringContainsString('Printer "Ünicode printer": Use 1-64 English letters', $text);
        $this->assertStringContainsString('Printer "Odd": The kind must be ipp, smb or tcpip.', $text);
        $this->assertStringContainsString('Printer "Direct"', $text);
        $this->assertStringContainsString('Printer "Wrong url": The IPP address must look like', $text);
        $this->assertStringNotContainsString('This is not a DMS print profile file', $text);
    }

    public function test_a_file_with_the_right_format_but_bad_parts_gets_the_real_reason(): void
    {
        $admin = $this->admin();
        foreach ([
            [['format' => 'dms.print-profile.v1', 'profile' => 'text', 'printers' => []], 'The file has no profile section.'],
            [['format' => 'dms.print-profile.v1', 'profile' => ['name' => 'X'], 'printers' => 'text'], 'The file has no list of printers.'],
            [['format' => 'other', 'profile' => ['name' => 'X'], 'printers' => []], 'This is not a DMS print profile file (format dms.print-profile.v1).'],
        ] as [$doc, $reason]) {
            $this->actingAs($admin)->followingRedirects()->post(route('admin.printing.profiles.import.preview'), ['file' => $this->upload((string) json_encode($doc))])
                ->assertOk()->assertSee($reason)->assertSee('data-import-upload', false);
        }
    }

    public function test_cancel_clears_a_failed_preview_and_a_new_upload_replaces_it(): void
    {
        $admin = $this->admin();
        $bad = $this->importJson(['name' => 'Bad', 'priority' => 5000]);
        $page = $this->actingAs($admin)->followingRedirects()->post(route('admin.printing.profiles.import.preview'), ['file' => $this->upload($bad)])->assertOk();
        $page->assertSee('The priority must be a whole number from 0 to 1000 (the file has "5000").')->assertSee('data-import-upload', false);
        // A reload does not show the failed preview again: it was shown once and is not kept.
        $this->actingAs($admin)->get(route('admin.printing.profiles.index'))->assertOk()->assertDontSee('The priority must be a whole number from 0 to 1000 (the file has "5000").')->assertDontSee('data-import-plan', false);

        // A valid preview stays until cancelled, the upload box is still there, and Cancel clears it for good.
        $good = $this->importJson(['name' => 'Good'], [['name' => 'Imp 1', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org/printers/imp1']]);
        $this->actingAs($admin)->post(route('admin.printing.profiles.import.preview'), ['file' => $this->upload($good)])->assertRedirect(route('admin.printing.profiles.index'));
        $this->actingAs($admin)->get(route('admin.printing.profiles.index'))->assertSee('data-import-plan', false)->assertSee('data-import-upload', false);
        $this->actingAs($admin)->post(route('admin.printing.profiles.import'), ['action' => 'cancel'])->assertRedirect(route('admin.printing.profiles.index'));
        $this->actingAs($admin)->get(route('admin.printing.profiles.index'))->assertDontSee('data-import-plan', false)->assertDontSee('The priority must be a whole number', false);

        // A new upload replaces an older pending preview.
        $this->actingAs($admin)->post(route('admin.printing.profiles.import.preview'), ['file' => $this->upload($good)]);
        $this->actingAs($admin)->followingRedirects()->post(route('admin.printing.profiles.import.preview'), ['file' => $this->upload($bad)])->assertSee('The priority must be a whole number');
        $this->actingAs($admin)->post(route('admin.printing.profiles.import'), ['action' => 'import'])->assertRedirect(route('admin.printing.profiles.index'));
        $this->assertSame(0, PrintProfile::query()->count());
    }

    // 5 & 6 -------------------------------------------------------------------------------------------------------------------

    public function test_a_printer_reached_through_a_profile_never_says_nobody_yet(): void
    {
        $this->printingOn();
        $printer = $this->ippPrinter('Lab 1');
        $this->profile('Profile A', [$printer]);
        $this->profile('Profile B', [$printer]);
        $admin = $this->admin();

        $list = $this->actingAs($admin)->get(route('admin.printing.printers.index'))->assertOk();
        $list->assertSee('Through print profiles:')->assertSee('Profile A')->assertSee('Profile B')->assertDontSee('Nobody yet');
        $edit = $this->actingAs($admin)->get(route('admin.printing.printers.edit', ['printerId' => $printer->id]))->assertOk();
        $edit->assertSee('data-through-profiles', false)->assertSee('Profile A')->assertDontSee('Not assigned to any PC or group yet.');

        $alone = $this->ippPrinter('Alone', 'alone');
        $this->actingAs($admin)->get(route('admin.printing.printers.edit', ['printerId' => $alone->id]))->assertSee('Not assigned to any PC or group yet.');
    }

    public function test_deleting_a_printer_names_the_profiles_and_leaves_a_warning(): void
    {
        $this->printingOn();
        $lab = $this->ippPrinter('Lab 1');
        $spare = $this->ippPrinter('Spare', 'spare');
        $solo = $this->profile('Solo profile', [$lab], ['default_printer_id' => $lab->id, 'default_printer_mode' => 'set_once']);
        $this->profile('Two printers', [$lab, $spare]);
        $admin = $this->admin();

        $edit = $this->actingAs($admin)->get(route('admin.printing.printers.edit', ['printerId' => $lab->id]))->assertOk();
        $edit->assertSee('data-delete-profiles', false)->assertSee('Solo profile')->assertSee('Two printers');
        $html = html_entity_decode($edit->getContent());
        $this->assertStringContainsString('These print profiles lose it: "Solo profile, Two printers".', $html);
        $this->assertStringContainsString('It is the default printer of: "Solo profile".', $html);
        $this->assertStringContainsString('These print profiles are left with no printers: "Solo profile".', $html);

        $this->actingAs($admin)->post(route('admin.printing.printers.delete', ['printerId' => $lab->id]))
            ->assertRedirect(route('admin.printing.printers.index'))
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'These print profiles now have no printers: "Solo profile".'));
        $solo->refresh();
        $this->assertNull($solo->default_printer_id);
        $this->assertSame('none', $solo->default_printer_mode);

        $this->actingAs($admin)->get(route('admin.printing.profiles.index'))->assertSee('data-profile-no-printers', false)->assertSee('This profile has no printers.');
        $this->actingAs($admin)->get(route('admin.printing.profiles.show', ['profileId' => $solo->id]))->assertSee('data-profile-no-printers', false)->assertSee('This profile has no printers.');
        // The other printer is still in "Two printers": its page names that profile only.
        $spareHtml = html_entity_decode($this->actingAs($admin)->get(route('admin.printing.printers.edit', ['printerId' => $spare->id]))->getContent());
        $this->assertStringContainsString('These print profiles lose it: "Two printers".', $spareHtml);
        $this->assertStringContainsString('These print profiles are left with no printers: "Two printers".', $spareHtml, 'the profile has only this printer left after the first delete');
    }

    // 7 -----------------------------------------------------------------------------------------------------------------------

    public function test_the_add_printer_form_accepts_http_addresses_like_the_quick_add(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('admin.printing.printers.store'), ['kind' => 'ipp', 'name' => 'Http printer', 'ipp_url' => 'http://print.example.org:631/printers/lab1', 'enabled' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('ipp://print.example.org:631/printers/lab1', Printer::query()->where('name', 'Http printer')->firstOrFail()->ipp_url);
        $this->actingAs($admin)->post(route('admin.printing.printers.store'), ['kind' => 'ipp', 'name' => 'Https printer', 'ipp_url' => 'HTTPS://print.example.org/printers/lab2', 'enabled' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('ipps://print.example.org/printers/lab2', Printer::query()->where('name', 'Https printer')->firstOrFail()->ipp_url);

        $bad = $this->actingAs($admin)->post(route('admin.printing.printers.store'), ['kind' => 'ipp', 'name' => 'Ftp printer', 'ipp_url' => 'ftp://print.example.org/x', 'enabled' => '1']);
        $bad->assertSessionHasErrors('ipp_url');
        $message = $bad->baseResponse->getSession()->get('errors')->getBag('default')->first('ipp_url');
        foreach (['ipps://', 'ipp://', 'https://', 'http://'] as $form) {
            $this->assertStringContainsString($form, $message);
        }

        $this->actingAs($admin)->get(route('admin.printing.printers.create'))->assertSee('DMS turns http:// into ipp:// and https:// into ipps://', false);
    }

    // 8 -----------------------------------------------------------------------------------------------------------------------

    public function test_validation_messages_name_the_field_in_both_languages(): void
    {
        $admin = $this->admin();
        $first = fn ($response, string $key) => $response->baseResponse->getSession()->get('errors')->getBag('default')->first($key);

        $r = $this->actingAs($admin)->post(route('admin.printing.profiles.tickets.upload'), []);
        $this->assertSame('The PrintTicket file field is required.', $first($r, 'ticket'));
        $r = $this->actingAs($admin)->post(route('admin.printing.profiles.import.preview'), []);
        $this->assertSame('The profile file field is required.', $first($r, 'file'));
        $r = $this->actingAs($admin)->post(route('admin.printing.papercut-client.server'), ['server_name' => 'papercut.example.org']);
        $this->assertSame('The PaperCut port field is required.', $first($r, 'server_port'));
        $r = $this->actingAs($admin)->post(route('admin.printing.profiles.capture'), ['device_id' => (string) Str::uuid()]);
        $this->assertSame('The printer field is required.', $first($r, 'printer_name'));
        $r = $this->actingAs($admin)->post(route('admin.printing.profiles.quick-add'), []);
        $this->assertSame('The printer address field is required.', $first($r, 'address'));
        $r = $this->actingAs($admin)->post(route('admin.printing.printers.by-address'), []);
        $this->assertSame('The printer address field is required.', $first($r, 'address'));

        $tr = fn () => $this->actingAs($admin)->withSession(['locale' => 'tr']);
        $r = $tr()->post(route('admin.printing.profiles.tickets.upload'), []);
        $this->assertSame('PrintTicket dosyası alanı zorunludur.', $first($r, 'ticket'));
        $r = $tr()->post(route('admin.printing.profiles.import.preview'), []);
        $this->assertSame('Profil dosyası alanı zorunludur.', $first($r, 'file'));
        $r = $tr()->post(route('admin.printing.papercut-client.server'), ['server_name' => 'papercut.example.org']);
        $this->assertSame('PaperCut bağlantı noktası alanı zorunludur.', $first($r, 'server_port'));
        $r = $tr()->post(route('admin.printing.profiles.quick-add'), []);
        $this->assertSame('Yazıcı adresi alanı zorunludur.', $first($r, 'address'));
    }

    // 9 -----------------------------------------------------------------------------------------------------------------------

    public function test_print_server_forms_return_to_printing_validate_everything_at_once_and_refuse_other_targets(): void
    {
        $admin = $this->admin();
        $create = route('admin.integrations.create', ['connector' => 'cups']);

        // The servers page opens the forms with a marker; the form keeps it and goes back there.
        $this->actingAs($admin)->get(route('admin.printing.servers'))->assertSee('return=printing-servers', false);
        $form = $this->actingAs($admin)->get($create.'?return=printing-servers')->assertOk();
        $form->assertSee('name="return" value="printing-servers"', false);
        $form->assertSee(route('admin.printing.servers'), false);

        $this->actingAs($admin)->post($create, ['return' => 'printing-servers', 'name' => 'Front CUPS', 'config' => ['host' => 'print.example.org', 'ipp_port' => 631, 'use_tls' => '1']])
            ->assertRedirect(route('admin.printing.servers'))
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'Front CUPS') && str_contains($s, 'turned off'));
        $instance = ConnectorInstance::query()->where('name', 'Front CUPS')->firstOrFail();
        $this->actingAs($admin)->post(route('admin.integrations.update', $instance->id), ['return' => 'printing-servers', 'name' => 'Front CUPS 2', 'config' => ['host' => 'print.example.org', 'ipp_port' => 631]])
            ->assertRedirect(route('admin.printing.servers'));

        // Only known markers count: a URL or an unknown value is ignored (the normal Integrations page is used).
        foreach (['https://evil.example/x', '//evil.example', 'admin.printing.servers', '/admin/printing/servers'] as $marker) {
            $this->actingAs($admin)->post($create, ['return' => $marker, 'name' => 'Other '.Str::random(4), 'config' => ['host' => 'print2.example.org', 'ipp_port' => 631]])
                ->assertRedirect(route('admin.integrations.index'));
            $this->actingAs($admin)->get($create.'?return='.urlencode($marker))->assertDontSee('name="return"', false);
        }

        // The name and the other fields are checked together.
        $both = $this->actingAs($admin)->post($create, ['name' => '', 'config' => ['host' => '']]);
        $errors = $both->baseResponse->getSession()->get('errors')->getBag('default');
        $this->assertTrue($errors->has('name'), 'the name error is shown');
        $this->assertTrue($errors->has('host'), 'the host error is shown in the same round');
        $this->assertSame(1, ConnectorInstance::query()->where('connector', 'cups')->where('name', 'Front CUPS 2')->count());
    }

    public function test_a_turned_off_print_server_says_what_to_do(): void
    {
        $off = $this->connector('cups', ['host' => 'print.example.org', 'ipp_port' => 631]);
        $off->enabled = false;
        $off->save();
        $this->actingAs($this->admin())->get(route('admin.printing.servers'))->assertOk()
            ->assertSee('data-server-off', false)->assertSee('Turned off: test it, then turn it on.')
            ->assertSee('aria-label="Add a CUPS server"', false);
    }

    // 10 & 11 -----------------------------------------------------------------------------------------------------------------

    public function test_the_pcs_page_opens_on_a_status_that_has_pcs(): void
    {
        $this->printingOn();
        $device = $this->makeDevice(['agent_version' => '1.13.0']);
        PrintDeviceSync::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'dirty' => false, 'status' => 'applied', 'last_result_at' => now()]);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.printing.pcs'))->assertOk()->assertSee('data-printing-pcs="applied"', false);
        $this->actingAs($admin)->get(route('admin.printing.pcs', ['status' => 'idle']))->assertOk()->assertSee('data-printing-pcs="idle"', false);
    }

    public function test_the_off_notice_is_on_the_printers_profiles_and_pcs_pages_but_not_when_printing_is_on(): void
    {
        $admin = $this->admin();
        foreach (['admin.printing.printers.index', 'admin.printing.profiles.index', 'admin.printing.pcs'] as $route) {
            $this->actingAs($admin)->get(route($route))->assertOk()
                ->assertSee('Printing is turned off: nothing is sent to PCs until you turn it on.')->assertSee(route('admin.printing.settings'), false);
        }
        $this->printingOn();
        foreach (['admin.printing.printers.index', 'admin.printing.profiles.index', 'admin.printing.pcs'] as $route) {
            $this->actingAs($admin)->get(route($route))->assertOk()->assertDontSee('nothing is sent to PCs until you turn it on');
        }
    }

    // 12 ----------------------------------------------------------------------------------------------------------------------

    public function test_papercut_print_deploy_counts_only_the_steps_that_apply(): void
    {
        $this->printingOn('papercut_print_deploy');
        $list = app(PrintingSetupChecklist::class)->build();
        $keys = collect($list['steps'])->mapWithKeys(fn ($s) => [$s['key'] => $s['optional']]);
        foreach (['server', 'reachable', 'printers', 'assigned'] as $key) {
            $this->assertTrue($keys[$key], $key.' does not apply with PaperCut Print Deploy');
        }
        $this->assertFalse($keys['enabled']);
        $this->assertFalse($keys['pcs']);
        $this->assertSame(2, $list['summary']['total']);

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.printing.printers.index'))->assertSee('The forms on this page to add and edit printers are not used in this mode', false);
        $this->actingAs($admin)->get(route('admin.printing.profiles.index'))->assertSee('only its PaperCut client settings are sent to PCs', false);
        // In DMS mode the steps are required again.
        $this->printingOn('dms');
        $this->assertSame(6, app(PrintingSetupChecklist::class)->build()['summary']['total']);
    }

    // 13 ----------------------------------------------------------------------------------------------------------------------

    public function test_the_papercut_package_list_puts_papercut_packages_first(): void
    {
        foreach (['Notepad', 'PaperCut MF Client', 'zz papercut ng', 'Git'] as $name) {
            $package = PackageModel::query()->create(['id' => (string) Str::uuid(), 'name' => $name, 'slug' => Str::slug($name), 'publisher' => 'P', 'package_type' => 'winget', 'is_active' => true]);
            PackageVersion::query()->create(['id' => (string) Str::uuid(), 'package_id' => $package->id, 'version' => '1.0', 'channel' => 'stable', 'install_args' => [], 'uninstall_args' => [], 'detection_rules' => [], 'is_deprecated' => false]);
        }
        $html = $this->actingAs($this->admin())->get(route('admin.printing.settings'))->assertOk()->getContent();
        $like = strpos($html, 'data-papercut-like');
        $other = strpos($html, 'data-papercut-other');
        $this->assertNotFalse($like);
        $this->assertGreaterThan($like, $other);
        $this->assertGreaterThan($like, strpos($html, 'PaperCut MF Client 1.0'));
        $this->assertLessThan($other, strpos($html, 'zz papercut ng 1.0'));
        $this->assertGreaterThan($other, strpos($html, 'Notepad 1.0'));
        $this->assertGreaterThan($other, strpos($html, 'Git 1.0'));
        $this->assertStringContainsString('Looks like PaperCut', $html);
        $this->assertStringContainsString('Other packages', $html);
    }

    // 14 ----------------------------------------------------------------------------------------------------------------------

    public function test_printtickets_are_listed_and_deleted_unless_a_profile_uses_them(): void
    {
        $this->printingOn();
        $printer = $this->ippPrinter('Lab 1');
        $used = $this->ticket('Used ticket');
        $free = $this->ticket('Free ticket');
        $this->profile('Uses ticket', [$printer]);
        $profile = PrintProfile::query()->where('name', 'Uses ticket')->firstOrFail();
        PrintProfilePrinter::query()->where('profile_id', $profile->id)->update(['print_ticket_id' => $used->id]);
        $admin = $this->admin();

        $page = $this->actingAs($admin)->get(route('admin.printing.profiles.index'))->assertOk();
        $page->assertSee('data-print-ticket="'.$used->id.'"', false)->assertSee('Free ticket')->assertSee('Uses ticket')->assertSee('Not used');

        $this->actingAs($admin)->from(route('admin.printing.profiles.index'))->post(route('admin.printing.profiles.tickets.delete', ['ticketId' => $used->id]))->assertSessionHasErrors('ticket');
        $this->assertTrue(PrintTicket::query()->whereKey($used->id)->exists());
        $this->assertStringContainsString('"Uses ticket"', $this->actingAs($admin)->from(route('admin.printing.profiles.index'))->post(route('admin.printing.profiles.tickets.delete', ['ticketId' => $used->id]))->baseResponse->getSession()->get('errors')->first('ticket'));

        $this->actingAs($admin)->post(route('admin.printing.profiles.tickets.delete', ['ticketId' => $free->id]))->assertSessionHas('status');
        $this->assertFalse(PrintTicket::query()->whereKey($free->id)->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'printing.ticket.deleted')->where('entity_id', $free->id)->exists());

        // Permission: printing.manage; CSRF is on for every web POST.
        $viewer = $this->actingAs(User::query()->create(['name' => 'V', 'email' => 'v@example.com', 'password' => 'password', 'is_active' => true]));
        $viewer->post(route('admin.printing.profiles.tickets.delete', ['ticketId' => $used->id]))->assertForbidden();
        $this->assertSame('POST', collect(app('router')->getRoutes()->getByName('admin.printing.profiles.tickets.delete')->methods())->first());
    }

    // 15 & 16 -----------------------------------------------------------------------------------------------------------------

    public function test_choose_who_gets_a_printer_goes_to_the_profiles_or_the_printers_list(): void
    {
        $printer = $this->ippPrinter('Lab 1');
        $url = fn () => collect(app(PrintingSetupChecklist::class)->build()['steps'])->firstWhere('key', 'assigned')['url'];
        $this->assertSame(route('admin.printing.profiles.index'), $url(), 'profiles are the way to give printers');
        $this->assign($printer, 'device', $this->makeDevice(['agent_version' => '1.13.0'])->id);
        $this->assertSame(route('admin.printing.printers.index'), $url(), 'profiles are not used: printers are given one by one');
        $this->profile('Any', [$printer]);
        $this->assertSame(route('admin.printing.profiles.index'), $url());
    }

    public function test_success_messages_promise_the_next_check_in(): void
    {
        $this->printingOn();
        $printer = $this->ippPrinter('Lab 1');
        $profile = $this->profile('P', [$printer]);
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2']);
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('admin.printing.profiles.update', ['profileId' => $profile->id]), ['name' => 'P', 'priority' => 50, 'printers' => [$printer->id => ['include' => '1']], 'default_printer_mode' => 'none', 'papercut_mode' => 'inherit'])
            ->assertSessionHas('status', 'Print profile saved. The PCs that have it get the change at their next check-in.');
        $this->actingAs($admin)->post(route('admin.printing.profiles.assign', ['profileId' => $profile->id]), ['target_type' => 'group', 'target_id' => $group->id])
            ->assertSessionHas('status', 'Print profile given. The PCs get it at their next check-in.');
    }

    // 17 & 18 -----------------------------------------------------------------------------------------------------------------

    public function test_forms_show_the_error_under_the_field_and_the_summary_links_to_it(): void
    {
        $admin = $this->admin();
        $page = $this->actingAs($admin)->from(route('admin.printing.profiles.create'))->followingRedirects()->post(route('admin.printing.profiles.store'), [
            'name' => '', 'priority' => 5000, 'default_printer_mode' => 'always', 'default_printer_id' => '', 'papercut_mode' => 'inherit',
        ])->assertOk();
        $page->assertSee('data-field-error="name"', false)->assertSee('data-field-error="priority"', false)->assertSee('data-field-error="default_printer_id"', false);
        $page->assertSee('href="#field-name"', false)->assertSee('href="#field-default_printer_id"', false)->assertSee('id="field-name"', false)->assertSee('border-rose-500', false);

        $printer = $this->actingAs($admin)->from(route('admin.printing.printers.create'))->followingRedirects()->post(route('admin.printing.printers.store'), ['kind' => 'tcpip', 'name' => '', 'host' => 'bad host', 'port' => 70000, 'enabled' => '1'])->assertOk();
        $printer->assertSee('data-field-error="name"', false)->assertSee('data-field-error="host"', false)->assertSee('data-field-error="port"', false)->assertSee('data-field-error="driver_name"', false);
        $printer->assertSee('Give the printer a name and tell DMS where it is.');

        $client = $this->actingAs($admin)->from(route('admin.printing.papercut-client'))->followingRedirects()->post(route('admin.printing.papercut-client.server'), ['server_name' => 'x', 'server_port' => 99999])->assertOk();
        $client->assertSee('data-field-error="server_port"', false);

        $ticket = $this->actingAs($admin)->from(route('admin.printing.profiles.create'))->followingRedirects()->post(route('admin.printing.profiles.tickets.upload'), [])->assertOk();
        $ticket->assertSee('data-field-error="ticket"', false);
    }

    public function test_a_failed_connector_save_keeps_the_error_under_the_field(): void
    {
        $page = $this->actingAs($this->admin())->from(route('admin.integrations.create', ['connector' => 'cups']))->followingRedirects()
            ->post(route('admin.integrations.store', ['connector' => 'cups']), ['name' => 'X', 'config' => ['host' => '']])->assertOk();
        $this->assertStringContainsString('Print server address', $page->getContent());
    }
}
