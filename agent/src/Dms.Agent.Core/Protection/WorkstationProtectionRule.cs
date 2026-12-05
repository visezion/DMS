using System.Text.Json;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Freeze.Client;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using FreezeErrors = Dms.Freeze.Core.ErrorCodes;

namespace Dms.Agent.Core.Protection;

/// <summary>Outcome of applying (or checking) one <c>workstation_protection</c> policy rule.</summary>
public sealed record WorkstationProtectionRuleResult(bool Compliant, string Message, Dictionary<string, object?>? Extra = null);

/// <summary>The <c>workstation_protection</c> rule of <c>apply_policy</c> (contract section 3). Kept behind an interface so that tests can substitute the engine.</summary>
public interface IWorkstationProtectionRule
{
    Task<WorkstationProtectionRuleResult> ApplyAsync(JsonElement config, bool enforce, CancellationToken cancellationToken);
}

/// <summary>
/// Routes the <c>workstation_protection</c> rule to the engine's <c>ConfigureAsync</c>. The rule is configuration only: the engine never
/// changes an existing requested mode, so re-applying the policy cannot undo an operator's thaw or a maintenance window. When the engine is
/// not installed or does not answer the rule is <b>non-compliant</b> with that reason, never compliant. With <c>enforce = false</c> nothing is
/// changed: the volumes and the overlay of the engine's report are compared with the rule.
/// </summary>
public sealed class EngineWorkstationProtectionRule(ProtectionRuntime runtime) : IWorkstationProtectionRule
{
    public async Task<WorkstationProtectionRuleResult> ApplyAsync(JsonElement config, bool enforce, CancellationToken cancellationToken)
    {
        ConfigureRequest request;
        try
        {
            request = ProtectionConfigureHandler.ParseConfiguration(config.ValueKind == JsonValueKind.Undefined ? JsonSerializer.SerializeToElement(new { }) : config);
        }
        catch (PayloadException ex)
        {
            return NonCompliant(FreezeErrors.InvalidRequest, ex.Message);
        }

        // The rule never carries these: they belong to the protection_configure job.
        request.RecoverFromCorruptState = false;
        request.CommandId = null;
        request.Restart = null;

        return enforce
            ? await EnforceAsync(request, cancellationToken).ConfigureAwait(false)
            : await CheckAsync(request, cancellationToken).ConfigureAwait(false);
    }

    private async Task<WorkstationProtectionRuleResult> EnforceAsync(ConfigureRequest request, CancellationToken cancellationToken)
    {
        try
        {
            ConfigureResult result = await runtime.Engine.ConfigureAsync(request, cancellationToken).ConfigureAwait(false);
            if (!result.NextSessionVerified)
            {
                return NonCompliant(FreezeErrors.VerificationFailed, "The engine did not confirm the configuration for the next session.");
            }

            var extra = new Dictionary<string, object?>
            {
                ["provider"] = result.Provider,
                ["applied"] = result.Applied,
                ["warnings"] = result.Warnings,
                ["restart_required"] = result.RestartRequired,
                ["next_session_verified"] = true,
            };
            string restart = result.RestartRequired ? "; a restart is required to apply it" : string.Empty;
            return new WorkstationProtectionRuleResult(true, $"workstation_protection configured (provider {result.Provider}, {result.Applied.Count} change(s) applied){restart}", extra);
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch (FreezeEngineUnavailableException ex)
        {
            return await Unavailable(ex.Message, cancellationToken).ConfigureAwait(false);
        }
        catch (Exception ex)
        {
            (string code, string message, _, _) = FreezeErrorMapper.Map(ex);
            return NonCompliant(code, message);
        }
    }

    private async Task<WorkstationProtectionRuleResult> CheckAsync(ConfigureRequest request, CancellationToken cancellationToken)
    {
        ProtectionReport? report = await runtime.Reports.TryCollectAsync(cancellationToken).ConfigureAwait(false);
        if (report is null)
        {
            return NonCompliant(FreezeErrors.InternalError, "The protection state could not be collected.");
        }

        if (report.Source != ReportSource.Engine)
        {
            return NonCompliant(
                FreezeErrors.EngineUnavailable,
                report.Engine.Installed ? "The protection engine is installed but did not answer." : "The protection engine is not installed on this device.",
                new Dictionary<string, object?> { ["engine_installed"] = report.Engine.Installed });
        }

        List<string> drift = Drift(report, request);
        return drift.Count == 0
            ? new WorkstationProtectionRuleResult(true, "workstation_protection matches the engine's volumes and overlay (read-only check)")
            : NonCompliant("drift", "workstation_protection differs from the engine: " + string.Join("; ", drift), new Dictionary<string, object?> { ["drift"] = drift });
    }

    /// <summary>Differences between the rule and the report (next-session volume protection and overlay settings).</summary>
    internal static List<string> Drift(ProtectionReport report, ConfigureRequest request)
    {
        var drift = new List<string>();
        if (report.ActiveProvider is null)
        {
            drift.Add("no protection provider is active");
        }
        else if (Dms.Freeze.Core.Providers.ProviderCatalog.IsKnown(request.Provider) && !string.Equals(request.Provider, report.ActiveProvider, StringComparison.OrdinalIgnoreCase))
        {
            drift.Add($"provider {report.ActiveProvider} is active, {request.Provider} is configured");
        }

        foreach (VolumeConfig wanted in request.Volumes)
        {
            VolumeReport? actual = report.Volumes.FirstOrDefault(v => string.Equals(v.Volume, wanted.Volume, StringComparison.OrdinalIgnoreCase));
            bool? next = actual?.ProtectedNext;
            if (wanted.Protect && next != true)
            {
                drift.Add($"volume {wanted.Volume} is not protected for the next session");
            }
            else if (!wanted.Protect && next == true)
            {
                drift.Add($"volume {wanted.Volume} is protected but the rule excludes it");
            }
        }

        if (request.Overlay is not null && report.Overlay is null)
        {
            drift.Add("the overlay settings of the device are not known"); // unknown is never treated as matching
        }

        if (request.Overlay is { } overlay && report.Overlay is { } current)
        {
            string? type = current.NextType ?? current.Type;
            if (overlay.Type is { } wantedType && !string.Equals(type, wantedType.ToString().ToLowerInvariant(), StringComparison.OrdinalIgnoreCase))
            {
                drift.Add($"overlay type is {type ?? "unknown"}, {wantedType.ToString().ToLowerInvariant()} is configured");
            }

            int? size = current.NextMaxSizeMb ?? current.MaxSizeMb;
            if (overlay.MaxSizeMb is { } wantedSize && size != wantedSize)
            {
                drift.Add($"overlay size is {size?.ToString() ?? "unknown"} MB, {wantedSize} MB is configured");
            }
        }

        return drift;
    }

    private async Task<WorkstationProtectionRuleResult> Unavailable(string detail, CancellationToken cancellationToken)
    {
        ProtectionSnapshot snapshot = await runtime.Reports.GetSnapshotAsync(TimeSpan.FromMinutes(1), cancellationToken).ConfigureAwait(false);
        string reason = snapshot.EngineInstalled
            ? "The protection engine is installed but did not answer"
            : "The protection engine is not installed on this device";
        return NonCompliant(
            FreezeErrors.EngineUnavailable,
            $"{reason}: {detail}",
            new Dictionary<string, object?> { ["engine_installed"] = snapshot.EngineInstalled });
    }

    private static WorkstationProtectionRuleResult NonCompliant(string code, string message, Dictionary<string, object?>? extra = null)
    {
        extra ??= new Dictionary<string, object?>();
        extra["error_code"] = code;
        return new WorkstationProtectionRuleResult(false, $"workstation_protection: {code}: {message}", extra);
    }
}
