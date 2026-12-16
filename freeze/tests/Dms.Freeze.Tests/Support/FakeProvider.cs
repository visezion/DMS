using Dms.Freeze.Core;
using Dms.Freeze.Core.Exclusions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;

namespace Dms.Freeze.Tests.Support;

/// <summary>
/// An in-memory protection provider that behaves like UWF where it matters: configuration changes only affect the NEXT session,
/// a simulated reboot copies next to current, listed volumes only, overlay type/size cannot change while the filter is on.
/// This fake is deliberately STRICTER than the real provider script: while the filter is on it refuses any request that carries a
/// type or size, even one equal to the next-session value, so a test that passes proves the engine itself never asks.
/// Failure injection covers unreadable state, ignored writes and failing calls.
/// </summary>
public sealed class FakeProvider : IProtectionProvider, IProviderDiscardThaw
{
    public const ProviderFeatures AllFeatures =
        ProviderFeatures.VolumeProtection | ProviderFeatures.Overlay | ProviderFeatures.FileExclusions | ProviderFeatures.RegistryExclusions
        | ProviderFeatures.CommitFile | ProviderFeatures.CommitRegistry | ProviderFeatures.ServicingMode | ProviderFeatures.SafeRestart
        | ProviderFeatures.DomainSecretPersistence;

    public FakeProvider(string id = "uwf", bool available = true)
    {
        Id = id;
        Capability = available
            ? new ProviderCapability(id, true, ProviderReason.Ok, new Dictionary<string, object?> { ["source"] = "fake" }, AllFeatures)
            : new ProviderCapability(id, false, id == "native" ? ProviderReason.DriverNotInstalled : ProviderReason.FeatureNotInstalled);
    }

    public string Id { get; }

    public ProviderCapability Capability { get; set; }

    public List<string> Calls { get; } = new();

    public int ReadCount { get; private set; }

    /// <summary>When set, the provider's upkeep asks for a restart with this reason (like the vhdx provider after the second refreeze step).</summary>
    public string? MaintainReason { get; set; }

    public Task<string?> MaintainAsync(CancellationToken cancellationToken) => Task.FromResult(MaintainReason);

    // Session state (UWF semantics)
    public bool? FilterCurrent { get; set; } = false;
    public bool? FilterNext { get; set; } = false;
    public Dictionary<string, bool> VolumesCurrent { get; } = new(StringComparer.OrdinalIgnoreCase);
    public Dictionary<string, bool> VolumesNext { get; } = new(StringComparer.OrdinalIgnoreCase);
    public List<string> FilesCurrent { get; } = new();
    public List<string> FilesNext { get; } = new();
    public List<string> RegistryCurrent { get; } = new();
    public List<string> RegistryNext { get; } = new();
    public bool PersistDomainCurrent { get; set; }
    public bool PersistDomainNext { get; set; }
    public OverlayType OverlayTypeCurrent { get; set; } = OverlayType.Ram;
    public OverlayType OverlayTypeNext { get; set; } = OverlayType.Ram;
    public int OverlayMaxCurrent { get; set; } = 1024;
    public int OverlayMaxNext { get; set; } = 1024;
    public double OverlayConsumption { get; set; }
    public double OverlayAvailable { get; set; } = 1024;
    public int WarningThreshold { get; set; } = 512;
    public int CriticalThreshold { get; set; } = 1024;
    public bool ServicingCurrent { get; set; }
    public bool ServicingNext { get; set; }

    // Failure injection
    public bool ReadFails { get; set; }
    public string ReadError { get; set; } = "injected read failure";
    public bool FilterNextUnknown { get; set; }

    /// <summary>The next-session overlay type and size cannot be read (the current session values still can).</summary>
    public bool OverlayNextUnknown { get; set; }

    public bool ExclusionsUnknown { get; set; }
    public bool IgnoreWrites { get; set; }
    public bool IgnoreExclusionWrites { get; set; }
    public Func<string, ProviderOpResult?>? Intercept { get; set; }

    /// <summary>Answers <see cref="CanPersistEngineData"/>: which paths the provider keeps durable without a commit (default: none, like UWF).</summary>
    public Func<string, bool>? PersistsEngineData { get; set; }

    public bool CanPersistEngineData(string path) => PersistsEngineData?.Invoke(path) == true;

    /// <summary>Makes every state read take this long (cooperatively: it honours cancellation).</summary>
    public TimeSpan ReadDelay { get; set; } = TimeSpan.Zero;

    public ProviderOpResult InstallResult { get; set; } = ProviderOpResult.Fail(ErrorCodes.RestartRequired, "restart needed");

    public void Protect(string volume, bool current, bool next)
    {
        VolumesCurrent[volume] = current;
        if (!current)
        {
            VolumesCurrent.Remove(volume);
        }

        if (next)
        {
            VolumesNext[volume] = true;
        }
        else
        {
            VolumesNext.Remove(volume);
        }
    }

    /// <summary>Puts the device into a fully protected state in both sessions (as if frozen and rebooted).</summary>
    public void SetFrozenEverywhere(string volume = "C:")
    {
        FilterCurrent = true;
        FilterNext = true;
        VolumesCurrent[volume] = true;
        VolumesNext[volume] = true;
    }

    public void SimulateReboot()
    {
        FilterCurrent = FilterNext;
        VolumesCurrent.Clear();
        foreach (var pair in VolumesNext)
        {
            VolumesCurrent[pair.Key] = pair.Value;
        }

        FilesCurrent.Clear();
        FilesCurrent.AddRange(FilesNext);
        RegistryCurrent.Clear();
        RegistryCurrent.AddRange(RegistryNext);
        PersistDomainCurrent = PersistDomainNext;
        OverlayTypeCurrent = OverlayTypeNext;
        OverlayMaxCurrent = OverlayMaxNext;
        ServicingCurrent = ServicingNext;
        OverlayConsumption = 0;
        OverlayAvailable = OverlayMaxCurrent;
    }

    public Task<ProviderCapability> DetectAsync(CancellationToken cancellationToken) => Task.FromResult(Capability);

    public async Task<ProviderState> ReadStateAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken)
    {
        if (ReadDelay > TimeSpan.Zero)
        {
            await Task.Delay(ReadDelay, cancellationToken).ConfigureAwait(false);
        }

        return ReadStateCore(volumes);
    }

    private ProviderState ReadStateCore(IReadOnlyCollection<string> volumes)
    {
        ReadCount++;
        if (ReadFails)
        {
            return ProviderState.Failure(Id, ReadError, "fake");
        }

        var all = volumes.Select(v => v.ToUpperInvariant())
            .Concat(VolumesCurrent.Keys.Select(v => v.ToUpperInvariant()))
            .Concat(VolumesNext.Keys.Select(v => v.ToUpperInvariant()))
            .Distinct()
            .OrderBy(v => v, StringComparer.Ordinal);

        var states = all.Select(v => new VolumeProviderState(
            v,
            VolumesCurrent.TryGetValue(v, out bool current) && current,
            VolumesNext.TryGetValue(v, out bool next) && next)
        {
            Listed = VolumesCurrent.ContainsKey(v) || VolumesNext.ContainsKey(v),
        }).ToList();

        var registryCurrent = RegistryCurrent.ToList();
        var registryNext = RegistryNext.ToList();

        return new ProviderState
        {
            ProviderId = Id,
            Outcome = ProbeOutcome.Ok,
            Source = "fake",
            FilterCurrent = FilterCurrent,
            FilterNext = FilterNextUnknown ? null : FilterNext,
            Volumes = states,
            Overlay = new OverlayProviderState
            {
                CurrentType = OverlayTypeCurrent,
                NextType = OverlayNextUnknown ? null : OverlayTypeNext,
                CurrentMaxSizeMb = OverlayMaxCurrent,
                NextMaxSizeMb = OverlayNextUnknown ? null : OverlayMaxNext,
                ConsumptionMb = OverlayConsumption,
                AvailableMb = OverlayAvailable,
                WarningThresholdMb = WarningThreshold,
                CriticalThresholdMb = CriticalThreshold,
            },
            Exclusions = new ExclusionProviderState
            {
                FilesCurrent = ExclusionsUnknown ? null : FilesCurrent.ToList(),
                FilesNext = ExclusionsUnknown ? null : FilesNext.ToList(),
                RegistryCurrent = ExclusionsUnknown ? null : registryCurrent,
                RegistryNext = ExclusionsUnknown ? null : registryNext,
                PersistDomainSecretCurrent = PersistDomainCurrent,
                PersistDomainSecretNext = PersistDomainNext,
            },
            Servicing = new ServicingProviderState(ServicingCurrent, ServicingNext),
        };
    }

    public Task<ProviderOpResult> ConfigureNextSessionAsync(NextSessionRequest request, CancellationToken cancellationToken)
    {
        string vols = string.Join(",", request.VolumeProtection.OrderBy(p => p.Key).Select(p => $"{p.Key}={p.Value}"));
        Calls.Add($"configure_next filter={request.FilterEnabled?.ToString() ?? "-"} volumes={vols}");
        if (Intercept?.Invoke("configure_next") is { } failure)
        {
            return Task.FromResult(failure);
        }

        if (IgnoreWrites)
        {
            return Task.FromResult(ProviderOpResult.Ok());
        }

        foreach ((string volume, bool protect) in request.VolumeProtection)
        {
            if (protect)
            {
                VolumesNext[volume.ToUpperInvariant()] = true;
            }
            else
            {
                VolumesNext.Remove(volume.ToUpperInvariant());
            }
        }

        if (request.FilterEnabled is { } enable)
        {
            FilterNext = enable;
        }

        return Task.FromResult(ProviderOpResult.Ok());
    }

    public Task<ProviderOpResult> ConfigureOverlayAsync(OverlayRequest request, CancellationToken cancellationToken)
    {
        Calls.Add($"overlay type={request.Type?.ToString() ?? "-"} max={request.MaxSizeMb?.ToString() ?? "-"} warn={request.WarningThresholdMb?.ToString() ?? "-"} crit={request.CriticalThresholdMb?.ToString() ?? "-"}");
        if (Intercept?.Invoke("overlay") is { } failure)
        {
            return Task.FromResult(failure);
        }

        if ((request.Type is not null || request.MaxSizeMb is not null) && FilterCurrent == true)
        {
            return Task.FromResult(ProviderOpResult.Fail(ErrorCodes.StateConflict, "UWF is enabled in the current session; overlay type and size can only be changed while it is disabled"));
        }

        if (IgnoreWrites)
        {
            return Task.FromResult(ProviderOpResult.Ok());
        }

        if (request.Type is { } type)
        {
            OverlayTypeNext = type;
        }

        if (request.MaxSizeMb is { } size)
        {
            OverlayMaxNext = size;
        }

        if (request.WarningThresholdMb is { } warning)
        {
            WarningThreshold = warning;
        }

        if (request.CriticalThresholdMb is { } critical)
        {
            CriticalThreshold = critical;
        }

        return Task.FromResult(ProviderOpResult.Ok());
    }

    public Task<ProviderOpResult> AddExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken)
    {
        Calls.Add("add_exclusions " + string.Join("; ", entries.Select(e => e.Path)));
        if (Intercept?.Invoke("add_exclusions") is { } failure)
        {
            return Task.FromResult(failure);
        }

        if (IgnoreWrites || IgnoreExclusionWrites)
        {
            return Task.FromResult(ProviderOpResult.Ok());
        }

        foreach (ExclusionEntry entry in entries)
        {
            if (entry.Kind == ExclusionKind.File)
            {
                if (!FilesNext.Contains(entry.Path, StringComparer.OrdinalIgnoreCase))
                {
                    FilesNext.Add(entry.Path);
                }
            }
            else
            {
                if (string.Equals(entry.Path, ExclusionPolicy.DomainSecretKey, StringComparison.OrdinalIgnoreCase))
                {
                    PersistDomainNext = true;
                }

                if (!RegistryNext.Contains(entry.Path, StringComparer.OrdinalIgnoreCase))
                {
                    RegistryNext.Add(entry.Path);
                }
            }
        }

        return Task.FromResult(ProviderOpResult.Ok());
    }

    public Task<ProviderOpResult> RemoveExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken)
    {
        Calls.Add("remove_exclusions " + string.Join("; ", entries.Select(e => e.Path)));
        foreach (ExclusionEntry entry in entries)
        {
            FilesNext.RemoveAll(p => string.Equals(p, entry.Path, StringComparison.OrdinalIgnoreCase));
            RegistryNext.RemoveAll(p => string.Equals(p, entry.Path, StringComparison.OrdinalIgnoreCase));
            if (string.Equals(entry.Path, ExclusionPolicy.DomainSecretKey, StringComparison.OrdinalIgnoreCase))
            {
                PersistDomainNext = false;
            }
        }

        return Task.FromResult(ProviderOpResult.Ok());
    }

    public Task<ProviderOpResult> DiscardThawAsync(CancellationToken cancellationToken)
    {
        Calls.Add("discard_thaw");
        ProviderOpResult result = Intercept?.Invoke("discard_thaw") ?? ProviderOpResult.Ok();
        if (result.Success)
        {
            FilterNext = true;
        }

        return Task.FromResult(result);
    }

    public Task<ProviderOpResult> CommitFileAsync(string path, CancellationToken cancellationToken)
    {
        Calls.Add("commit_file " + path);
        return Task.FromResult(Intercept?.Invoke("commit_file") ?? ProviderOpResult.Ok());
    }

    public Task<ProviderOpResult> CommitRegistryAsync(string registryKey, string? valueName, CancellationToken cancellationToken)
    {
        Calls.Add($"commit_registry {registryKey} {valueName}");
        return Task.FromResult(Intercept?.Invoke("commit_registry") ?? ProviderOpResult.Ok());
    }

    public Task<ProviderOpResult> SetServicingModeAsync(bool enabled, CancellationToken cancellationToken)
    {
        Calls.Add("servicing " + enabled);
        ServicingNext = enabled;
        return Task.FromResult(ProviderOpResult.Ok());
    }

    public Task<ProviderOpResult> EnsureFeatureInstalledAsync(CancellationToken cancellationToken)
    {
        Calls.Add("install_feature");
        return Task.FromResult(InstallResult);
    }

    public Task<ProviderOpResult> SafeRestartAsync(CancellationToken cancellationToken)
    {
        Calls.Add("safe_restart");
        return Task.FromResult(Intercept?.Invoke("safe_restart") ?? ProviderOpResult.Ok());
    }

    /// <summary>Calls that changed provider configuration (everything but reads).</summary>
    public IEnumerable<string> MutatingCalls => Calls.Where(c => !c.StartsWith("read", StringComparison.Ordinal));
}
