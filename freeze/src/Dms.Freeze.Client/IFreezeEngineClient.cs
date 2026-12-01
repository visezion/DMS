using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Client;

/// <summary>
/// The DMS Freeze engine's local API as typed async calls (named pipe <c>\\.\pipe\dms-freeze-v1</c>, API version 1). Every call can
/// throw <see cref="FreezeClientException"/> (see <see cref="FreezeEngineUnavailableException"/>, <see cref="FreezeNotElevatedException"/>,
/// <see cref="FreezeTimeoutException"/>, <see cref="FreezeUnauthorizedException"/>, <see cref="FreezeApiException"/> and the others) or
/// <see cref="OperationCanceledException"/> when its token is cancelled. Operations that change state accept a <c>CommandId</c>: repeating a
/// call with the same id returns the original result (marked <c>Replayed</c>) instead of running twice, so retrying after a timeout is safe.
/// This interface exists so the DMS agent can substitute a fake in its own tests.
/// </summary>
public interface IFreezeEngineClient
{
    /// <summary>Engine name, version, API version, install id, operating mode, the operations it offers and its limits.</summary>
    Task<HelloResult> HelloAsync(CancellationToken cancellationToken = default);

    /// <summary>The protection report (<c>dms.protection-report.v1</c>), computed from provider readback.</summary>
    Task<ProtectionReport> GetStatusAsync(StatusRequest? request = null, CancellationToken cancellationToken = default);

    /// <summary>Requests a mode: frozen, thawed, thawed_restarts (with a count), thawed_locked, maintenance, audit_only or emergency_recovery.</summary>
    Task<SetModeResult> SetModeAsync(SetModeRequest request, CancellationToken cancellationToken = default);

    /// <summary>Applies a <c>workstation_protection</c> configuration (provider, volumes, overlay, presets, exclusions, schedules).</summary>
    Task<ConfigureResult> ConfigureAsync(ConfigureRequest request, CancellationToken cancellationToken = default);

    /// <summary>Starts a maintenance window: the engine thaws (restarting if asked) and enforces the deadline itself, even if the agent and server are gone.</summary>
    Task<BeginMaintenanceResult> BeginMaintenanceAsync(BeginMaintenanceRequest request, CancellationToken cancellationToken = default);

    /// <summary>Reports progress of the running maintenance window (phase, task counts, last error).</summary>
    Task<UpdateMaintenanceResult> UpdateMaintenanceAsync(UpdateMaintenanceRequest request, CancellationToken cancellationToken = default);

    /// <summary>Ends the maintenance window and re-requests the mode that was active before it (optionally restarting).</summary>
    Task<EndMaintenanceResult> EndMaintenanceAsync(EndMaintenanceRequest request, CancellationToken cancellationToken = default);

    /// <summary>Throws away the changes of the maintenance (thawed) session and returns to the protected baseline (vhdx provider only).</summary>
    Task<DiscardMaintenanceResult> DiscardMaintenanceAsync(DiscardMaintenanceRequest request, CancellationToken cancellationToken = default);

    /// <summary>The engine's recent events (acknowledged or not) and how many are still unacknowledged.</summary>
    Task<GetEventsResult> GetEventsAsync(GetEventsRequest? request = null, CancellationToken cancellationToken = default);

    /// <summary>Tells the engine the server stored these events; they stop being repeated in reports.</summary>
    Task<AckEventsResult> AckEventsAsync(IEnumerable<string> eventIds, CancellationToken cancellationToken = default);

    /// <summary>Tells the engine the server stored the recovery key; the engine stops sending it.</summary>
    Task<AckRecoveryKeyResult> AckRecoveryKeyAsync(string keyId, CancellationToken cancellationToken = default);

    /// <summary>Issues a 9 digit challenge for a purpose (<c>thaw_next_restart</c>, <c>unlock_console_60m</c>, <c>emergency_recovery</c>).</summary>
    Task<RecoveryChallengeResult> RecoveryChallengeAsync(string purpose, CancellationToken cancellationToken = default);

    /// <summary>Redeems the 10 digit response to a challenge. A wrong code throws <see cref="FreezeApiException"/> (<c>recovery_code_invalid</c> or <c>recovery_locked_out</c>).</summary>
    Task<RecoveryRedeemResult> RecoveryRedeemAsync(RecoveryRedeemRequest request, CancellationToken cancellationToken = default);

    /// <summary>Sets the local console password from a <c>pbkdf2-sha256$iterations$salt$hash</c> string (at least 100000 iterations).</summary>
    Task<SetLocalPasswordResult> SetLocalPasswordAsync(string passwordHash, string? commandId = null, CancellationToken cancellationToken = default);

    /// <summary>The preflight checklist, recent events, the engine log tail and the current report.</summary>
    Task<DiagnosticsResult> DiagnosticsAsync(DiagnosticsRequest? request = null, CancellationToken cancellationToken = default);

    /// <summary>Schedules a restart now or when nobody is signed in, subject to the reboot-loop guard unless forced.</summary>
    Task<ScheduleRestartResult> ScheduleRestartAsync(ScheduleRestartRequest request, CancellationToken cancellationToken = default);

    /// <summary>Aborts a pending restart and drops a deferred "restart when nobody is signed in" request.</summary>
    Task<CancelRestartResult> CancelRestartAsync(CancellationToken cancellationToken = default);

    /// <summary>Makes one file's overlay changes permanent without thawing (refused for protected system locations).</summary>
    Task<CommitResult> CommitFileAsync(string path, CancellationToken cancellationToken = default);

    /// <summary>Makes one registry key's (or value's) overlay changes permanent without thawing (refused for protected system locations).</summary>
    Task<CommitResult> CommitRegistryAsync(string key, string? value = null, CancellationToken cancellationToken = default);
}
