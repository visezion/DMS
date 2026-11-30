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

    /// <summary>Every code defined by the contract, for validation and tests.</summary>
    public static readonly IReadOnlyList<string> All =
    [
        EngineUnavailable, UnsupportedApiVersion, ProviderUnavailable, EditionUnsupported, NotElevated,
        InvalidRequest, ExclusionDenied, StateConflict, MaintenanceActive, MaintenanceNotFound,
        RestartRequired, OverlayCritical, OverlayExhausted, VerificationFailed, Timeout, Unauthorized,
        RecoveryCodeInvalid, RecoveryLockedOut, ArtifactHashMismatch, DownloadFailed, InstallFailed,
        InternalError, StateNotDurable, DriverFilterWithoutDriver, LayoutMoved, StateSpaceUnavailable, DriverUpdatePending,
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
