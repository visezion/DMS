using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Engine;

/// <summary>What causes a change of the requested mode.</summary>
public enum TransitionTrigger
{
    /// <summary>Operator or server command <c>set_mode</c> (frozen, thawed, thawed_locked, thawed_restarts, audit_only).</summary>
    SetMode,

    /// <summary><c>begin_maintenance</c>.</summary>
    BeginMaintenance,

    /// <summary><c>end_maintenance</c> (completed, failed or cancelled): back to the prior mode.</summary>
    EndMaintenance,

    /// <summary>The engine enforces the maintenance deadline: back to the prior mode.</summary>
    DeadlineEnforced,

    /// <summary>The thaw-N-restarts counter reached zero on a new boot: frozen.</summary>
    ThawRestartsExhausted,

    /// <summary>A redeemed <c>emergency_recovery</c> code.</summary>
    EmergencyRecover,
}

/// <summary>Result of validating a transition.</summary>
public sealed record TransitionDecision(bool Allowed, string? ErrorCode = null, string? Message = null)
{
    public static TransitionDecision Allow { get; } = new(true);

    public static TransitionDecision Deny(string code, string message) => new(false, code, message);
}

/// <summary>
/// The requested-mode state machine (contract 1.1). Transitions are validated here and nowhere else; an invalid transition is
/// an error (<c>state_conflict</c>, <c>maintenance_active</c>, <c>maintenance_not_found</c> or <c>invalid_request</c>), never a
/// silent no-op. Modes: frozen, thawed, thawed_locked, thawed_restarts, maintenance, audit_only, emergency_recovery.
/// <para>
/// Summary of the table (<c>current</c> may be <c>null</c> for an engine that never had a mode):
/// <list type="bullet">
/// <item>SetMode(frozen|thawed|thawed_locked|thawed_restarts|audit_only): allowed from every mode except maintenance
/// (<c>maintenance_active</c>: end the session first). Leaving emergency_recovery is allowed (it is the way out).</item>
/// <item>BeginMaintenance: allowed from frozen, thawed, thawed_locked, thawed_restarts, audit_only. From maintenance:
/// <c>maintenance_active</c>. From emergency_recovery or an engine without a mode: <c>state_conflict</c>.</item>
/// <item>EndMaintenance: only from maintenance (otherwise <c>maintenance_not_found</c>); returns to the prior mode.</item>
/// <item>DeadlineEnforced: only from maintenance. ThawRestartsExhausted: only from thawed_restarts.</item>
/// <item>EmergencyRecover: allowed from any mode (a redeemed recovery code is the authority); it cancels a maintenance session.</item>
/// </list>
/// </para>
/// </summary>
public static class StateMachine
{
    /// <summary>The modes <c>set_mode</c> accepts.</summary>
    public static readonly IReadOnlyList<RequestedMode> SetModeTargets =
        [RequestedMode.Frozen, RequestedMode.Thawed, RequestedMode.ThawedLocked, RequestedMode.ThawedRestarts, RequestedMode.AuditOnly];

    public static TransitionDecision Validate(RequestedMode? current, TransitionTrigger trigger, RequestedMode? target = null)
    {
        switch (trigger)
        {
            case TransitionTrigger.SetMode:
                if (target is null || !target.Value.IsSetModeTarget())
                {
                    return TransitionDecision.Deny(ErrorCodes.InvalidRequest,
                        $"'{target?.ToWire() ?? "null"}' cannot be requested with set_mode; use frozen, thawed, thawed_locked, thawed_restarts or audit_only.");
                }

                return current == RequestedMode.Maintenance
                    ? TransitionDecision.Deny(ErrorCodes.MaintenanceActive, "A maintenance session is active; end it before changing the mode.")
                    : TransitionDecision.Allow;

            case TransitionTrigger.BeginMaintenance:
                return current switch
                {
                    null => TransitionDecision.Deny(ErrorCodes.StateConflict,
                        "The engine has no requested mode yet; set a mode (or configure an initial_mode) before starting maintenance."),
                    RequestedMode.Maintenance => TransitionDecision.Deny(ErrorCodes.MaintenanceActive, "A maintenance session is already active."),
                    RequestedMode.EmergencyRecovery => TransitionDecision.Deny(ErrorCodes.StateConflict,
                        "The device is in emergency recovery; leave it with set_mode before starting maintenance."),
                    _ => TransitionDecision.Allow,
                };

            case TransitionTrigger.EndMaintenance:
                return current == RequestedMode.Maintenance
                    ? TransitionDecision.Allow
                    : TransitionDecision.Deny(ErrorCodes.MaintenanceNotFound, "No maintenance session is active.");

            case TransitionTrigger.DeadlineEnforced:
                return current == RequestedMode.Maintenance
                    ? TransitionDecision.Allow
                    : TransitionDecision.Deny(ErrorCodes.StateConflict, "No maintenance session is active; there is no deadline to enforce.");

            case TransitionTrigger.ThawRestartsExhausted:
                return current == RequestedMode.ThawedRestarts
                    ? TransitionDecision.Allow
                    : TransitionDecision.Deny(ErrorCodes.StateConflict, "The engine is not in thawed_restarts mode.");

            case TransitionTrigger.EmergencyRecover:
                return TransitionDecision.Allow;

            default:
                return TransitionDecision.Deny(ErrorCodes.InternalError, $"Unknown trigger {trigger}.");
        }
    }

    /// <summary>
    /// Allowed maintenance phase changes requested through <c>update_maintenance</c>. Terminal phases are reached only through
    /// <c>end_maintenance</c> or the deadline. The engine itself also advances <c>thaw_requested</c> to <c>thawed_verified</c>
    /// when it observes a thawed session.
    /// </summary>
    public static bool IsAllowedPhaseChange(MaintenancePhase from, MaintenancePhase to) => (from, to) switch
    {
        (_, MaintenancePhase.Completed or MaintenancePhase.Failed or MaintenancePhase.Cancelled or MaintenancePhase.TimedOut) => false,
        (_, MaintenancePhase.Preflight) => false,
        (MaintenancePhase.Preflight or MaintenancePhase.ThawRequested, MaintenancePhase.ThawRequested) => true,
        (MaintenancePhase.Preflight or MaintenancePhase.ThawRequested, MaintenancePhase.ThawedVerified) => true,
        (MaintenancePhase.ThawedVerified, MaintenancePhase.ThawedVerified or MaintenancePhase.Executing or MaintenancePhase.RefreezeRequested) => true,
        (MaintenancePhase.Executing, MaintenancePhase.Executing or MaintenancePhase.RefreezeRequested) => true,
        (MaintenancePhase.RefreezeRequested, MaintenancePhase.RefreezeRequested or MaintenancePhase.Verifying) => true,
        (MaintenancePhase.Verifying, MaintenancePhase.Verifying) => true,
        _ => false,
    };
}
