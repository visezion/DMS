using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Agent.Core.Protocol;
using Dms.Freeze.Client;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using FreezeErrors = Dms.Freeze.Core.ErrorCodes;

namespace Dms.Agent.Core.Protection.Maintenance;

/// <summary>
/// <c>protection_maintenance</c> (contract 4.1). The handler only starts the workflow: the preflight, the notification and the opening of
/// the engine's window happen here (so a refusal is an ordinary failed result); everything after that runs in the orchestrator's
/// background loop and posts the one final job result. It needs the signed command, which the orchestrator persists and verifies again
/// before running tasks after a restart.
/// </summary>
public sealed class ProtectionMaintenanceHandler(MaintenanceOrchestrator orchestrator) : ISignedCommandJobHandler
{
    public string JobType => ProtectionJobTypes.Maintenance;

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken) =>
        Task.FromResult<(string, int, object?)>((
            "failed",
            1,
            new Dictionary<string, object?>
            {
                ["error_code"] = FreezeErrors.InternalError,
                ["message"] = "protection_maintenance can only run from a signed command.",
            }));

    public Task<(string Status, int ExitCode, object? Result)> ExecuteSignedAsync(SignedCommandDto command, CancellationToken cancellationToken) =>
        orchestrator.StartAsync(command, cancellationToken);
}

/// <summary>
/// <c>protection_maintenance_cancel</c>: ends the maintenance window and re-requests the prior mode. A run this agent knows is cancelled
/// through its orchestrator (the running task is stopped, the engine's window is ended with outcome <c>cancelled</c> and the maintenance
/// job's result is posted with phase <c>cancelled</c>). A window the agent does not know (for example one opened from the local console)
/// is ended directly with the engine.
/// </summary>
public sealed class ProtectionMaintenanceCancelHandler(ProtectionRuntime runtime, MaintenanceOrchestrator orchestrator) : ProtectionHandlerBase(runtime)
{
    public override string JobType => ProtectionJobTypes.MaintenanceCancel;

    protected override async Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken)
    {
        string id = payload.RequireString("maintenance_id");
        if (!Guid.TryParse(id, out _))
        {
            throw new PayloadException("'maintenance_id' must be a uuid.");
        }

        MaintenanceState? state = await orchestrator.CancelAsync(id, cancellationToken).ConfigureAwait(false);
        if (state is not null)
        {
            if (state.FinalOutcome == MaintenancePhases.Cancelled || (state.EngineEnded && state.CancelRequested && state.FinalOutcome is null))
            {
                return await SuccessAsync(
                    new Dictionary<string, object?>
                    {
                        ["message"] = "The maintenance window was cancelled and the prior mode was re-requested.",
                        ["maintenance_id"] = id,
                        ["requested_mode"] = state.PriorMode,
                        ["restart_scheduled"] = state.RestartScheduled,
                    },
                    cancellationToken).ConfigureAwait(false);
            }

            return await FailAsync(
                FreezeErrors.MaintenanceNotFound,
                $"The maintenance run had already ended ({state.FinalOutcome ?? state.Phase}) before it could be cancelled.",
                cancellationToken).ConfigureAwait(false);
        }

        return await CancelDirectlyAsync(id, CommandId(payload), cancellationToken).ConfigureAwait(false);
    }

    private async Task<(string Status, int ExitCode, object? Result)> CancelDirectlyAsync(string id, string? commandId, CancellationToken ct)
    {
        EndMaintenanceResult end = await Runtime.Engine.EndMaintenanceAsync(
            new EndMaintenanceRequest
            {
                MaintenanceId = id,
                Outcome = "cancelled",
                Restart = RestartRequest.None,
                CommandId = commandId is null ? null : $"{commandId}:end",
            },
            ct).ConfigureAwait(false);

        var response = new Dictionary<string, object?>
        {
            ["message"] = "The maintenance window was cancelled and the prior mode was re-requested.",
            ["maintenance_id"] = id,
            ["requested_mode"] = end.RequestedMode.ToWire(),
            ["next_session_verified"] = end.NextSessionVerified,
            ["restart_required"] = end.RestartRequired,
        };
        MarkReplay(response, end);

        // A thawed device whose prior mode is frozen only becomes protected again with a restart.
        if (end.RequestedMode == RequestedMode.Frozen && end.RestartRequired)
        {
            ScheduleRestartResult restart = await Runtime.Engine.ScheduleRestartAsync(
                new ScheduleRestartRequest
                {
                    When = RestartWhen.Now,
                    DelaySeconds = 120,
                    Message = "DMS: the maintenance was cancelled; this computer will restart to be protected again.",
                    CommandId = commandId is null ? null : $"{commandId}:restart",
                },
                ct).ConfigureAwait(false);
            response["restart"] = ProtectionJson.ToElement(restart.Restart);
            RestartWarnings.Add(response, new RestartRequest { When = RestartWhen.Now }, restart.Restart);
        }

        if (!end.NextSessionVerified)
        {
            return await FailAsync(FreezeErrors.VerificationFailed, "The engine did not confirm the prior mode for the next session.", ct, extra: response).ConfigureAwait(false);
        }

        return await SuccessAsync(response, ct).ConfigureAwait(false);
    }
}
