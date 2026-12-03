<?php

namespace App\Services\Protection;

use App\Support\Protection\ProtectionProviders;

/**
 * Plain-language facts about DMS Native Protection (`vhdx`, experimental) for one device, built from the stored report
 * (`boot` object, the `vhdx` entry of `providers`, report errors) and the last applied policy. Pure: nothing here reads the
 * database, so the pages, the overview, the risk facts and the tests share one interpretation.
 *
 * Display status is NOT decided here: a device shows as Protected only when the engine's effective state is `protected`
 * (ProtectionStatus::deriveDisplayStatus). These facts explain the state; they never upgrade it.
 */
final class VhdxProviderFacts
{
    /** Host free-space thresholds used when the policy does not set host_space (draft contract v0 defaults). */
    public const DEFAULT_WARNING_FREE_MB = 20480;
    public const DEFAULT_CRITICAL_FREE_MB = 10240;

    /** @var list<string> */
    public const ERROR_CODES = ProtectionStatus::VHDX_ERROR_CODES;

    /**
     * @param  array<int,mixed>|null  $providers
     * @param  array<string,mixed>|null  $boot
     * @param  array<int,mixed>|null  $errors
     * @param  array<string,mixed>|null  $desiredConfig
     * @return array<string,mixed>
     */
    public static function summarize(?string $activeProvider, ?array $providers, ?array $boot, ?array $errors = null, ?array $desiredConfig = null): array
    {
        $entry = null;
        foreach ((array) $providers as $provider) {
            if (is_array($provider) && ($provider['id'] ?? null) === ProtectionProviders::VHDX) {
                $entry = $provider;
                break;
            }
        }
        $details = is_array($entry['details'] ?? null) ? $entry['details'] : [];
        $active = $activeProvider === ProtectionProviders::VHDX;
        $hasBoot = $boot !== null && ($boot['provider'] ?? ProtectionProviders::VHDX) === ProtectionProviders::VHDX;
        $reported = array_column(array_filter((array) $errors, 'is_array'), null, 'code');
        $codes = array_values(array_intersect(self::ERROR_CODES, array_keys($reported)));
        $present = $entry !== null || $hasBoot || $active || $codes !== [];

        $space = is_array($desiredConfig['host_space'] ?? null) ? $desiredConfig['host_space'] : [];
        $warningAt = (int) ($space['warning_free_mb'] ?? self::DEFAULT_WARNING_FREE_MB);
        $criticalAt = (int) ($space['critical_free_mb'] ?? self::DEFAULT_CRITICAL_FREE_MB);
        $free = isset($boot['host_free_mb']) ? (float) $boot['host_free_mb'] : null;
        $hostStatus = match (true) {
            $free === null => 'unknown',
            $free < $criticalAt => 'critical',
            $free < $warningAt => 'warning',
            default => 'normal',
        };

        $entries = $hasBoot && is_array($boot['boot_entries'] ?? null) ? $boot['boot_entries'] : null;
        $integrity = $hasBoot && is_array($boot['integrity'] ?? null) ? $boot['integrity'] : null;
        $rotation = $hasBoot && is_array($boot['rotation'] ?? null) ? $boot['rotation'] : null;
        $baselines = $hasBoot ? array_values(array_filter((array) ($boot['baselines'] ?? []), 'is_array')) : [];
        usort($baselines, fn (array $a, array $b) => (int) ($b['version'] ?? 0) <=> (int) ($a['version'] ?? 0));

        $warnings = [];
        $add = function (string $code, string $severity, string $message) use (&$warnings): void {
            $warnings[] = ['code' => $code, 'severity' => $severity, 'message' => $message];
        };

        // Only a PC with a layout can be "not running from it"; an engine on a PC without one (never converted, or after an undo) reports
        // native_boot=false too and is simply not protected (lab, CIU after the E-lab-5 recovery).
        $layoutKnown = $active || $hasBoot || ($entry['available'] ?? null) === true;
        if (array_key_exists('native_boot', $details) && $details['native_boot'] === false && $layoutKnown || isset($reported['native_boot_not_active'])) {
            $add('native_boot_not_active', 'critical', 'Windows is not running from the DMS virtual disk, so nothing is protected in this session.');
        }
        if ($hasBoot && ($boot['next_child_ready'] ?? null) === false) {
            $add('next_child_not_ready', 'critical', 'The clean disk for the next restart is not ready; the next boot would not start from a clean state.');
        }
        if ($hasBoot && ($rotation['error'] ?? null) !== null || isset($reported['child_rotation_failed'])) {
            $add('child_rotation_failed', 'critical', 'The last attempt to prepare the next clean disk failed'.(($rotation['error'] ?? null) ? ' ('.$rotation['error'].')' : '').'.');
        }
        $bootDiffers = ($entries['consistent'] ?? null) === false || ($integrity['boot_configuration_expected'] ?? null) === false;
        if ($bootDiffers || isset($reported['boot_configuration_tampered'])) {
            // The engine keeps a "repaired" note as a warning for 24 h after it restored the entries; critical only while they still differ.
            $tamperCritical = $bootDiffers || ($reported['boot_configuration_tampered']['severity'] ?? null) === 'critical';
            $add('boot_configuration_tampered', $tamperCritical ? 'critical' : 'warning', $tamperCritical
                ? 'The boot entries are not what the engine set. They may have been changed outside DMS.'
                : 'The boot entries were changed outside DMS and the engine restored them. '.($reported['boot_configuration_tampered']['message'] ?? ''));
        }
        if (($integrity['baseline_unchanged_since_freeze'] ?? null) === false || isset($reported['baseline_integrity_failed'])) {
            $add('baseline_integrity_failed', 'critical', 'The protected baseline no longer matches what was recorded when it was frozen.');
        }
        if ($hostStatus === 'critical' || $hostStatus === 'warning' || isset($reported['host_volume_low_space'])) {
            $severity = $hostStatus === 'critical' || ($reported['host_volume_low_space']['severity'] ?? null) === 'critical' ? 'critical' : 'warning';
            $add('host_volume_low_space', $severity, 'The host volume has '.($free !== null ? self::gigabytes($free) : 'little').' free ('.($severity === 'critical' ? 'critical below '.self::gigabytes($criticalAt) : 'warning below '.self::gigabytes($warningAt)).').');
        }

        $seen = [];
        $warnings = array_values(array_filter($warnings, function (array $w) use (&$seen): bool {
            if (isset($seen[$w['code']])) {
                return false;
            }
            $seen[$w['code']] = true;

            return true;
        }));

        return [
            'present' => $present,
            'active' => $active,
            'display_name' => ProtectionProviders::label(ProtectionProviders::VHDX),
            'stability' => ProtectionProviders::stability(ProtectionProviders::VHDX),
            'implemented' => isset($details['implemented']) ? (bool) $details['implemented'] : null,
            'native_boot' => array_key_exists('native_boot', $details) && is_bool($details['native_boot']) ? $details['native_boot'] : null,
            'host_volume' => $details['host_volume'] ?? null,
            'bitlocker_compatible' => false,
            'bitlocker_notice' => ProtectionProviders::BITLOCKER_NOTICE,
            'has_boot' => $hasBoot,
            'booted_from' => $hasBoot ? ($boot['booted_from'] ?? 'unknown') : null,
            'session' => $hasBoot ? ($boot['session'] ?? 'unknown') : null,
            'next_boot' => $hasBoot ? ($boot['next_boot'] ?? 'unknown') : null,
            'next_child_ready' => $hasBoot ? ($boot['next_child_ready'] ?? null) : null,
            'baseline' => $hasBoot ? ($boot['baseline'] ?? null) : null,
            'baselines' => $baselines,
            'host_free_mb' => $free,
            'host_status' => $hostStatus,
            'warning_free_mb' => $warningAt,
            'critical_free_mb' => $criticalAt,
            'host_free_percent' => $free === null ? null : self::meterPercent($free, $warningAt),
            'child_used_mb' => $hasBoot && isset($boot['child_used_mb']) ? (float) $boot['child_used_mb'] : null,
            'boot_entries' => $entries,
            'rotation' => $rotation,
            'integrity' => $integrity,
            'error_codes' => $codes,
            'warnings' => $warnings,
            'has_tamper_alert' => array_intersect(['boot_configuration_tampered', 'baseline_integrity_failed'], array_column($warnings, 'code')) !== [],
            'low_host_space' => $hostStatus === 'critical' || $hostStatus === 'warning' || isset($reported['host_volume_low_space']),
        ];
    }

    /**
     * Compact summary for list rows (Protected Devices table). Null when the row has nothing to say about the provider.
     *
     * @param  array<string,mixed>  $facts  {@see summarize()}
     * @return array<string,mixed>|null
     */
    public static function rowSummary(array $facts): ?array
    {
        if (! $facts['present'] && ! $facts['active']) {
            return null;
        }
        $parts = [];
        if ($facts['has_boot']) {
            $parts[] = 'booted from '.self::locationLabel($facts['booted_from']);
            $parts[] = $facts['session'] === 'unknown' ? 'session unknown' : $facts['session'];
            if ($facts['host_free_mb'] !== null) {
                $parts[] = self::gigabytes($facts['host_free_mb']).' free on host';
            }
        } elseif ($facts['native_boot'] === false) {
            $parts[] = 'not booted from the DMS virtual disk';
        } else {
            $parts[] = 'no boot facts reported';
        }

        return [
            'text' => implode(' · ', $parts),
            'warnings' => $facts['warnings'],
            'host_status' => $facts['host_status'],
        ];
    }

    public static function locationLabel(?string $location): string
    {
        return match ($location) {
            'child_a' => 'child A',
            'child_b' => 'child B',
            'base' => 'the baseline',
            'other' => 'another boot entry',
            default => 'unknown',
        };
    }

    public static function gigabytes(int|float $mb): string
    {
        return number_format($mb / 1024, $mb >= 10240 ? 0 : 1).' GB';
    }

    /** Fill of the free-space meter: 100 percent = the warning threshold doubled, so the warning mark sits in the middle. */
    private static function meterPercent(float $free, int $warningAt): float
    {
        $scale = max(1, $warningAt * 2);

        return round(max(0.0, min(100.0, $free / $scale * 100)), 1);
    }
}
