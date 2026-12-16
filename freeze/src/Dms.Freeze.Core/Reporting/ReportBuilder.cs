using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;

namespace Dms.Freeze.Core.Reporting;

/// <summary>Everything the report is built from. Built by the engine (<c>source=engine</c>) or the probe (<c>source=agent_probe</c>).</summary>
public sealed class ReportInputs
{
    public required DateTimeOffset Now { get; init; }

    public required ReportSource Source { get; init; }

    public required EngineInfo Engine { get; init; }

    /// <summary>Engine state; <c>null</c> for a probe.</summary>
    public EngineState? State { get; init; }

    public bool StateCorrupt { get; init; }

    public IReadOnlyList<ProviderCapability> Capabilities { get; init; } = Array.Empty<ProviderCapability>();

    public ProviderCapability? ActiveCapability { get; init; }

    public ProviderState? ProviderState { get; init; }

    public SystemFacts Facts { get; init; } = new();

    public IReadOnlyDictionary<string, string>? BitLocker { get; init; }

    public Func<string, VolumeFacts> VolumeFacts { get; init; } = v => new VolumeFacts(v, false, null, null, null, null);

    public string SystemDrive { get; init; } = "C:";

    public IReadOnlyList<EngineEvent> Events { get; init; } = Array.Empty<EngineEvent>();

    public RecoveryKeyReport? RecoveryKey { get; init; }

    public IReadOnlyList<ReportError> ExtraErrors { get; init; } = Array.Empty<ReportError>();
}

/// <summary>Builds the contract section 2 report. A pure function: no I/O, no clock, no defaults for unknown values.</summary>
public static class ReportBuilder
{
    public static ProtectionReport Build(ReportInputs input)
    {
        EngineState? state = input.State;
        IReadOnlyList<string> configured = ConfiguredVolumes(state?.Configuration);

        EffectiveStateResult effective = EffectiveStateCalculator.Compute(new EffectiveStateInputs
        {
            Source = input.Source,
            StateCorrupt = input.StateCorrupt,
            RequestedMode = state?.RequestedMode,
            Maintenance = state?.Maintenance,
            Capabilities = input.Capabilities,
            ActiveCapability = input.ActiveCapability,
            ProviderState = input.ProviderState,
            ConfiguredVolumes = configured,
            SystemDrive = input.SystemDrive,
        });

        var report = new ProtectionReport
        {
            CollectedAt = input.Now,
            Source = input.Source,
            Engine = input.Engine,
            ActiveProvider = input.ActiveCapability?.Id,
            Providers = input.Capabilities.Select(c => c.ToReport()).ToList(),
            RequestedMode = input.Source == ReportSource.Engine ? state?.RequestedMode : null,
            EffectiveState = effective.State,
            RestartRequired = effective.RestartRequired,
            ThawRestartsRemaining = input.Source == ReportSource.Engine ? state?.ThawRestartsRemaining : null,
            Maintenance = state?.Maintenance is { } m ? ToReport(m) : null,
            Volumes = BuildVolumes(input, configured),
            Overlay = BuildOverlay(input.ProviderState),
            Exclusions = BuildExclusions(input.ProviderState),
            PersistentSpaces = BuildPersistentSpaces(input.ProviderState),
            Compatibility = BuildCompatibility(input),
            RecoveryKey = input.RecoveryKey,
            Events = input.Events.ToList(),
            StateRevision = state?.StateRevision,
            Boot = input.ProviderState?.Boot,
        };

        if (input.Source == ReportSource.Engine && state is not null && effective.RestartRequired && state.RequestedMode is { } mode)
        {
            report.Pending = new PendingInfo { Mode = mode, Reason = PendingReason(state) };
        }

        // A volume filter entry without an installed driver keeps that volume from starting (read-only: the probe reports, the engine repairs).
        var dangling = new List<ReportError>();
        foreach (ProviderCapability capability in input.Capabilities)
        {
            if (capability.Details.TryGetValue("dangling_filter_volumes", out object? value) && value is string[] { Length: > 0 } volumes)
            {
                dangling.Add(new ReportError
                {
                    Code = ErrorCodes.DriverFilterWithoutDriver,
                    Message = $"{volumes.Length} volume device(s) list the DMS Freeze filter but its driver is not installed; they cannot start at the next boot: {string.Join(", ", volumes)}.",
                    Severity = EventSeverity.Critical,
                });
            }
        }

        report.Errors = effective.Errors.Concat(input.ExtraErrors).Concat(dangling)
            .GroupBy(e => (e.Code, e.Message))
            .Select(g => g.First())
            .ToList();

        return report;
    }

    public static MaintenanceReport ToReport(MaintenanceSession session) => new()
    {
        Id = session.Id,
        Phase = session.Phase,
        StartedAt = session.StartedAt,
        DeadlineAt = session.DeadlineAt,
        TasksTotal = session.TasksTotal,
        TasksCompleted = session.TasksCompleted,
        LastError = session.LastError,
    };

    /// <summary>Volumes the configuration protects (<c>protect=true</c>), upper-cased.</summary>
    public static IReadOnlyList<string> ConfiguredVolumes(ProtectionConfiguration? configuration) =>
        configuration?.Volumes.Where(v => v.Protect).Select(v => v.Volume.ToUpperInvariant()).Distinct().ToList() ?? new List<string>();

    private static string PendingReason(EngineState state) => state.RequestedMode switch
    {
        RequestedMode.Frozen => "write protection will be applied at the next restart",
        RequestedMode.Thawed => "write protection will be lifted at the next restart",
        RequestedMode.ThawedLocked => "write protection will be lifted at the next restart (ordinary users restricted)",
        RequestedMode.ThawedRestarts => $"write protection will be lifted for the next {state.ThawRestartsRemaining} restart(s), then re-applied",
        RequestedMode.AuditOnly => "write protection will be lifted at the next restart (changes are audited)",
        RequestedMode.Maintenance => "the maintenance thaw takes effect at the next restart",
        RequestedMode.EmergencyRecovery => "emergency recovery: protection is disabled at the next restart",
        _ => "a configuration change takes effect at the next restart",
    };

    private static List<VolumeReport> BuildVolumes(ReportInputs input, IReadOnlyList<string> configured)
    {
        var drives = new List<string>(configured);
        if (input.ProviderState is { } provider)
        {
            drives.AddRange(provider.Volumes.Select(v => v.Volume));
        }

        if (drives.Count == 0 && input.ActiveCapability is not null)
        {
            drives.Add(input.SystemDrive);
        }

        var list = new List<VolumeReport>();
        foreach (string drive in drives.Select(d => d.ToUpperInvariant()).Distinct().OrderBy(d => d, StringComparer.Ordinal))
        {
            VolumeFacts facts = input.VolumeFacts(drive);
            ProviderState? usable = input.ProviderState is { Outcome: not ProbeOutcome.Failed } ? input.ProviderState : null;
            DriverVolumeDetail? driver = usable?.FindVolume(drive)?.Driver;
            list.Add(new VolumeReport
            {
                InstanceId = driver?.InstanceId,
                DriverState = driver?.DriverState,
                OverlayMaxMb = driver?.OverlayMaxMb,
                OverlayUsedMb = driver?.OverlayUsedMb,
                OverlayStatus = driver?.OverlayStatus,
                WritesRedirected = driver?.WritesRedirected,
                WritesFailed = driver?.WritesFailed,
                ReadsServed = driver?.ReadsServed,
                LastError = driver?.LastError,
                IsSystem = driver?.IsSystem,
                OverlayType = driver?.OverlayType,
                SessionMode = driver?.SessionMode,
                NextMode = driver?.NextMode,
                ThawRestartsRemaining = driver?.ThawRestartsRemaining,
                ControlStatus = driver?.ControlStatus,
                OverlayEncrypted = driver?.OverlayEncrypted,
                PassThroughMb = driver?.PassThroughMb,
                LayoutValid = driver?.LayoutValid,
                Volume = drive,
                ProtectedCurrent = usable is null ? null : ProviderStateAnalysis.ProtectedCurrent(usable, drive),
                ProtectedNext = usable is null ? null : ProviderStateAnalysis.ProtectedNext(usable, drive),
                Filesystem = facts.FileSystem,
                SizeBytes = facts.SizeBytes,
                FreeBytes = facts.FreeBytes,
            });
        }

        return list;
    }

    /// <summary>The native provider's persistent spaces and state space (<c>persistent_spaces[]</c>, PHASE6_DESIGN.md section 6).</summary>
    private static List<PersistentSpaceReport> BuildPersistentSpaces(ProviderState? provider)
    {
        var list = new List<PersistentSpaceReport>();
        if (provider is null || provider.Outcome == ProbeOutcome.Failed)
        {
            return list;
        }

        foreach (Providers.Native.PersistentSpaceStatusEntry entry in provider.PersistentSpaces.OrderBy(e => e.HostVolume, StringComparer.Ordinal).ThenBy(e => e.Kind, StringComparer.Ordinal).ThenBy(e => e.Id, StringComparer.Ordinal))
        {
            list.Add(new PersistentSpaceReport
            {
                Id = entry.Id,
                Label = entry.Label,
                DriveLetter = entry.DriveLetter,
                SizeMb = entry.SizeMb,
                Hidden = entry.Hidden,
                Status = entry.Status switch
                {
                    "attached" => PersistentSpaceStatus.Attached,
                    "detached" => PersistentSpaceStatus.Detached,
                    "missing" => PersistentSpaceStatus.Missing,
                    _ => PersistentSpaceStatus.Error,
                },
                HostVolume = entry.HostVolume,
                Kind = entry.Kind,
            });
        }

        return list;
    }

    private static OverlayReport? BuildOverlay(ProviderState? provider)
    {
        if (provider is null || provider.Outcome == ProbeOutcome.Failed || provider.Overlay is not { } overlay)
        {
            return null;
        }

        string? Name(OverlayType? type) => type switch { OverlayType.Ram => "ram", OverlayType.Disk => "disk", _ => null };

        var report = new OverlayReport
        {
            Type = Name(overlay.CurrentType),
            MaxSizeMb = overlay.CurrentMaxSizeMb,
            UsedMb = overlay.ConsumptionMb,
            AvailableMb = overlay.AvailableMb,
            WarningThresholdMb = overlay.WarningThresholdMb,
            CriticalThresholdMb = overlay.CriticalThresholdMb,
            Status = OverlayAnalysis.Status(overlay),
        };

        if (overlay.NextType is { } nextType && nextType != overlay.CurrentType)
        {
            report.NextType = Name(nextType);
        }

        if (overlay.NextMaxSizeMb is { } nextSize && nextSize != overlay.CurrentMaxSizeMb)
        {
            report.NextMaxSizeMb = nextSize;
        }

        return report;
    }

    private static ExclusionsReport BuildExclusions(ProviderState? provider)
    {
        if (provider is null || provider.Outcome == ProbeOutcome.Failed)
        {
            return new ExclusionsReport();
        }

        ExclusionProviderState e = provider.Exclusions;
        return new ExclusionsReport
        {
            Files = (e.FilesNext ?? e.FilesCurrent ?? Array.Empty<string>()).OrderBy(p => p, StringComparer.OrdinalIgnoreCase).ToList(),
            Registry = (e.RegistryNext ?? e.RegistryCurrent ?? Array.Empty<string>()).OrderBy(p => p, StringComparer.OrdinalIgnoreCase).ToList(),
            FilesCurrent = e.FilesCurrent?.OrderBy(p => p, StringComparer.OrdinalIgnoreCase).ToList(),
            RegistryCurrent = e.RegistryCurrent?.OrderBy(p => p, StringComparer.OrdinalIgnoreCase).ToList(),
            DurablePathsCurrent = provider.DurablePathsCurrent.OrderBy(p => p, StringComparer.OrdinalIgnoreCase).ToList(),
        };
    }

    private static CompatibilityReport BuildCompatibility(ReportInputs input)
    {
        SystemFacts f = input.Facts;
        return new CompatibilityReport
        {
            OsCaption = f.OsCaption,
            EditionId = f.EditionId,
            Build = f.Build,
            Architecture = f.Architecture,
            Firmware = f.Firmware,
            SecureBoot = f.SecureBoot,
            Bitlocker = input.BitLocker is null ? null : new Dictionary<string, string>(input.BitLocker),
            FastStartupEnabled = f.FastStartupEnabled,
            HibernationEnabled = f.HibernationEnabled,
            DomainJoined = f.DomainJoined,
        };
    }
}
