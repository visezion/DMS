<?php

namespace Tests\Feature;

use App\Services\Policies\PolicyCatalogService;
use App\Services\Policies\PolicyRemovalRuleBuilder;
use App\Services\Policies\PolicyRuleValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The built-in catalog presets do what their label says on Windows, and removing them never breaks Windows. */
class PolicyCatalogPresetsTest extends TestCase
{
    use RefreshDatabase;

    private function presets(): array
    {
        return collect(app(PolicyCatalogService::class)->policyCatalog())->keyBy('key')->all();
    }

    public function test_every_preset_passes_the_rule_validator_except_the_local_admin_examples(): void
    {
        $validator = app(PolicyRuleValidator::class);
        foreach ($this->presets() as $key => $preset) {
            if (! empty($preset['requires_approval'])) {
                continue; // App Control enforce is refused until a second person approves it, by design.
            }
            $error = $validator->validateRuleConfig((string) $preset['rule_type'], (array) $preset['rule_json']);
            if (in_array($key, ['local_admins_baseline', 'lab_local_admin_restriction'], true)) {
                $this->assertStringContainsString('still contains the example "CHANGE-ME\\', (string) $error, $key);
                continue;
            }
            $this->assertNull($error, $key.': '.$error);
        }
    }

    public function test_scheduled_task_commands_fit_the_schtasks_limit_and_longer_ones_are_refused(): void
    {
        foreach ($this->presets() as $key => $preset) {
            if ($preset['rule_type'] === 'scheduled_task') {
                $this->assertLessThanOrEqual(261, strlen((string) $preset['rule_json']['command']), $key);
            }
        }

        $error = app(PolicyRuleValidator::class)->validateRuleConfig('scheduled_task', [
            'task_name' => 'TooLong', 'schedule' => 'daily', 'time' => '01:00', 'command' => 'cmd.exe /c echo '.str_repeat('x', 250),
        ]);
        $this->assertSame('Scheduled task rule "command" is 266 characters; Windows accepts at most 261. Shorten it or put it in a script file.', $error);
    }

    public function test_presets_that_could_not_work_are_gone_or_rewritten(): void
    {
        $presets = $this->presets();

        // A missing audit script and a registry value that does not turn on Shared PC mode.
        $this->assertArrayNotHasKey('daily_security_task', $presets);
        $this->assertArrayNotHasKey('lab_shared_pc_mode', $presets);

        // Guest is disabled by its well-known RID instead of a made-up value in the SAM hive.
        $this->assertSame('command', $presets['disable_guest_account']['rule_type']);
        $this->assertStringContainsString("-like '*-501'", $presets['disable_guest_account']['rule_json']['command']);
        $this->assertStringContainsString('Disable-LocalUser', $presets['disable_guest_account']['rule_json']['command']);

        // PowerShell 2.0 is removed as a Windows feature, and builds without it are not an error.
        $psv2 = $presets['disable_powershell_v2']['rule_json']['command'];
        $this->assertSame('command', $presets['disable_powershell_v2']['rule_type']);
        $this->assertStringContainsString('Disable-WindowsOptionalFeature -Online -FeatureName MicrosoftWindowsPowerShellV2Root -NoRestart', $psv2);
        $this->assertStringContainsString('catch { $f = $null }', $psv2);

        // AppIDSvc is a protected service: Set-Service is refused, sc.exe config is the documented way.
        $this->assertStringContainsString('sc.exe config AppIDSvc start= auto', $presets['kiosk_applocker_service_enforced']['rule_json']['command']);
        // Back to manual start: sc.exe config ... start= demand is refused there ("Access is denied", Windows 11 lab PC), the
        // service's Start value can be written.
        $this->assertSame(['type' => 'registry', 'config' => ['path' => 'HKLM\\SYSTEM\\CurrentControlSet\\Services\\AppIDSvc', 'name' => 'Start', 'type' => 'DWORD', 'value' => 3], 'enforce' => true], $presets['kiosk_applocker_service_enforced']['remove_rules'][0]);

        // The agent has no install window; the presets only set active hours, which it does apply.
        $this->assertArrayNotHasKey('force_install_window', $presets['windows_update_business']['rule_json']);
        $this->assertArrayNotHasKey('force_install_window', $presets['lab_maintenance_window_updates']['rule_json']);

        // Domain PCs need domain time for Kerberos; the time zone is not forced to UTC.
        $this->assertSame(['sync_mode' => 'all', 'resync' => true], $presets['time_sync_baseline']['rule_json']);

        // "on Startup" really runs at startup.
        $this->assertSame('onstart', $presets['lab_clear_temp_on_boot']['rule_json']['schedule']);
    }

    public function test_presets_with_example_values_say_so(): void
    {
        $presets = $this->presets();
        foreach (['dns_static_servers', 'ipv4_static_address'] as $key) {
            $this->assertStringEndsWith('(edit first)', $presets[$key]['label']);
            $this->assertStringContainsString('are examples', $presets[$key]['description']);
        }
        foreach (['lab_disable_store', 'lab_disable_consumer_features'] as $key) {
            $this->assertStringContainsString('Windows Pro ignores it', $presets[$key]['description']);
        }
    }

    public function test_removing_a_preset_puts_windows_defaults_back_instead_of_deleting_them(): void
    {
        $presets = $this->presets();
        $expected = [
            'block_usb_storage' => 3,
            'allow_usb_storage' => 3,
            'lab_non_persistent_block_removable' => 3,
            'kiosk_shell_explorer_only' => 'explorer.exe',
            'enforce_uac' => 1,
            'disable_rdp' => 1,
            'lab_non_persistent_disable_cached_logons' => '10',
            'lab_non_persistent_clear_pagefile' => 0,
        ];
        foreach ($expected as $key => $value) {
            $remove = $presets[$key]['remove_rules'];
            $this->assertCount(1, $remove, $key);
            $this->assertSame('present', $remove[0]['config']['ensure'], $key);
            $this->assertSame($value, $remove[0]['config']['value'], $key);
        }

        // "Enable Remote Desktop" is a remote_desktop rule: its removal turns Remote Desktop off and deletes the DMS firewall rules.
        $this->assertSame([['type' => 'remote_desktop', 'config' => ['enabled' => false], 'enforce' => true]], $presets['enable_rdp']['remove_rules']);

        // Values Windows does not need are still simply deleted.
        $cmd = $presets['disable_cmd']['remove_rules'][0]['config'];
        $this->assertSame('absent', $cmd['ensure']);
        $this->assertArrayNotHasKey('value', $cmd);
    }

    public function test_removing_a_local_admin_preset_restores_the_previous_members(): void
    {
        foreach (['local_admins_baseline', 'lab_local_admin_restriction'] as $key) {
            $config = $this->presets()[$key]['remove_rules'][0]['config'];
            $this->assertSame('absent', $config['ensure'], $key);
            $this->assertTrue($config['restore_previous'], $key);
        }
    }

    public function test_the_removal_builder_handles_registry_paths_case_insensitively(): void
    {
        $rules = app(PolicyRemovalRuleBuilder::class)->buildRemovalRulesForPolicyRule('registry', [
            'path' => 'hklm\\system\\currentcontrolset\\services\\usbstor', 'name' => 'start', 'type' => 'DWORD', 'value' => 4,
        ]);
        $this->assertSame(['path' => 'hklm\\system\\currentcontrolset\\services\\usbstor', 'name' => 'start', 'type' => 'DWORD', 'value' => 3, 'ensure' => 'present'], $rules[0]['config']);
    }
}
