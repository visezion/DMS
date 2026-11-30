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
    public static function summarize(?string $activeProvider, ?array $providers, ?array $volumes, ?array $overlay = null, ?array $desiredConfig = null): array
    {
        $entry = self::providerEntry($providers);
        $details = is_array($entry['details'] ?? null) ? $entry['details'] : [];
        $active = $activeProvider === self::PROVIDER_ID;
        $requestedNative = ($desiredConfig['provider'] ?? null) === self::PROVIDER_ID;
        $required = $active || $requestedNative;

        $rows = [];
        $failed = [];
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
            ];
            if ($state === 'protection_failed') {
                $failed[] = (string) ($volume['volume'] ?? '?');
            }
            $worstOverlay = self::worse($worstOverlay, is_string($status) ? $status : null);
        }
        $worstOverlay = self::worse($worstOverlay, is_string($overlay['status'] ?? null) ? $overlay['status'] : null);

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
