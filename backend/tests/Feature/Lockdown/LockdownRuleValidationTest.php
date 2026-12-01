<?php

namespace Tests\Feature\Lockdown;

use App\Models\PolicyRule;
use App\Services\Lockdown\AppControlRuleValidator;
use App\Services\Lockdown\DeviceControlRuleValidator;
use App\Services\Lockdown\LockdownCatalog;
use App\Services\Lockdown\LockdownConfig;
use App\Services\Lockdown\LockdownRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesLockdownFixtures;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class LockdownRuleValidationTest extends TestCase
{
    use CreatesLockdownFixtures;
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function codes(array $result): array
    {
        return array_column($result['errors'], 'code');
    }

    public function test_the_audit_preset_is_valid_and_the_enforce_preset_is_refused_without_an_approval(): void
    {
        $v = app(AppControlRuleValidator::class);
        $this->assertTrue($v->validate(LockdownCatalog::find(LockdownCatalog::KEY_AUDIT)['rule_json'])['valid']);

        $enforce = $v->validate(LockdownCatalog::find(LockdownCatalog::KEY_ENFORCE)['rule_json']);
        $this->assertFalse($enforce['valid']);
        $this->assertSame(['approval_required'], $this->codes($enforce));
    }

    public function test_the_catalog_has_the_four_presets_with_the_agreed_names(): void
    {
        $labels = array_column(LockdownCatalog::presets(), 'label');
        $this->assertContains('App Control — audit (recommended start)', $labels);
        $this->assertContains('App Control — enforce (after audit)', $labels);
        $this->assertContains('Block USB storage', $labels);
        $this->assertContains('Read-only USB storage', $labels);

        $device = app(DeviceControlRuleValidator::class);
        foreach (LockdownCatalog::presets() as $preset) {
            if ($preset['rule_type'] === 'device_control') {
                $this->assertTrue($device->validate($preset['rule_json'])['valid'], $preset['key']);
            }
        }
    }

    public function test_the_policy_catalog_page_lists_the_lockdown_presets(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $keys = collect((new \ReflectionMethod(\App\Http\Controllers\Web\AdminConsoleController::class, 'policyCatalog'))
            ->invoke(app(\App\Http\Controllers\Web\AdminConsoleController::class)))->pluck('key');
        foreach ([LockdownCatalog::KEY_AUDIT, LockdownCatalog::KEY_ENFORCE, LockdownCatalog::KEY_USB_BLOCK, LockdownCatalog::KEY_USB_READONLY] as $key) {
            $this->assertTrue($keys->contains($key), $key);
        }
    }

    public function test_agent_side_validation_is_mirrored(): void
    {
        $v = app(AppControlRuleValidator::class);
        $cases = [
            'bad mode' => [['mode' => 'block'], 'invalid_value'],
            'unknown key' => [['mode' => 'audit', 'surprise' => 1], 'unknown_key'],
            'revision 0' => [['revision' => 0], 'invalid_value'],
            'revision too big' => [['revision' => 70000], 'invalid_value'],
            'revision string' => [['revision' => '3'], 'invalid_value'],
            'single policy id' => [['policy_id' => 'A244370E-44C9-4C06-B551-F6016E563076'], 'invalid_value'],
            'equal ids' => [['policy_id' => '6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac01', 'supplemental_policy_id' => '6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac01'], 'invalid_value'],
            'not a guid' => [['policy_id' => 'nope'], 'invalid_value'],
            'bad hash' => [['allow_hashes' => [['name' => 'x', 'sha256' => 'abc']]], 'invalid_value'],
            'deny a tool DMS runs' => [['deny_file_names' => ['powershell.exe']], 'dms_required_tool'],
            'deny a path-like name' => [['deny_file_names' => ['..\\x.exe']], 'invalid_value'],
            'unknown deny group' => [['deny_groups' => ['everything']], 'invalid_value'],
            'program files wildcard' => [['allow_paths' => ['C:\\Program Files\\*']], 'invalid_path'],
            'user folder' => [['allow_paths' => ['C:\\Users\\Public\\Tools\\*']], 'invalid_path'],
            'relative path' => [['allow_paths' => ['Tools\\x\\*']], 'invalid_path'],
            'dotdot' => [['allow_paths' => ['C:\\Program Files\\..\\x\\y']], 'invalid_path'],
            'wildcard in the middle' => [['allow_paths' => ['C:\\Program Files\\*\\x\\y.exe']], 'invalid_path'],
            'custom without xml' => [['source' => 'custom'], 'required'],
            'custom wrong hash' => [['source' => 'custom', 'custom_xml_base64' => base64_encode('<x/>'), 'custom_sha256' => str_repeat('0', 64)], 'mismatch'],
            'min audit not int' => [['min_audit_hours' => '72'], 'invalid_type'],
        ];
        foreach ($cases as $name => [$config, $code]) {
            $result = $v->validate($config);
            $this->assertFalse($result['valid'], $name);
            $this->assertContains($code, $this->codes($result), $name);
        }

        $ok = $v->validate([
            'mode' => 'audit', 'revision' => 3, 'allow_paths' => ['C:\\Program Files\\Vendor\\*'],
            'allow_hashes' => [['name' => 'Chem lab tool', 'sha256' => str_repeat('a1', 32)]], 'deny_groups' => ['tamper_tools'],
            'source' => 'custom', 'custom_xml_base64' => base64_encode('<x/>'), 'custom_sha256' => hash('sha256', '<x/>'),
        ]);
        $this->assertTrue($ok['valid'], json_encode($ok));
    }

    public function test_device_control_validation(): void
    {
        $v = app(DeviceControlRuleValidator::class);
        $this->assertTrue($v->validate(['removable_storage' => ['removable_disks' => 'read_only', 'cd_dvd' => 'allow', 'deny_all' => false]])['valid']);
        $this->assertTrue($v->validate(['device_install' => ['deny_device_ids' => ['USB\\VID_0781&PID_5530'], 'layered' => true]])['valid']);

        $bad = [
            'empty' => [[], 'empty'],
            'unknown top key' => [['usb' => true], 'unknown_key'],
            'bad mode' => [['removable_storage' => ['removable_disks' => 'block']], 'invalid_value'],
            'unknown class' => [['removable_storage' => ['modems' => 'deny']], 'unknown_key'],
            'wildcard id' => [['device_install' => ['deny_device_ids' => ['USB\\VID_*']]], 'invalid_value'],
            'class not guid' => [['device_install' => ['deny_device_classes' => ['USB']]], 'invalid_value'],
            'deny keyboards' => [['device_install' => ['deny_device_classes' => ['{4D36E96B-E325-11CE-BFC1-08002BE10318}']]], 'protected_class'],
            'deny usb hubs' => [['device_install' => ['deny_device_classes' => ['{36fc9e60-c465-11cf-8056-444553540000}']]], 'protected_class'],
            'too many' => [['device_install' => ['deny_device_ids' => array_map(fn ($i) => 'USB\\VID_'.$i, range(1, 201))]], 'too_many'],
            'layered not bool' => [['device_install' => ['layered' => 'yes']], 'invalid_type'],
        ];
        foreach ($bad as $name => [$config, $code]) {
            $result = $v->validate($config);
            $this->assertFalse($result['valid'], $name);
            $this->assertContains($code, $this->codes($result), $name);
        }
        // Protected classes may be allow-listed.
        $this->assertTrue($v->validate(['device_install' => ['allow_device_classes' => ['{4d36e96b-e325-11ce-bfc1-08002be10318}']]])['valid']);
    }

    public function test_the_policy_api_validates_and_refuses_enforce_without_an_approval(): void
    {
        $admin = $this->makeSuperAdmin();
        $policyId = (string) Str::uuid();
        \App\Models\Policy::query()->create(['id' => $policyId, 'name' => 'API lockdown', 'slug' => 'api-lockdown', 'category' => 'security', 'status' => 'active']);
        $headers = $this->bearer($admin);

        $this->postJson("/api/v1/admin/policies/{$policyId}/versions", ['version_number' => 1, 'rules' => [['type' => 'app_control', 'mode' => 'enforce', 'config' => ['mode' => 'enforce']]]], $headers)
            ->assertStatus(422);
        $this->postJson("/api/v1/admin/policies/{$policyId}/versions", ['version_number' => 1, 'rules' => [['type' => 'device_control', 'mode' => 'enforce', 'config' => ['device_install' => ['deny_device_ids' => ['USB\\*']]]]]], $headers)
            ->assertStatus(422);
        $this->assertSame(0, PolicyRule::query()->whereIn('rule_type', ['app_control', 'device_control'])->count());

        $this->postJson("/api/v1/admin/policies/{$policyId}/versions", ['version_number' => 1, 'rules' => [['type' => 'app_control', 'mode' => 'audit', 'config' => ['mode' => 'audit', 'revision' => 1]]]], $headers)
            ->assertStatus(201);
        $this->assertSame(1, PolicyRule::query()->where('rule_type', 'app_control')->count());
    }

    public function test_a_forged_approval_object_is_refused_by_the_validator(): void
    {
        $v = app(AppControlRuleValidator::class);
        $forged = ['mode' => 'enforce', 'revision' => 1, 'approval' => ['approval_id' => 'A-2026-1201-004', 'approved_by' => 'a@b.c', 'approver_type' => 'human', 'approved_at_utc' => now()->toIso8601String()]];
        $result = $v->validate($forged);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('not an approved request recorded', $result['errors'][0]['message']);

        $ai = $forged;
        $ai['approval']['approver_type'] = 'ai';
        $this->assertStringContainsString('human', $v->validate($ai)['errors'][0]['message']);
    }

    public function test_the_config_hash_ignores_the_approval_and_key_order(): void
    {
        $a = ['mode' => 'enforce', 'revision' => 2, 'allow_paths' => ['C:\\A\\B\\*']];
        $b = ['allow_paths' => ['C:\\A\\B\\*'], 'revision' => 2, 'mode' => 'enforce', 'approval' => ['approval_id' => 'x']];
        $this->assertSame(LockdownConfig::hash($a), LockdownConfig::hash($b));
        $this->assertNotSame(LockdownConfig::hash($a), LockdownConfig::hash($a + ['min_audit_hours' => 1]));
    }

    public function test_lockdown_rule_and_job_type_detection(): void
    {
        $this->assertTrue(LockdownRules::isLockdownRule('app_control'));
        $this->assertTrue(LockdownRules::isLockdownRule('DEVICE_CONTROL'));
        $this->assertFalse(LockdownRules::isLockdownRule('registry'));
        foreach (['app_control_revert_to_audit', 'app_control_remove', 'app_control_report', 'app_control_new_thing'] as $type) {
            $this->assertTrue(LockdownRules::isLockdownJobType($type), $type);
        }
        $this->assertFalse(LockdownRules::isLockdownJobType('apply_policy'));
    }
}
