using Dms.Agent.Core.Protection.Handlers;
using Dms.Agent.Core.Protocol;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using FreezeErrors = Dms.Freeze.Core.ErrorCodes;

namespace Dms.Agent.Core.Protection.Maintenance;

/// <summary>
/// <c>protection_discard_maintenance</c>: throws away every change made while the device was thawed or in a maintenance window and returns it to
/// its protected baseline (engine <c>discard_maintenance</c>, vhdx provider only). A maintenance run that this agent still has open is refused
/// (<c>maintenance_active</c>): ending it would re-request the prior mode, and discarding under a running installer would leave a half-applied change. The device needs a restart to
/// be protected again; <c>restart</c> asks for it like the other protection jobs.
/// </summary>
public sealed class ProtectionDiscardMaintenanceHandler(ProtectionRuntime runtime, MaintenanceOrchestrator orchestrator) : ProtectionHandlerBase(runtime)
{
    public override string JobType => ProtectionJobTypes.DiscardMaintenance;

    protected override async Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken)
    {
        string? maintenanceId = payload.GetString("maintenance_id");
        if (maintenanceId is { Length: > 0 } && !Guid.TryParse(maintenanceId, out _))
        {
            throw new PayloadException("'maintenance_id' must be a uuid.");
        }

        RestartRequest? restart = payload.GetRestart();
        string? commandId = CommandId(payload);

        string? active = orchestrator.ActiveMaintenanceId();
        if (active is not null)
        {
            // Ending a running window would re-request the prior mode (a restart then freezes what the tasks changed), the opposite of a discard.
            return await FailAsync(
                FreezeErrors.MaintenanceActive,
                "A maintenance run is still open on this device. Let it finish, or cancel it, before discarding its changes.",
                cancellationToken,
                extra: new Dictionary<string, object?> { ["maintenance_id"] = active }).ConfigureAwait(false);
        }

        DiscardMaintenanceResult result = await Runtime.Engine.DiscardMaintenanceAsync(
            new DiscardMaintenanceRequest
            {
                MaintenanceId = maintenanceId,
                Restart = restart,
                CommandId = commandId,
            },
            cancellationToken).ConfigureAwait(false);

        if (!result.NextSessionVerified)
        {
            return await FailAsync(FreezeErrors.VerificationFailed, "The engine did not confirm that the device returns to its protected baseline.", cancellationToken)
                .ConfigureAwait(false);
        }

        var response = new Dictionary<string, object?>
        {
            ["message"] = "The maintenance changes were discarded. Restart the device to be protected again.",
            ["discarded"] = true,
            ["maintenance_id"] = result.MaintenanceId,
            ["requested_mode"] = result.RequestedMode.ToWire(),
            ["next_session_verified"] = result.NextSessionVerified,
            ["restart_required"] = result.RestartRequired,
            ["restart"] = ProtectionJson.ToElement(result.Restart),
            ["state_revision"] = result.StateRevision,
        };
        MarkReplay(response, result);
        RestartWarnings.Add(response, restart, result.Restart);
        return await SuccessAsync(response, cancellationToken).ConfigureAwait(false);
    }
}
