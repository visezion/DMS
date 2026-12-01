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

    /// <summary>Native provider only: what the driver reports about this volume (<c>null</c> for UWF and when nothing was read).</summary>
    public DriverVolumeDetail? Driver { get; init; }
}

/// <summary>
/// The native driver's per volume facts, carried to the report's <c>volumes[]</c> entry. Every member is <c>null</c> when it was not read.
/// <see cref="DriverState"/> is <c>pass_through</c>, <c>protected</c>, <c>protection_failed</c> or <c>not_attached</c>.
/// </summary>
public sealed record DriverVolumeDetail
{
    public string? InstanceId { get; init; }
    public string? DriverState { get; init; }
    public double? OverlayMaxMb { get; init; }
    public double? OverlayUsedMb { get; init; }
    public string? OverlayStatus { get; init; }
    public long? WritesRedirected { get; init; }
    public long? WritesFailed { get; init; }
    public long? ReadsServed { get; init; }
    public string? LastError { get; init; }

    // ---- protocol 3 (PHASE6_DESIGN.md section 9); every member is null when the driver did not report it ----

    public bool? IsSystem { get; init; }

    /// <summary><c>ram</c> or <c>disk</c>.</summary>
    public string? OverlayType { get; init; }

    /// <summary><c>frozen</c>, <c>thawed</c> or <c>thawed_restarts</c> (the current session).</summary>
    public string? SessionMode { get; init; }

    /// <summary><c>frozen</c>, <c>thawed</c> or <c>thawed_restarts</c> (the control block now: what the next boot does).</summary>
    public string? NextMode { get; init; }

    public int? ThawRestartsRemaining { get; init; }

    /// <summary><c>ok</c>, <c>fail_safe_default</c>, <c>read_error</c> or <c>no_layout</c>.</summary>
    public string? ControlStatus { get; init; }

    public bool? OverlayEncrypted { get; init; }

    public double? PassThroughMb { get; init; }

    public bool? LayoutValid { get; init; }
}

/// <summary>A problem a provider found that belongs in the report's <c>errors[]</c> (for example <c>layout_moved</c>).</summary>
public sealed record ProviderProblem(string Code, string Message, bool Critical);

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

    /// <summary>
    /// A status the provider itself computed (the native driver reports a usage level per volume). When set, it is used instead of
    /// deriving one from consumption and thresholds.
    /// </summary>
    public OverlayStatus? ReportedStatus { get; init; }

    /// <summary>
    /// The sizes only matter while some volume is (or will be) protected. The native provider sets this when neither session protects a
    /// volume, so a configured budget that nothing uses yet does not read as "restart required".
    /// </summary>
    public bool IgnoreSizeInRestartCheck { get; init; }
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

    /// <summary>Native provider: the persistent spaces and the state space (report <c>persistent_spaces[]</c>).</summary>
    public IReadOnlyList<Native.PersistentSpaceStatusEntry> PersistentSpaces { get; init; } = Array.Empty<Native.PersistentSpaceStatusEntry>();

    /// <summary>
    /// Native provider: engine directories that are durable in the CURRENT session although their volume is write-protected, because they are
    /// junctions into the attached state space (see <see cref="Engine.StateDurability"/>). Empty for every other provider.
    /// </summary>
    public IReadOnlyList<string> DurablePathsCurrent { get; init; } = Array.Empty<string>();

    /// <summary>Native provider: <c>layout_moved</c>, <c>state_space_unavailable</c>.</summary>
    public IReadOnlyList<ProviderProblem> Problems { get; init; } = Array.Empty<ProviderProblem>();

    /// <summary>Non-fatal read problems (one per section that could not be read).</summary>
    public IReadOnlyList<string> Issues { get; init; } = Array.Empty<string>();

    /// <summary>The vhdx provider's boot facts (the report's <c>boot</c> object); <c>null</c> for every other provider.</summary>
    public BootReport? Boot { get; init; }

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

/// <summary>
/// Request to change the next-session configuration. <c>null</c> filter = leave the filter alone. <see cref="Mode"/> and <see cref="ThawRestarts"/>
/// say WHICH mode the engine is applying (the native provider writes it into the control block: thawed restarts is mode 3 with a count; the
/// maintenance, locked, audit and emergency modes set the control flags). UWF ignores them.
/// </summary>
public sealed record NextSessionRequest(bool? FilterEnabled, IReadOnlyDictionary<string, bool> VolumeProtection)
{
    public RequestedMode? Mode { get; init; }

    public int? ThawRestarts { get; init; }
}

/// <summary>One persistent space the engine wants on a host volume.</summary>
public sealed record PersistentSpaceRequest(string Id, string? Label, int SizeMb, string? DriveLetter, bool Hidden, string? HostVolume);

/// <summary>The persistent spaces a configuration wants (the complete list: spaces that are not in it are deleted).</summary>
public sealed record PersistentSpacesRequest(IReadOnlyList<PersistentSpaceRequest> Spaces, IReadOnlyCollection<string> ProtectedVolumes);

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

    /// <summary>Structured details of a failure (for example <c>reason</c>), merged into the error's <c>details</c> by the engine.</summary>
    public IReadOnlyDictionary<string, object?>? Details { get; private init; }

    public ProviderOpResult WithDetails(IReadOnlyDictionary<string, object?> details) =>
        new(Success, ErrorCode, Message, Steps) { Details = details };

    public static ProviderOpResult Ok(IReadOnlyList<ProviderStep>? steps = null) =>
        new(true, null, null, steps ?? Array.Empty<ProviderStep>());

    public static ProviderOpResult Fail(string errorCode, string message, IReadOnlyList<ProviderStep>? steps = null) =>
        new(false, errorCode, message, steps ?? Array.Empty<ProviderStep>());

    /// <summary>Convenience for an operation a provider does not support.</summary>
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
    /// <summary>The wire id (see <see cref="ProviderCatalog"/>): <c>uwf</c>, <c>native</c>, <c>vhdx</c> or <c>recovery</c>.</summary>
    string Id { get; }

    /// <summary>Capability detection with a contract reason code. Never throws for expected failures.</summary>
    Task<ProviderCapability> DetectAsync(CancellationToken cancellationToken);

    /// <summary>Reads current and next session state for the filter, the given volumes, overlay and exclusions.</summary>
    Task<ProviderState> ReadStateAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken);
}

/// <summary>What a provider's self-repair did (the native provider removes a filter entry that names a driver which is not installed).</summary>
public sealed record ProviderRepairResult(IReadOnlyList<string> Removed, IReadOnlyList<string> Failed)
{
    public static ProviderRepairResult None { get; } = new(Array.Empty<string>(), Array.Empty<string>());
}

/// <summary>
/// A protection backend. Implementations: <see cref="Uwf.UwfProtectionProvider"/> (Windows Unified Write Filter) and
/// <see cref="Native.NativeProtectionProvider"/> (the DMS Freeze volume filter driver, RAM overlay).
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

    /// <summary>
    /// Engine-visible behaviours that used to be keyed on provider ids (preflight severity, prerequisite install, thaw without the prerequisite).
    /// The default comes from <see cref="ProviderCatalog"/> by <see cref="IReadOnlyProtectionProvider.Id"/>, so uwf and native keep exactly today's
    /// behaviour; a new provider overrides this or adds a catalog entry and needs no engine edit.
    /// </summary>
    ProviderBehavior Behavior => ProviderCatalog.BehaviorFor(Id);

    /// <summary>
    /// False for a block level provider that cannot exclude paths or registry keys (the native driver). The engine then does not ask it
    /// to add or remove exclusions: entries on volumes that are not protected are trivially "excluded", entries on a protected volume are refused.
    /// </summary>
    bool SupportsExclusions => true;

    /// <summary>
    /// True when the overlay type and size can only change while the filter is off in the current session (UWF). The native driver reads
    /// its overlay size when a volume starts, so changing the configured size while frozen is safe and takes effect at the next start.
    /// </summary>
    bool OverlayChangeNeedsFilterOff => true;

    /// <summary>
    /// Validates the volumes a frozen configuration would protect BEFORE anything is changed (so a refusal never leaves a half applied
    /// configuration). Providers with nothing to check return success.
    /// </summary>
    Task<ProviderOpResult> PreflightProtectionAsync(IReadOnlyCollection<string> protectVolumes, CancellationToken cancellationToken) =>
        Task.FromResult(ProviderOpResult.Ok());

    /// <summary>
    /// Removes configuration that could do harm without the provider working (native: a volume filter entry whose driver is not installed would
    /// keep the volume from starting). Runs as SYSTEM at engine start and before a configuration is applied. Default: nothing to repair.
    /// </summary>
    Task<ProviderRepairResult> RepairAsync(CancellationToken cancellationToken) => Task.FromResult(ProviderRepairResult.None);

    /// <summary>
    /// True when the provider keeps the engine's own data directory durable on a volume it protects without exclusions (the native provider moves
    /// them into the state space of a system volume it protects). The readiness gate of the provider decides WHEN that has happened.
    /// </summary>
    bool CanPersistEngineData(string path) => false;

    /// <summary>True when the provider can host persistent spaces (the native provider; the driver's capabilities are checked when they are configured).</summary>
    bool SupportsPersistentSpaces => false;

    /// <summary>
    /// Creates, keeps and deletes the persistent spaces of the configuration (the list is complete). Only possible while the host volume is thawed
    /// (<c>state_conflict</c>, <c>details.reason = persistent_space_requires_thawed</c>); a list that already is what exists changes nothing.
    /// </summary>
    Task<ProviderOpResult> ConfigurePersistentSpacesAsync(PersistentSpacesRequest request, CancellationToken cancellationToken) =>
        Task.FromResult(request.Spaces.Count == 0
            ? ProviderOpResult.Ok()
            : ProviderOpResult.Unavailable(Id, "persistent spaces are not supported by this provider"));

    /// <summary>
    /// Removes the provider's persistent configuration of a volume (native: the layout of a volume, in a thawed session; the files follow at the next
    /// start). A volume the provider has nothing for is a success.
    /// </summary>
    Task<ProviderOpResult> ReleaseVolumeAsync(string volume, CancellationToken cancellationToken) => Task.FromResult(ProviderOpResult.Ok());

    /// <summary>
    /// Runs once at engine start, after the state is open: the native provider verifies the extents of its persistent area files against the
    /// layout (<c>layout_moved</c>), attaches the persistent spaces and finishes removals that were waiting for a restart. Never throws.
    /// </summary>
    Task OnEngineStartAsync(CancellationToken cancellationToken) => Task.CompletedTask;

    /// <summary>
    /// Periodic upkeep, called after the provider's start hook and by the engine's verification loop (every few minutes): the vhdx provider repairs
    /// boot configuration tampering, checks baseline integrity and the host volume's free space. Returns the reason why the machine must restart now
    /// (the engine records an immediate restart intent, which goes through the normal restart path and its loop guard), or <c>null</c>. Never throws.
    /// </summary>
    Task<string?> MaintainAsync(CancellationToken cancellationToken) => Task.FromResult<string?>(null);

    /// <summary>Installs the provider's prerequisite (for UWF: the optional Windows feature; for native: the driver package). May require a restart.</summary>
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

/// <summary>An event a provider wants the engine to record (the engine adds the id and the time).</summary>
public sealed record ProviderEventNote(string Type, Models.EventSeverity Severity, IReadOnlyDictionary<string, object?> Details);

/// <summary>Optional: a provider whose tunables come from the policy (applied at start and at every configure, no restart needed).</summary>
public interface IProviderTunables
{
    /// <summary>Applies the configuration's <c>host_space</c> and <c>baseline</c> (<c>null</c> = defaults).</summary>
    void ApplyTunables(Models.HostSpaceConfig? hostSpace, Models.BaselineConfig? baseline);
}

/// <summary>Optional: a provider whose restart requests are bounded by its OWN guard, so that the generic restart-loop guard must not block or count them (the vhdx refreeze completion).</summary>
public interface IProviderRestartExemption
{
    bool IsRestartGuardExempt(string reason);
}

/// <summary>
/// Optional: a provider that can throw away the changes made in a thawed (maintenance) session and go back to the protected baseline
/// (the vhdx provider's discard of the thaw child). The engine's <c>discard_maintenance</c> operation needs it.
/// </summary>
public interface IProviderDiscardThaw
{
    Task<ProviderOpResult> DiscardThawAsync(CancellationToken cancellationToken);
}

/// <summary>Optional: a provider that has things to report on its own (the engine asks once at start).</summary>
public interface IProviderEventSource
{
    Task<IReadOnlyList<ProviderEventNote>> TakeEventsAsync(CancellationToken cancellationToken);
}
