using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;

namespace Dms.Freeze.Core.Engine;

/// <summary>Inputs for <see cref="EffectiveStateCalculator"/>.</summary>
public sealed class EffectiveStateInputs
{
    public ReportSource Source { get; init; }

    public bool StateCorrupt { get; init; }

    public RequestedMode? RequestedMode { get; init; }

    public MaintenanceSession? Maintenance { get; init; }

    /// <summary>All providers' capabilities (uwf, native).</summary>
    public IReadOnlyList<ProviderCapability> Capabilities { get; init; } = Array.Empty<ProviderCapability>();

    /// <summary>The provider that is in use; <c>null</c> when none is usable.</summary>
    public ProviderCapability? ActiveCapability { get; init; }

    public ProviderState? ProviderState { get; init; }

    /// <summary>Volumes configured for protection (<c>protect=true</c>). Empty when the engine has no configuration (or in a probe).</summary>
    public IReadOnlyList<string> ConfiguredVolumes { get; init; } = Array.Empty<string>();

    public string SystemDrive { get; init; } = "C:";
}

/// <summary>Output of <see cref="EffectiveStateCalculator"/>.</summary>
public sealed class EffectiveStateResult
{
    public EffectiveState State { get; init; } = EffectiveState.Unknown;

    public bool RestartRequired { get; init; }

    public IReadOnlyList<string> EvaluatedVolumes { get; init; } = Array.Empty<string>();

    public List<ReportError> Errors { get; } = new();
}

/// <summary>
/// Computes <c>effective_state</c> (contract 1.2) from provider readback ONLY. The requested mode never influences the answer
/// except to recognise a maintenance session whose current session is confirmed thawed. A failed probe is
/// <c>error</c> (engine) or <c>unknown</c> (read-only agent probe), never <c>unprotected</c> by default, and
/// <c>protected</c> requires the provider to have confirmed every configured volume.
/// </summary>
public static class EffectiveStateCalculator
{
    private static readonly HashSet<ProviderReason> Definitive =
    [
        ProviderReason.NotWindows,
        ProviderReason.EditionUnsupported,
        ProviderReason.DriverNotInstalled,
        ProviderReason.DriverVersionMismatch,
        ProviderReason.DisabledByPolicy,
        ProviderReason.NotImplemented,
        ProviderReason.ExperimentalDisabled,
        ProviderReason.BootEnvironmentNotReady,
        ProviderReason.OperationOnly,
    ];

    public static EffectiveStateResult Compute(EffectiveStateInputs input)
    {
        bool isEngine = input.Source == ReportSource.Engine;

        if (input.StateCorrupt)
        {
            var corrupt = new EffectiveStateResult { State = EffectiveState.Error };
            corrupt.Errors.Add(new ReportError
            {
                Code = ErrorCodes.InternalError,
                Message = "The engine state file is corrupt. The provider configuration was left untouched; protection is neither enabled nor disabled by the engine until the state is repaired.",
                Severity = EventSeverity.Critical,
            });
            return corrupt;
        }

        if (input.ActiveCapability is null)
        {
            return NoProvider(input, isEngine);
        }

        ProviderState? provider = input.ProviderState;
        if (provider is null || provider.Outcome == ProbeOutcome.Failed)
        {
            var failed = new EffectiveStateResult { State = isEngine ? EffectiveState.Error : EffectiveState.Unknown };
            failed.Errors.Add(new ReportError
            {
                Code = ErrorCodes.VerificationFailed,
                Message = $"The protection state could not be read back from the {input.ActiveCapability.Id} provider: {provider?.Error ?? "no state available"}.",
                Severity = isEngine ? EventSeverity.Critical : EventSeverity.Warning,
            });
            return failed;
        }

        IReadOnlyList<string> volumes = EvaluatedVolumes(input, provider);
        bool restartRequired = ProviderStateAnalysis.RestartRequired(provider) == true;

        // Confirmed per volume protection in the CURRENT session (tri-state).
        var statuses = volumes.Select(v => ProviderStateAnalysis.ProtectedCurrent(provider, v)).ToList();

        if (provider.FilterCurrent is null || statuses.Any(s => s is null))
        {
            var unknown = new EffectiveStateResult
            {
                State = isEngine ? EffectiveState.Error : EffectiveState.Unknown,
                RestartRequired = restartRequired,
                EvaluatedVolumes = volumes,
            };
            unknown.Errors.Add(new ReportError
            {
                Code = ErrorCodes.VerificationFailed,
                Message = "The current session protection state could not be fully confirmed by the provider.",
                Severity = isEngine ? EventSeverity.Critical : EventSeverity.Warning,
            });
            return unknown;
        }

        int protectedCount = statuses.Count(s => s == true);
        EffectiveState state;
        if (volumes.Count == 0 || protectedCount == 0)
        {
            state = EffectiveState.Unprotected;
        }
        else if (protectedCount == volumes.Count)
        {
            state = EffectiveState.Protected;
        }
        else
        {
            state = EffectiveState.Partial;
        }

        var errors = new List<ReportError>();

        OverlayStatus overlay = OverlayAnalysis.Status(provider.Overlay);
        if (state is EffectiveState.Protected or EffectiveState.Partial && overlay == OverlayStatus.Exhausted)
        {
            state = EffectiveState.Error;
            errors.Add(new ReportError
            {
                Code = ErrorCodes.OverlayExhausted,
                Message = "The write filter overlay is exhausted. Restart the device (preferably through the write filter's own restart) to restore normal operation.",
                Severity = EventSeverity.Critical,
            });
        }
        else if (overlay == OverlayStatus.Critical && state != EffectiveState.Unprotected)
        {
            errors.Add(new ReportError
            {
                Code = ErrorCodes.OverlayCritical,
                Message = "The write filter overlay reached its critical threshold.",
                Severity = EventSeverity.Warning,
            });
        }

        // A maintenance session is "maintenance" only once the provider confirms the current session is thawed.
        if (state == EffectiveState.Unprotected && input.Maintenance is not null)
        {
            state = EffectiveState.Maintenance;
        }

        var result = new EffectiveStateResult { State = state, RestartRequired = restartRequired, EvaluatedVolumes = volumes };
        result.Errors.AddRange(errors);
        return result;
    }

    private static EffectiveStateResult NoProvider(EffectiveStateInputs input, bool isEngine)
    {
        IReadOnlyList<ProviderCapability> capabilities = input.Capabilities;
        // Only the providers `auto` can choose decide "nothing here can protect this device"; vhdx and recovery (explicit only) never turn a device into error or unknown.
        var considered = capabilities.Where(c => Providers.ProviderCatalog.AutoOrderOf(c.Id) is not null).ToList();
        if (considered.Count == 0)
        {
            considered = capabilities.ToList();
        }

        bool allDefinitive = considered.Count > 0 && considered.All(c => Definitive.Contains(c.Reason));
        if (allDefinitive)
        {
            return new EffectiveStateResult { State = EffectiveState.Unsupported };
        }

        if (capabilities.Any(c => c.Reason == ProviderReason.FeaturePendingRestart))
        {
            return new EffectiveStateResult { State = EffectiveState.Unprotected, RestartRequired = true };
        }

        if (capabilities.Any(c => c.Reason == ProviderReason.FeatureNotInstalled))
        {
            // A supported edition without the write filter installed: confirmed not protected.
            return new EffectiveStateResult { State = EffectiveState.Unprotected };
        }

        var unknown = new EffectiveStateResult { State = isEngine ? EffectiveState.Error : EffectiveState.Unknown };
        string reasons = string.Join(", ", capabilities.Select(c => $"{c.Id}: {c.Reason.ToWire()}"));
        unknown.Errors.Add(new ReportError
        {
            Code = ErrorCodes.ProviderUnavailable,
            Message = $"No protection provider could be probed ({(reasons.Length == 0 ? "none registered" : reasons)}).",
            Severity = isEngine ? EventSeverity.Critical : EventSeverity.Warning,
        });
        return unknown;
    }

    /// <summary>The volumes whose protection is evaluated: configured ones, else what the provider lists, else the system drive.</summary>
    internal static IReadOnlyList<string> EvaluatedVolumes(EffectiveStateInputs input, ProviderState provider)
    {
        if (input.ConfiguredVolumes.Count > 0)
        {
            return input.ConfiguredVolumes.Select(v => v.ToUpperInvariant()).Distinct().OrderBy(v => v, StringComparer.Ordinal).ToList();
        }

        var listed = provider.Volumes
            .Where(v => v.ProtectedCurrent == true || v.ProtectedNext == true)
            .Select(v => v.Volume.ToUpperInvariant())
            .Distinct()
            .OrderBy(v => v, StringComparer.Ordinal)
            .ToList();

        return listed.Count > 0 ? listed : [input.SystemDrive.ToUpperInvariant()];
    }
}

/// <summary>Overlay consumption analysis (thresholds become events and the report <c>overlay.status</c>).</summary>
public static class OverlayAnalysis
{
    public static OverlayStatus Status(OverlayProviderState? overlay)
    {
        if (overlay?.ReportedStatus is { } reported)
        {
            return reported;
        }

        if (overlay?.ConsumptionMb is not { } used)
        {
            return OverlayStatus.Unknown;
        }

        bool exhausted = (overlay.CurrentMaxSizeMb is { } max && max > 0 && used >= max)
            || (overlay.AvailableMb is { } available && available <= 0 && used > 0);
        if (exhausted)
        {
            return OverlayStatus.Exhausted;
        }

        if (overlay.CriticalThresholdMb is { } critical && used >= critical)
        {
            return OverlayStatus.Critical;
        }

        if (overlay.WarningThresholdMb is { } warning && used >= warning)
        {
            return OverlayStatus.Warning;
        }

        return OverlayStatus.Normal;
    }
}
