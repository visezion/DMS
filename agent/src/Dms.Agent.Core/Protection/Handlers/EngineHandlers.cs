using System.Text.Json;
using Dms.Agent.Core.Protocol;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using FreezeErrors = Dms.Freeze.Core.ErrorCodes;

namespace Dms.Agent.Core.Protection.Handlers;

/// <summary>
/// <c>protection_set_mode</c>: <c>SetModeAsync</c>. Success means the request was accepted <b>and</b> the next-session configuration
/// was read back and verified by the engine; it does not mean "protected now". <c>thawed_locked</c> and <c>audit_only</c> are passed
/// to the engine, which refuses them in this build with <c>invalid_request</c>; that refusal is reported as it is.
/// </summary>
public sealed class ProtectionSetModeHandler(ProtectionRuntime runtime) : ProtectionHandlerBase(runtime)
{
    private static readonly RequestedMode[] PayloadModes =
        [RequestedMode.Frozen, RequestedMode.Thawed, RequestedMode.ThawedLocked, RequestedMode.ThawedRestarts, RequestedMode.AuditOnly];

    public override string JobType => ProtectionJobTypes.SetMode;

    protected override async Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken)
    {
        string modeText = payload.RequireString("mode");
        if (!RequestedModeExtensions.TryParseWire(modeText, out RequestedMode mode) || !PayloadModes.Contains(mode))
        {
            throw new PayloadException("'mode' must be frozen, thawed, thawed_locked, thawed_restarts or audit_only.");
        }

        int? restarts = payload.GetInt("restarts");
        if (mode == RequestedMode.ThawedRestarts)
        {
            if (restarts is null or < 1 or > 50)
            {
                throw new PayloadException("'restarts' must be between 1 and 50 for thawed_restarts.");
            }
        }
        else if (restarts is not null)
        {
            throw new PayloadException("'restarts' is only allowed for thawed_restarts.");
        }

        RestartRequest? restart = payload.GetRestart();
        SetModeResult result = await Runtime.Engine.SetModeAsync(
            new SetModeRequest
            {
                Mode = mode,
                Restarts = restarts,
                Restart = restart,
                Reason = Truncate(payload.GetString("reason"), 256),
                CommandId = CommandId(payload),
            },
            cancellationToken).ConfigureAwait(false);

        if (!result.Accepted || !result.NextSessionVerified)
        {
            return await FailAsync(
                FreezeErrors.VerificationFailed,
                "The engine did not confirm that the next-session configuration matches the requested mode.",
                cancellationToken).ConfigureAwait(false);
        }

        var response = new Dictionary<string, object?>
        {
            ["message"] = $"Mode {result.RequestedMode.ToWire()} requested and verified for the next session.",
            ["accepted"] = result.Accepted,
            ["requested_mode"] = result.RequestedMode.ToWire(),
            ["thaw_restarts_remaining"] = result.ThawRestartsRemaining,
            ["next_session_verified"] = result.NextSessionVerified,
            ["restart_required"] = result.RestartRequired,
            ["pending"] = result.Pending is null ? null : ProtectionJson.ToElement(result.Pending),
            ["restart"] = ProtectionJson.ToElement(result.Restart),
            ["state_revision"] = result.StateRevision,
        };
        MarkReplay(response, result);
        RestartWarnings.Add(response, restart, result.Restart);
        return await SuccessAsync(response, cancellationToken).ConfigureAwait(false);
    }
}

/// <summary>
/// Adds a warning when a restart was asked for but the engine did not schedule it (the mode change itself still stands). Warnings that the
/// result already carries (the engine's own, for a configuration) are kept.
/// </summary>
internal static class RestartWarnings
{
    public static void Add(Dictionary<string, object?> response, RestartRequest? asked, RestartOutcome outcome)
    {
        if (asked is null || asked.When != RestartWhen.Now || outcome.Scheduled)
        {
            return;
        }

        var warnings = response.TryGetValue("warnings", out object? existing) && existing is IEnumerable<string> known
            ? known.ToList()
            : new List<string>();
        warnings.Add($"A restart was requested but not scheduled ({outcome.DeferredReason ?? outcome.Error ?? "unknown reason"}). The change applies at the next restart.");
        response["warnings"] = warnings;
    }
}

/// <summary>
/// <c>protection_configure</c>: <c>ConfigureAsync</c> with the payload as a <c>workstation_protection</c> configuration plus an
/// optional restart. Configuration only: the engine never changes an existing requested mode.
/// </summary>
public sealed class ProtectionConfigureHandler(ProtectionRuntime runtime) : ProtectionHandlerBase(runtime)
{
    public override string JobType => ProtectionJobTypes.Configure;

    protected override async Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken)
    {
        ConfigureRequest request = ParseConfiguration(payload.Raw);

        // Quarantining a damaged engine state is an explicit operator action on the device, never something a job can ask for.
        request.RecoverFromCorruptState = false;

        // The restart is read the way every other job reads it: validated, never sooner than the minimum delay, and without the engine's
        // "force" switch, which bypasses the reboot-loop guard and is for an operator at the device, not for a job payload.
        request.Restart = payload.GetRestart();

        ConfigureResult result = await Runtime.Engine.ConfigureAsync(request, cancellationToken).ConfigureAwait(false);
        if (!result.NextSessionVerified)
        {
            return await FailAsync(
                FreezeErrors.VerificationFailed,
                "The engine did not confirm that the next-session configuration matches the requested configuration.",
                cancellationToken).ConfigureAwait(false);
        }

        var response = new Dictionary<string, object?>
        {
            ["message"] = $"Protection configured (provider {result.Provider}) and verified for the next session.",
            ["provider"] = result.Provider,
            ["applied"] = result.Applied,
            ["warnings"] = result.Warnings,
            ["requested_mode"] = result.RequestedMode?.ToWire(),
            ["next_session_verified"] = result.NextSessionVerified,
            ["restart_required"] = result.RestartRequired,
            ["restart"] = ProtectionJson.ToElement(result.Restart),
            ["state_revision"] = result.StateRevision,
        };
        MarkReplay(response, result);
        RestartWarnings.Add(response, request.Restart, result.Restart);
        return await SuccessAsync(response, cancellationToken).ConfigureAwait(false);
    }

    /// <summary>Parses a <c>workstation_protection</c> config (the policy rule's <c>config</c> or this job's payload).</summary>
    public static ConfigureRequest ParseConfiguration(JsonElement json)
    {
        try
        {
            return FreezeJson.Deserialize<ConfigureRequest>(json.GetRawText())
                ?? throw new PayloadException("The configuration is empty.");
        }
        catch (JsonException ex)
        {
            throw new PayloadException($"The configuration is not valid ({ex.Path ?? "$"}).");
        }
    }
}

/// <summary>
/// <c>protection_status</c>: collects the protection report. It succeeds only when the <b>engine</b> answered; when the engine is
/// not installed or not reachable the job fails with <c>engine_unavailable</c> but still carries the read-only probe's report, so the
/// server learns what the agent could see.
/// </summary>
public sealed class ProtectionStatusHandler(ProtectionRuntime runtime) : ProtectionHandlerBase(runtime)
{
    public override string JobType => ProtectionJobTypes.Status;

    protected override async Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken)
    {
        ProtectionReport? report = await Runtime.Reports.TryCollectAsync(cancellationToken).ConfigureAwait(false);
        if (report is null)
        {
            return await FailAsync(FreezeErrors.InternalError, "The protection state could not be collected.", cancellationToken).ConfigureAwait(false);
        }

        var response = new Dictionary<string, object?> { ["protection"] = Runtime.Reports.ToJson(report) };
        if (report.Source != ReportSource.Engine)
        {
            string reason = report.Engine.Installed
                ? "The protection engine is installed but did not answer."
                : "The protection engine is not installed on this device.";
            return await FailAsync(FreezeErrors.EngineUnavailable, reason, cancellationToken, extra: response).ConfigureAwait(false);
        }

        response["message"] = $"Protection report collected (effective state {EffectiveStateName(report.EffectiveState)}).";
        return ("success", 0, response);
    }

    internal static string EffectiveStateName(EffectiveState state) => JsonNamingPolicy.SnakeCaseLower.ConvertName(state.ToString());
}

/// <summary>
/// <c>protection_diagnostics</c>: the engine's preflight checklist, events and log tail. The result adds <c>preflight[]</c>,
/// <c>events[]</c> and <c>engine_log_tail[]</c> to the report.
/// </summary>
public sealed class ProtectionDiagnosticsHandler(ProtectionRuntime runtime) : ProtectionHandlerBase(runtime)
{
    public override string JobType => ProtectionJobTypes.Diagnostics;

    protected override async Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken)
    {
        bool includeEvents = payload.GetBool("include_events") ?? true;
        int maxEvents = Math.Clamp(payload.GetInt("max_events") ?? 200, 1, 1000);

        DiagnosticsResult result = await Runtime.Engine.DiagnosticsAsync(
            new DiagnosticsRequest { IncludeEvents = includeEvents, MaxEvents = maxEvents, IncludeLogTail = true, LogTailLines = 100 },
            cancellationToken).ConfigureAwait(false);

        var response = new Dictionary<string, object?>
        {
            ["message"] = $"Diagnostics collected ({result.Preflight.Count} checks, {result.Events.Count} events).",
            ["preflight"] = ProtectionJson.ToElement(result.Preflight),
            ["events"] = ProtectionJson.ToElement(result.Events),
            ["engine_log_tail"] = result.EngineLogTail,
        };
        return await SuccessAsync(response, cancellationToken).ConfigureAwait(false);
    }
}

/// <summary>
/// <c>protection_set_local_password</c>: hands the PBKDF2 hash to the engine. The plaintext never reaches the agent. The hash is
/// neither logged nor echoed in the result.
/// </summary>
public sealed class ProtectionSetLocalPasswordHandler(ProtectionRuntime runtime) : ProtectionHandlerBase(runtime)
{
    public override string JobType => ProtectionJobTypes.SetLocalPassword;

    protected override async Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken)
    {
        string hash = payload.RequireString("password_hash");
        if (!hash.StartsWith("pbkdf2-sha256$", StringComparison.Ordinal))
        {
            throw new PayloadException("'password_hash' must be a pbkdf2-sha256$<iterations>$<salt_b64>$<hash_b64> string.");
        }

        SetLocalPasswordResult result = await Runtime.Engine.SetLocalPasswordAsync(hash, CommandId(payload), cancellationToken).ConfigureAwait(false);
        if (!result.Configured)
        {
            return await FailAsync(FreezeErrors.VerificationFailed, "The engine did not confirm the local console password.", cancellationToken).ConfigureAwait(false);
        }

        var response = new Dictionary<string, object?>
        {
            ["message"] = "The local console password was set.",
            ["configured"] = true,
        };
        MarkReplay(response, result);
        return await SuccessAsync(response, cancellationToken).ConfigureAwait(false);
    }
}
