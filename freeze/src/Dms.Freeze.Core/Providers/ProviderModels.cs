using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Providers;

/// <summary>Optional capabilities a provider can offer.</summary>
[Flags]
public enum ProviderFeatures
{
    None = 0,
    VolumeProtection = 1,
    Overlay = 2,
    FileExclusions = 4,
    RegistryExclusions = 8,
    CommitFile = 16,
    CommitRegistry = 32,
    ServicingMode = 64,
    SafeRestart = 128,
    DomainSecretPersistence = 256,
}

/// <summary>Result of capability detection (maps to one <c>providers[]</c> report entry).</summary>
public sealed class ProviderCapability
{
    public ProviderCapability(string id, bool available, ProviderReason reason,
        IReadOnlyDictionary<string, object?>? details = null, ProviderFeatures features = ProviderFeatures.None)
    {
        Id = id;
        Available = available;
        Reason = reason;
        Details = details ?? new Dictionary<string, object?>();
        Features = available ? features : ProviderFeatures.None;
    }

    public string Id { get; }

    /// <summary>True only with positive evidence that the provider can protect this device now.</summary>
    public bool Available { get; }

    public ProviderReason Reason { get; }

    public IReadOnlyDictionary<string, object?> Details { get; }

    /// <summary>Features usable right now (empty when unavailable).</summary>
    public ProviderFeatures Features { get; }

    public ProviderReport ToReport() => new()
    {
        Id = Id,
        Available = Available,
        Reason = Reason,
        Details = new Dictionary<string, object?>(Details),
    };
}

/// <summary>How complete a provider state read was.</summary>
public enum ProbeOutcome
{
    /// <summary>Everything that was asked for was read.</summary>
    Ok,

    /// <summary>Some sections could not be read; those values are <c>null</c> (unknown).</summary>
    Partial,

    /// <summary>Nothing trustworthy could be read; every value is unknown.</summary>
    Failed,
}

/// <summary>Provider state per volume. Tri-state: <c>null</c> = unknown.</summary>
public sealed record VolumeProviderState(string Volume, bool? ProtectedCurrent, bool? ProtectedNext)
{
    /// <summary>True when the provider lists this volume at all (UWF only lists volumes it knows about).</summary>
    public bool Listed { get; init; } = true;
}

/// <summary>Overlay readback (sizes in megabytes). <c>null</c> = unknown.</summary>
public sealed record OverlayProviderState
{
    public OverlayType? CurrentType { get; init; }
    public OverlayType? NextType { get; init; }
    public int? CurrentMaxSizeMb { get; init; }
    public int? NextMaxSizeMb { get; init; }
    public double? ConsumptionMb { get; init; }
    public double? AvailableMb { get; init; }
    public int? WarningThresholdMb { get; init; }
    public int? CriticalThresholdMb { get; init; }
}

/// <summary>Exclusion readback. A <c>null</c> list means that list could not be read (unknown), not "empty".</summary>
public sealed record ExclusionProviderState
{
    public IReadOnlyList<string>? FilesCurrent { get; init; }
    public IReadOnlyList<string>? FilesNext { get; init; }
    public IReadOnlyList<string>? RegistryCurrent { get; init; }
    public IReadOnlyList<string>? RegistryNext { get; init; }
    public bool? PersistDomainSecretCurrent { get; init; }
    public bool? PersistDomainSecretNext { get; init; }
}

/// <summary>Servicing mode readback.</summary>
public sealed record ServicingProviderState(bool? Current, bool? Next);

/// <summary>
/// A provider's readback of its own state. Nothing here may be defaulted: every value the provider could not
/// confirm is <c>null</c>.
/// </summary>
public sealed class ProviderState
{
    public required string ProviderId { get; init; }

    public ProbeOutcome Outcome { get; init; } = ProbeOutcome.Failed;

    /// <summary>Where the data came from: <c>cim</c>, <c>uwfmgr</c> or <c>none</c>.</summary>
    public string Source { get; init; } = "none";

    public bool? FilterCurrent { get; init; }
    public bool? FilterNext { get; init; }
    public IReadOnlyList<VolumeProviderState> Volumes { get; init; } = Array.Empty<VolumeProviderState>();
    public OverlayProviderState? Overlay { get; init; }
    public ExclusionProviderState Exclusions { get; init; } = new();
    public ServicingProviderState? Servicing { get; init; }

    /// <summary>Provider-level restart requirement (e.g. a pending feature install). <c>null</c> = unknown.</summary>
    public bool? RestartRequired { get; init; }

    /// <summary>Non-fatal read problems (one per section that could not be read).</summary>
    public IReadOnlyList<string> Issues { get; init; } = Array.Empty<string>();

    /// <summary>Set when <see cref="Outcome"/> is <see cref="ProbeOutcome.Failed"/>.</summary>
    public string? Error { get; init; }

    public static ProviderState Failure(string providerId, string error, string source = "none") => new()
    {
        ProviderId = providerId,
        Outcome = ProbeOutcome.Failed,
        Source = source,
        Error = error,
    };

    public VolumeProviderState? FindVolume(string volume) =>
        Volumes.FirstOrDefault(v => string.Equals(v.Volume, volume, StringComparison.OrdinalIgnoreCase));
}

/// <summary>Request to change the next-session configuration. <c>null</c> filter = leave the filter alone.</summary>
public sealed record NextSessionRequest(bool? FilterEnabled, IReadOnlyDictionary<string, bool> VolumeProtection);

/// <summary>Request to change overlay settings. <c>null</c> members are left unchanged.</summary>
public sealed record OverlayRequest(OverlayType? Type, int? MaxSizeMb, int? WarningThresholdMb, int? CriticalThresholdMb);

/// <summary>One step of a provider operation, for diagnostics.</summary>
public sealed record ProviderStep(string Name, bool Ok, string? Detail = null);

/// <summary>Outcome of a mutating provider call.</summary>
public sealed class ProviderOpResult
{
    private ProviderOpResult(bool success, string? errorCode, string? message, IReadOnlyList<ProviderStep> steps)
    {
        Success = success;
        ErrorCode = errorCode;
        Message = message;
        Steps = steps;
    }

    public bool Success { get; }

    /// <summary>A contract error code when <see cref="Success"/> is false.</summary>
    public string? ErrorCode { get; }

    public string? Message { get; }

    public IReadOnlyList<ProviderStep> Steps { get; }

    public static ProviderOpResult Ok(IReadOnlyList<ProviderStep>? steps = null) =>
        new(true, null, null, steps ?? Array.Empty<ProviderStep>());

    public static ProviderOpResult Fail(string errorCode, string message, IReadOnlyList<ProviderStep>? steps = null) =>
        new(false, errorCode, message, steps ?? Array.Empty<ProviderStep>());

    /// <summary>Convenience for providers that cannot do anything (the native provider in this build).</summary>
    public static ProviderOpResult Unavailable(string providerId, string detail) =>
        Fail(ErrorCodes.ProviderUnavailable, $"Provider '{providerId}' is unavailable: {detail}");
}

/// <summary>The kind of an exclusion.</summary>
public enum ExclusionKind
{
    File,
    Registry,
}

/// <summary>One normalised exclusion handed to a provider.</summary>
public sealed record ExclusionEntry(ExclusionKind Kind, string Path)
{
    /// <summary>Where the entry came from (<c>preset:&lt;name&gt;</c>, <c>config</c>, <c>engine</c>).</summary>
    public string Source { get; init; } = "config";

    /// <summary>Engine-required entries (its own state directories) can never be removed by configuration.</summary>
    public bool EngineRequired { get; init; }
}

/// <summary>
/// The read-only half of a provider: capability detection and state readback. The agent's in-process probe depends on this
/// interface only, so it cannot call a mutating method (a compile time guarantee that probing never changes anything).
/// </summary>
public interface IReadOnlyProtectionProvider
{
    /// <summary><c>uwf</c> or <c>native</c>.</summary>
    string Id { get; }

    /// <summary>Capability detection with a contract reason code. Never throws for expected failures.</summary>
    Task<ProviderCapability> DetectAsync(CancellationToken cancellationToken);

    /// <summary>Reads current and next session state for the filter, the given volumes, overlay and exclusions.</summary>
    Task<ProviderState> ReadStateAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken);
}

/// <summary>
/// A protection backend. Implementations: <see cref="Uwf.UwfProtectionProvider"/> (Windows Unified Write Filter) and
/// <see cref="Native.NativeProtectionProvider"/> (detection only in this build: the kernel driver is a pass-through prototype that protects nothing).
/// All reads are tri-state and all mutating calls must be followed by a readback by the caller before it claims success.
/// </summary>
public interface IProtectionProvider : IReadOnlyProtectionProvider
{
    /// <summary>Configures the NEXT session: filter on/off and volume protection.</summary>
    Task<ProviderOpResult> ConfigureNextSessionAsync(NextSessionRequest request, CancellationToken cancellationToken);

    /// <summary>
    /// Overlay type/size (next session) and thresholds. A type or size can only be CHANGED while the filter is disabled in the current
    /// session: while it is enabled a provider may accept one that already is the next-session value (nothing changes) and must refuse
    /// a different one with <c>state_conflict</c>. The engine does not rely on that tolerance: it checks first, and leaves an unchanged
    /// type or size out of the request. Thresholds can be set in either state.
    /// </summary>
    Task<ProviderOpResult> ConfigureOverlayAsync(OverlayRequest request, CancellationToken cancellationToken);

    /// <summary>Adds exclusions (effective at the next restart). Already present entries are not an error.</summary>
    Task<ProviderOpResult> AddExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken);

    /// <summary>Removes exclusions (effective at the next restart). Missing entries are not an error.</summary>
    Task<ProviderOpResult> RemoveExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken);

    /// <summary>Commits a file from the overlay to the physical volume (current session, filter active).</summary>
    Task<ProviderOpResult> CommitFileAsync(string path, CancellationToken cancellationToken);

    /// <summary>Commits a registry key (and optionally a single value) from the overlay.</summary>
    Task<ProviderOpResult> CommitRegistryAsync(string registryKey, string? valueName, CancellationToken cancellationToken);

    /// <summary>Enables/disables the provider's servicing mode for the next session.</summary>
    Task<ProviderOpResult> SetServicingModeAsync(bool enabled, CancellationToken cancellationToken);

    /// <summary>Installs the provider's prerequisite (for UWF: the optional Windows feature). May require a restart.</summary>
    Task<ProviderOpResult> EnsureFeatureInstalledAsync(CancellationToken cancellationToken);

    /// <summary>Restarts the machine through the provider (safe even when the overlay is full).</summary>
    Task<ProviderOpResult> SafeRestartAsync(CancellationToken cancellationToken);

    /// <summary>
    /// Restart-required detection: true when the current session differs from the configured next session
    /// (or the provider has a pending prerequisite). <c>null</c> when it cannot be determined.
    /// </summary>
    async Task<bool?> IsRestartRequiredAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken)
    {
        var state = await ReadStateAsync(volumes, cancellationToken).ConfigureAwait(false);
        return ProviderStateAnalysis.RestartRequired(state);
    }
}
