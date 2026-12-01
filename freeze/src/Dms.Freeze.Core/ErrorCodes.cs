namespace Dms.Freeze.Core;

/// <summary>
/// Shared error codes (INTEGRATION_CONTRACT.md section 6). The string values are the wire values
/// returned in the local API <c>error.code</c> field and in protection report <c>errors[].code</c>.
/// </summary>
public static class ErrorCodes
{
    public const string EngineUnavailable = "engine_unavailable";
    public const string UnsupportedApiVersion = "unsupported_api_version";
    public const string ProviderUnavailable = "provider_unavailable";
    public const string EditionUnsupported = "edition_unsupported";
    public const string NotElevated = "not_elevated";
    public const string InvalidRequest = "invalid_request";

    /// <summary>A provider tunable (host_space, baseline) is out of range or inconsistent.</summary>
    public const string InvalidConfig = "invalid_config";
    public const string ExclusionDenied = "exclusion_denied";
    public const string StateConflict = "state_conflict";
    public const string MaintenanceActive = "maintenance_active";
    public const string MaintenanceNotFound = "maintenance_not_found";
    public const string RestartRequired = "restart_required";
    public const string OverlayCritical = "overlay_critical";
    public const string OverlayExhausted = "overlay_exhausted";
    public const string VerificationFailed = "verification_failed";
    public const string Timeout = "timeout";
    public const string Unauthorized = "unauthorized";
    public const string RecoveryCodeInvalid = "recovery_code_invalid";
    public const string RecoveryLockedOut = "recovery_locked_out";
    public const string ArtifactHashMismatch = "artifact_hash_mismatch";
    public const string DownloadFailed = "download_failed";
    public const string InstallFailed = "install_failed";
    public const string InternalError = "internal_error";

    /// <summary>
    /// Contract amendment C-2/C-5 (report errors only): the write filter is active in the current session and an engine data
    /// directory (state, events, logs, secrets) is not excluded in THIS session, so engine state could revert at the next restart.
    /// </summary>
    public const string StateNotDurable = "state_not_durable";

    /// <summary>
    /// Report-only (critical): a volume device lists the DMS Freeze filter in its UpperFilters while the driver is not installed. That volume cannot
    /// start at the next boot. The engine removes its own entry (event <c>driver_filter_removed</c>); the read-only probe only reports it.
    /// </summary>
    public const string DriverFilterWithoutDriver = "driver_filter_without_driver";

    /// <summary>
    /// Report-only (critical, PHASE6_DESIGN.md section 2): a persistent area file of a natively protected volume is not where the published layout
    /// says. The engine refuses to freeze that volume until the layout is rebuilt in a thawed session.
    /// </summary>
    public const string LayoutMoved = "layout_moved";

    /// <summary>
    /// Report-only (critical, PHASE6_DESIGN.md section 5): the state space could not be attached or mounted. The engine's and the agent's state
    /// directories lead nowhere, so the engine fails closed and refuses every change.
    /// </summary>
    public const string StateSpaceUnavailable = "state_space_unavailable";

    /// <summary>
    /// Report-only (warning): the bundled driver is newer than the installed one but cannot be staged because the system volume is frozen; thaw it to update the driver.
    /// </summary>
    public const string DriverUpdatePending = "driver_update_pending";

    /// <summary>Report-only (warning): the configured provider conflicts with the DMS layout Windows is running from (vhdx is authoritative); the configured provider is not acted on.</summary>
    public const string ProviderConflict = "provider_conflict";

    /// <summary>Report-only (warning or critical, vhdx provider): the host volume of the DMSNative layout is low on free space.</summary>
    public const string HostVolumeLowSpace = "host_volume_low_space";

    /// <summary>Report-only (vhdx): Windows Update was paused in a thaw session because the host volume is running out of space.</summary>
    public const string MaintenanceUpdatesPaused = "maintenance_updates_paused";

    /// <summary>Report-only (vhdx, critical): the transition session was restarted repeatedly and still boots again; the boot configuration was repaired by the engine.</summary>
    public const string RefreezeBootLoop = "refreeze_boot_loop";

    /// <summary>Report-only (warning): the engine wants the PC restarted to finish something and the restart has not happened (blocked by the loop guard, or waiting for users to sign out).</summary>
    public const string RestartPending = "restart_pending";

    /// <summary>Report-only (vhdx provider): the boot entries were changed outside the engine (critical when they could not be restored, warning once restored).</summary>
    public const string BootConfigurationTampered = "boot_configuration_tampered";

    /// <summary>Report-only (critical, vhdx provider): a baseline version file differs from what was recorded when it was sealed, or Windows runs from the baseline itself.</summary>
    public const string BaselineIntegrityFailed = "baseline_integrity_failed";

    /// <summary>Report-only (critical, vhdx provider): the next frozen child could not be prepared, so the next boot would not start clean.</summary>
    public const string ChildRotationFailed = "child_rotation_failed";

    /// <summary>Report-only (critical, vhdx provider): configured, but Windows is not running from a VHDX in the DMSNative layout.</summary>
    public const string NativeBootNotActive = "native_boot_not_active";

    /// <summary>Every code defined by the contract, for validation and tests.</summary>
    public static readonly IReadOnlyList<string> All =
    [
        EngineUnavailable, UnsupportedApiVersion, ProviderUnavailable, EditionUnsupported, NotElevated,
        InvalidRequest, InvalidConfig, ExclusionDenied, StateConflict, MaintenanceActive, MaintenanceNotFound,
        RestartRequired, OverlayCritical, OverlayExhausted, VerificationFailed, Timeout, Unauthorized,
        RecoveryCodeInvalid, RecoveryLockedOut, ArtifactHashMismatch, DownloadFailed, InstallFailed,
        InternalError, StateNotDurable, DriverFilterWithoutDriver, LayoutMoved, StateSpaceUnavailable, DriverUpdatePending,
        ProviderConflict, HostVolumeLowSpace, MaintenanceUpdatesPaused, RefreezeBootLoop, RestartPending, BootConfigurationTampered, BaselineIntegrityFailed, ChildRotationFailed, NativeBootNotActive,
    ];

    public static bool IsKnown(string? code) => code is not null && All.Contains(code);
}

/// <summary>An operation failed with a contract error code. Carries optional structured details.</summary>
public sealed class FreezeException : Exception
{
    public FreezeException(string code, string message, IReadOnlyDictionary<string, object?>? details = null, Exception? inner = null)
        : base(message, inner)
    {
        Code = code;
        Details = details;
    }

    /// <summary>One of <see cref="ErrorCodes"/>.</summary>
    public string Code { get; }

    /// <summary>Optional machine readable details (never contains secrets).</summary>
    public IReadOnlyDictionary<string, object?>? Details { get; }
}
