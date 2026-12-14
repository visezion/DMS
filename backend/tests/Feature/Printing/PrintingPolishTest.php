<?php

namespace Tests\Feature\Printing;

use App\Models\Printing\PrintCapture;
use App\Services\Printing\PrintCaptureService;
use App\Services\Printing\PrintDesiredState;
use App\Services\Printing\PrintingOverview;
use App\Services\Printing\PrintingRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Paper trays reported as JobInputBin, and shared printer names with spaces (agent 1.13.1). */
class PrintingPolishTest extends TestCase
{
    use PrintingSyncFixtures;
    use RefreshDatabase;

    private const PSK = 'http://schemas.microsoft.com/windows/2003/08/printing/printschemakeywords';

    private function capture(array $features): PrintCapture
    {
        return new PrintCapture(['capabilities' => $features]);
    }

    private function feature(string $name, array $options): array
    {
        return ['ns' => self::PSK, 'name' => $name, 'display' => $name, 'options' => array_map(fn ($o) => ['ns' => 'http://schemas.example.org/xrx', 'name' => $o, 'display' => $o], $options)];
    }

    public function test_job_input_bin_trays_fill_the_paper_tray_menu_and_leave_the_vendor_list(): void
    {
        $capture = $this->capture([$this->feature('JobInputBin', ['Tray1', 'Tray2']), $this->feature('PageMediaType', ['Plain'])]);

        $this->assertSame('JobInputBin', PrintCaptureService::trayFeature($capture));
        $this->assertSame(['Tray1', 'Tray2'], array_column(PrintCaptureService::optionsOf($capture, PrintCaptureService::TRAY_FEATURES), 'name'));
        $this->assertSame([], PrintCaptureService::vendorFeatures($capture));
    }

    public function test_page_input_bin_wins_and_a_job_input_bin_beside_it_stays_a_vendor_row(): void
    {
        $capture = $this->capture([$this->feature('PageInputBin', ['A']), $this->feature('JobInputBin', ['B'])]);

        $this->assertSame('PageInputBin', PrintCaptureService::trayFeature($capture));
        $this->assertSame(['A'], array_column(PrintCaptureService::optionsOf($capture, PrintCaptureService::TRAY_FEATURES), 'name'));
        $this->assertSame(['JobInputBin'], array_column(PrintCaptureService::vendorFeatures($capture), 'name'));
    }

    public function test_no_tray_feature_means_an_empty_menu(): void
    {
        $capture = $this->capture([$this->feature('PageMediaType', ['Plain'])]);

        $this->assertNull(PrintCaptureService::trayFeature($capture));
        $this->assertSame([], PrintCaptureService::optionsOf($capture, PrintCaptureService::TRAY_FEATURES));
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function shares(): array
    {
        return [
            'plain' => ['lab1', true], 'one space' => ['Front Desk', true], 'two words and digits' => ['HP Laser 2', true], '80 chars' => [str_repeat('a', 80), true],
            '81 chars' => [str_repeat('a', 81), false], 'leading space' => [' lab', false], 'trailing space' => ['lab ', false], 'tab' => ["lab\t1", false],
            'newline' => ["lab 1\n", false], 'quote' => ['lab "1"', false], 'single quote' => ["lab '1", false], 'slash' => ['lab/1 x', false], 'backslash' => ['lab\\1 x', false],
            'semicolon' => ['lab; calc', false], 'ampersand' => ['lab & calc', false], 'dollar' => ['lab 1$', false], 'comma' => ['lab, 1', false], 'percent' => ['lab %x%', false],
            'backtick' => ['lab `x', false], 'unicode space' => ["lab\u{00A0}1", false], 'empty' => ['', false],
        ];
    }

    #[DataProvider('shares')]
    public function test_the_share_rule(string $value, bool $valid): void
    {
        $this->assertSame($valid, PrintingRules::smbShare($value), json_encode($value));
    }

    public function test_other_queues_still_refuse_spaces(): void
    {
        $this->assertFalse(PrintingRules::queue('Front Desk'));
        $this->assertSame(['queue_name' => 'The queue name may use letters, digits . _ - only.'], PrintingRules::printerErrors(['name' => 'X', 'kind' => 'ipp', 'connector_instance_id' => 'c', 'queue_name' => 'a b']));
        $this->assertSame([], PrintingRules::printerErrors(['name' => 'X', 'kind' => 'smb', 'connector_instance_id' => 'c', 'queue_name' => 'Front Desk']));
    }

    public function test_the_feature_level_covers_the_space_support_agent(): void
    {
        $this->assertTrue(version_compare(\App\Services\Agent\AgentVersionGuard::SOURCE_FEATURE_LEVEL, PrintingRules::SMB_SPACES_MIN_AGENT_VERSION, '>='));
        $this->assertTrue(PrintingRules::smbShareNeedsNewerAgent('Front Desk', '1.13.0'));
        $this->assertFalse(PrintingRules::smbShareNeedsNewerAgent('Front Desk', '1.13.1'));
        $this->assertFalse(PrintingRules::smbShareNeedsNewerAgent('Front Desk', '1.14.0+abc'));
        $this->assertFalse(PrintingRules::smbShareNeedsNewerAgent('lab1', '1.13.0'));
        $this->assertTrue(PrintingRules::smbShareNeedsNewerAgent('Front Desk', null));
        $this->assertStringContainsString(PrintingRules::SMB_SPACES_MIN_AGENT_VERSION, (string) file_get_contents(resource_path('views/admin/printing/windows-shares.blade.php')));
    }

    public function test_an_old_agent_never_gets_a_share_name_with_a_space_but_keeps_its_other_printers(): void
    {
        $this->printingOn();
        $smb = $this->connector('smb_print_server', ['host' => 'smb.example.org']);
        $spaced = $this->ippPrinter('Front', 'x', ['kind' => 'smb', 'ipp_url' => null, 'connector_instance_id' => $smb->id, 'queue_name' => 'Front Desk', 'driver_name' => 'HP Universal Printing PCL 6']);
        $plain = $this->ippPrinter('Plain', 'lab1');
        $old = $this->makeDevice(['agent_version' => '1.13.0']);
        $new = $this->makeDevice(['agent_version' => '1.13.1']);
        foreach ([$old, $new] as $device) {
            $this->assign($spaced, 'device', $device->id);
            $this->assign($plain, 'device', $device->id);
        }

        $oldNames = array_column(app(PrintDesiredState::class)->forDevice($old)['payload']['printers'], 'name');
        $newPrinters = app(PrintDesiredState::class)->forDevice($new)['payload']['printers'];

        $this->assertSame(['Plain'], $oldNames);
        $this->assertEqualsCanonicalizing(['Front', 'Plain'], array_column($newPrinters, 'name'));
        $this->assertSame('Front Desk', collect($newPrinters)->firstWhere('name', 'Front')['queue']);

        $page = app(PrintingOverview::class)->forDevice($old);
        $row = collect($page['printers'])->first(fn ($r) => $r['printer']->id === $spaced->id);
        $this->assertSame('agent_too_old', $row['status']);
        $this->assertStringContainsString('agent 1.13.1', (string) $row['message']);
    }
}
