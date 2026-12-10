<?php

namespace Tests\Feature\Policies;

use App\Services\Policies\PolicyRuleValidator;
use App\Services\Printing\PointAndPrintGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Point and Print and spooler RPC values DMS never writes (PrintNightmare hardening), however the path or number is spelled. */
class PointAndPrintGuardTest extends TestCase
{
    use CreatesProtectionFixtures;
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    private const PNP = 'HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows NT\\Printers\\PointAndPrint';
    private const RPC = 'HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows NT\\Printers\\RPC';
    private const PRINT = 'HKLM\\SYSTEM\\CurrentControlSet\\Control\\Print';

    public static function refused(): array
    {
        return [
            'no warning on install' => [self::PNP, 'NoWarningNoElevationOnInstall', 1],
            'update prompt' => [self::PNP, 'UpdatePromptSettings', 2],
            'restrict admins off' => [self::PNP, 'RestrictDriverInstallationToAdministrators', 0],
            'named pipe' => [self::RPC, 'RpcUseNamedPipeProtocol', 1],
            'rpc privacy off' => [self::PRINT, 'RpcAuthnLevelPrivacyEnabled', 0],
            'numeric string' => [self::PNP, 'NoWarningNoElevationOnInstall', '1'],
            'hex string' => [self::PNP, 'UpdatePromptSettings', '0x2'],
            'zero hex string' => [self::PNP, 'RestrictDriverInstallationToAdministrators', '0x0'],
            'zero string with spaces' => [self::PRINT, 'RpcAuthnLevelPrivacyEnabled', ' 00 '],
            'not a number' => [self::PNP, 'NoWarningNoElevationOnInstall', 'yes'],
            'array data' => [self::PNP, 'UpdatePromptSettings', [1]],
            'null data' => [self::PNP, 'RestrictDriverInstallationToAdministrators', null],
            'lower case path and name' => ['hklm\\software\\policies\\microsoft\\windows nt\\printers\\pointandprint', 'nowarningnoelevationoninstall', 1],
            'HKEY_LOCAL_MACHINE' => ['HKEY_LOCAL_MACHINE\\SOFTWARE\\Policies\\Microsoft\\Windows NT\\Printers\\PointAndPrint', 'UpdatePromptSettings', 1],
            'HKLM colon' => ['HKLM:\\SOFTWARE\\Policies\\Microsoft\\Windows NT\\Printers\\RPC', 'RpcUseNamedPipeProtocol', 1],
            'forward slashes' => ['HKLM/SOFTWARE/Policies/Microsoft/Windows NT/Printers/PointAndPrint', 'UpdatePromptSettings', 1],
            'duplicate and trailing backslashes' => ['HKLM\\\\SOFTWARE\\\\Policies\\Microsoft\\Windows NT\\\\Printers\\PointAndPrint\\', 'UpdatePromptSettings', 1],
            'powershell provider prefix' => ['Registry::HKEY_LOCAL_MACHINE\\SYSTEM\\CurrentControlSet\\Control\\Print', 'RpcAuthnLevelPrivacyEnabled', 0],
            'ControlSet001' => ['HKLM\\SYSTEM\\ControlSet001\\Control\\Print', 'RpcAuthnLevelPrivacyEnabled', 0],
            'WOW6432Node' => ['HKLM\\SOFTWARE\\WOW6432Node\\Policies\\Microsoft\\Windows NT\\Printers\\PointAndPrint', 'NoWarningNoElevationOnInstall', 1],
            'relative to HKLM' => ['SOFTWARE\\Policies\\Microsoft\\Windows NT\\Printers\\PointAndPrint', 'NoWarningNoElevationOnInstall', 1],
        ];
    }

    #[DataProvider('refused')]
    public function test_weakening_values_are_refused(string $path, string $name, mixed $data): void
    {
        $this->assertNotNull(PointAndPrintGuard::violation($path, $name, $data));
        $this->assertNotNull(PointAndPrintGuard::violation($path, $name, $data, 'present'));
    }

    public static function allowed(): array
    {
        return [
            'no warning secure' => [self::PNP, 'NoWarningNoElevationOnInstall', 0],
            'update prompt secure' => [self::PNP, 'UpdatePromptSettings', '0'],
            'restrict admins on' => [self::PNP, 'RestrictDriverInstallationToAdministrators', 1],
            'restrict admins hex' => [self::PNP, 'RestrictDriverInstallationToAdministrators', '0x1'],
            'named pipe off' => [self::RPC, 'RpcUseNamedPipeProtocol', 0],
            'rpc privacy on' => [self::PRINT, 'RpcAuthnLevelPrivacyEnabled', 1],
            'other value in the same key' => [self::PNP, 'ServerList', 'x'],
            'same name elsewhere' => ['HKLM\\SOFTWARE\\Vendor', 'NoWarningNoElevationOnInstall', 1],
            'user hive' => ['HKCU\\SOFTWARE\\Policies\\Microsoft\\Windows NT\\Printers\\PointAndPrint', 'NoWarningNoElevationOnInstall', 1],
            'unrelated key' => ['HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows\\System', 'DisableCMD', 1],
        ];
    }

    #[DataProvider('allowed')]
    public function test_secure_and_unrelated_values_are_allowed(string $path, string $name, mixed $data): void
    {
        $this->assertNull(PointAndPrintGuard::violation($path, $name, $data));
    }

    public function test_removing_a_value_is_always_allowed(): void
    {
        foreach (['absent', 'ABSENT', 'delete', 'remove'] as $ensure) {
            $this->assertNull(PointAndPrintGuard::violation(self::PNP, 'RestrictDriverInstallationToAdministrators', 0, $ensure));
            $this->assertNull(PointAndPrintGuard::violation(self::PNP, 'NoWarningNoElevationOnInstall', 1, $ensure));
            $this->assertNull(PointAndPrintGuard::violation(self::PRINT, 'RpcAuthnLevelPrivacyEnabled', 0, $ensure));
        }
    }

    public function test_a_registry_policy_rule_with_a_weakening_value_is_rejected_by_the_real_validator(): void
    {
        $validator = new PolicyRuleValidator;
        $rule = ['path' => self::PNP, 'name' => 'NoWarningNoElevationOnInstall', 'type' => 'DWORD', 'value' => 1];
        $this->assertStringContainsString('NoWarningNoElevationOnInstall', (string) $validator->validateRuleConfig('registry', $rule));
        $this->assertNull($validator->validateRuleConfig('registry', ['value' => 0] + $rule));
        $this->assertNull($validator->validateRuleConfig('registry', ['ensure' => 'absent'] + $rule));
        $this->assertNotNull($validator->validateRuleConfig('registry', ['path' => self::PRINT, 'name' => 'RpcAuthnLevelPrivacyEnabled', 'type' => 'DWORD', 'value' => 0]));
    }

    public function test_nested_baseline_rules_go_through_the_guard_too(): void
    {
        $validator = new PolicyRuleValidator;
        $weak = ['path' => self::PNP, 'name' => 'RestrictDriverInstallationToAdministrators', 'type' => 'DWORD', 'value' => 0];
        // registry_values only compare the PC with an expected value (nothing is written), so they may describe a weakened PC.
        $this->assertNull($validator->validateRuleConfig('baseline_profile', ['registry_values' => [$weak]]));
        $this->assertNotNull($validator->validateRuleConfig('baseline_profile', ['remediation_rules' => [['type' => 'registry', 'config' => $weak]]]));
        $this->assertNotNull($validator->validateRuleConfig('baseline_profile', ['remove_rules' => [['type' => 'registry', 'config' => $weak]]]));
        $this->assertNull($validator->validateRuleConfig('baseline_profile', ['registry_values' => [['value' => 1] + $weak]]));
    }

    public function test_the_admin_api_refuses_a_weakening_registry_rule(): void
    {
        $admin = $this->makeSuperAdmin();
        $policyId = (string) \Illuminate\Support\Str::uuid();
        \App\Models\Policy::query()->create(['id' => $policyId, 'name' => 'API print', 'slug' => 'api-print', 'category' => 'security', 'status' => 'active']);
        $weak = ['path' => self::PNP, 'name' => 'NoWarningNoElevationOnInstall', 'type' => 'DWORD', 'value' => 1];
        $headers = $this->bearer($admin);

        $this->postJson("/api/v1/admin/policies/{$policyId}/versions", ['version_number' => 1, 'rules' => [['type' => 'registry', 'mode' => 'enforce', 'config' => $weak]]], $headers)->assertStatus(422);
        $this->postJson("/api/v1/admin/policies/{$policyId}/versions", ['version_number' => 1, 'rules' => [['type' => 'baseline_profile', 'mode' => 'enforce', 'config' => ['remediation_rules' => [['type' => 'registry', 'config' => $weak]]]]]], $headers)->assertStatus(422);
        $this->assertSame(0, \App\Models\PolicyRule::query()->count());
    }

    public function test_dispatch_refuses_a_stored_weakening_rule(): void
    {
        $policy = \App\Models\Policy::query()->create(['id' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Old', 'slug' => 'old-print', 'category' => 'security', 'status' => 'active']);
        $version = \App\Models\PolicyVersion::query()->create(['id' => (string) \Illuminate\Support\Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active']);
        $weak = ['path' => self::PNP, 'name' => 'UpdatePromptSettings', 'type' => 'DWORD', 'value' => 2];
        \App\Models\PolicyRule::query()->create(['id' => (string) \Illuminate\Support\Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => 0, 'rule_type' => 'baseline_profile',
            'rule_config' => ['remove_rules' => [['type' => 'registry', 'config' => $weak]]], 'enforce' => true]);

        $this->expectException(\DomainException::class);
        app(\App\Services\Policies\PolicyDispatchService::class)->dispatchRules($version);
    }
}
