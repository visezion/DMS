using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Freeze.Tests.Engine;

public class StateMachineTests
{
    private static readonly RequestedMode?[] AllCurrents =
    [
        null,
        RequestedMode.Frozen,
        RequestedMode.Thawed,
        RequestedMode.ThawedLocked,
        RequestedMode.ThawedRestarts,
        RequestedMode.Maintenance,
        RequestedMode.AuditOnly,
        RequestedMode.EmergencyRecovery,
    ];

    public static IEnumerable<object?[]> SetModeCombinations() =>
        from current in AllCurrents
        from target in StateMachine.SetModeTargets
        select new object?[] { current, target };

    public static IEnumerable<object?[]> CurrentsOnly() => AllCurrents.Select(c => new object?[] { c });

    [Theory]
    [MemberData(nameof(SetModeCombinations))]
    public void SetMode_is_allowed_from_every_mode_except_maintenance(RequestedMode? current, RequestedMode target)
    {
        TransitionDecision decision = StateMachine.Validate(current, TransitionTrigger.SetMode, target);

        if (current == RequestedMode.Maintenance)
        {
            Assert.False(decision.Allowed);
            Assert.Equal(ErrorCodes.MaintenanceActive, decision.ErrorCode);
        }
        else
        {
            Assert.True(decision.Allowed, decision.Message);
        }
    }

    [Theory]
    [MemberData(nameof(CurrentsOnly))]
    public void SetMode_refuses_targets_that_set_mode_cannot_request(RequestedMode? current)
    {
        foreach (RequestedMode? invalid in new RequestedMode?[] { RequestedMode.Maintenance, RequestedMode.EmergencyRecovery, null })
        {
            TransitionDecision decision = StateMachine.Validate(current, TransitionTrigger.SetMode, invalid);
            Assert.False(decision.Allowed);
            Assert.Equal(ErrorCodes.InvalidRequest, decision.ErrorCode);
        }
    }

    [Theory]
    [MemberData(nameof(CurrentsOnly))]
    public void BeginMaintenance_table(RequestedMode? current)
    {
        TransitionDecision decision = StateMachine.Validate(current, TransitionTrigger.BeginMaintenance, RequestedMode.Maintenance);

        switch (current)
        {
            case null:
            case RequestedMode.EmergencyRecovery:
                Assert.False(decision.Allowed);
                Assert.Equal(ErrorCodes.StateConflict, decision.ErrorCode);
                break;
            case RequestedMode.Maintenance:
                Assert.False(decision.Allowed);
                Assert.Equal(ErrorCodes.MaintenanceActive, decision.ErrorCode);
                break;
            default:
                Assert.True(decision.Allowed, decision.Message);
                break;
        }
    }

    [Theory]
    [MemberData(nameof(CurrentsOnly))]
    public void EndMaintenance_is_only_valid_during_maintenance(RequestedMode? current)
    {
        TransitionDecision decision = StateMachine.Validate(current, TransitionTrigger.EndMaintenance);
        if (current == RequestedMode.Maintenance)
        {
            Assert.True(decision.Allowed);
        }
        else
        {
            Assert.False(decision.Allowed);
            Assert.Equal(ErrorCodes.MaintenanceNotFound, decision.ErrorCode);
        }
    }

    [Theory]
    [MemberData(nameof(CurrentsOnly))]
    public void DeadlineEnforced_is_only_valid_during_maintenance(RequestedMode? current)
    {
        TransitionDecision decision = StateMachine.Validate(current, TransitionTrigger.DeadlineEnforced);
        Assert.Equal(current == RequestedMode.Maintenance, decision.Allowed);
        if (!decision.Allowed)
        {
            Assert.Equal(ErrorCodes.StateConflict, decision.ErrorCode);
        }
    }

    [Theory]
    [MemberData(nameof(CurrentsOnly))]
    public void ThawRestartsExhausted_is_only_valid_in_thawed_restarts(RequestedMode? current)
    {
        TransitionDecision decision = StateMachine.Validate(current, TransitionTrigger.ThawRestartsExhausted);
        Assert.Equal(current == RequestedMode.ThawedRestarts, decision.Allowed);
        if (!decision.Allowed)
        {
            Assert.Equal(ErrorCodes.StateConflict, decision.ErrorCode);
        }
    }

    [Theory]
    [MemberData(nameof(CurrentsOnly))]
    public void EmergencyRecover_is_allowed_from_every_mode(RequestedMode? current) =>
        Assert.True(StateMachine.Validate(current, TransitionTrigger.EmergencyRecover, RequestedMode.EmergencyRecovery).Allowed);

    [Fact]
    public void Every_requested_mode_is_covered_by_the_table()
    {
        // 7 modes in the contract plus "no mode yet".
        Assert.Equal(Enum.GetValues<RequestedMode>().Length + 1, AllCurrents.Length);
    }

    [Theory]
    [InlineData(MaintenancePhase.Preflight, MaintenancePhase.ThawRequested, true)]
    [InlineData(MaintenancePhase.Preflight, MaintenancePhase.ThawedVerified, true)]
    [InlineData(MaintenancePhase.ThawRequested, MaintenancePhase.ThawedVerified, true)]
    [InlineData(MaintenancePhase.ThawedVerified, MaintenancePhase.Executing, true)]
    [InlineData(MaintenancePhase.ThawedVerified, MaintenancePhase.RefreezeRequested, true)]
    [InlineData(MaintenancePhase.Executing, MaintenancePhase.Executing, true)]
    [InlineData(MaintenancePhase.Executing, MaintenancePhase.RefreezeRequested, true)]
    [InlineData(MaintenancePhase.RefreezeRequested, MaintenancePhase.Verifying, true)]
    [InlineData(MaintenancePhase.ThawRequested, MaintenancePhase.Executing, false)]
    [InlineData(MaintenancePhase.ThawedVerified, MaintenancePhase.ThawRequested, false)]
    [InlineData(MaintenancePhase.Executing, MaintenancePhase.ThawedVerified, false)]
    [InlineData(MaintenancePhase.RefreezeRequested, MaintenancePhase.Executing, false)]
    [InlineData(MaintenancePhase.Verifying, MaintenancePhase.Executing, false)]
    [InlineData(MaintenancePhase.Executing, MaintenancePhase.Completed, false)]
    [InlineData(MaintenancePhase.Executing, MaintenancePhase.Failed, false)]
    [InlineData(MaintenancePhase.Executing, MaintenancePhase.Cancelled, false)]
    [InlineData(MaintenancePhase.Executing, MaintenancePhase.TimedOut, false)]
    [InlineData(MaintenancePhase.Executing, MaintenancePhase.Preflight, false)]
    public void Maintenance_phase_changes(MaintenancePhase from, MaintenancePhase to, bool allowed) =>
        Assert.Equal(allowed, StateMachine.IsAllowedPhaseChange(from, to));

    [Theory]
    [InlineData(RequestedMode.Frozen, "frozen")]
    [InlineData(RequestedMode.Thawed, "thawed")]
    [InlineData(RequestedMode.ThawedLocked, "thawed_locked")]
    [InlineData(RequestedMode.ThawedRestarts, "thawed_restarts")]
    [InlineData(RequestedMode.Maintenance, "maintenance")]
    [InlineData(RequestedMode.AuditOnly, "audit_only")]
    [InlineData(RequestedMode.EmergencyRecovery, "emergency_recovery")]
    public void Wire_names_match_the_contract(RequestedMode mode, string wire)
    {
        Assert.Equal(wire, mode.ToWire());
        Assert.True(RequestedModeExtensions.TryParseWire(wire, out RequestedMode parsed));
        Assert.Equal(mode, parsed);
        Assert.Equal($"\"{wire}\"", FreezeJson.Serialize(mode));
    }
}
