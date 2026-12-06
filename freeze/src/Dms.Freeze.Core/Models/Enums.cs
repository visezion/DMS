namespace Dms.Freeze.Core.Models;

/// <summary>Requested mode (contract 1.1). Wire values are the snake_case names.</summary>
public enum RequestedMode
{
    Frozen,
    Thawed,
    ThawedLocked,
    ThawedRestarts,
    Maintenance,
    AuditOnly,
    EmergencyRecovery,
}

/// <summary>Effective state of the current boot session (contract 1.2). Computed from provider readback only.</summary>
public enum EffectiveState
{
    Protected,
    Unprotected,
    Partial,
    Maintenance,
    Error,
    Unsupported,
    Unknown,
}

/// <summary>Provider availability reason (contract 2, <c>providers[].reason</c>).</summary>
public enum ProviderReason
{
    Ok,
    NotWindows,
    EditionUnsupported,
    FeatureNotInstalled,
    FeaturePendingRestart,
    ToolMissing,
    NotElevated,
    ProbeFailed,
    DriverNotInstalled,
    DriverVersionMismatch,
    DisabledByPolicy,

    /// <summary>The provider is registered but has no implementation yet (<c>vhdx</c>, <c>recovery</c>). Additive.</summary>
    NotImplemented,

    /// <summary>The provider is implemented but its experimental gate is off. Additive.</summary>
    ExperimentalDisabled,

    /// <summary>The provider is implemented but the boot environment is not ready for it (the vhdx provider: Windows is not running from a VHDX in DMSNative, or the edition cannot native boot). Additive.</summary>
    BootEnvironmentNotReady,

    /// <summary>The provider is implemented but protects nothing live: it only performs operations (the <c>recovery</c> re-image provider). Additive.</summary>
    OperationOnly,
}

/// <summary><c>overlay.status</c> (contract 2).</summary>
public enum OverlayStatus
{
    Normal,
    Warning,
    Critical,
    Exhausted,
    Unknown,
}

/// <summary>Overlay storage type.</summary>
public enum OverlayType
{
    Ram,
    Disk,
}

/// <summary>Maintenance phases (contract 2).</summary>
public enum MaintenancePhase
{
    Preflight,
    ThawRequested,
    ThawedVerified,
    Executing,
    RefreezeRequested,
    Verifying,
    Completed,
    Failed,
    Cancelled,
    TimedOut,
}

/// <summary>Severity of events and report errors.</summary>
public enum EventSeverity
{
    Info,
    Warning,
    Critical,
}

/// <summary>When a restart should happen relative to a command.</summary>
public enum RestartWhen
{
    None,
    Now,
    IfNoUsers,
}

/// <summary>Where a protection report came from (contract 2 field rules).</summary>
public enum ReportSource
{
    Engine,
    AgentProbe,
}

/// <summary>Firmware type for <c>compatibility.firmware</c>.</summary>
public enum FirmwareType
{
    Bios,
    Uefi,
}

/// <summary>Persistent space status (contract 2). The UWF provider never reports any.</summary>
public enum PersistentSpaceStatus
{
    Attached,
    Detached,
    Missing,
    Error,
}

/// <summary>Helper predicates over <see cref="RequestedMode"/>.</summary>
public static class RequestedModeExtensions
{
    /// <summary>True for modes in which the next session must NOT be write-protected.</summary>
    public static bool WantsUnprotectedSession(this RequestedMode mode) => mode is
        RequestedMode.Thawed or RequestedMode.ThawedLocked or RequestedMode.ThawedRestarts or
        RequestedMode.Maintenance or RequestedMode.AuditOnly or RequestedMode.EmergencyRecovery;

    /// <summary>True when the mode is one of the plain thawed variants an operator can request through set_mode.</summary>
    public static bool IsSetModeTarget(this RequestedMode mode) => mode is
        RequestedMode.Frozen or RequestedMode.Thawed or RequestedMode.ThawedLocked or
        RequestedMode.ThawedRestarts or RequestedMode.AuditOnly;

    /// <summary>Wire name, e.g. <c>thawed_locked</c>.</summary>
    public static string ToWire(this RequestedMode mode) => mode switch
    {
        RequestedMode.Frozen => "frozen",
        RequestedMode.Thawed => "thawed",
        RequestedMode.ThawedLocked => "thawed_locked",
        RequestedMode.ThawedRestarts => "thawed_restarts",
        RequestedMode.Maintenance => "maintenance",
        RequestedMode.AuditOnly => "audit_only",
        RequestedMode.EmergencyRecovery => "emergency_recovery",
        _ => throw new ArgumentOutOfRangeException(nameof(mode)),
    };

    /// <summary>Parses a wire name; returns false for unknown text.</summary>
    public static bool TryParseWire(string? text, out RequestedMode mode)
    {
        switch (text)
        {
            case "frozen": mode = RequestedMode.Frozen; return true;
            case "thawed": mode = RequestedMode.Thawed; return true;
            case "thawed_locked": mode = RequestedMode.ThawedLocked; return true;
            case "thawed_restarts": mode = RequestedMode.ThawedRestarts; return true;
            case "maintenance": mode = RequestedMode.Maintenance; return true;
            case "audit_only": mode = RequestedMode.AuditOnly; return true;
            case "emergency_recovery": mode = RequestedMode.EmergencyRecovery; return true;
            default: mode = default; return false;
        }
    }
}

/// <summary>Helper for <see cref="ProviderReason"/> wire names.</summary>
public static class ProviderReasonExtensions
{
    /// <summary>Wire name, e.g. <c>edition_unsupported</c>.</summary>
    public static string ToWire(this ProviderReason reason) => reason switch
    {
        ProviderReason.Ok => "ok",
        ProviderReason.NotWindows => "not_windows",
        ProviderReason.EditionUnsupported => "edition_unsupported",
        ProviderReason.FeatureNotInstalled => "feature_not_installed",
        ProviderReason.FeaturePendingRestart => "feature_pending_restart",
        ProviderReason.ToolMissing => "tool_missing",
        ProviderReason.NotElevated => "not_elevated",
        ProviderReason.ProbeFailed => "probe_failed",
        ProviderReason.DriverNotInstalled => "driver_not_installed",
        ProviderReason.DriverVersionMismatch => "driver_version_mismatch",
        ProviderReason.DisabledByPolicy => "disabled_by_policy",
        ProviderReason.NotImplemented => "not_implemented",
        ProviderReason.ExperimentalDisabled => "experimental_disabled",
        ProviderReason.BootEnvironmentNotReady => "boot_environment_not_ready",
        ProviderReason.OperationOnly => "operation_only",
        _ => throw new ArgumentOutOfRangeException(nameof(reason)),
    };

    /// <summary>
    /// Maps an unavailability reason to the contract error code an operation should return.
    /// </summary>
    public static string ToErrorCode(this ProviderReason reason) => reason switch
    {
        ProviderReason.EditionUnsupported => ErrorCodes.EditionUnsupported,
        ProviderReason.NotElevated => ErrorCodes.NotElevated,
        ProviderReason.FeaturePendingRestart => ErrorCodes.RestartRequired,
        _ => ErrorCodes.ProviderUnavailable,
    };
}
