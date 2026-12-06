<?php

namespace App\Services\Protection;

/**
 * Derives the native kernel driver facts (Phase 5) from the stored parts of one protection report: the `native`
 * provider entry, the per-volume driver fields and the overlay. Pure and read-only, shared by the pages, the API,
 * the fleet reports and the AI fact builder, so every surface judges a native device the same way.
 *
 * Nothing here can make a device look protected: the display status stays derived from the effective state only.
 */
final class NativeDriverFacts
{
    public const PROVIDER_ID = 'native';

    /** Overlay statuses ordered from best to worst (unknown does not outrank a known problem). */
    private const OVERLAY_RANK = ['normal' => 1, 'warning' => 2, 'critical' => 3, 'exhausted' => 4];

    /**
     * @param  array<int,mixed>|null  $providers
     * @return array<string,mixed>|null
     */
    public static function providerEntry(?array $providers, string $id = self::PROVIDER_ID): ?array
    {
        foreach ((array) $providers as $provider) {
            if (is_array($provider) && strtolower((string) ($provider['id'] ?? '')) === $id) {
                return $provider;
            }
        }

        return null;
    }

    /**
     * @param  array<int,mixed>|null  $providers
     * @param  array<int,mixed>|null  $volumes
     * @param  array<string,mixed>|null  $overlay
     * @param  array<string,mixed>|null  $desiredConfig  the last configuration the server sent (may name provider=native)
     * @return array<string,mixed>
     */
    public static function summarize(?string $activeProvider, ?array $providers, ?array $volumes, ?array $overlay = null, ?array $desiredConfig = null, ?array $persistentSpaces = null): array
    {
        $entry = self::providerEntry($providers);
        $details = is_array($entry['details'] ?? null) ? $entry['details'] : [];
        $active = $activeProvider === self::PROVIDER_ID;
        $requestedNative = ($desiredConfig['provider'] ?? null) === self::PROVIDER_ID;
        $required = $active || $requestedNative;

        $rows = [];
        $failed = [];
        $systemProtected = false;
        $systemSeen = false;
        $controlProblems = [];
        $layoutInvalid = [];
        $worstOverlay = null;
        foreach ((array) $volumes as $volume) {
            if (! is_array($volume)) {
                continue;
            }
            $state = $volume['driver_state'] ?? null;
            $status = $volume['overlay_status'] ?? null;
            $hasDriverData = $state !== null || $status !== null || isset($volume['overlay_used_mb']) || isset($volume['instance_id']);
            if (! $hasDriverData) {
                continue;
            }
            $max = isset($volume['overlay_max_mb']) ? (float) $volume['overlay_max_mb'] : null;
            $used = isset($volume['overlay_used_mb']) ? (float) $volume['overlay_used_mb'] : null;
            $rows[] = [
                'volume' => $volume['volume'] ?? null,
                'instance_id' => $volume['instance_id'] ?? null,
                'driver_state' => $state,
                'overlay_status' => $status,
                'overlay_used_mb' => $used,
                'overlay_max_mb' => $max,
                'overlay_used_percent' => $max !== null && $max > 0 && $used !== null ? round($used / $max * 100, 1) : null,
                'writes_redirected' => $volume['writes_redirected'] ?? null,
                'writes_failed' => $volume['writes_failed'] ?? null,
                'reads_served' => $volume['reads_served'] ?? null,
                'last_error' => $volume['last_error'] ?? null,
                // Phase 6 (all optional)
                'is_system' => $volume['is_system'] ?? null,
                'overlay_type' => $volume['overlay_type'] ?? null,
                'overlay_encrypted' => $volume['overlay_encrypted'] ?? null,
                'session_mode' => $volume['session_mode'] ?? null,
                'next_mode' => $volume['next_mode'] ?? null,
                'thaw_restarts_remaining' => $volume['thaw_restarts_remaining'] ?? null,
                'control_status' => $volume['control_status'] ?? null,
                'pass_through_mb' => $volume['pass_through_mb'] ?? null,
                'layout_valid' => $volume['layout_valid'] ?? null,
            ];
            if (($volume['is_system'] ?? null) === true) {
                $systemProtected = $systemProtected || $state === 'protected';
                $systemSeen = true;
            }
            if (in_array($volume['control_status'] ?? null, ['fail_safe_default', 'read_error'], true)) {
                $controlProblems[] = (string) ($volume['volume'] ?? '?');
            }
            if (($volume['layout_valid'] ?? null) === false) {
                $layoutInvalid[] = (string) ($volume['volume'] ?? '?');
            }
            if ($state === 'protection_failed') {
                $failed[] = (string) ($volume['volume'] ?? '?');
            }
            $worstOverlay = self::worse($worstOverlay, is_string($status) ? $status : null);
        }
        $worstOverlay = self::worse($worstOverlay, is_string($overlay['status'] ?? null) ? $overlay['status'] : null);

        $readiness = is_array($details['system_volume_readiness'] ?? null) ? $details['system_volume_readiness'] : null;
        $readinessProblems = [];
        foreach ((array) $readiness as $key => $value) {
            if ($value === true) {
                $readinessProblems[] = (string) $key;
            }
        }
        $wantsSystem = $systemSeen;
        foreach ((array) ($desiredConfig['volumes'] ?? []) as $wanted) {
            if (is_array($wanted) && strtoupper((string) ($wanted['volume'] ?? '')) === 'C:' && ($wanted['protect'] ?? true) === true) {
                $wantsSystem = true;
            }
        }
        $spaces = [];
        foreach ((array) $persistentSpaces as $space) {
            if (is_array($space)) {
                $spaces[] = $space;
            }
        }
        $stateSpace = is_array($details['state_space'] ?? null) ? $details['state_space'] : null;

        $summary = [
            // An unavailable native provider that says nothing (no details) is not worth a card.
            'present' => $entry !== null && (($entry['available'] ?? false) === true || $details !== []),
            'active' => $active,
            'required' => $required,
            'available' => $entry['available'] ?? null,
            'reason' => $entry['reason'] ?? null,
            'implemented' => $details['implemented'] ?? null,
            'driver_service_present' => $details['driver_service_present'] ?? null,
            'driver_package_bundled' => $details['driver_package_bundled'] ?? null,
            'driver_version' => $details['driver_version'] ?? null,
            'protocol_version' => $details['protocol_version'] ?? null,
            'capabilities' => array_values((array) ($details['capabilities'] ?? [])),
            'attached_volumes' => $details['attached_volumes'] ?? null,
            'attach_failures' => $details['attach_failures'] ?? null,
            'control_device' => $details['control_device'] ?? null,
            'test_signing' => $details['test_signing'] ?? null,
            'system_volume_supported' => $details['system_volume_supported'] ?? false,
            'overlay_types' => array_values((array) ($details['overlay_types'] ?? [])),
            'boot_start' => $details['boot_start'] ?? null,
            'has_system_volume_capability' => ($details['system_volume_supported'] ?? false) === true || in_array('system_volume', (array) ($details['capabilities'] ?? []), true),
            'has_disk_overlay_capability' => in_array('disk_overlay', (array) ($details['capabilities'] ?? []), true) || in_array('disk', (array) ($details['overlay_types'] ?? []), true),
            'system_volume_readiness' => $readiness,
            'readiness_problems' => $readinessProblems,
            'system_volume_wanted' => $wantsSystem,
            'system_volume_protected' => $systemProtected,
            'system_volume_not_ready' => $wantsSystem && $readinessProblems !== [],
            'control_problem_volumes' => $controlProblems,
            'layout_invalid_volumes' => $layoutInvalid,
            'state_space' => $stateSpace,
            'persistent_spaces' => $spaces,
            'volumes' => $rows,
            'failed_volumes' => $failed,
            'worst_overlay_status' => $worstOverlay,
        ];
        $summary['warnings'] = self::warnings($summary);

        return $summary;
    }

    /**
     * Operator-facing problems, most severe first. A native provider that is neither active nor requested does not
     * raise environment warnings (a lab PC without test signing is normal when nobody asked for the driver).
     *
     * @param  array<string,mixed>  $s
     * @return list<array{code:string,severity:string,message:string}>
     */
    private static function warnings(array $s): array
    {
        $warnings = [];

        if ($s['failed_volumes'] !== []) {
            $warnings[] = [
                'code' => 'protection_failed',
                'severity' => 'critical',
                'message' => 'The driver could not protect volume '.implode(', ', $s['failed_volumes']).'. Writes to it reach the disk.',
            ];
        }

        $worst = $s['worst_overlay_status'];
        if ($worst === 'exhausted') {
            $warnings[] = ['code' => 'overlay_exhausted', 'severity' => 'critical', 'message' => 'The RAM overlay is exhausted; further changes on the protected volume cannot be redirected safely.'];
        } elseif ($worst === 'critical') {
            $warnings[] = ['code' => 'overlay_critical', 'severity' => 'critical', 'message' => 'The RAM overlay is critically full. Restart the PC to discard it or raise the overlay budget.'];
        }

        if ($s['control_problem_volumes'] !== []) {
            $warnings[] = ['code' => 'control_block_fail_safe', 'severity' => 'warning', 'message' => 'The control block of volume '.implode(', ', $s['control_problem_volumes']).' is unreadable or fell back to its fail-safe default, so the next-boot mode is not what was set.'];
        }
        if ($s['layout_invalid_volumes'] !== []) {
            $warnings[] = ['code' => 'layout_invalid', 'severity' => 'critical', 'message' => 'The pass-through layout of volume '.implode(', ', $s['layout_invalid_volumes']).' is invalid; the driver protects nothing there until the layout is rebuilt while thawed.'];
        }
        if ($s['system_volume_not_ready']) {
            $warnings[] = ['code' => 'system_volume_not_ready', 'severity' => 'warning', 'message' => 'The system volume is not ready to be frozen: '.implode(', ', array_map(fn (string $k) => self::readinessLabel($k), $s['readiness_problems'])).'.'];
        }
        if (is_array($s['state_space']) && in_array($s['state_space']['status'] ?? null, ['detached', 'missing', 'error'], true)) {
            $warnings[] = ['code' => 'state_space_'.$s['state_space']['status'], 'severity' => 'critical', 'message' => 'The state space (the engine and agent state on a frozen system volume) is '.$s['state_space']['status'].'.'];
        }

        if ($s['required']) {
            if ($s['test_signing'] === false) {
                $warnings[] = ['code' => 'test_signing_off', 'severity' => 'critical', 'message' => 'The native driver is required but Windows test signing is off, so the test-signed driver cannot load. Enable test signing (lab devices only).'];
            }
            if (in_array($s['control_device'], ['absent', 'access_denied', 'error'], true)) {
                $warnings[] = ['code' => 'control_device_'.$s['control_device'], 'severity' => 'warning', 'message' => 'The driver control device is '.str_replace('_', ' ', (string) $s['control_device']).'; the engine cannot talk to the driver.'];
            }
            if ($s['driver_service_present'] === false && $s['driver_package_bundled'] === false) {
                $warnings[] = ['code' => 'driver_missing', 'severity' => 'warning', 'message' => 'The driver is not installed and the engine package does not bundle one.'];
            }
        }
        if (is_int($s['attach_failures']) && $s['attach_failures'] > 0) {
            $warnings[] = ['code' => 'attach_failures', 'severity' => 'warning', 'message' => $s['attach_failures'].' volume attach failure(s) reported by the driver.'];
        }

        return $warnings;
    }

    /**
     * Plain-language name of a readiness flag that is still in effect.
     */
    public static function readinessLabel(string $key): string
    {
        return [
            'paging_file_on_volume' => 'a paging file is on the system volume',
            'hibernation_enabled' => 'hibernation is on',
            'fast_startup_enabled' => 'Fast Startup is on',
            'system_restore_enabled' => 'System Restore is on for the system volume',
            'dedicated_dump_on_volume' => 'a dedicated crash dump file is on the system volume',
            'defrag_task_enabled' => 'scheduled defragmentation is on',
        ][$key] ?? $key;
    }

    /**
     * What the engine changes on the system volume to make it ready, per readiness flag.
     */
    public static function readinessAction(string $key): string
    {
        return [
            'paging_file_on_volume' => 'Moves the paging file to an unprotected volume (or disables it when there is none).',
            'hibernation_enabled' => 'Turns hibernation off (powercfg /h off).',
            'fast_startup_enabled' => 'Turns Fast Startup off.',
            'system_restore_enabled' => 'Turns System Restore off for the system volume.',
            'dedicated_dump_on_volume' => 'Removes the dedicated dump file from the system volume.',
            'defrag_task_enabled' => 'Turns scheduled defragmentation off.',
        ][$key] ?? '';
    }

    private static function worse(?string $a, ?string $b): ?string
    {
        $rankA = self::OVERLAY_RANK[$a ?? ''] ?? 0;
        $rankB = self::OVERLAY_RANK[$b ?? ''] ?? 0;
        if ($rankA === 0 && $rankB === 0) {
            return $a ?? $b;
        }

        return $rankB > $rankA ? $b : $a;
    }
}
