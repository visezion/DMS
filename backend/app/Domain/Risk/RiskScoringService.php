<?php

namespace App\Domain\Risk;

/**
 * Fixed-weight risk rules over the derived device metrics (see DeviceTelemetryDataBuilder).
 *
 * Workstation Protection signals are additive to the rules below and only read `$metrics['protection']`, the facts
 * DeviceProtectionFactsBuilder derives from stored protection data. A device without that key (it never reported
 * protection data) scores exactly as before: no data is not a risk. Thresholds live in config('dms.protection_risk').
 *
 *   factor key                       weight   fires when
 *   protection_not_enforced          18       protection is expected (requested mode frozen, or an active protection policy)
 *                                             but the display status has been unprotected or error for >= 240 min
 *                                    24       ... for >= 1440 min
 *   protection_overlay_critical      10       overlay status is critical
 *   protection_overlay_exhausted     16       overlay status is exhausted
 *   protection_volume_failed         14       the native kernel driver could not protect a volume (driver_state protection_failed)
 *   protection_state_not_durable     14       the report carries the critical error state_not_durable
 *   protection_layout_moved          14       the report carries the critical error layout_moved (Phase 6, native)
 *   protection_state_space_unavailable 14     the report carries the critical error state_space_unavailable (Phase 6, native)
 *   protection_host_volume_low_space / _boot_configuration_tampered / _baseline_integrity_failed / _child_rotation_failed / _native_boot_not_active
 *                                    14       the report carries that error code (DMS Native Protection `vhdx`, experimental; diagnostic-first, report only)
 *   protection_system_volume_not_ready 6      the system volume is meant to be frozen natively but the readiness checklist is not met
 *   protection_engine_unreachable     8       the engine is installed but does not answer
 *   protection_provider_unsupported   6       protection is expected but no provider can protect the device (state unsupported)
 *   protection_maintenance_failures   8       >= 2 consecutive failed/timed-out maintenance runs within 14 days
 *   protection_restart_pending        5       a restart has been required for >= 1440 min
 *
 * Current-state signals need a fresh report (the device is online); the maintenance signal is history-based.
 * The total is clamped to 100 like every other rule.
 */
class RiskScoringService
{
    public function score(array $metrics): array
    {
        $score = 0.0;
        $factorBreakdown = [];
        $findings = [];

        $addFactor = function (string $key, float $contribution, array $finding = []) use (&$score, &$factorBreakdown, &$findings): void {
            $score += $contribution;
            $factorBreakdown[$key] = round($contribution, 2);
            if ($finding !== []) {
                $findings[] = $finding;
            }
        };

        $failedLogins = (int) ($metrics['failed_logins_24h'] ?? 0);
        if ($failedLogins >= 5) {
            $severity = $failedLogins >= 10 ? 'high' : 'medium';
            $addFactor('failed_logins', min(22, $failedLogins * 2.2), [
                'finding_type' => 'failed_login_burst',
                'severity' => $severity,
                'confidence' => 0.82,
                'summary' => 'Repeated failed logins detected.',
                'evidence' => ['failed_logins_24h' => $failedLogins],
                'fingerprint' => 'failed_login_burst',
            ]);
        }

        $suspiciousPowerShell = (int) ($metrics['suspicious_powershell_24h'] ?? 0);
        if ($suspiciousPowerShell > 0) {
            $addFactor('suspicious_powershell', min(26, 12 + ($suspiciousPowerShell * 6)), [
                'finding_type' => 'suspicious_powershell',
                'severity' => 'high',
                'confidence' => 0.9,
                'summary' => 'Suspicious PowerShell execution chain detected.',
                'evidence' => ['suspicious_powershell_24h' => $suspiciousPowerShell],
                'fingerprint' => 'suspicious_powershell',
            ]);
        }

        if (! (bool) ($metrics['defender_enabled'] ?? true)) {
            $addFactor('defender_disabled', 20, [
                'finding_type' => 'defender_disabled',
                'severity' => 'high',
                'confidence' => 0.95,
                'summary' => 'Microsoft Defender is disabled.',
                'evidence' => ['defender_enabled' => false],
                'fingerprint' => 'defender_disabled',
            ]);
        }

        if (! (bool) ($metrics['firewall_enabled'] ?? true)) {
            $addFactor('firewall_disabled', 14, [
                'finding_type' => 'firewall_disabled',
                'severity' => 'medium',
                'confidence' => 0.9,
                'summary' => 'Firewall protection is disabled.',
                'evidence' => ['firewall_enabled' => false],
                'fingerprint' => 'firewall_disabled',
            ]);
        }

        if (! (bool) ($metrics['bitlocker_enabled'] ?? true)) {
            $addFactor('bitlocker_disabled', 12, [
                'finding_type' => 'bitlocker_disabled',
                'severity' => 'medium',
                'confidence' => 0.86,
                'summary' => 'Disk encryption is disabled.',
                'evidence' => ['bitlocker_enabled' => false],
                'fingerprint' => 'bitlocker_disabled',
            ]);
        }

        $patchGapCount = (int) ($metrics['patch_gap_count'] ?? 0);
        if ($patchGapCount >= 3) {
            $addFactor('patch_gaps', min(18, $patchGapCount * 3), [
                'finding_type' => 'patch_gap',
                'severity' => $patchGapCount >= 6 ? 'high' : 'medium',
                'confidence' => 0.8,
                'summary' => 'Patch gaps exceed baseline.',
                'evidence' => ['patch_gap_count' => $patchGapCount],
                'fingerprint' => 'patch_gap',
            ]);
        }

        $usbEvents = (int) ($metrics['usb_events_24h'] ?? 0);
        if ($usbEvents > 0) {
            $addFactor('usb_activity', min(10, 4 + ($usbEvents * 2)), [
                'finding_type' => 'usb_activity',
                'severity' => 'low',
                'confidence' => 0.68,
                'summary' => 'USB storage activity detected.',
                'evidence' => ['usb_events_24h' => $usbEvents],
                'fingerprint' => 'usb_activity',
            ]);
        }

        $externalConnections = (int) ($metrics['external_connections_24h'] ?? 0);
        if ($externalConnections >= 10) {
            $addFactor('external_connections', min(14, 6 + ($externalConnections * 0.5)), [
                'finding_type' => 'unusual_external_connections',
                'severity' => 'medium',
                'confidence' => 0.7,
                'summary' => 'High volume of external connection activity detected.',
                'evidence' => ['external_connections_24h' => $externalConnections],
                'fingerprint' => 'unusual_external_connections',
            ]);
        }

        $protection = $metrics['protection'] ?? null;
        if (is_array($protection) && $protection !== []) {
            $this->scoreProtection($protection, $addFactor);
        }

        $score = max(0, min(100, round($score, 2)));
        $severity = $score >= 80 ? 'critical' : ($score >= 60 ? 'high' : ($score >= 30 ? 'medium' : 'low'));

        return [
            'score' => $score,
            'severity' => $severity,
            'confidence' => $findings === [] ? 0.55 : round(collect($findings)->avg('confidence'), 2),
            'factor_breakdown' => $factorBreakdown,
            'findings' => $findings,
        ];
    }

    /**
     * Workstation Protection signals (weights in the class comment).
     *
     * @param  array<string,mixed>  $protection  DeviceProtectionFactsBuilder facts
     * @param  callable(string,float,array<string,mixed>):void  $addFactor
     */
    private function scoreProtection(array $protection, callable $addFactor): void
    {
        $fresh = (bool) ($protection['fresh'] ?? true);
        $expected = (bool) ($protection['expected_protected'] ?? false);
        $display = (string) ($protection['display_status'] ?? 'unknown');
        $statusMinutes = is_numeric($protection['status_minutes'] ?? null) ? (int) $protection['status_minutes'] : null;

        $notEnforcedAfter = max(1, (int) config('dms.protection_risk.not_enforced_after_minutes', 240));
        $escalateAfter = max($notEnforcedAfter, (int) config('dms.protection_risk.not_enforced_escalate_after_minutes', 1440));
        $restartAfter = max(1, (int) config('dms.protection_risk.restart_pending_after_minutes', 1440));
        $maintenanceThreshold = max(1, (int) config('dms.protection_risk.maintenance_failures_threshold', 2));

        if ($fresh && $expected && in_array($display, ['unprotected', 'error'], true) && $statusMinutes !== null && $statusMinutes >= $notEnforcedAfter) {
            $prolonged = $statusMinutes >= $escalateAfter;
            $addFactor('protection_not_enforced', $prolonged ? 24.0 : 18.0, [
                'finding_type' => 'protection_not_enforced',
                'severity' => $prolonged ? 'high' : 'medium',
                'confidence' => 0.88,
                'summary' => sprintf('Protection is expected on this device but it has reported "%s" for %s.', $display, $this->duration($statusMinutes)),
                'evidence' => [
                    'display_status' => $display,
                    'status_minutes' => $statusMinutes,
                    'threshold_minutes' => $notEnforcedAfter,
                    'expected_reason' => $protection['expected_reason'] ?? null,
                    'requested_mode' => $protection['requested_mode'] ?? null,
                    'effective_state' => $protection['effective_state'] ?? null,
                ],
                'fingerprint' => 'protection_not_enforced',
            ]);
        }

        $overlay = (string) ($protection['overlay_status'] ?? '');
        if ($fresh && in_array($overlay, ['critical', 'exhausted'], true)) {
            $exhausted = $overlay === 'exhausted';
            $key = $exhausted ? 'protection_overlay_exhausted' : 'protection_overlay_critical';
            $addFactor($key, $exhausted ? 16.0 : 10.0, [
                'finding_type' => $key,
                'severity' => $exhausted ? 'high' : 'medium',
                'confidence' => 0.9,
                'summary' => $exhausted
                    ? 'The protection overlay is exhausted; changes can no longer be redirected safely.'
                    : 'The protection overlay is critically full.',
                'evidence' => [
                    'overlay_status' => $overlay,
                    'overlay_used_percent' => $protection['overlay_used_percent'] ?? null,
                ],
                'fingerprint' => $key,
            ]);
        }

        $failedVolumes = array_values(array_filter((array) ($protection['native_failed_volumes'] ?? []), 'is_string'));
        if ($fresh && $failedVolumes !== []) {
            $addFactor('protection_volume_failed', 14.0, [
                'finding_type' => 'protection_volume_failed',
                'severity' => 'high',
                'confidence' => 0.92,
                'summary' => 'The native protection driver could not protect volume '.implode(', ', array_slice($failedVolumes, 0, 8)).'; writes to it reach the disk.',
                'evidence' => ['failed_volumes' => array_slice($failedVolumes, 0, 8), 'active_provider' => $protection['active_provider'] ?? null],
                'fingerprint' => 'protection_volume_failed',
            ]);
        }

        if ($fresh && ((bool) ($protection['state_not_durable'] ?? false) || in_array('state_not_durable', (array) ($protection['error_codes'] ?? []), true))) {
            $addFactor('protection_state_not_durable', 14.0, [
                'finding_type' => 'protection_state_not_durable',
                'severity' => 'high',
                'confidence' => 0.92,
                'summary' => 'The protection engine reports that its own state would not survive a restore (state_not_durable).',
                'evidence' => ['error_code' => 'state_not_durable'],
                'fingerprint' => 'protection_state_not_durable',
            ]);
        }

        foreach (['layout_moved' => 'The native driver reports that the pass-through layout of a volume no longer matches the disk (layout_moved); that volume is not protected until the layout is rebuilt while thawed.', 'state_space_unavailable' => 'The state space (engine and agent state on a frozen system volume) could not be attached (state_space_unavailable); state writes fail closed.',
            'host_volume_low_space' => 'The host volume of DMS Native Protection (experimental) is low on free space (host_volume_low_space); the next restart may not be able to start from a clean copy.',
            'boot_configuration_tampered' => 'The boot configuration of DMS Native Protection (experimental) was changed outside the engine (boot_configuration_tampered); the next restart may not start from the protected copy.',
            'baseline_integrity_failed' => 'The protected baseline of DMS Native Protection (experimental) failed its integrity check (baseline_integrity_failed).',
            'child_rotation_failed' => 'DMS Native Protection (experimental) could not prepare a clean disposable disk for the next restart (child_rotation_failed).',
            'native_boot_not_active' => 'DMS Native Protection (experimental) is configured but Windows is not running from the DMS virtual disk (native_boot_not_active); nothing is protected in this session.',
        ] as $code => $summaryText) {
            if ($fresh && in_array($code, (array) ($protection['error_codes'] ?? []), true)) {
                $addFactor('protection_'.$code, 14.0, [
                    'finding_type' => 'protection_'.$code,
                    'severity' => 'high',
                    'confidence' => 0.92,
                    'summary' => $summaryText,
                    'evidence' => ['error_code' => $code],
                    'fingerprint' => 'protection_'.$code,
                ]);
            }
        }

        if ($fresh && (bool) ($protection['system_volume_not_ready'] ?? false)) {
            $addFactor('protection_system_volume_not_ready', 6.0, [
                'finding_type' => 'protection_system_volume_not_ready',
                'severity' => 'medium',
                'confidence' => 0.85,
                'summary' => 'The system volume cannot be frozen yet: the readiness checklist (paging file, hibernation, Fast Startup, System Restore, dump file, defragmentation) is not met.',
                'evidence' => ['reasons' => array_slice((array) ($protection['system_volume_not_ready_reasons'] ?? []), 0, 8)],
                'fingerprint' => 'protection_system_volume_not_ready',
            ]);
        }

        if ($fresh && ($protection['engine_installed'] ?? null) === true && ($protection['engine_reachable'] ?? null) === false) {
            $addFactor('protection_engine_unreachable', 8.0, [
                'finding_type' => 'protection_engine_unreachable',
                'severity' => 'medium',
                'confidence' => 0.8,
                'summary' => 'The protection engine is installed but does not answer.',
                'evidence' => ['engine_installed' => true, 'engine_reachable' => false],
                'fingerprint' => 'protection_engine_unreachable',
            ]);
        }

        if ($fresh && $expected && (bool) ($protection['provider_unsupported'] ?? false)) {
            $addFactor('protection_provider_unsupported', 6.0, [
                'finding_type' => 'protection_provider_unsupported',
                'severity' => 'low',
                'confidence' => 0.85,
                'summary' => 'Protection is assigned to this device but no protection provider can protect it.',
                'evidence' => [
                    'effective_state' => 'unsupported',
                    'expected_reason' => $protection['expected_reason'] ?? null,
                ],
                'fingerprint' => 'protection_provider_unsupported',
            ]);
        }

        $maintenanceFailures = (int) ($protection['maintenance_failures'] ?? 0);
        if ($maintenanceFailures >= $maintenanceThreshold) {
            $addFactor('protection_maintenance_failures', 8.0, [
                'finding_type' => 'protection_maintenance_failures',
                'severity' => 'medium',
                'confidence' => 0.85,
                'summary' => sprintf('The last %d maintenance runs on this device failed.', $maintenanceFailures),
                'evidence' => [
                    'consecutive_failures' => $maintenanceFailures,
                    'last_failure_at' => $protection['maintenance_last_failure_at'] ?? null,
                ],
                'fingerprint' => 'protection_maintenance_failures',
            ]);
        }

        $restartMinutes = is_numeric($protection['restart_minutes'] ?? null) ? (int) $protection['restart_minutes'] : null;
        if ($fresh && (bool) ($protection['restart_required'] ?? false) && $restartMinutes !== null && $restartMinutes >= $restartAfter) {
            $addFactor('protection_restart_pending', 5.0, [
                'finding_type' => 'protection_restart_pending',
                'severity' => 'low',
                'confidence' => 0.9,
                'summary' => sprintf('A restart has been required to apply protection changes for %s.', $this->duration($restartMinutes)),
                'evidence' => ['restart_minutes' => $restartMinutes, 'threshold_minutes' => $restartAfter],
                'fingerprint' => 'protection_restart_pending',
            ]);
        }
    }

    private function duration(int $minutes): string
    {
        if ($minutes >= 2880) {
            return intdiv($minutes, 1440).' days';
        }
        if ($minutes >= 120) {
            return intdiv($minutes, 60).' hours';
        }

        return $minutes.' minutes';
    }
}
