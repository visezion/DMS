using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Platform;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Core.Providers.Stub;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Core.Providers.Uwf;

namespace Dms.Freeze.Core.Reporting;

/// <summary>Options of the read-only probe.</summary>
public sealed class ProbeOptions
{
    /// <summary>Overall time budget. When it runs out the probe returns what it has plus a <c>timeout</c> error.</summary>
    public TimeSpan Timeout { get; init; } = TimeSpan.FromSeconds(30);

    /// <summary>Include BitLocker status (one extra PowerShell call, needs elevation).</summary>
    public bool IncludeBitLocker { get; init; } = true;

    /// <summary>Volume to report when the provider lists none.</summary>
    public string? SystemDrive { get; init; }
}

/// <summary>
/// The read-only protection probe (<c>source=agent_probe</c>) the DMS agent calls in-process when the engine is not installed or not
/// reachable. It uses only <see cref="IReadOnlyProtectionProvider"/> (no mutating call is even expressible), never writes anything,
/// and is bounded by a timeout. <c>requested_mode</c>, <c>pending</c>, <c>thaw_restarts_remaining</c>, <c>maintenance</c>,
/// <c>events</c> and <c>recovery_key</c> are empty: those belong to the engine.
/// </summary>
public sealed class ProtectionProbe
{
    private const string EngineServiceKey = @"HKLM\SYSTEM\CurrentControlSet\Services\DmsFreeze";

    private readonly IReadOnlyList<IReadOnlyProtectionProvider> _providers;
    private readonly ISystemInfo _systemInfo;
    private readonly IRegistryAccess _registry;
    private readonly IPlatform _platform;
    private readonly IClock _clock;

    public ProtectionProbe(
        IReadOnlyList<IReadOnlyProtectionProvider> providers,
        ISystemInfo systemInfo,
        IRegistryAccess registry,
        IPlatform platform,
        IClock? clock = null)
    {
        _providers = providers;
        _systemInfo = systemInfo;
        _registry = registry;
        _platform = platform;
        _clock = clock ?? SystemClock.Instance;
    }

    /// <summary>The production probe: real Windows services, UWF provider with short timeouts, native detection.</summary>
    public static ProtectionProbe CreateDefault()
    {
        var runner = new SystemProcessRunner();
        var registry = new WindowsRegistryAccess();
        var platform = new WindowsPlatform();
        var fileSystem = new WindowsFileSystem();
        var systemInfo = new WindowsSystemInfo(registry, runner, platform);
        IReadOnlyProtectionProvider[] providers =
        [
            new UwfProtectionProvider(runner, registry, platform, fileSystem, options: UwfProviderOptions.Probe),
            NativeProtectionProvider.CreateDefault(registry, platform, runner, fileSystem),
            VhdxProtectionProvider.CreateDefault(runner, registry, platform, systemInfo, null, Path.Combine(platform.ProgramDataDirectory, "DMS", "Freeze")),
            new StubProtectionProvider(ProviderCatalog.Recovery),
        ];
        return new ProtectionProbe(providers, systemInfo, registry, platform);
    }

    /// <summary>
    /// Collects a protection report without changing anything. Never throws for expected failures: a probe that cannot determine
    /// the state reports <c>unknown</c> (never "unprotected") together with an error.
    /// </summary>
    public async Task<ProtectionReport> CollectAsync(ProbeOptions? options = null, CancellationToken cancellationToken = default)
    {
        options ??= new ProbeOptions();
        using var budget = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        budget.CancelAfter(options.Timeout);

        var capabilities = new List<ProviderCapability>();
        ProviderState? state = null;
        SystemFacts facts = new();
        IReadOnlyDictionary<string, string>? bitlocker = null;
        var extraErrors = new List<ReportError>();
        string systemDrive = (options.SystemDrive ?? _platform.SystemDrive).ToUpperInvariant();

        try
        {
            IReadOnlyProtectionProvider? active = null;
            ProviderCapability? activeCapability = null;
            foreach (IReadOnlyProtectionProvider provider in _providers)
            {
                ProviderCapability capability = await provider.DetectAsync(budget.Token).ConfigureAwait(false);
                capabilities.Add(capability);
                bool authoritative = capability.Available && ProviderCatalog.BehaviorFor(provider.Id).AuthoritativeWhenAvailable;
                if (authoritative || (active is null && capability.Available && ProviderCatalog.AutoOrderOf(provider.Id) is not null))
                {
                    active = provider;
                    activeCapability = capability;
                }
            }

            if (active is not null)
            {
                state = await active.ReadStateAsync([systemDrive], budget.Token).ConfigureAwait(false);
            }

            facts = await _systemInfo.GetFactsAsync(budget.Token).ConfigureAwait(false);
            if (options.IncludeBitLocker && _systemInfo.IsProcessElevated())
            {
                bitlocker = await _systemInfo.GetBitLockerAsync([systemDrive], budget.Token).ConfigureAwait(false);
            }

            return Build(capabilities, activeCapability, state, facts, bitlocker, systemDrive, extraErrors);
        }
        catch (OperationCanceledException) when (!cancellationToken.IsCancellationRequested)
        {
            extraErrors.Add(new ReportError
            {
                Code = ErrorCodes.Timeout,
                Message = $"The protection probe did not finish within {(int)options.Timeout.TotalSeconds} seconds.",
                Severity = EventSeverity.Warning,
            });

            // Whatever was collected before the budget ran out is still reported; the state stays unknown.
            return Build(capabilities, null, null, facts, bitlocker, systemDrive, extraErrors, forceUnknown: true);
        }
    }

    private ProtectionReport Build(
        IReadOnlyList<ProviderCapability> capabilities,
        ProviderCapability? active,
        ProviderState? state,
        SystemFacts facts,
        IReadOnlyDictionary<string, string>? bitlocker,
        string systemDrive,
        IReadOnlyList<ReportError> extraErrors,
        bool forceUnknown = false)
    {
        bool engineInstalled = _registry.KeyExists(EngineServiceKey);
        ProtectionReport report = ReportBuilder.Build(new ReportInputs
        {
            Now = _clock.UtcNow,
            Source = ReportSource.AgentProbe,
            Engine = new EngineInfo
            {
                Installed = engineInstalled,
                Reachable = false,
                Version = null,
                ApiVersion = null,
                InstallId = null,
                OperatingMode = null,
            },
            State = null,
            Capabilities = capabilities,
            ActiveCapability = active,
            ProviderState = state,
            Facts = facts,
            BitLocker = bitlocker,
            VolumeFacts = _systemInfo.GetVolumeFacts,
            SystemDrive = systemDrive,
            ExtraErrors = extraErrors,
        });

        if (forceUnknown)
        {
            report.EffectiveState = EffectiveState.Unknown;
        }

        return report;
    }
}
