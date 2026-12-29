<?php

namespace App\Support\Protection;

/**
 * The Microsoft UWF setup DMS uses for C:, in one place: the "Microsoft UWF: Freeze C:" policy preset and the
 * "UWF: set up and freeze C:" action on the protection pages send exactly this configuration to the engine.
 */
final class UwfBaseline
{
    /** Engine `configure` parameters (a workstation_protection rule). */
    public const CONFIG = [
        'provider' => ProtectionProviders::UWF,
        'volumes' => [['volume' => 'C:', 'protect' => true]],
        'overlay' => ['type' => 'disk', 'max_size_mb' => 4096, 'warning_threshold_mb' => 3072, 'critical_threshold_mb' => 3584],
        'exclusion_presets' => ['dms_agent_state', 'domain_trust'],
        'disable_fast_startup' => true,
        'initial_mode' => 'frozen',
    ];

    /** Reasons the uwf provider reports that setting it up can fix (the engine turns the feature on). */
    public const FIXABLE_REASONS = ['feature_not_installed', 'feature_pending_restart'];

    /**
     * True when the PC's Windows edition has Microsoft UWF (Enterprise, Education, IoT Enterprise), from its last report: UWF is the
     * active provider, or the uwf provider is listed with any reason other than edition_unsupported. A PC that never reported its
     * providers counts as false, so the UWF actions are only offered for PCs known to have it.
     *
     * @param  array<int,mixed>|null  $providers
     */
    public static function editionSupports(?string $activeProvider, ?array $providers): bool
    {
        if ($activeProvider === ProtectionProviders::UWF) {
            return true;
        }
        foreach ((array) $providers as $provider) {
            if (is_array($provider) && ($provider['id'] ?? null) === ProtectionProviders::UWF) {
                return ($provider['reason'] ?? null) !== 'edition_unsupported';
            }
        }

        return false;
    }

    /**
     * Why a PC cannot be set up for UWF, from its last report, or null when it can (or when the report says too little:
     * then the PC decides). Returns [code, reason].
     *
     * @param  array<int,mixed>|null  $providers
     * @return array{0:string,1:string}|null
     */
    public static function setupBlock(?string $activeProvider, ?array $providers): ?array
    {
        if (in_array($activeProvider, [ProtectionProviders::VHDX, ProtectionProviders::NATIVE], true)) {
            return ['other_provider_active', 'This PC is protected by '.self::providerName($activeProvider).', not Microsoft UWF. Use the general freeze and thaw actions for it; UWF cannot be added on top.'];
        }
        if ($activeProvider === ProtectionProviders::UWF) {
            return null;
        }

        foreach ((array) $providers as $provider) {
            if (! is_array($provider) || ($provider['id'] ?? null) !== ProtectionProviders::UWF) {
                continue;
            }
            $reason = $provider['reason'] ?? null;
            if (($provider['available'] ?? null) === true || in_array($reason, self::FIXABLE_REASONS, true)) {
                return null;
            }
            if ($reason === 'edition_unsupported') {
                return ['uwf_edition_unsupported', 'This PC\'s Windows edition has no Microsoft UWF (UWF needs Enterprise, Education or IoT Enterprise; Pro and Home do not have it).'];
            }

            return ['uwf_unavailable', 'Microsoft UWF is not available on this PC. Run "Collect diagnostics" to see why.'];
        }

        return null;
    }

    /**
     * Why a UWF freeze or unfreeze cannot run on a PC, or null when UWF protects it (or the PC never reported: then it decides).
     *
     * @param  array<int,mixed>|null  $providers
     * @return array{0:string,1:string}|null
     */
    public static function modeBlock(?string $activeProvider, ?array $providers, bool $reported): ?array
    {
        if (! $reported || $activeProvider === ProtectionProviders::UWF) {
            return null;
        }
        if (in_array($activeProvider, [ProtectionProviders::VHDX, ProtectionProviders::NATIVE], true)) {
            return ['other_provider_active', 'This PC is protected by '.self::providerName($activeProvider).', not Microsoft UWF. Use the general freeze and thaw actions for it.'];
        }

        return self::setupBlock($activeProvider, $providers)
            ?? ['uwf_not_set_up', 'Microsoft UWF is not set up on this PC yet. Run "UWF: set up and freeze C:" first.'];
    }

    private static function providerName(string $provider): string
    {
        return $provider === ProtectionProviders::VHDX ? 'DMS Native Protection' : 'the DMS native driver';
    }
}
