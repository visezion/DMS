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
public sealed class VhdxProtectionProvider : IProtectionProvider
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
        IProcessRunner runner, IRegistryAccess registry, IPlatform platform, ISystemInfo systemInfo, IRestartExecutor? restart, string engineRoot, VhdxOptions? options = null)
    {
        var host = new WindowsVhdxHost(runner, platform);
        var bcd = new BcdEditBootConfigurationStore(runner, platform);
        var disks = new FallbackDifferencingDiskService(new Native.WindowsVirtualDiskService(runner, platform), new DiskpartDifferencingDiskService(runner, platform));
        var links = new VhdxStateLinks(new Native.WindowsStateDirectoryOps(runner, platform), engineRoot, Path.Combine(platform.ProgramDataDirectory, "DMS", "Agent", "state"));
        var manager = new VhdxSessionManager(bcd, disks, host, systemInfo, registry, platform, SystemClock.Instance, links, options ?? new VhdxOptions());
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
        details["native_boot"] = obs.Facts.Readable ? obs.Slot != VhdxSlot.Other : null;
        details["host_volume"] = obs.Facts.HostLetter;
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

        details["booted_from"] = obs.Slot.ToString().ToLowerInvariant();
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

    public Task<string?> MaintainAsync(CancellationToken cancellationToken) => _manager.MaintainAsync(cancellationToken);

    /// <summary>Maintenance rollback: forget the thaw child and return to frozen children of the current version.</summary>
    public Task<ProviderOpResult> DiscardThawAsync(CancellationToken cancellationToken) => _manager.DiscardThawAsync(cancellationToken);

    /// <summary>Baseline rollback to an older version (frozen session only).</summary>
    public Task<ProviderOpResult> RollbackBaselineAsync(int version, CancellationToken cancellationToken) => _manager.RollbackBaselineAsync(version, cancellationToken);
}
