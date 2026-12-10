<?php

namespace Tests\Feature\GroupPolicy;

use App\Services\GroupPolicy\GpoEntryValidator;
use App\Services\GroupPolicy\GpoSettingsCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\FakeSambaToolRunner;
use Tests\Support\GroupPolicyFixtures;
use Tests\TestCase;

/** Group Policy never writes weakened Point and Print values; a GPO that already has one is shown and flagged. */
class GpoPointAndPrintTest extends TestCase
{
    use CreatesProtectionFixtures;
    use GroupPolicyFixtures;
    use RefreshDatabase;

    private const PNP_KEY = 'Software\\Policies\\Microsoft\\Windows NT\\Printers\\PointAndPrint';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGroupPolicy();
        $this->sambaConnection();
        $this->actingAs($this->makeSuperAdmin());
    }

    private function lab(): string
    {
        return trim(self::LAB_GPO, '{}');
    }

    public function test_the_entry_validator_refuses_weakening_values_and_accepts_secure_ones(): void
    {
        foreach ([['NoWarningNoElevationOnInstall', '1'], ['UpdatePromptSettings', '2'], ['RestrictDriverInstallationToAdministrators', '0']] as [$name, $data]) {
            try {
                GpoEntryValidator::validate(['class' => 'MACHINE', 'keyname' => 'HKLM\\'.self::PNP_KEY, 'valuename' => $name, 'type' => 'REG_DWORD', 'data' => $data]);
                $this->fail($name.' should be refused');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($name, $e->getMessage());
            }
        }
        $ok = GpoEntryValidator::validate(['class' => 'MACHINE', 'keyname' => self::PNP_KEY, 'valuename' => 'RestrictDriverInstallationToAdministrators', 'type' => 'REG_DWORD', 'data' => '1']);
        $this->assertSame(1, $ok->data);
        // The same value name in the user hive is not a Point and Print setting.
        $user = GpoEntryValidator::validate(['class' => 'USER', 'keyname' => self::PNP_KEY, 'valuename' => 'UpdatePromptSettings', 'type' => 'REG_DWORD', 'data' => '1']);
        $this->assertSame(1, $user->data);
    }

    public function test_the_advanced_editor_rejects_a_weakening_value_through_the_controller(): void
    {
        $this->post(route('admin.gpo.settings.read', $this->lab()))->assertRedirect();
        FakeSambaToolRunner::$calls = [];
        $this->post(route('admin.gpo.settings', $this->lab()), [
            'base_version' => 65537,
            'advanced' => [['class' => 'MACHINE', 'keyname' => 'HKLM\\'.self::PNP_KEY, 'valuename' => 'NoWarningNoElevationOnInstall', 'type' => 'REG_DWORD', 'data' => '1']],
        ])->assertSessionHasErrors('gpo');
        $this->assertSame([], FakeSambaToolRunner::subs());
    }

    public function test_the_catalog_no_longer_offers_no_and_refuses_it(): void
    {
        $def = GpoSettingsCatalog::find('machine_printer_drivers_admins');
        $this->assertSame([1], array_keys($def['options']));
        $this->assertSame(1, GpoSettingsCatalog::entryFor('machine_printer_drivers_admins', '1')->data);
        $this->expectException(InvalidArgumentException::class);
        GpoSettingsCatalog::entryFor('machine_printer_drivers_admins', '0');
    }

    public function test_a_gpo_that_already_holds_zero_is_still_shown_flagged_and_not_changed_silently(): void
    {
        FakeSambaToolRunner::$settings[self::LAB_GPO] = [
            'MACHINE|software\\policies\\microsoft\\windows nt\\printers\\pointandprint|restrictdriverinstallationtoadministrators' => ['keyname' => self::PNP_KEY, 'valuename' => 'RestrictDriverInstallationToAdministrators', 'class' => 'MACHINE', 'type' => 'REG_DWORD', 'data' => 0],
        ];
        $this->post(route('admin.gpo.settings.read', $this->lab()))->assertRedirect();
        $html = $this->get(route('admin.gpo.show', $this->lab()))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<option value="0" selected>0 - [^<]*weakens security#', $html);
        $this->assertStringNotContainsString('Yes (recommended)</option>'."\n".'            <option value="0">No', $html);

        // Saving the form as it is stays refused with the reason (the admin picks Yes or Not configured); nothing is written.
        FakeSambaToolRunner::$calls = [];
        $this->post(route('admin.gpo.settings', $this->lab()), ['base_version' => 65537, 'catalog' => ['machine_printer_drivers_admins' => '0']])->assertSessionHasErrors('gpo');
        $this->assertSame([], FakeSambaToolRunner::subs());
    }
}
