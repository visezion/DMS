<?php

namespace Tests\Support;

use App\Models\Device;
use App\Models\Policy;
use App\Models\User;
use App\Services\Lockdown\AppControlReportIngestor;
use App\Services\Lockdown\LockdownActor;
use App\Services\Lockdown\LockdownCatalog;
use App\Services\Lockdown\LockdownPolicyService;

/**
 * Fixtures for the Lockdown (application control) tests. Use together with CreatesProtectionFixtures.
 */
trait CreatesLockdownFixtures
{
    /** @var list<string> */
    protected array $lockdownPermissions = ['app_control.view', 'app_control.audit', 'app_control.enforce', 'app_control.killswitch', 'device_control.edit'];

    protected function lockdownUser(?array $permissions = null): User
    {
        return $this->makeUser($permissions ?? $this->lockdownPermissions);
    }

    /**
     * The report an agent sends (contract section 5), with sensible audit-complete defaults.
     *
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    protected function agentReport(array $overrides = []): array
    {
        $events = array_replace([
            'window_hours' => 24, 'events_scanned' => 120, 'truncated' => false,
            'would_block_total' => 14, 'blocked_total' => 0, 'distinct_files' => 2,
            'dms_component_would_block' => 0, 'dms_component_blocked' => 0, 'by_policy' => [],
            'top' => [
                ['file' => 'C:\\Program Files\\ChemLab\\labtool.exe', 'sha256_authenticode' => str_repeat('AB', 32), 'process' => 'explorer.exe', 'would_block' => 9, 'blocked' => 0, 'last_seen_utc' => now()->subHour()->toIso8601String(), 'dms_component' => false],
                ['file' => 'C:\\Games\\fun.exe', 'sha256_authenticode' => null, 'process' => 'explorer.exe', 'would_block' => 5, 'blocked' => 0, 'last_seen_utc' => now()->subHours(2)->toIso8601String(), 'dms_component' => false],
            ],
        ], $overrides['events'] ?? []);
        unset($overrides['events']);

        return array_replace([
            'collected_at' => now()->toIso8601String(), 'os_build' => '19045', 'edition' => 'Professional', 'display_version' => '22H2', 'secure_boot' => true,
            'deploy_method' => 'FilePlacement', 'compiler_expected' => true, 'mode' => 'audit',
            'policy_id' => '6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac01', 'supplemental_policy_id' => '6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac02',
            'revision' => 1, 'policy_version' => '10.1.0.1', 'deployed_at_utc' => now()->subDays(4)->toIso8601String(),
            'audit_started_utc' => now()->subDays(4)->toIso8601String(), 'audit_hours' => 96,
            'enforced_since_utc' => null, 'kill_switch_at_utc' => null, 'reboot_required' => false, 'signed' => false,
            'tamper_boundary' => 'unsigned policy: a local administrator can remove it; DMS re-asserts it and reports drift',
            'active_policies' => [['policy_id' => '6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac01', 'base_policy_id' => '6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac01', 'name' => 'DMS App Control', 'version' => '10.1.0.1', 'system_policy' => false, 'signed' => false, 'enforced' => false, 'source' => 'citool']],
            'dms_policy_present' => true, 'events' => $events,
        ], $overrides);
    }

    /**
     * @param  array<string,mixed>  $overrides
     */
    protected function storeReport(Device $device, array $overrides = []): void
    {
        app(AppControlReportIngestor::class)->store($device, $this->agentReport($overrides));
    }

    /**
     * An audit policy on a group of $count devices. Returns [policy, devices, group].
     *
     * @return array{0:Policy,1:list<Device>,2:\App\Models\DeviceGroup}
     */
    protected function auditPolicyOnGroup(User $creator, int $count = 2): array
    {
        $devices = [];
        for ($i = 0; $i < $count; $i++) {
            $devices[] = $this->makeDevice(['hostname' => 'LOCK-PC-'.$i]);
        }
        $group = $this->makeGroup(array_map(fn (Device $d) => $d->id, $devices), 'Lab 1');
        $policy = app(LockdownPolicyService::class)->createFromPreset(LockdownCatalog::KEY_AUDIT, 'group', $group->id, $creator, LockdownActor::HUMAN);

        return [$policy, $devices, $group];
    }
}
