<?php

namespace App\Services\Protection;

use Carbon\CarbonInterface;

/**
 * Vocabulary and derivation rules from INTEGRATION_CONTRACT.md section 1.
 */
final class ProtectionStatus
{
    public const SCHEMA_V1 = 'dms.protection-report.v1';

    public const EFFECTIVE_STATES = [
        'protected', 'unprotected', 'partial', 'maintenance', 'error', 'unsupported', 'unknown',
    ];

    public const REQUESTED_MODES = [
        'frozen', 'thawed', 'thawed_locked', 'thawed_restarts', 'maintenance', 'audit_only', 'emergency_recovery',
    ];

    public const DISPLAY_STATUSES = [
        'protected', 'unprotected', 'maintenance', 'pending_restart', 'offline', 'unsupported', 'error', 'unknown',
    ];

    public const DISPLAY_LABELS = [
        'protected' => 'Protected',
        'unprotected' => 'Unprotected',
        'maintenance' => 'Maintenance',
        'pending_restart' => 'Pending restart',
        'offline' => 'Offline',
        'unsupported' => 'Unsupported',
        'error' => 'Error',
        'unknown' => 'Unknown',
    ];

    public const OVERLAY_STATUSES = ['normal', 'warning', 'critical', 'exhausted', 'unknown'];

    /**
     * Per-volume state reported by the native kernel driver (Phase 5).
     */
    public const DRIVER_STATES = ['pass_through', 'protected', 'protection_failed', 'not_attached'];

    public const OVERLAY_TYPES = ['ram', 'disk'];

    public const SESSION_MODES = ['frozen', 'thawed', 'thawed_restarts'];

    public const CONTROL_STATUSES = ['ok', 'fail_safe_default', 'read_error', 'no_layout'];

    /** Phase 6 system volume readiness: each flag is true when the thing is still in effect on the system volume (all must be false to freeze C:). */
    public const READINESS_KEYS = [
        'paging_file_on_volume', 'hibernation_enabled', 'fast_startup_enabled',
        'system_restore_enabled', 'dedicated_dump_on_volume', 'defrag_task_enabled',
    ];

    public const SPACE_STATUSES = ['attached', 'detached', 'missing', 'error'];

    public const CONTROL_DEVICE_STATES = ['open', 'absent', 'access_denied', 'error'];

    public const OVERLAY_WARNING_STATUSES = ['warning', 'critical', 'exhausted'];

    public const MAINTENANCE_PHASES = [
        'preflight', 'thaw_requested', 'thawed_verified', 'executing', 'refreeze_requested',
        'verifying', 'completed', 'failed', 'cancelled', 'timed_out',
    ];

    public const MAINTENANCE_FINAL_PHASES = ['completed', 'failed', 'cancelled', 'timed_out'];

    public const SEVERITIES = ['info', 'warning', 'critical'];

    public const RECOVERY_PURPOSES = ['thaw_next_restart', 'unlock_console_60m', 'emergency_recovery'];

    /**
     * Error codes shared with the engine and the agent (contract section 6).
     */
    public const ERROR_CODES = [
        'engine_unavailable', 'unsupported_api_version', 'provider_unavailable', 'edition_unsupported',
        'not_elevated', 'invalid_request', 'exclusion_denied', 'state_conflict', 'maintenance_active',
        'maintenance_not_found', 'restart_required', 'overlay_critical', 'overlay_exhausted',
        'verification_failed', 'timeout', 'unauthorized', 'recovery_code_invalid', 'recovery_locked_out',
        'artifact_hash_mismatch', 'download_failed', 'install_failed', 'internal_error',
    ];

    /**
     * Codes that appear only in a report's `errors[]` and are never returned by an operation (contract section 6).
     * `state_not_durable` is critical: the engine's own state would not survive a restore, so the device shows as `error`.
     * `driver_filter_without_driver` is critical: a volume lists the native filter but the driver is not installed, so that volume
     * cannot start at the next boot (the engine service removes the entry when it runs).
     * `layout_moved` (Phase 6) is critical: the pass-through layout of a volume no longer matches the disk, so the driver protects nothing there
     * until the layout is rebuilt in a thawed session. `state_space_unavailable` is critical: the state VHDX did not attach, so writes of the
     * engine and agent state fail closed.
     */
    public const REPORT_ONLY_ERROR_CODES = [
        // Engine 0.5.3: a restart is needed to finish a change and has not happened yet. A warning, never critical by itself.
        'restart_pending',
        // Agent 1.15.5: the agent withheld the recovery key because the DMS address is not https. A warning, never critical.
        'recovery_key_withheld',
        'state_not_durable', 'driver_filter_without_driver', 'layout_moved', 'state_space_unavailable',
        // DMS Native Protection (`vhdx`, experimental), draft contract v0: report only, never returned by an operation.
        'host_volume_low_space', 'boot_configuration_tampered', 'baseline_integrity_failed', 'child_rotation_failed', 'native_boot_not_active',
    ];

    /**
     * Report-only error codes of the `vhdx` provider with the finding they raise. `host_volume_low_space` is a warning or critical by the host free
     * space thresholds (the severity comes from the report); the others are critical.
     */
    public const VHDX_ERROR_CODES = ['host_volume_low_space', 'boot_configuration_tampered', 'baseline_integrity_failed', 'child_rotation_failed', 'native_boot_not_active'];

    /**
     * Display status derivation, first match wins (contract 1.5).
     *
     * @param  bool  $offline  device last seen longer ago than protection.offline_after_minutes
     * @param  bool  $everReported  a protection report has been received at least once
     * @param  bool  $engineUnhealthy  NativeEngineHealth found a problem; it only turns `protected` into `error`
     */
    public static function deriveDisplayStatus(
        bool $offline,
        bool $everReported,
        ?string $effectiveState,
        bool $restartRequired,
        bool $hasCriticalError,
        bool $engineUnhealthy = false,
    ): string {
        if ($offline) {
            return 'offline';
        }

        if (! $everReported) {
            return 'unknown';
        }

        if ($effectiveState === 'unsupported') {
            return 'unsupported';
        }

        if ($effectiveState === 'error' || $hasCriticalError) {
            return 'error';
        }

        if ($effectiveState === 'maintenance') {
            return 'maintenance';
        }

        if ($restartRequired) {
            return 'pending_restart';
        }

        if ($effectiveState === 'protected') {
            // A protected session whose engine is not running (DMS Native Protection) is not plainly healthy: the next restart may not start clean.
            return $engineUnhealthy ? 'error' : 'protected';
        }

        if ($effectiveState === 'unprotected') {
            return 'unprotected';
        }

        if ($effectiveState === 'partial') {
            return 'error';
        }

        return 'unknown';
    }

    /**
     * A device is offline when it was last seen strictly longer ago than the threshold (or never).
     */
    public static function isOffline(?CarbonInterface $lastSeenAt, int $offlineAfterMinutes, ?CarbonInterface $now = null): bool
    {
        if ($lastSeenAt === null) {
            return true;
        }

        $now ??= ProtectionTime::now();

        return $lastSeenAt->lt($now->copy()->subMinutes(max(1, $offlineAfterMinutes)));
    }

    public static function isOverlayWarning(?string $overlayStatus): bool
    {
        return in_array($overlayStatus, self::OVERLAY_WARNING_STATUSES, true);
    }
}
