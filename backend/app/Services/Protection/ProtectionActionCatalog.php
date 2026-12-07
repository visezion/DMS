<?php

namespace App\Services\Protection;

/**
 * Admin intents ("actions") and the job types they produce (contract section 4).
 */
final class ProtectionActionCatalog
{
    public const SET_MODE = 'set_mode';
    public const CONFIGURE = 'configure';
    public const STATUS = 'status';
    public const DIAGNOSTICS = 'diagnostics';
    public const MAINTENANCE = 'maintenance';
    public const MAINTENANCE_CANCEL = 'maintenance_cancel';
    public const DISCARD_MAINTENANCE = 'discard_maintenance';
    public const ENGINE_INSTALL = 'engine_install';
    public const ENGINE_UNINSTALL = 'engine_uninstall';
    public const SET_LOCAL_PASSWORD = 'set_local_password';
    public const POWER = 'power';
    public const NOTIFY = 'notify';
    public const WAKE_ON_LAN = 'wake_on_lan';
    public const NATIVE_PREFLIGHT = 'native_preflight';
    public const NATIVE_INSTALL = 'native_install';
    public const NATIVE_UNINSTALL = 'native_uninstall';
    public const NATIVE_BOOT_ONCE = 'native_boot_once';

    /**
     * DMS Native Protection (experimental) actions. Human-only: never offered to or proposed by AI, never created by the
     * generic job paths (their job types start with `protection_`, see ProtectionJobGuard).
     */
    public const NATIVE_ACTIONS = [self::NATIVE_PREFLIGHT, self::NATIVE_INSTALL, self::NATIVE_UNINSTALL, self::NATIVE_BOOT_ONCE];

    /**
     * Actions approved as critical risk. A human request is confirmed with the admin's own password and runs at once (still an
     * explicit, audited step); AI-originated requests wait for one admin to confirm them with their password.
     */
    public const CRITICAL_ACTIONS = [self::NATIVE_INSTALL, self::NATIVE_UNINSTALL];

    public const PERM_VIEW = 'protection.view';
    public const PERM_OPERATE = 'protection.operate';
    public const PERM_MANAGE = 'protection.manage';
    public const PERM_RECOVERY = 'protection.recovery';
    public const PERM_RELEASES = 'protection.releases';

    /**
     * job_type            job type delivered to the agent
     * permission          RBAC slug required to create the command (contract section 8)
     * requires_engine     skip devices that report the engine as not installed
     * always_approval     a human must approve before any job is created, for every origin
     * ai_approval         AI-originated commands need approval (every mutating action)
     * priority            jobs.priority (higher is delivered first)
     * reason_required     the admin must state a reason
     * supersedes          a newer queued command with different params replaces an older one
     *
     * @var array<string,array<string,mixed>>
     */
    private const DEFINITIONS = [
        self::SET_MODE => ['job_type' => 'protection_set_mode', 'permission' => self::PERM_OPERATE, 'requires_engine' => true, 'always_approval' => false, 'ai_approval' => true, 'priority' => 100, 'reason_required' => false, 'supersedes' => true],
        self::CONFIGURE => ['job_type' => 'protection_configure', 'permission' => self::PERM_MANAGE, 'requires_engine' => true, 'always_approval' => false, 'ai_approval' => true, 'priority' => 100, 'reason_required' => false, 'supersedes' => true],
        self::STATUS => ['job_type' => 'protection_status', 'permission' => self::PERM_OPERATE, 'requires_engine' => false, 'always_approval' => false, 'ai_approval' => false, 'priority' => 80, 'reason_required' => false, 'supersedes' => false],
        self::DIAGNOSTICS => ['job_type' => 'protection_diagnostics', 'permission' => self::PERM_OPERATE, 'requires_engine' => false, 'always_approval' => false, 'ai_approval' => false, 'priority' => 80, 'reason_required' => false, 'supersedes' => false],
        self::MAINTENANCE => ['job_type' => 'protection_maintenance', 'permission' => self::PERM_MANAGE, 'requires_engine' => true, 'always_approval' => false, 'ai_approval' => true, 'priority' => 100, 'reason_required' => true, 'supersedes' => false],
        self::MAINTENANCE_CANCEL => ['job_type' => 'protection_maintenance_cancel', 'permission' => self::PERM_OPERATE, 'requires_engine' => true, 'always_approval' => false, 'ai_approval' => true, 'priority' => 120, 'reason_required' => false, 'supersedes' => false],
        self::DISCARD_MAINTENANCE => ['job_type' => 'protection_discard_maintenance', 'permission' => self::PERM_MANAGE, 'requires_engine' => true, 'always_approval' => true, 'ai_approval' => true, 'priority' => 120, 'reason_required' => true, 'supersedes' => false],
        self::ENGINE_INSTALL => ['job_type' => 'protection_engine_install', 'permission' => self::PERM_RELEASES, 'requires_engine' => false, 'always_approval' => false, 'ai_approval' => true, 'priority' => 100, 'reason_required' => false, 'supersedes' => false],
        self::ENGINE_UNINSTALL => ['job_type' => 'protection_engine_uninstall', 'permission' => self::PERM_RECOVERY, 'requires_engine' => true, 'always_approval' => true, 'ai_approval' => true, 'priority' => 100, 'reason_required' => true, 'supersedes' => false],
        self::SET_LOCAL_PASSWORD => ['job_type' => 'protection_set_local_password', 'permission' => self::PERM_MANAGE, 'requires_engine' => true, 'always_approval' => false, 'ai_approval' => true, 'priority' => 100, 'reason_required' => false, 'supersedes' => true],
        self::POWER => ['job_type' => 'power_action', 'permission' => self::PERM_OPERATE, 'requires_engine' => false, 'always_approval' => false, 'ai_approval' => true, 'priority' => 100, 'reason_required' => false, 'supersedes' => false],
        self::NOTIFY => ['job_type' => 'notify_users', 'permission' => self::PERM_OPERATE, 'requires_engine' => false, 'always_approval' => false, 'ai_approval' => false, 'priority' => 100, 'reason_required' => false, 'supersedes' => false],
        self::WAKE_ON_LAN => ['job_type' => 'wake_on_lan', 'permission' => self::PERM_OPERATE, 'requires_engine' => false, 'always_approval' => false, 'ai_approval' => true, 'priority' => 110, 'reason_required' => false, 'supersedes' => false],
        self::NATIVE_PREFLIGHT => ['job_type' => 'protection_native_preflight', 'permission' => self::PERM_OPERATE, 'requires_engine' => true, 'always_approval' => false, 'ai_approval' => true, 'priority' => 90, 'reason_required' => false, 'supersedes' => false],
        self::NATIVE_INSTALL => ['job_type' => 'protection_native_install', 'permission' => self::PERM_MANAGE, 'requires_engine' => true, 'always_approval' => true, 'ai_approval' => true, 'priority' => 100, 'reason_required' => false, 'supersedes' => false],
        self::NATIVE_UNINSTALL => ['job_type' => 'protection_native_uninstall', 'permission' => self::PERM_MANAGE, 'requires_engine' => true, 'always_approval' => true, 'ai_approval' => true, 'priority' => 100, 'reason_required' => true, 'supersedes' => false],
        self::NATIVE_BOOT_ONCE => ['job_type' => 'protection_native_boot_once', 'permission' => self::PERM_OPERATE, 'requires_engine' => true, 'always_approval' => false, 'ai_approval' => true, 'priority' => 100, 'reason_required' => false, 'supersedes' => false],
    ];

    /**
     * Job types whose failures must not be retried automatically by the generic retry loop: a retry would
     * restart machines, repeat notifications or rerun a maintenance window outside its schedule.
     * (The agent's explicit E_TRANSIENT retry request is still honoured.)
     */
    private const NO_AUTO_RETRY_EXTRA = ['power_action', 'notify_users', 'wake_on_lan'];

    /**
     * @return list<string>
     */
    public static function actions(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    public static function exists(string $action): bool
    {
        return isset(self::DEFINITIONS[$action]);
    }

    /**
     * @return array<string,mixed>
     */
    public static function definition(string $action): array
    {
        return self::DEFINITIONS[$action] ?? throw new \InvalidArgumentException("Unknown protection action [$action].");
    }

    public static function jobType(string $action): string
    {
        return (string) self::definition($action)['job_type'];
    }

    public static function permission(string $action): string
    {
        return (string) self::definition($action)['permission'];
    }

    /**
     * Whether a command needs a human approval before its job is created.
     */
    public static function requiresApproval(string $action, string $origin): bool
    {
        $definition = self::definition($action);
        if ($definition['always_approval']) {
            return true;
        }

        return $origin === 'ai' && (bool) $definition['ai_approval'];
    }

    /**
     * @return list<string>
     */
    public static function jobTypes(): array
    {
        return array_values(array_unique(array_map(fn (array $d) => (string) $d['job_type'], self::DEFINITIONS)));
    }

    public static function actionForJobType(string $jobType): ?string
    {
        foreach (self::DEFINITIONS as $action => $definition) {
            if ($definition['job_type'] === $jobType) {
                return $action;
            }
        }

        return null;
    }

    /**
     * Job types handled by the protection lifecycle hooks (status sync, result handling).
     */
    public static function isProtectionJobType(?string $jobType): bool
    {
        if ($jobType === null || $jobType === '') {
            return false;
        }

        return str_starts_with($jobType, 'protection_') || in_array($jobType, self::NO_AUTO_RETRY_EXTRA, true);
    }

    public static function disablesAutoRetry(?string $jobType): bool
    {
        return self::isProtectionJobType($jobType);
    }

    /**
     * @return array<string,string> action => permission, for UI capability checks
     */
    public static function permissionMap(): array
    {
        return array_map(fn (array $d) => (string) $d['permission'], self::DEFINITIONS);
    }
}
