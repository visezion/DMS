<?php

namespace Tests\Feature\Web;

use App\Integrations\Support\SafeUrl;
use App\Models\ConnectorInstance;
use App\Models\Printing\Printer;
use App\Models\Printing\PrintProfile;
use App\Services\Integrations\ConnectorManager;
use App\Services\Printing\Server\SmbClientRunner;
use App\Services\Printing\Server\SmbShareLister;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Modern view, Printing: the pages that have their own layout (settings, print servers, PaperCut client, shared printers of a print server,
 * the printer form and the print profile page). Each keeps its classic markup underneath (hidden), the same routes, field names and
 * forms, and has no untranslated text in Turkish.
 */
class ModernDeskPrintingPagesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private const HIDE = 'html[data-ui="modern"] [data-pk-classic] { display: none !important; }';

    private function page(string $url, string $locale = 'en'): string
    {
        return (string) $this->withSession(['locale' => $locale])->get($url)->assertOk()->getContent();
    }

    private function assertTurkish(string $url, array $ignore = []): void
    {
        $en = $this->page($url, 'en');
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr', $ignore)), $url);
    }

    private function printer(string $name = 'Lab Ricoh'): Printer
    {
        return Printer::query()->create(['id' => (string) Str::uuid(), 'name' => $name, 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/lab1', 'enabled' => true]);
    }

    public function test_settings_is_a_control_panel_with_the_same_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->page(route('admin.printing.settings'));

        $this->assertStringContainsString('data-pk-settings', $html);
        $this->assertStringContainsString(self::HIDE, $html);
        $this->assertStringContainsString('action="'.route('admin.printing.settings.update').'"', $html);
        foreach (['name="enabled"', 'name="printer_authority" value="dms"', 'name="printer_authority" value="papercut_print_deploy"', 'name="papercut_package_version_id"'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringContainsString('role="switch"', $html);
        $this->assertStringContainsString('data-pk-papercut-link', $html);
        $this->assertStringContainsString('data-printing-settings', $html);
        $this->assertTurkish(route('admin.printing.settings'));
    }

    public function test_servers_are_a_rack_and_keep_the_add_links(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $cups = ConnectorInstance::query()->create(['id' => (string) Str::uuid(), 'connector' => 'cups', 'name' => 'Lab CUPS', 'enabled' => true, 'config' => ['host' => 'print.example.org', 'ipp_port' => 631, 'use_tls' => true], 'secrets' => []]);
        $html = $this->page(route('admin.printing.servers'));

        $this->assertStringContainsString('data-pk-rack', $html);
        $this->assertStringContainsString('data-pk-server="'.$cups->id.'"', $html);
        $this->assertStringContainsString('data-server="'.$cups->id.'"', $html);
        $this->assertStringContainsString(route('admin.integrations.create', ['connector' => 'cups', 'return' => 'printing-servers']), str_replace('&amp;', '&', $html));
        $this->assertStringContainsString(self::HIDE, $html);
        $this->assertTurkish(route('admin.printing.servers'), ['Lab CUPS', 'print.example.org']);
    }

    public function test_the_papercut_client_page_is_three_stages_with_the_same_forms(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->page(route('admin.printing.papercut-client'));

        foreach (['upload', 'server', 'deploy'] as $stage) {
            $this->assertStringContainsString('data-pk-stage="'.$stage.'"', $html, $stage);
        }
        $this->assertStringContainsString('action="'.route('admin.printing.papercut-client.upload').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.printing.papercut-client.server').'"', $html);
        foreach (['name="client_zip"', 'name="server_name"', 'name="server_ip"', 'name="server_port"'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringContainsString('data-papercut-health', $html);
        $this->assertStringContainsString(self::HIDE, $html);
        $this->assertTurkish(route('admin.printing.papercut-client'));
    }

    public function test_the_printer_form_has_the_setup_sheet_and_the_same_fields(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $printer = $this->printer();

        foreach ([route('admin.printing.printers.create') => route('admin.printing.printers.store'), route('admin.printing.printers.edit', ['printerId' => $printer->id]) => route('admin.printing.printers.update', ['printerId' => $printer->id])] as $url => $action) {
            $html = $this->page($url);
            $this->assertStringContainsString('data-pk-plate', $html, $url);
            foreach (['ipp', 'smb', 'tcpip'] as $kind) {
                $this->assertStringContainsString('data-pk-kind="'.$kind.'"', $html, $kind);
            }
            $this->assertStringContainsString('action="'.$action.'"', $html, $url);
            foreach (['name="name"', 'name="kind"', 'name="queue_name"', 'name="ipp_url"', 'name="host"', 'name="port"', 'name="driver_name"', 'name="location"', 'data-printer-preview'] as $needle) {
                $this->assertStringContainsString($needle, $html, $needle);
            }
            $this->assertTurkish($url, ['Lab Ricoh']);
        }
    }

    public function test_the_print_profile_page_opens_with_the_recipe_card(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $printer = $this->printer();
        $profile = PrintProfile::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab profile', 'priority' => 60, 'enabled' => true, 'default_printer_id' => $printer->id, 'default_printer_mode' => 'set_once', 'papercut_mode' => 'inherit']);

        $new = $this->page(route('admin.printing.profiles.create'));
        $this->assertStringContainsString('data-pk-recipe', $new);
        $this->assertStringContainsString('action="'.route('admin.printing.profiles.store').'"', $new);
        $this->assertTurkish(route('admin.printing.profiles.create'), ['Lab Ricoh']);

        $url = route('admin.printing.profiles.show', ['profileId' => $profile->id]);
        $html = $this->page($url);
        $this->assertStringContainsString('data-pk-recipe', $html);
        $this->assertStringContainsString('href="#pk-who"', $html);
        $this->assertStringContainsString('id="pk-who"', $html);
        $this->assertStringContainsString('action="'.route('admin.printing.profiles.update', ['profileId' => $profile->id]).'"', $html);
        foreach (['name="name"', 'name="priority"', 'name="enabled"', 'data-profile-form', 'data-profile-assignments'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertTurkish($url, ['Lab profile', 'Lab Ricoh']);
    }

    public function test_the_shared_printers_page_is_a_picker_with_the_same_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $server = ConnectorInstance::query()->create(['id' => (string) Str::uuid(), 'connector' => 'smb_print_server', 'name' => 'Windows print', 'enabled' => true, 'config' => ['host' => 'print.example.org', 'cups_backend' => false, 'allow_private_network' => true], 'secrets' => []]);
        $fake = new class implements SmbClientRunner {
            public function run(array $command, int $timeoutSeconds): array
            {
                return ['exit' => 0, 'stdout' => "Printer|HP-LaserJet|Floor 1\nPrinter|Lab1|Lab one\nPrinter|Front Desk|x\nPrinter|bad;name|x\n", 'stderr' => ''];
            }
        };
        SafeUrl::useResolver(fn () => ['10.1.2.3']);
        $this->app->instance(SmbShareLister::class, new SmbShareLister(app(ConnectorManager::class), $fake));
        Printer::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab1', 'kind' => 'smb', 'connector_instance_id' => $server->id, 'queue_name' => 'Lab1', 'enabled' => true]);

        $url = route('admin.printing.windows-shares', ['serverId' => $server->id]);
        $html = $this->page($url);
        SafeUrl::useResolver(null);

        $this->assertStringContainsString('data-pk-shares', $html);
        $this->assertStringContainsString('action="'.route('admin.printing.windows-shares.add', ['serverId' => $server->id]).'"', $html);
        $this->assertStringContainsString('name="shares[]" value="HP-LaserJet"', $html);
        $this->assertStringContainsString('data-pk-share="Lab1"', $html);
        $this->assertStringContainsString('data-pk-space-note', $html);
        $this->assertStringContainsString('data-pk-unusable', $html);
        $this->assertStringContainsString('data-shares-form', $html);
        $this->assertStringContainsString(self::HIDE, $html);
    }

    public function test_the_classic_pages_still_show_the_classic_markup_only_through_the_hide_rule(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->page(route('admin.printing.settings'));
        // The modern block is a .mu-only element (hidden by the shell in the classic view), the classic card keeps its own markup.
        $this->assertStringContainsString('class="mu-only pk"', $html);
        $this->assertStringContainsString('data-pk-classic', $html);
        $this->assertStringContainsString('data-printing-settings', $html);
    }
}
