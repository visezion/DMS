<?php

namespace App\Domain\Remediation;

use App\Services\Protection\ProtectionActionCatalog;

/**
 * The only Workstation Protection operations the AI (assistant, remediation planner, autonomous response) may
 * propose. Everything else in the protection module is human-only. INTEGRATION_CONTRACT.md section 8 requires
 * AI-originated protection actions to go through the existing approval workflow and makes engine uninstall,
 * emergency recovery, storage formatting and driver installation always human-approved. Beyond that, the AI never
 * touches the freeze engine, storage or drivers directly: it can only submit the three fixed commands below.
 *
 * Vetted actions
 *
 *   key                              protection action   mutating   what it sends to the device
 *   protection_refresh_status        status              no         protection_status (read-only report)
 *   protection_collect_diagnostics   diagnostics         no         protection_diagnostics (preflight checks, events, log tail)
 *   protection_refreeze              set_mode            yes        protection_set_mode, mode "frozen", restart "none"
 *
 * The parameters of a vetted action are fixed here and never taken from AI output, so a model cannot turn a re-freeze
 * into "freeze now" (a restart), a thaw or any other mode. Execution always goes through
 * ProtectionCommandService::submit() with origin "ai", which applies the module's own approval gate and audit trail.
 *
 * NOT available to the AI in any form (no catalog entry, no executor, rejected by ProtectionJobGuard): thaw in any
 * variant (thawed, thawed_locked, thawed_restarts, audit_only, maintenance), power actions (restart, shutdown,
 * logoff, lock), Wake-on-LAN, user notifications, maintenance windows, protection configuration, engine install
 * and uninstall, the local console password, recovery codes and emergency recovery, and anything touching storage
 * formatting or drivers.
 */
final class ProtectionAiActions
{
    public const REFRESH_STATUS = 'protection_refresh_status';
    public const COLLECT_DIAGNOSTICS = 'protection_collect_diagnostics';
    public const REFREEZE = 'protection_refreeze';

    /** ActionCatalog execution_strategy of the vetted actions: executed through ProtectionCommandService only. */
    public const EXECUTION_STRATEGY = 'protection_command';

    /** Idempotency keys of AI protection commands: "ai-remediation-<remediation action id>". */
    public const IDEMPOTENCY_PREFIX = 'ai-remediation-';

    /**
     * Action keys that belong to the protection namespace. A key matching this pattern may exist in the catalog only
     * when it is vetted above: rows added to autonomous_action_definitions cannot introduce new ones.
     */
    private const RESERVED_KEY_PATTERN = '/(^protection_|thaw|freeze|unfreeze|uwf|wake_on_lan|power_action|reboot_restore|native_(preflight|install|uninstall|boot_once)|boot_once|vhdx)/';

    /**
     * @var array<string,array{action:string,mutating:bool}>
     */
    private const VETTED = [
        self::REFRESH_STATUS => ['action' => ProtectionActionCatalog::STATUS, 'mutating' => false],
        self::COLLECT_DIAGNOSTICS => ['action' => ProtectionActionCatalog::DIAGNOSTICS, 'mutating' => false],
        self::REFREEZE => ['action' => ProtectionActionCatalog::SET_MODE, 'mutating' => true],
    ];

    /**
     * Protection module actions with no AI counterpart. `set_mode` is only reachable as the fixed re-freeze above.
     *
     * @var list<string>
     */
    public const HUMAN_ONLY_MODULE_ACTIONS = [
        ProtectionActionCatalog::CONFIGURE,
        ProtectionActionCatalog::MAINTENANCE,
        ProtectionActionCatalog::MAINTENANCE_CANCEL,
        ProtectionActionCatalog::DISCARD_MAINTENANCE,
        ProtectionActionCatalog::ENGINE_INSTALL,
        ProtectionActionCatalog::ENGINE_UNINSTALL,
        ProtectionActionCatalog::SET_LOCAL_PASSWORD,
        ProtectionActionCatalog::POWER,
        ProtectionActionCatalog::NOTIFY,
        ProtectionActionCatalog::WAKE_ON_LAN,
        ProtectionActionCatalog::NATIVE_PREFLIGHT,
        ProtectionActionCatalog::NATIVE_INSTALL,
        ProtectionActionCatalog::NATIVE_UNINSTALL,
        ProtectionActionCatalog::NATIVE_BOOT_ONCE,
    ];

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::VETTED);
    }

    public static function isVetted(string $actionKey): bool
    {
        return isset(self::VETTED[$actionKey]);
    }

    /**
     * True for a key inside the protection namespace that is NOT vetted (never allowed in the catalog).
     */
    public static function isReservedButNotVetted(string $actionKey): bool
    {
        return ! self::isVetted($actionKey) && preg_match(self::RESERVED_KEY_PATTERN, strtolower($actionKey)) === 1;
    }

    public static function isMutating(string $actionKey): bool
    {
        return (bool) (self::VETTED[$actionKey]['mutating'] ?? false);
    }

    /**
     * The ProtectionActionCatalog action a vetted key maps to.
     */
    public static function protectionAction(string $actionKey): string
    {
        return self::VETTED[$actionKey]['action'] ?? throw new \InvalidArgumentException("[$actionKey] is not a vetted protection AI action.");
    }

    /**
     * Fixed command parameters. Nothing here comes from AI output.
     *
     * @return array<string,mixed>
     */
    public static function params(string $actionKey): array
    {
        return match ($actionKey) {
            self::REFRESH_STATUS => [],
            self::COLLECT_DIAGNOSTICS => ['include_events' => true, 'max_events' => 100],
            self::REFREEZE => ['mode' => 'frozen', 'restart' => ['when' => 'none', 'delay_seconds' => 0, 'message' => '']],
            default => throw new \InvalidArgumentException("[$actionKey] is not a vetted protection AI action."),
        };
    }

    /**
     * Catalog fields that database overrides (autonomous_action_definitions) can never change.
     *
     * @return array<string,mixed>
     */
    public static function pinnedDefinition(string $actionKey): array
    {
        $pinned = [
            'supported_target_types' => ['device'],
            'required_parameters' => [],
            'reversible' => false,
            'rollback_handler' => null,
            'execution_strategy' => self::EXECUTION_STRATEGY,
            'default_payload' => [],
        ];

        if (self::isMutating($actionKey)) {
            $pinned += [
                'recommended_approval_mode' => 'approval_required',
                'approval_required' => true,
                'safety_class' => 'moderate',
            ];
        }

        return $pinned;
    }

    /**
     * The remediation action id an AI protection command was created for, or null for any other command.
     */
    public static function remediationActionId(?string $idempotencyKey): ?string
    {
        if ($idempotencyKey === null || ! str_starts_with($idempotencyKey, self::IDEMPOTENCY_PREFIX)) {
            return null;
        }

        $id = substr($idempotencyKey, strlen(self::IDEMPOTENCY_PREFIX));

        return $id !== '' ? $id : null;
    }
}
