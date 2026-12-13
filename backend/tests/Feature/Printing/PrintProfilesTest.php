<?php

namespace Tests\Feature\Printing;

use App\Models\DmsJob;
use App\Models\Permission;
use App\Models\Printing\PrintCapture;
use App\Models\Printing\PrintDeviceState;
use App\Models\Printing\PrintDeviceSync;
use App\Models\Printing\PrintProfile;
use App\Models\Printing\PrintProfileAssignment;
use App\Models\Printing\PrintProfilePrinter;
use App\Models\Printing\PrintTicket;
use App\Models\Role;
use App\Models\User;
use App\Services\Printing\PrintCaptureService;
use App\Services\Printing\PrintDesiredState;
use App\Services\Printing\PrintingRules;
use App\Services\Printing\PrintProfileResolver;
use App\Services\Printing\PrintProfileService;
use App\Services\Printing\PrintProfileTransfer;
use App\Services\Printing\PrintResultIngestor;
use App\Services\Printing\PrintSettings;
use App\Services\Printing\PrintSettingsException;
use App\Services\Printing\PrintSyncService;
use App\Services\Printing\PrintTicketXml;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

/** Print profiles: the conflict order, the settings model, the payload, the uploads, the capture and the pages. */
class PrintProfilesTest extends TestCase
{
    use PrintingSyncFixtures;
    use RefreshDatabase;

    private const PSF = 'http://schemas.microsoft.com/windows/2003/08/printing/printschemaframework';

    private const PSK = 'http://schemas.microsoft.com/windows/2003/08/printing/printschemakeywords';

    private function profile(string $name, array $printers, array $extra = []): PrintProfile
    {
        return app(PrintProfileService::class)->create($extra + [
            'name' => $name,
            'printers' => array_map(fn ($p) => is_array($p) ? $p : ['printer_id' => $p->id], $printers),
        ]);
    }

    private function give(PrintProfile $profile, string $type, string $id): void
    {
        app(PrintProfileService::class)->assign($profile, $type, $id);
    }

    private function user(array $permissions): User
    {
        $user = User::query()->create(['name' => 'U', 'email' => Str::lower(Str::random(10)).'@example.com', 'password' => 'password', 'is_active' => true]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'r'.Str::random(5), 'slug' => 'r-'.Str::lower(Str::random(8))]);
        foreach ($permissions as $slug) {
            $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug])->id]);
        }
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    private function admin(): User
    {
        return $this->user(['printing.view', 'printing.manage', 'printing.deploy', 'settings.manage', 'devices.read', 'groups.read']);
    }

    private function ticketXml(string $extra = ''): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><psf:PrintTicket xmlns:psf="'.self::PSF.'" xmlns:psk="'.self::PSK.'" version="1">'
            .'<psf:Feature name="psk:PageOutputColor"><psf:Option name="psk:Monochrome" /></psf:Feature>'.$extra.'</psf:PrintTicket>';
    }

    // The conflict order ---------------------------------------------------------------------------------------------------

    public function test_a_profile_given_to_the_pc_wins_over_a_group_profile_with_a_higher_priority(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $group = $this->makeGroup([$device->id]);
        $lab = $this->ippPrinter('Lab', 'lab');
        $high = $this->profile('Group high', [['printer_id' => $lab->id, 'settings' => ['color' => 'color']]], ['priority' => 900]);
        $direct = $this->profile('Direct low', [['printer_id' => $lab->id, 'settings' => ['color' => 'mono', 'duplex' => 'long_edge']]], ['priority' => 1]);
        $this->give($high, 'group', $group->id);
        $this->give($direct, 'device', $device->id);

        $r = app(PrintProfileResolver::class)->forDevice($device);

        $this->assertSame('Direct low', $r['printers'][$lab->id]['profile']->name);
        // All settings come from the winner; nothing is mixed in from the loser.
        $this->assertSame(['color' => 'mono', 'duplex' => 'long_edge'], $r['printers'][$lab->id]['settings']);
        $this->assertSame([['kind' => 'settings', 'subject' => 'Lab', 'winner' => 'Direct low', 'loser' => 'Group high', 'reason' => 'direct']], $r['conflicts']);

        // The losing profile's page gives the fix that works: raising 900 further cannot beat a profile given to the PC itself.
        $this->actingAs($this->admin())->get(route('admin.printing.profiles.show', ['profileId' => $high->id]))->assertOk()
            ->assertSee('a profile given to a PC always wins over one given through a group, whatever the priority')
            ->assertDontSee('Raise the priority of this profile to change that.');
    }

    public function test_between_groups_the_higher_priority_wins_then_the_name(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $g1 = $this->makeGroup([$device->id], 'G1');
        $g2 = $this->makeGroup([$device->id], 'G2');
        $lab = $this->ippPrinter('Lab', 'lab');
        $a = $this->profile('A profile', [['printer_id' => $lab->id, 'settings' => ['quality' => 'draft']]], ['priority' => 50]);
        $b = $this->profile('B profile', [['printer_id' => $lab->id, 'settings' => ['quality' => 'high']]], ['priority' => 50]);
        $c = $this->profile('C profile', [['printer_id' => $lab->id, 'settings' => ['quality' => 'normal']]], ['priority' => 10]);
        $this->give($b, 'group', $g1->id);
        $this->give($a, 'group', $g2->id);
        $this->give($c, 'group', $g1->id);

        $r = app(PrintProfileResolver::class)->forDevice($device);

        $this->assertSame(['A profile', 'B profile', 'C profile'], array_values(array_map(fn ($p) => $p['profile']->name, $r['profiles'])));
        $this->assertSame(['quality' => 'draft'], $r['printers'][$lab->id]['settings']);
        $this->assertSame(['B profile' => 'name', 'C profile' => 'priority'], collect($r['conflicts'])->pluck('reason', 'loser')->all());
    }

    public function test_printers_are_the_union_and_a_turned_off_profile_gives_nothing(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $group = $this->makeGroup([$device->id]);
        $one = $this->ippPrinter('One', 'one');
        $two = $this->ippPrinter('Two', 'two');
        $three = $this->ippPrinter('Three', 'three');
        $direct = $this->ippPrinter('Direct', 'direct');
        $this->assign($direct, 'device', $device->id);
        $this->give($this->profile('P1', [$one]), 'group', $group->id);
        $this->give($this->profile('P2', [$one, $two]), 'device', $device->id);
        $this->give($this->profile('Off', [$three], ['enabled' => false]), 'group', $group->id);

        $keys = array_column(app(PrintDesiredState::class)->forDevice($device)['payload']['printers'], 'key');

        $expected = [$one->id, $two->id, $direct->id];
        sort($expected);
        $this->assertSame($expected, $keys);
    }

    public function test_default_printer_and_papercut_come_from_the_first_profile_that_sets_them(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $group = $this->makeGroup([$device->id]);
        $one = $this->ippPrinter('One', 'one');
        $two = $this->ippPrinter('Two', 'two');
        $first = $this->profile('First', [$one], ['priority' => 100]);
        $second = $this->profile('Second', [$two], ['priority' => 10, 'default_printer_id' => $two->id, 'default_printer_mode' => 'always',
            'papercut_mode' => 'on', 'papercut_server' => ['host' => 'papercut.example.org', 'port' => '9191']]);
        $this->give($first, 'group', $group->id);
        $this->give($second, 'group', $group->id);

        $r = app(PrintProfileResolver::class)->forDevice($device);
        $this->assertSame('Two', $r['default']['printer']->name);
        $this->assertSame('always', $r['default']['mode']);
        $this->assertSame('on', $r['papercut']['mode']);

        $payload = app(PrintDesiredState::class)->forDevice($device)['payload'];
        $this->assertSame('Two', $payload['default_printer']['name']);
        $this->assertSame('always', $payload['default_printer']['mode']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $payload['default_printer']['stamp']);
        $this->assertTrue($payload['papercut']['present']);
    }

    // The settings model and the payload -----------------------------------------------------------------------------------

    public function test_settings_are_checked_against_the_allowlists(): void
    {
        $this->assertEquals(['color' => 'mono', 'pages_per_sheet' => 2, 'collate' => false], PrintSettings::normalize(['color' => 'mono', 'pages_per_sheet' => '2', 'collate' => '0', 'duplex' => '']));
        $bad = [
            ['color' => 'rainbow'], ['paper_size' => 'ISOA99'], ['pages_per_sheet' => 3], ['unknown' => 'x'],
            ['input_bin' => ['ns' => 'not a uri', 'name' => 'Tray1']],
            ['vendor' => array_fill(0, 21, ['feature' => ['ns' => 'http://example.org/x', 'name' => 'F'], 'option' => ['ns' => 'http://example.org/x', 'name' => 'O']])],
        ];
        foreach ($bad as $settings) {
            try {
                PrintSettings::normalize($settings);
                $this->fail('Accepted '.json_encode($settings));
            } catch (PrintSettingsException $e) {
                $this->assertNotSame([], $e->errors);
            }
        }
    }

    public function test_capable_agents_get_settings_and_old_agents_get_printers_without_them(): void
    {
        $this->printingOn();
        $new = $this->makeDevice(['agent_version' => '1.13.0']);
        $old = $this->makeDevice(['agent_version' => '1.12.9']);
        $lab = $this->ippPrinter('Lab', 'lab');
        $profile = $this->profile('Save paper', [['printer_id' => $lab->id, 'settings' => ['color' => 'mono', 'duplex' => 'long_edge']]], ['default_printer_id' => $lab->id, 'default_printer_mode' => 'set_once']);
        $this->give($profile, 'device', $new->id);
        $this->give($profile, 'device', $old->id);

        $newPayload = app(PrintDesiredState::class)->forDevice($new)['payload'];
        $oldPayload = app(PrintDesiredState::class)->forDevice($old)['payload'];

        $this->assertSame(['color' => 'mono', 'duplex' => 'long_edge'], $newPayload['printers'][0]['settings']);
        $this->assertArrayHasKey('default_printer', $newPayload);
        $this->assertArrayNotHasKey('settings', $oldPayload['printers'][0]);
        $this->assertArrayNotHasKey('default_printer', $oldPayload);

        // The old agent's result is marked: the settings and the default printer need a newer agent.
        $jobs = $this->syncJobs($old);
        $job = end($jobs);
        app(PrintResultIngestor::class)->ingestJobResult($old, $job, [
            'desired_hash' => $job->payload['desired_hash'],
            'printers' => [['key' => $lab->id, 'name' => 'Lab', 'status' => 'installed', 'message' => '']],
            'removed' => [], 'papercut' => ['status' => 'not_managed', 'message' => ''],
        ], 'success');
        $this->assertSame('agent_too_old', PrintDeviceState::query()->where('device_id', $old->id)->value('settings_status'));
        $this->assertSame('agent_too_old', PrintDeviceSync::query()->where('device_id', $old->id)->value('default_printer_status'));
    }

    public function test_changing_a_setting_changes_the_desired_hash(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $lab = $this->ippPrinter('Lab', 'lab');
        $profile = $this->profile('P', [['printer_id' => $lab->id, 'settings' => ['color' => 'mono']]]);
        $this->give($profile, 'device', $device->id);
        $before = app(PrintDesiredState::class)->forDevice($device)['payload']['desired_hash'];

        app(PrintProfileService::class)->update($profile, ['name' => 'P', 'printers' => [['printer_id' => $lab->id, 'settings' => ['color' => 'color']]]]);

        $this->assertNotSame($before, app(PrintDesiredState::class)->forDevice($device)['payload']['desired_hash']);
    }

    public function test_a_shared_printer_takes_no_settings_and_the_default_must_be_a_profile_printer(): void
    {
        $this->printingOn();
        $this->connector('smb_print_server', ['host' => 'smb.example.org']);
        $smb = \App\Models\Printing\Printer::query()->create(['id' => (string) Str::uuid(), 'name' => 'Shared', 'kind' => 'smb', 'host' => 'smb.example.org', 'queue_name' => 'lab1', 'enabled' => true]);
        $other = $this->ippPrinter('Other', 'other');

        $this->expectException(ValidationException::class);
        try {
            $this->profile('Bad', [['printer_id' => $smb->id, 'settings' => ['color' => 'mono']]]);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('printers.0.settings', $e->errors());
            $this->profile('Bad default', [$smb], ['default_printer_id' => $other->id, 'default_printer_mode' => 'set_once']);
        }
    }

    public function test_settings_and_default_results_are_stored(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $lab = $this->ippPrinter('Lab', 'lab');
        $this->give($this->profile('P', [['printer_id' => $lab->id, 'settings' => ['color' => 'mono']]], ['default_printer_id' => $lab->id, 'default_printer_mode' => 'set_once']), 'device', $device->id);
        $jobs = $this->syncJobs($device);
        $job = end($jobs);

        app(PrintResultIngestor::class)->ingestJobResult($device, $job, [
            'desired_hash' => $job->payload['desired_hash'],
            'printers' => [['key' => $lab->id, 'name' => 'Lab', 'status' => 'installed', 'message' => '',
                'settings' => ['status' => 'partial', 'message' => '', 'not_supported' => ['color', 'vendor']]]],
            'removed' => [], 'papercut' => ['status' => 'not_managed', 'message' => ''],
            'default_printer' => ['status' => 'set', 'message' => ''],
        ], 'success');

        $state = PrintDeviceState::query()->where('device_id', $device->id)->first();
        $this->assertSame('partial', $state->settings_status);
        $this->assertStringContainsString('Not offered by this printer: colour, vendor options.', (string) $state->settings_message);
        $this->assertSame('set', PrintDeviceSync::query()->where('device_id', $device->id)->value('default_printer_status'));
    }

    // Uploads ---------------------------------------------------------------------------------------------------------------

    public function test_a_print_ticket_is_cleaned_and_unsafe_or_foreign_xml_is_refused(): void
    {
        $clean = PrintTicketXml::clean($this->ticketXml());
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $clean);
        $this->assertStringContainsString('psk:Monochrome', $clean);

        $refused = [
            '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]>'.substr($this->ticketXml(), strlen('<?xml version="1.0" encoding="UTF-8"?>')),
            '<?xml version="1.0"?><psf:PrintCapabilities xmlns:psf="'.self::PSF.'" />',
            $this->ticketXml('<script xmlns="http://www.w3.org/1999/xhtml">x</script>'),
            $this->ticketXml('<?php echo 1; ?>'),
            $this->ticketXml(str_repeat('<psf:Feature name="psk:X"><psf:Option name="psk:Y" /></psf:Feature>', 6000)),
            'not xml',
        ];
        foreach ($refused as $i => $xml) {
            try {
                PrintTicketXml::clean($xml);
                $this->fail('Accepted refused ticket '.$i);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_export_and_import_round_trip_without_secrets(): void
    {
        $this->printingOn();
        $cups = $this->connector('cups', ['host' => 'print.example.org', 'ipp_port' => 631, 'use_tls' => true]);
        $cups->forceFill(['secrets' => ['ssh_private_key' => 'SECRETKEYVALUE-123']])->save();
        $lab = $this->ippPrinter('Lab', 'x', ['ipp_url' => null, 'connector_instance_id' => $cups->id, 'queue_name' => 'lab1']);
        $ticket = PrintTicket::query()->create(['id' => (string) Str::uuid(), 'name' => 'Mono', 'source' => 'upload', 'xml' => PrintTicketXml::clean($this->ticketXml()), 'sha256' => 'x']);
        $profile = $this->profile('Labs', [['printer_id' => $lab->id, 'settings' => ['duplex' => 'long_edge'], 'print_ticket_id' => $ticket->id]],
            ['priority' => 70, 'default_printer_id' => $lab->id, 'default_printer_mode' => 'set_once']);

        $json = json_encode(app(PrintProfileTransfer::class)->export($profile));
        $this->assertStringNotContainsString('SECRETKEYVALUE', $json);
        $this->assertStringContainsString('dms.print-profile.v1', $json);

        $plan = app(PrintProfileTransfer::class)->plan($json);
        $this->assertSame('Labs 2', $plan['profile_name']);
        $this->assertSame('reuse', $plan['printers'][0]['action']);

        $copy = app(PrintProfileTransfer::class)->import($json);
        $this->assertFalse($copy->enabled);
        $this->assertSame(70, $copy->priority);
        $this->assertSame((string) $lab->id, (string) $copy->default_printer_id);
        $row = PrintProfilePrinter::query()->where('profile_id', $copy->id)->first();
        $this->assertSame(['duplex' => 'long_edge'], $row->settings);
        $this->assertNotNull($row->print_ticket_id);
        $this->assertNotSame((string) $ticket->id, (string) $row->print_ticket_id);
    }

    public function test_an_import_naming_an_unknown_print_server_is_refused(): void
    {
        $json = json_encode(['format' => 'dms.print-profile.v1', 'profile' => ['name' => 'X'], 'printers' => [['name' => 'Lab', 'kind' => 'ipp', 'connector' => 'Not here', 'queue_name' => 'lab']]]);

        $this->assertNotSame([], app(PrintProfileTransfer::class)->plan($json)['errors']);
        $this->expectException(ValidationException::class);
        app(PrintProfileTransfer::class)->import($json);
    }

    // Capture ---------------------------------------------------------------------------------------------------------------

    public function test_a_capture_needs_a_new_agent_and_its_result_is_stored_bounded(): void
    {
        $this->printingOn();
        $old = $this->makeDevice(['agent_version' => '1.12.0']);
        $device = $this->makeDevice();
        try {
            app(PrintCaptureService::class)->request($old, 'Lab');
            $this->fail('An old agent was asked to capture.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $capture = app(PrintCaptureService::class)->request($device, 'Lab');
        $job = DmsJob::query()->findOrFail($capture->job_id);
        $this->assertSame(PrintingRules::JOB_CAPTURE, $job->job_type);
        $this->assertSame(['printer_name' => 'Lab'], array_intersect_key((array) $job->payload, ['printer_name' => true]));

        $features = [];
        for ($i = 0; $i < 150; $i++) {
            $features[] = ['ns' => 'http://example.org/v', 'name' => 'F'.$i, 'display' => str_repeat('d', 500), 'options' => [['ns' => 'http://example.org/v', 'name' => 'O', 'display' => 'O']]];
        }
        $features[] = ['ns' => self::PSK, 'name' => 'PageInputBin', 'display' => 'Tray', 'options' => [['ns' => self::PSK, 'name' => 'Tray1', 'display' => 'Tray 1']]];
        app(PrintCaptureService::class)->ingestJobResult($device, $job, ['printer_name' => 'Lab', 'driver' => 'Xerox GPD', 'features' => $features, 'current' => [], 'print_ticket' => $this->ticketXml()], 'success');

        $capture->refresh();
        $this->assertSame('done', $capture->status);
        $this->assertCount(100, $capture->capabilities);
        $this->assertLessThanOrEqual(200, mb_strlen($capture->capabilities[0]['display']));
        $this->assertNotNull($capture->print_ticket_id);
        $this->assertSame('captured', PrintTicket::query()->findOrFail($capture->print_ticket_id)->source);
    }

    // Pages -----------------------------------------------------------------------------------------------------------------

    public function test_the_pages_render_and_a_profile_is_saved_from_the_form(): void
    {
        $this->printingOn();
        $admin = $this->admin();
        $device = $this->makeDevice();
        $group = $this->makeGroup([$device->id], 'Labs');
        $lab = $this->ippPrinter('Lab 1', 'lab1');

        $this->actingAs($admin)->get(route('admin.printing.profiles.index'))->assertOk()->assertSee('Print profiles');
        $this->actingAs($admin)->get(route('admin.printing.profiles.create'))->assertOk()->assertSee('Save paper')->assertSee('Lab 1');

        $this->actingAs($admin)->post(route('admin.printing.profiles.store'), [
            'name' => 'Computer labs', 'priority' => '60', 'enabled' => '1',
            'printers' => [$lab->id => ['include' => '1', 'settings' => ['color' => 'mono', 'duplex' => 'long_edge', 'paper_size' => '', 'collate' => '']]],
            'default_printer_id' => $lab->id, 'default_printer_mode' => 'set_once', 'papercut_mode' => 'inherit',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $profile = PrintProfile::query()->where('name', 'Computer labs')->firstOrFail();
        $this->assertSame(60, $profile->priority);
        $this->assertSame(['color' => 'mono', 'duplex' => 'long_edge'], PrintProfilePrinter::query()->where('profile_id', $profile->id)->value('settings'));

        $this->actingAs($admin)->post(route('admin.printing.profiles.assign-picked'), ['profile_id' => $profile->id, 'target_type' => 'group', 'target_id' => $group->id])->assertRedirect();
        $this->assertTrue(PrintProfileAssignment::query()->where('profile_id', $profile->id)->where('target_id', $group->id)->exists());
        $this->assertNotEmpty($this->syncJobs($device));

        $this->actingAs($admin)->get(route('admin.printing.profiles.show', ['profileId' => $profile->id]))->assertOk()->assertSee('This profile reaches 1 PC(s) now.');
        $this->actingAs($admin)->get(route('admin.devices.show', ['deviceId' => $device->id]))->assertOk()->assertSee('Print profiles on this PC')->assertSee('Black and white');
        $this->actingAs($admin)->get(route('admin.printing.profiles.export', ['profileId' => $profile->id]))->assertOk();
    }

    public function test_a_viewer_can_look_but_not_change_or_assign(): void
    {
        $this->printingOn();
        $viewer = $this->user(['printing.view']);
        $profile = $this->profile('P', []);

        $this->actingAs($viewer)->get(route('admin.printing.profiles.index'))->assertOk();
        $this->actingAs($viewer)->get(route('admin.printing.profiles.show', ['profileId' => $profile->id]))->assertOk()->assertDontSee('Delete profile');
        $this->actingAs($viewer)->get(route('admin.printing.profiles.create'))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.printing.profiles.store'), ['name' => 'X'])->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.printing.profiles.update', ['profileId' => $profile->id]), ['name' => 'X'])->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.printing.profiles.delete', ['profileId' => $profile->id]))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.printing.profiles.assign', ['profileId' => $profile->id]), ['target_type' => 'device', 'target_id' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.printing.profiles.capture'), ['device_id' => (string) Str::uuid(), 'printer_name' => 'Lab'])->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.printing.profiles.tickets.upload'), [])->assertForbidden();
    }

    public function test_an_uploaded_ticket_with_a_doctype_is_refused(): void
    {
        $this->printingOn();
        $admin = $this->admin();
        $bad = UploadedFile::fake()->createWithContent('t.xml', '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e "x">]><psf:PrintTicket xmlns:psf="'.self::PSF.'" />');
        $good = UploadedFile::fake()->createWithContent('t.xml', $this->ticketXml());

        $this->actingAs($admin)->post(route('admin.printing.profiles.tickets.upload'), ['ticket' => $bad])->assertSessionHasErrors();
        $this->assertSame(0, PrintTicket::query()->count());
        $this->actingAs($admin)->post(route('admin.printing.profiles.tickets.upload'), ['ticket' => $good, 'ticket_name' => 'Mono'])->assertSessionHasNoErrors();
        $this->assertSame('Mono', PrintTicket::query()->value('name'));
    }

    public function test_deleting_a_printer_takes_it_out_of_profiles(): void
    {
        $this->printingOn();
        $lab = $this->ippPrinter('Lab', 'lab');
        $profile = $this->profile('P', [$lab], ['default_printer_id' => $lab->id, 'default_printer_mode' => 'always']);

        app(\App\Services\Printing\PrinterService::class)->delete($lab);

        $this->assertSame(0, PrintProfilePrinter::query()->where('profile_id', $profile->id)->count());
        $profile->refresh();
        $this->assertNull($profile->default_printer_id);
        $this->assertSame('none', $profile->default_printer_mode);
        $this->assertSame(0, PrintCapture::query()->count());
    }

    // Review fixes ----------------------------------------------------------------------------------------------------------

    public function test_utf16_without_a_byte_order_mark_cannot_hide_a_doctype(): void
    {
        $doc = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE a [<!ENTITY e "boom">]><psf:PrintTicket xmlns:psf="'.self::PSF.'" version="1"><psf:Feature name="&e;" /></psf:PrintTicket>';
        foreach ([mb_convert_encoding($doc, 'UTF-16LE', 'UTF-8'), mb_convert_encoding($doc, 'UTF-16BE', 'UTF-8')] as $xml) {
            try {
                PrintTicketXml::clean($xml);
                $this->fail('A UTF-16 ticket without byte order mark was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        // With a byte order mark it is converted and the DOCTYPE is seen.
        $this->expectException(InvalidArgumentException::class);
        PrintTicketXml::clean("\xFF\xFE".mb_convert_encoding($doc, 'UTF-16LE', 'UTF-8'));
    }

    public function test_the_import_plan_reports_what_the_import_would_refuse(): void
    {
        $json = json_encode(['format' => 'dms.print-profile.v1', 'profile' => ['name' => str_repeat('N', 120), 'priority' => 5000], 'printers' => [
            ['name' => 'Lab', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org/printers/lab', 'settings' => ['color' => 'rainbow']],
            ['name' => 'Other', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org/printers/other', 'print_ticket' => ['name' => 'x', 'xml' => '<!DOCTYPE x><x/>']],
        ]]);

        $plan = app(PrintProfileTransfer::class)->plan($json);

        $this->assertCount(3, $plan['errors']);
        $this->assertLessThanOrEqual(80, mb_strlen($plan['profile_name']));
        try {
            app(PrintProfileTransfer::class)->import($json);
            $this->fail('Imported a file with errors.');
        } catch (ValidationException $e) {
            $this->assertSame(['file'], array_keys($e->errors()));
        }
        $this->assertSame(0, PrintProfile::query()->count());
    }

    public function test_vendor_options_are_saved_from_the_form_and_kept_without_a_capture(): void
    {
        $this->printingOn();
        $admin = $this->admin();
        $lab = $this->ippPrinter('Lab', 'lab');
        $ns = 'http://schemas.microsoft.com/windows/2003/08/printing/v10.0.19041.1/ns0000';
        $post = fn (array $vendor) => [
            'name' => 'Vendor', 'priority' => '50', 'enabled' => '1', 'default_printer_mode' => 'none', 'papercut_mode' => 'inherit',
            'printers' => [$lab->id => ['include' => '1', 'settings' => ['vendor' => $vendor]]],
        ];

        $this->actingAs($admin)->post(route('admin.printing.profiles.store'), $post([['feature' => $ns.'|PageXrxHalftone', 'option' => $ns.'|Fine'], ['feature' => $ns.'|Other', 'option' => '']]))
            ->assertSessionHasNoErrors();
        $profile = PrintProfile::query()->where('name', 'Vendor')->firstOrFail();
        $this->assertSame([['feature' => ['ns' => $ns, 'name' => 'PageXrxHalftone'], 'option' => ['ns' => $ns, 'name' => 'Fine']]],
            PrintProfilePrinter::query()->where('profile_id', $profile->id)->value('settings')['vendor']);

        // No capture of this printer exists: the stored vendor option is still in the form, so saving keeps it.
        $this->actingAs($admin)->get(route('admin.printing.profiles.show', ['profileId' => $profile->id]))->assertOk()
            ->assertSee('value="'.$ns.'|PageXrxHalftone"', false)->assertSee('PageXrxHalftone');
    }

    public function test_a_turned_off_profile_reaches_no_pc(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $profile = $this->profile('Off', [$this->ippPrinter('Lab', 'lab')], ['enabled' => false]);
        $this->give($profile, 'device', $device->id);

        $this->assertSame([], app(PrintSyncService::class)->devicesForProfile($profile));
        $this->assertSame(0, app(PrintProfileService::class)->affectedCount($profile));
    }

    public function test_a_capture_without_answer_expires_and_a_finished_one_is_used(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $lab = $this->ippPrinter('Lab', 'lab');
        $done = app(PrintCaptureService::class)->request($device, 'Lab');
        app(PrintCaptureService::class)->ingestJobResult($device, DmsJob::query()->findOrFail($done->job_id), ['features' => [
            ['ns' => self::PSK, 'name' => 'PageInputBin', 'display' => 'Tray', 'options' => [['ns' => self::PSK, 'name' => 'Tray1', 'display' => 'Tray 1']]],
        ]], 'success');
        $pending = app(PrintCaptureService::class)->request($device, 'Lab');
        $this->assertSame('pending', $pending->status);

        // The newer capture is still waiting: the finished one fills the form.
        $this->actingAs($this->admin())->get(route('admin.printing.profiles.create'))->assertOk()->assertSee('Tray 1');

        $this->travel(61)->minutes();
        $this->assertSame(1, app(PrintCaptureService::class)->expireStale());
        $this->assertSame('failed', $pending->refresh()->status);
        $this->assertSame('done', $done->refresh()->status);
    }

    public function test_ids_that_are_not_uuids_are_refused_cleanly(): void
    {
        $this->printingOn();
        $admin = $this->admin();
        $profile = $this->profile('P', []);

        $this->actingAs($admin)->post(route('admin.printing.profiles.assign', ['profileId' => $profile->id]), ['target_type' => 'group', 'target_id' => 'not-a-uuid'])->assertSessionHasErrors('target_id');
        $this->actingAs($admin)->post(route('admin.printing.profiles.capture'), ['device_id' => '1 OR 1=1', 'printer_name' => 'Lab'])->assertSessionHasErrors('device_id');
        $this->actingAs($admin)->post('/admin/printing/profiles/'.$profile->id.'/assignments/not-a-uuid/delete')->assertNotFound();
    }
}
