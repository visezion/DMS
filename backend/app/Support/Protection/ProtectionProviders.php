<?php

namespace App\Support\Protection;

/**
 * The single source of protection provider knowledge for the backend and the dashboard: wire ids, display names,
 * stability and which `workstation_protection` rule fields each provider supports. Mirrors the engine's
 * `ProviderCatalog` (freeze/src/Dms.Freeze.Core/Providers/ProviderCatalog.cs). Wire ids never change: stored
 * policies, reports and `active_provider` carry them (`native` stays the id of the kernel provider).
 *
 *   uwf       Microsoft UWF (optional)                     production
 *   native    DMS Kernel Protection (research)             research     (needs a test-signed or attested driver)
 *   vhdx      DMS Native Protection (experimental)         experimental (certificate-free; BitLocker not available)
 *   recovery  DMS Recovery (experimental)                  experimental (later; no rules, nothing to select yet)
 */
final class ProtectionProviders
{
    public const AUTO = 'auto';
    public const UWF = 'uwf';
    public const NATIVE = 'native';
    public const VHDX = 'vhdx';
    public const RECOVERY = 'recovery';
    public const NONE = 'none';

    /** Ids a policy or a volume command may name (`recovery` is in the catalog but cannot be selected yet). Constants so other classes can use them in constant expressions. */
    public const RULE_IDS = ['auto', 'uwf', 'native', 'vhdx'];

    /** Ids the Protected Devices filter accepts: every catalog provider plus `none`. */
    public const FILTER_IDS = ['uwf', 'native', 'vhdx', 'recovery', 'none'];

    public const BITLOCKER_NOTICE = 'BitLocker is not available with this provider: Microsoft does not support BitLocker on the host volume or on volumes inside a VHDX that Windows boots from. Experimental, not production-ready.';

    /** Rule fields every provider shares. */
    private const COMMON_FIELDS = ['provider', 'volumes', 'initial_mode', 'disable_fast_startup'];

    /**
     * @return array<string,array{id:string,name:string,short_name:string,stability:string,optional:bool,selectable:bool,rule_fields:list<string>,summary:string}>
     */
    public static function catalog(): array
    {
        return [
            self::UWF => [
                'id' => self::UWF,
                'name' => 'Microsoft UWF (optional)',
                'short_name' => 'Microsoft UWF',
                'stability' => 'production',
                'optional' => true,
                'selectable' => true,
                'rule_fields' => array_merge(self::COMMON_FIELDS, ['overlay', 'file_exclusions', 'registry_exclusions', 'exclusion_presets', 'persistent_spaces']),
                'summary' => 'The Windows Unified Write Filter, for editions that include it (Enterprise, Education, IoT). Optional.',
            ],
            self::NATIVE => [
                'id' => self::NATIVE,
                'name' => 'DMS Kernel Protection (research)',
                'short_name' => 'DMS Kernel Protection',
                'stability' => 'research',
                'optional' => true,
                'selectable' => true,
                'rule_fields' => array_merge(self::COMMON_FIELDS, ['overlay', 'persistent_spaces']),
                'summary' => 'The DMS kernel filter driver. Research track: it needs a test-signed (lab) or attestation-signed driver, so it is not the certificate-free path.',
            ],
            self::VHDX => [
                'id' => self::VHDX,
                'name' => 'DMS Native Protection (experimental)',
                'short_name' => 'DMS Native Protection',
                'stability' => 'experimental',
                'optional' => false,
                'selectable' => true,
                'rule_fields' => array_merge(self::COMMON_FIELDS, ['baseline', 'host_space', 'persistent_folders']),
                'summary' => 'Certificate-free: Windows boots from a protected VHDX baseline and a disposable differencing child, using only Microsoft-signed boot components. Experimental, pending validation. BitLocker is not available.',
            ],
            self::RECOVERY => [
                'id' => self::RECOVERY,
                'name' => 'DMS Recovery (experimental)',
                'short_name' => 'DMS Recovery',
                'stability' => 'experimental',
                'optional' => false,
                'selectable' => false,
                'rule_fields' => [],
                'summary' => 'Offline revert through the device recovery environment. Planned for later; it cannot be selected in a policy yet.',
            ],
        ];
    }

    /** @return list<string> ids of every provider the catalog knows */
    public static function ids(): array
    {
        return array_keys(self::catalog());
    }

    /** Ids a policy or a volume command may name (`auto` first; excludes providers that cannot be selected yet). @return list<string> */
    public static function ruleIds(): array
    {
        return self::RULE_IDS;
    }

    /** Ids the Protected Devices filter accepts (every provider plus `none`). @return list<string> */
    public static function filterIds(): array
    {
        return self::FILTER_IDS;
    }

    public static function isKnown(?string $id): bool
    {
        return is_string($id) && isset(self::catalog()[$id]);
    }

    /** True for `vhdx`, the provider whose report carries the `boot` object. */
    public static function isVhdx(?string $id): bool
    {
        return $id === self::VHDX;
    }

    /** Display name by the catalog; unknown ids are shown as they are, `null` as "No provider". */
    public static function label(?string $id): string
    {
        if ($id === null || $id === '' || $id === self::NONE) {
            return 'No provider';
        }
        if ($id === self::AUTO) {
            return 'Auto (as the device decides)';
        }

        return self::catalog()[$id]['name'] ?? $id;
    }

    public static function shortName(?string $id): string
    {
        return self::catalog()[(string) $id]['short_name'] ?? self::label($id);
    }

    /** `production`, `experimental`, `research`, or null for ids the catalog does not know. */
    public static function stability(?string $id): ?string
    {
        return self::catalog()[(string) $id]['stability'] ?? null;
    }

    public static function stabilityLabel(?string $id): ?string
    {
        return match (self::stability($id)) {
            'production' => 'production',
            'experimental' => 'experimental',
            'research' => 'research',
            default => null,
        };
    }

    /** Badge tone for the stability. */
    public static function stabilityTone(?string $id): string
    {
        return match (self::stability($id)) {
            'production' => 'emerald',
            'experimental' => 'amber',
            'research' => 'slate',
            default => 'slate',
        };
    }

    /** @return list<string> rule fields the provider supports (empty for `auto` and unknown ids) */
    public static function ruleFields(?string $id): array
    {
        return self::catalog()[(string) $id]['rule_fields'] ?? [];
    }

    public static function supportsField(?string $id, string $field): bool
    {
        return in_array($field, self::ruleFields($id), true);
    }

    /**
     * Option list for provider `<select>`s: value, label, stability (null for `auto`) and whether it can be chosen.
     *
     * @return list<array{value:string,label:string,stability:?string,stability_tone:string,disabled:bool,hint:?string}>
     */
    public static function options(bool $includeAuto = true): array
    {
        $options = [];
        if ($includeAuto) {
            $options[] = ['value' => self::AUTO, 'label' => self::label(self::AUTO), 'stability' => null, 'stability_tone' => 'slate', 'disabled' => false, 'hint' => null];
        }
        foreach (self::catalog() as $id => $entry) {
            $options[] = [
                'value' => $id,
                'label' => $entry['name'],
                'stability' => $entry['stability'],
                'stability_tone' => self::stabilityTone($id),
                'disabled' => ! $entry['selectable'],
                'hint' => $entry['selectable'] ? null : 'not available yet',
            ];
        }

        return $options;
    }

    /** Plain-language "experimental" warning to show next to the provider, or null for providers without one. */
    public static function experimentalNotice(?string $id): ?string
    {
        return match ($id) {
            self::VHDX => 'Experimental: not production-ready. '.self::BITLOCKER_NOTICE,
            self::NATIVE => 'Research: needs a test-signed (lab) or attestation-signed driver. Not production-ready.',
            self::RECOVERY => 'Experimental and not available yet.',
            default => null,
        };
    }
}
