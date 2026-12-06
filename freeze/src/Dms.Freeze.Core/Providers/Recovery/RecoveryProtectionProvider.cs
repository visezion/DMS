using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Platform;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Core.Providers.Vhdx.Install;

namespace Dms.Freeze.Core.Providers.Recovery;

/// <summary>
/// The <c>recovery</c> provider (EXPERIMENTAL, lab only; replaces the stub): re-image recovery from a customer-built WinPE. It is an OPERATIONS provider: it never protects a volume live, so
/// <see cref="DetectAsync"/> reports <c>available = false</c> with <see cref="ProviderReason.OperationOnly"/> and its readiness in <c>details</c>; every protection call is refused with
/// <c>provider_unavailable</c> (selecting it as the protection provider can never claim protection). The operations are on <see cref="Manager"/> and reach the wire as the
/// <c>protection_recovery_*</c> jobs of RECOVERY_PROVIDER_CONTRACT.md.
/// </summary>
public sealed class RecoveryProtectionProvider : IProtectionProvider
{
    public RecoveryProtectionProvider(RecoveryManager manager) => Manager = manager;

    public string Id => ProviderCatalog.Recovery;

    public RecoveryManager Manager { get; }

    /// <summary>Wires the real services (bcdedit, manage-bde, DISM, VSS, file system).</summary>
    public static RecoveryProtectionProvider CreateDefault(IProcessRunner runner, IRegistryAccess registry, IPlatform platform, ISystemInfo systemInfo, string engineVersion, RecoveryOptions? options = null)
    {
        _ = registry;
        return new RecoveryProtectionProvider(CreateManager(runner, platform, systemInfo, engineVersion, options));
    }

    public static RecoveryManager CreateManager(IProcessRunner runner, IPlatform platform, ISystemInfo systemInfo, string engineVersion, RecoveryOptions? options = null) =>
        new(new WindowsRecoveryHost(), new BcdEditBootConfigurationStore(runner, platform), new BcdEditRecoveryEntryWriter(runner, platform), new ManageBdeController(runner, platform),
            systemInfo, platform, SystemClock.Instance, runner, new WindowsShadowCopyService(runner, platform), new DismImagingService(runner, platform), options, engineVersion);

    /// <summary>The manager the console uses (works on this machine, not through the engine, like <c>dmsfreeze vhdx</c>).</summary>
    public static RecoveryManager CreateConsoleManager(string engineVersion)
    {
        var runner = new SystemProcessRunner();
        var platform = new WindowsPlatform();
        var systemInfo = new WindowsSystemInfo(new WindowsRegistryAccess(), runner, platform);
        return CreateManager(runner, platform, systemInfo, engineVersion);
    }

    public async Task<ProviderCapability> DetectAsync(CancellationToken cancellationToken)
    {
        ProviderDescriptor? descriptor = ProviderCatalog.Find(Id);
        var details = new Dictionary<string, object?>
        {
            ["display_name"] = descriptor?.DisplayName ?? Id,
            ["stability"] = descriptor?.StabilityWire ?? "experimental",
            ["implemented"] = true,
            ["operation_only"] = true,
            ["lab_only"] = true,
        };

        try
        {
            RecoveryPreflight pre = await Manager.PreflightAsync(cancellationToken).ConfigureAwait(false);
            RecoveryStatus status = await Manager.StatusAsync(cancellationToken).ConfigureAwait(false);
            details["winpe_present"] = pre.WinPePresent;
            details["winpe_hash_ok"] = pre.WinPeHashOk;
            details["baseline_present"] = pre.BaselinePresent;
            details["baseline_hash_ok"] = pre.BaselineHashOk;
            details["adk_present"] = pre.AdkRoot is not null;
            details["bitlocker"] = pre.BitLocker;
            details["host_free_mb"] = pre.HostFreeMb;
            details["can_reimage"] = pre.CanReimage;
            details["can_capture"] = pre.CanCapture;
            details["can_build_winpe"] = pre.CanBuildWinPe;
            details["baselines"] = status.Baselines.Select(b => new Dictionary<string, object?> { ["id"] = b.Id, ["size_bytes"] = b.SizeBytes, ["created_at"] = b.CreatedAt, ["sha256"] = b.Sha256 }).ToArray();
            details["pending_op"] = status.Pending is { } p ? new Dictionary<string, object?> { ["op"] = p.Op, ["baseline_id"] = p.BaselineId, ["requested_at"] = p.RequestedAt, ["armed"] = status.BootSequenceArmed } : null;
            details["last_result"] = status.LastResult is { } r ? new Dictionary<string, object?> { ["op"] = r.Op, ["ok"] = r.Ok, ["message"] = r.Message, ["finished_at"] = r.FinishedAt, ["baseline_id"] = r.BaselineId } : null;
            details["checks"] = pre.Checks.Select(c => new Dictionary<string, object?> { ["id"] = c.Id, ["status"] = c.Status, ["detail"] = c.Detail }).ToArray();
            details["problems"] = status.Problems;
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            details["probe_error"] = ex.Message;
            return new ProviderCapability(Id, false, ProviderReason.ProbeFailed, details);
        }

        return new ProviderCapability(Id, false, ProviderReason.OperationOnly, details);
    }

    public Task<ProviderState> ReadStateAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken) =>
        Task.FromResult(ProviderState.Failure(Id, "the recovery provider does not protect volumes; it reports through providers[].details"));

    private Task<ProviderOpResult> Refuse() => Task.FromResult(ProviderOpResult.Unavailable(Id, ProviderReason.OperationOnly.ToWire()));

    public Task<ProviderOpResult> ConfigureNextSessionAsync(NextSessionRequest request, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> ConfigureOverlayAsync(OverlayRequest request, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> AddExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> RemoveExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> CommitFileAsync(string path, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> CommitRegistryAsync(string registryKey, string? valueName, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> SetServicingModeAsync(bool enabled, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> EnsureFeatureInstalledAsync(CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> SafeRestartAsync(CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> PreflightProtectionAsync(IReadOnlyCollection<string> protectVolumes, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> ConfigurePersistentSpacesAsync(PersistentSpacesRequest request, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> ReleaseVolumeAsync(string volume, CancellationToken cancellationToken) => Refuse();
}
