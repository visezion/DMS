using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>
/// The DMS Native Protection Provider (<c>vhdx</c>, experimental, certificate-free): Windows boots natively from a differencing child of a baseline VHDX
/// on the host volume; every frozen session starts from a clean child, a thaw runs on a persistent thaw child that a two step refreeze promotes to the
/// next baseline version. Mechanism and power-loss analysis: <c>VHDX_PROVIDER_DESIGN.md</c>; report contract: <c>VHDX_PROVIDER_CONTRACT.md</c>.
/// <para>
/// Not part of <c>auto</c> (catalog); selected only with <c>provider: "vhdx"</c>. The state machine is <see cref="VhdxSessionManager"/>; this class adapts
/// it to <see cref="IProtectionProvider"/>. Protection is never claimed without a readback of the boot configuration (<c>FilterNext</c> is read from the
/// BCD's default entry, <c>FilterCurrent</c> from the disk Windows is actually running from).
/// </para>
/// </summary>
public sealed class VhdxProtectionProvider : IProtectionProvider, IProviderEventSource, IProviderTunables, IProviderRestartExemption, IProviderDiscardThaw
{
    private readonly VhdxSessionManager _manager;
    private readonly IPlatform _platform;
    private readonly ISystemInfo _systemInfo;
    private readonly IRestartExecutor? _restart;
    private readonly FallbackDifferencingDiskService? _creation;

    public VhdxProtectionProvider(
        VhdxSessionManager manager, IPlatform platform, ISystemInfo systemInfo, IRestartExecutor? restart = null, FallbackDifferencingDiskService? creation = null)
    {
        _manager = manager;
        _platform = platform;
        _systemInfo = systemInfo;
        _restart = restart;
        _creation = creation;
    }

    public string Id => ProviderCatalog.Vhdx;

    public VhdxSessionManager Manager => _manager;

    /// <summary>
    /// The production wiring: bcdedit for the BCD, VirtDisk then diskpart for children, PowerShell for the boot facts, junctions for the state
    /// directories (<paramref name="engineRoot"/> = <c>C:\ProgramData\DMS\Freeze</c>).
    /// </summary>
    public static VhdxProtectionProvider CreateDefault(
        IProcessRunner runner, IRegistryAccess registry, IPlatform platform, ISystemInfo systemInfo, IRestartExecutor? restart, string engineRoot, VhdxOptions? options = null, Action<string>? log = null)
    {
        var host = new WindowsVhdxHost(runner, platform);
        var bcd = new BcdEditBootConfigurationStore(runner, platform);
        var disks = new FallbackDifferencingDiskService(new Native.WindowsVirtualDiskService(runner, platform), new DiskpartDifferencingDiskService(runner, platform));
        var links = new VhdxStateLinks(new Native.WindowsStateDirectoryOps(runner, platform), engineRoot, Path.Combine(platform.ProgramDataDirectory, "DMS", "Agent", "state"));
        var manager = new VhdxSessionManager(bcd, disks, host, systemInfo, registry, platform, SystemClock.Instance, links, options ?? new VhdxOptions(), new WindowsHostSecurity(runner, platform), new WindowsBootEventLog(runner, platform)) { Log = log };
        return new VhdxProtectionProvider(manager, platform, systemInfo, restart, disks);
    }

    public bool SupportsExclusions => false;

    public bool OverlayChangeNeedsFilterOff => false;

    public bool CanPersistEngineData(string path) =>
        _manager.DurablePaths.Any(p => path.TrimEnd('\\').StartsWith(p.TrimEnd('\\'), StringComparison.OrdinalIgnoreCase));

    public async Task<ProviderCapability> DetectAsync(CancellationToken cancellationToken)
    {
        ProviderDescriptor descriptor = ProviderCatalog.Find(Id)!;
        var details = new Dictionary<string, object?>
        {
            ["display_name"] = descriptor.DisplayName,
            ["stability"] = descriptor.StabilityWire,
            ["implemented"] = true,
            ["bitlocker_compatible"] = false,
        };

        if (!_platform.IsWindows)
        {
            return new ProviderCapability(Id, false, ProviderReason.NotWindows, details);
        }

        VhdxObservation obs = await _manager.ObserveAsync(cancellationToken, readBcd: false).ConfigureAwait(false);
        details["host_space"] = new Dictionary<string, object?>
        {
            ["warning_free_mb"] = _manager.Options.WarningFreeMb,
            ["critical_free_mb"] = _manager.Options.CriticalFreeMb,
            ["reserve_mb"] = _manager.Options.ReserveMb,
            ["reserve_mb_present"] = _manager.Guard.ReservePresent(obs.Paths),
            ["updates_paused"] = _manager.Guard.UpdatesPaused(obs.Paths),
        };
        details["baseline"] = new Dictionary<string, object?> { ["keep_versions"] = _manager.Options.KeepVersions };
        details["native_boot"] = obs.Facts.Readable ? obs.Slot != VhdxSlot.Other : null;
        details["host_volume"] = obs.Facts.HostLetter;
        if ((await _manager.ReadServiceOpResultAsync(false, cancellationToken).ConfigureAwait(false)).Result is { } serviceOp)
        {
            details["service_op"] = ServiceOpDetails(serviceOp);
        }
        if (!obs.Facts.Readable)
        {
            details["error"] = obs.Facts.Error;
            return new ProviderCapability(Id, false, ProviderReason.ProbeFailed, details);
        }

        SystemFacts facts = await _systemInfo.GetFactsAsync(cancellationToken).ConfigureAwait(false);
        if (facts.EditionId is { } edition && edition.StartsWith("Core", StringComparison.OrdinalIgnoreCase))
        {
            return new ProviderCapability(Id, false, ProviderReason.EditionUnsupported, details);
        }

        if (obs.Slot == VhdxSlot.Other)
        {
            return new ProviderCapability(Id, false, ProviderReason.BootEnvironmentNotReady, details);
        }

        details["booted_from"] = VhdxPaths.Wire(obs.Slot);
        return new ProviderCapability(Id, true, ProviderReason.Ok, details,
            ProviderFeatures.VolumeProtection | ProviderFeatures.Overlay | ProviderFeatures.SafeRestart);
    }

    public Task<ProviderState> ReadStateAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken) =>
        _manager.ReadStateAsync(volumes, _creation?.LastCreateMethod, cancellationToken);

    public Task<ProviderOpResult> ConfigureNextSessionAsync(NextSessionRequest request, CancellationToken cancellationToken) =>
        _manager.ConfigureAsync(request, cancellationToken);

    public Task<ProviderOpResult> PreflightProtectionAsync(IReadOnlyCollection<string> protectVolumes, CancellationToken cancellationToken) =>
        _manager.PreflightAsync(protectVolumes, cancellationToken);

    public Task<ProviderOpResult> ConfigureOverlayAsync(OverlayRequest request, CancellationToken cancellationToken) =>
        Task.FromResult(request.Type is not null || request.MaxSizeMb is not null
            ? ProviderOpResult.Fail(ErrorCodes.InvalidRequest,
                    "The vhdx provider has no overlay type or size: changes live in a differencing child on the host volume (its limit is the host volume's free space).")
                .WithDetails(new Dictionary<string, object?> { ["reason"] = "overlay_not_supported" })
            : ProviderOpResult.Ok([new ProviderStep("overlay_thresholds", true, "ignored: the host volume's free space thresholds apply")]));

    public Task<ProviderOpResult> AddExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken) =>
        Task.FromResult(entries.Count == 0 ? ProviderOpResult.Ok() : ProviderOpResult.Unavailable(Id, "exclusions do not exist for this provider (use persistent folders)"));

    public Task<ProviderOpResult> RemoveExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken) =>
        Task.FromResult(entries.Count == 0 ? ProviderOpResult.Ok() : ProviderOpResult.Unavailable(Id, "exclusions do not exist for this provider"));

    public Task<ProviderOpResult> CommitFileAsync(string path, CancellationToken cancellationToken) =>
        Task.FromResult(ProviderOpResult.Unavailable(Id, "committing a file out of a differencing child is not supported; thaw, change, refreeze"));

    public Task<ProviderOpResult> CommitRegistryAsync(string registryKey, string? valueName, CancellationToken cancellationToken) =>
        Task.FromResult(ProviderOpResult.Unavailable(Id, "committing a registry key is not supported; thaw, change, refreeze"));

    public Task<ProviderOpResult> SetServicingModeAsync(bool enabled, CancellationToken cancellationToken) =>
        Task.FromResult(ProviderOpResult.Unavailable(Id, "a servicing mode does not exist for this provider; use maintenance (thaw, update, refreeze)"));

    public Task<ProviderOpResult> EnsureFeatureInstalledAsync(CancellationToken cancellationToken) =>
        Task.FromResult(ProviderOpResult.Unavailable(Id, "the provider has no installable prerequisite"));

    /// <summary>A restart discards the session of a frozen child, so a nearly full host volume is relieved by an ordinary restart without delay.</summary>
    public async Task<ProviderOpResult> SafeRestartAsync(CancellationToken cancellationToken)
    {
        if (_restart is null)
        {
            return ProviderOpResult.Unavailable(Id, "no restart executor is available");
        }

        RestartExecution result = await _restart.ScheduleAsync(0, "DMS Freeze: the host volume is full; restarting discards this session.", cancellationToken).ConfigureAwait(false);
        return result.Scheduled
            ? ProviderOpResult.Ok([new ProviderStep("restart", true, result.AlreadyScheduled ? "already scheduled" : "scheduled")])
            : ProviderOpResult.Fail(ErrorCodes.InternalError, result.Error ?? "the restart could not be scheduled");
    }

    public Task OnEngineStartAsync(CancellationToken cancellationToken) => _manager.StartAsync(cancellationToken);

    /// <summary>The policy's thresholds and kept versions, effective at once (<c>null</c> = the defaults).</summary>
    public void ApplyTunables(HostSpaceConfig? hostSpace, BaselineConfig? baseline)
    {
        var defaults = new VhdxOptions();
        _manager.Options.WarningFreeMb = hostSpace?.WarningFreeMb ?? defaults.WarningFreeMb;
        _manager.Options.CriticalFreeMb = hostSpace?.CriticalFreeMb ?? defaults.CriticalFreeMb;
        _manager.Options.ReserveMb = hostSpace?.ReserveMb ?? defaults.ReserveMb;
        _manager.Options.KeepVersions = baseline?.KeepVersions ?? defaults.KeepVersions;
    }

    /// <summary>The restart that completes a refreeze is bounded by the dedicated refreeze-loop guard (2 restarts + one after a repair, per control state), not by the generic one.</summary>
    public bool IsRestartGuardExempt(string reason) => reason.StartsWith("refreeze:", StringComparison.Ordinal);

    private static Dictionary<string, object?> ServiceOpDetails(Install.ServiceOpResult result) => new()
    {
        ["op"] = result.Op,
        ["ok"] = result.Ok,
        ["message"] = result.Message,
        ["finished_at"] = FreezeJson.FormatTimestamp(result.FinishedAt),
        ["requested_by"] = result.RequestedBy,
        ["reported"] = result.ReportedAt is not null,
    };

    /// <summary>The result of a service-OS operation (the helper task of a converted PC), once: the engine records it as the event <c>native_service_op</c>.</summary>
    public async Task<IReadOnlyList<ProviderEventNote>> TakeEventsAsync(CancellationToken cancellationToken)
    {
        var notes = new List<ProviderEventNote>(_manager.Guard.Drain());
        (Install.ServiceOpResult? result, bool fresh) = await _manager.ReadServiceOpResultAsync(true, cancellationToken).ConfigureAwait(false);
        if (result is not null && fresh)
        {
            notes.Add(new ProviderEventNote("native_service_op", result.Ok ? EventSeverity.Info : EventSeverity.Warning, ServiceOpDetails(result)));
        }

        return notes;
    }

    public Task<string?> MaintainAsync(CancellationToken cancellationToken) => _manager.MaintainAsync(cancellationToken);

    /// <summary>Maintenance rollback: forget the thaw child and return to frozen children of the current version.</summary>
    public Task<ProviderOpResult> DiscardThawAsync(CancellationToken cancellationToken) => _manager.DiscardThawAsync(cancellationToken);

    /// <summary>Boots recovery once (<c>service-os</c>): the next restart boots the remembered original loader entry, which is not displayed in the (hidden) boot menu.</summary>
    public Task<ProviderOpResult> BootOnceAsync(string target, CancellationToken cancellationToken) => _manager.BootOnceAsync(target, cancellationToken);

    /// <summary>Baseline rollback to an older version (frozen session only).</summary>
    public Task<ProviderOpResult> RollbackBaselineAsync(int version, CancellationToken cancellationToken) => _manager.RollbackBaselineAsync(version, cancellationToken);
}
