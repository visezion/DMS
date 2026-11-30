using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Agent.Core.Protocol;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using FreezeErrors = Dms.Freeze.Core.ErrorCodes;

namespace Dms.Agent.Core.Protection.Native;

/// <summary>
/// <c>protection_native_preflight</c>: read only. Runs <c>dmsfreeze vhdx preflight --json</c> (SYSTEM) and returns its report: <c>checks[]</c>
/// (<c>id</c>, <c>status</c> pass|warn|fail, <c>detail</c>), <c>can_convert</c> and <c>estimate</c> (<c>temp_mb</c>, <c>minutes</c>, ...).
/// </summary>
public sealed class ProtectionNativePreflightHandler(ProtectionRuntime runtime) : ProtectionHandlerBase(runtime)
{
    public override string JobType => ProtectionJobTypes.NativePreflight;

    protected override async Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken)
    {
        bool fixedVhdx = payload.GetBool("fixed_vhdx") ?? false;
        string[] arguments = fixedVhdx ? ["vhdx", "preflight", "--json", "--fixed"] : ["vhdx", "preflight", "--json"];
        ProcessResult run = await Runtime.Processes.RunAsync(new ProcessRequest(Runtime.Paths.EngineConsoleExe, arguments, TimeSpan.FromMinutes(5)), cancellationToken).ConfigureAwait(false);
        if (!run.Started)
        {
            return await FailAsync(FreezeErrors.InstallFailed, $"The engine console could not be started ({run.StartError}); the DMS Freeze engine must be installed first.", cancellationToken).ConfigureAwait(false);
        }

        if (run.TimedOut)
        {
            return await FailAsync(FreezeErrors.Timeout, "The preflight did not finish within 5 minutes.", cancellationToken).ConfigureAwait(false);
        }

        // Exit code 1 means "cannot convert": the report is still the answer.
        JsonElement? report = NativeInstallRunner.TryParseJson(run.StandardOutput);
        if (report is null)
        {
            return await FailAsync(
                FreezeErrors.InstallFailed, $"The preflight did not return a report (exit code {run.ExitCode}).", cancellationToken,
                extra: new Dictionary<string, object?> { ["console_output_tail"] = NativeInstallRunner.Tail(run.StandardOutput + Environment.NewLine + run.StandardError) }).ConfigureAwait(false);
        }

        var result = new Dictionary<string, object?>
        {
            ["checks"] = report.Value.TryGetProperty("checks", out JsonElement checks) ? checks.Clone() : JsonSerializer.SerializeToElement(Array.Empty<object>()),
            ["can_convert"] = report.Value.TryGetProperty("can_convert", out JsonElement can) && can.ValueKind == JsonValueKind.True,
            ["estimate"] = report.Value.TryGetProperty("estimate", out JsonElement estimate) ? estimate.Clone() : JsonSerializer.SerializeToElement(new { temp_mb = 0, minutes = 0 }),
        };
        foreach (string optional in new[] { "host_volume", "resumable_phase", "already_installed" })
        {
            if (report.Value.TryGetProperty(optional, out JsonElement value) && value.ValueKind != JsonValueKind.Null)
            {
                result[optional] = value.Clone();
            }
        }

        return await SuccessAsync(result, cancellationToken).ConfigureAwait(false);
    }
}

/// <summary><c>protection_native_install</c>: starts the background install (see <see cref="NativeInstallRunner"/>); the one result is posted when it ends.</summary>
public sealed class ProtectionNativeInstallHandler(NativeInstallRunner runner) : ISignedCommandJobHandler
{
    public string JobType => ProtectionJobTypes.NativeInstall;

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken) =>
        Task.FromResult<(string, int, object?)>((
            "failed",
            1,
            new Dictionary<string, object?>
            {
                ["error_code"] = FreezeErrors.InternalError,
                ["message"] = "protection_native_install can only run from a signed command.",
            }));

    public Task<(string Status, int ExitCode, object? Result)> ExecuteSignedAsync(SignedCommandDto command, CancellationToken cancellationToken) =>
        runner.StartAsync(command, cancellationToken);
}

/// <summary>
/// <c>protection_native_uninstall</c>: from the protected Windows, <c>dmsfreeze vhdx uninstall --request</c> writes the request for the service-OS helper and sets
/// the one-time boot into the service OS; the agent then restarts the device. The helper there removes the layout, re-enables the agent and restarts into
/// the original Windows, where the device checks in as unprotected.
/// </summary>
public sealed class ProtectionNativeUninstallHandler(ProtectionRuntime runtime) : ProtectionHandlerBase(runtime)
{
    public override string JobType => ProtectionJobTypes.NativeUninstall;

    protected override bool IdempotentByCommandId => true;

    protected override async Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken)
    {
        string? reason = payload.GetString("reason");
        if (reason is { Length: > 500 })
        {
            throw new PayloadException("'reason' is at most 500 characters.");
        }

        ProcessResult run = await Runtime.Processes.RunAsync(
            new ProcessRequest(Runtime.Paths.EngineConsoleExe, ["vhdx", "uninstall", "--request"], TimeSpan.FromMinutes(2)), cancellationToken).ConfigureAwait(false);
        var response = new Dictionary<string, object?> { ["console_exit_code"] = run.ExitCode };
        if (!run.Started)
        {
            return await FailAsync(FreezeErrors.InstallFailed, $"The engine console could not be started ({run.StartError}).", cancellationToken).ConfigureAwait(false);
        }

        if (run.TimedOut || run.ExitCode != 0)
        {
            response["console_output_tail"] = NativeInstallRunner.Tail(run.StandardOutput + Environment.NewLine + run.StandardError);
            string failed = run.StandardError.Split(['\r', '\n'], StringSplitOptions.RemoveEmptyEntries).LastOrDefault(l => l.StartsWith("Failed", StringComparison.Ordinal)) ?? "The removal could not be requested.";
            return await FailAsync(run.TimedOut ? FreezeErrors.Timeout : FreezeErrors.StateConflict, ProtectionLogRedactor.Sanitize(failed), cancellationToken, extra: response).ConfigureAwait(false);
        }

        bool scheduled = await RestartAsync(CommandId(payload), payload.GetRestart(), cancellationToken).ConfigureAwait(false);
        response["restart_scheduled"] = scheduled;
        response["message"] = scheduled
            ? "The removal was requested; the device restarts into the service OS, which removes the protection and restarts into the original Windows."
            : "The removal was requested but no restart was scheduled; restart the device to carry it out.";
        if (!scheduled)
        {
            response["restart_required"] = true;
        }

        return await SuccessAsync(response, cancellationToken).ConfigureAwait(false);
    }

    private async Task<bool> RestartAsync(string? commandId, RestartRequest? asked, CancellationToken ct)
    {
        if (asked is { When: RestartWhen.None })
        {
            return false;
        }

        try
        {
            ScheduleRestartResult result = await Runtime.Engine.ScheduleRestartAsync(
                new ScheduleRestartRequest
                {
                    When = asked?.When ?? RestartWhen.Now,
                    DelaySeconds = asked?.DelaySeconds is > 0 ? asked.DelaySeconds : 60,
                    Message = asked?.Message ?? "DMS: native protection is being removed; this computer restarts.",
                    CommandId = commandId is null ? null : commandId + ":restart",
                }, ct).ConfigureAwait(false);
            return result.Restart.Scheduled;
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            Runtime.Log.Warning("The restart for the removal of native protection was not scheduled.", ex);
            return false;
        }
    }
}

/// <summary>
/// <c>protection_native_boot_once</c> <c>{ target: "service-os", restart? }</c>: <c>dmsfreeze vhdx boot-once service-os</c>, a one-time recovery boot into the original
/// Windows. The restart is optional and scheduled like the restart of the other protection commands.
/// </summary>
public sealed class ProtectionNativeBootOnceHandler(ProtectionRuntime runtime) : ProtectionHandlerBase(runtime)
{
    public override string JobType => ProtectionJobTypes.NativeBootOnce;

    protected override bool IdempotentByCommandId => true;

    protected override async Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken)
    {
        string target = payload.RequireString("target");
        if (target != "service-os")
        {
            throw new PayloadException("'target' must be service-os.");
        }

        RestartRequest? restart = payload.GetRestart();
        ProcessResult run = await Runtime.Processes.RunAsync(
            new ProcessRequest(Runtime.Paths.EngineConsoleExe, ["vhdx", "boot-once", "service-os"], TimeSpan.FromMinutes(2)), cancellationToken).ConfigureAwait(false);
        if (!run.Started)
        {
            return await FailAsync(FreezeErrors.InstallFailed, $"The engine console could not be started ({run.StartError}).", cancellationToken).ConfigureAwait(false);
        }

        if (run.TimedOut || run.ExitCode != 0)
        {
            string failed = run.StandardError.Split(['\r', '\n'], StringSplitOptions.RemoveEmptyEntries).LastOrDefault(l => l.StartsWith("Failed", StringComparison.Ordinal)) ?? "The one-time boot could not be set.";
            return await FailAsync(
                run.TimedOut ? FreezeErrors.Timeout : FreezeErrors.StateConflict, ProtectionLogRedactor.Sanitize(failed), cancellationToken,
                extra: new Dictionary<string, object?> { ["console_exit_code"] = run.ExitCode, ["console_output_tail"] = NativeInstallRunner.Tail(run.StandardOutput + Environment.NewLine + run.StandardError) }).ConfigureAwait(false);
        }

        var response = new Dictionary<string, object?>
        {
            ["target"] = target,
            ["message"] = "The next restart boots the service OS once.",
        };
        if (restart is { When: not RestartWhen.None })
        {
            ScheduleRestartResult scheduled = await Runtime.Engine.ScheduleRestartAsync(
                new ScheduleRestartRequest
                {
                    When = restart.When,
                    DelaySeconds = restart.DelaySeconds,
                    Message = restart.Message ?? "DMS: restarting into the service OS (recovery boot).",
                    CommandId = CommandId(payload) is { } id ? id + ":restart" : null,
                }, cancellationToken).ConfigureAwait(false);
            response["restart"] = ProtectionJson.ToElement(scheduled.Restart);
            response["restart_scheduled"] = scheduled.Restart.Scheduled;
            RestartWarnings.Add(response, restart, scheduled.Restart);
        }
        else
        {
            response["restart_scheduled"] = false;
        }

        return await SuccessAsync(response, cancellationToken).ConfigureAwait(false);
    }
}
