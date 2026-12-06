using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Engine;

public class EngineMaintenanceTests
{
    [Fact]
    public async Task A_maintenance_session_walks_through_the_phases_and_returns_to_the_prior_mode()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        DateTimeOffset started = host.Clock.UtcNow;

        BeginMaintenanceResult begin = await host.BeginMaintenanceAsync(90, r => { r.TasksTotal = 3; });

        Assert.False(begin.AlreadyThawed);
        Assert.True(begin.NextSessionVerified);
        Assert.True(begin.RestartRequired);
        Assert.Equal(MaintenancePhase.ThawRequested, begin.Maintenance.Phase);
        Assert.Equal(started + TimeSpan.FromMinutes(90), begin.Maintenance.DeadlineAt);
        Assert.Equal(3, begin.Maintenance.TasksTotal);
        Assert.False(host.Uwf.FilterNext);

        // Thaw requested but not restarted: the truth is still "protected", not "maintenance".
        ProtectionReport pending = await host.StatusAsync();
        Assert.Equal(RequestedMode.Maintenance, pending.RequestedMode);
        Assert.Equal(EffectiveState.Protected, pending.EffectiveState);
        Assert.True(pending.RestartRequired);
        Assert.Equal(MaintenancePhase.ThawRequested, pending.Maintenance!.Phase);

        // The agent cannot declare the thaw verified while the provider says protected.
        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.UpdateMaintenanceAsync(new UpdateMaintenanceRequest { Phase = MaintenancePhase.ThawedVerified }, CancellationToken.None),
            ErrorCodes.VerificationFailed);

        await host.RebootAsync();
        ProtectionReport thawed = await host.StatusAsync();
        Assert.Equal(MaintenancePhase.ThawedVerified, thawed.Maintenance!.Phase); // advanced by the engine itself
        Assert.Equal(EffectiveState.Maintenance, thawed.EffectiveState);

        await host.Engine.UpdateMaintenanceAsync(new UpdateMaintenanceRequest { Phase = MaintenancePhase.Executing, TasksCompleted = 1 }, CancellationToken.None);
        UpdateMaintenanceResult progress = await host.Engine.UpdateMaintenanceAsync(
            new UpdateMaintenanceRequest { TasksCompleted = 2, LastError = "task 2 warning" }, CancellationToken.None);
        Assert.Equal(MaintenancePhase.Executing, progress.Maintenance.Phase);
        Assert.Equal(2, progress.Maintenance.TasksCompleted);
        Assert.Equal("task 2 warning", progress.Maintenance.LastError);
        Assert.Equal("task 2 warning", (await host.StatusAsync()).Errors.Single(e => e.Message.Contains("maintenance")).Message[13..]);

        await host.Engine.UpdateMaintenanceAsync(new UpdateMaintenanceRequest { Phase = MaintenancePhase.RefreezeRequested, LastError = string.Empty }, CancellationToken.None);

        EndMaintenanceResult end = await host.EndMaintenanceAsync("completed", new RestartRequest { When = RestartWhen.Now, DelaySeconds = 5 });

        Assert.Equal(RequestedMode.Frozen, end.RequestedMode);
        Assert.Equal(MaintenancePhase.Completed, end.FinalPhase);
        Assert.True(end.NextSessionVerified);
        Assert.True(end.RestartRequired);
        Assert.True(end.Restart.Scheduled);
        Assert.True(host.Uwf.FilterNext);
        Assert.Null(host.Engine.State.Maintenance);
        Assert.Null((await host.StatusAsync()).Maintenance);
        Assert.True(host.HasEvent("maintenance_started"));
        Assert.True(host.HasEvent("maintenance_ended"));

        await host.RebootAsync();
        Assert.Equal(EffectiveState.Protected, (await host.StatusAsync()).EffectiveState);
    }

    [Fact]
    public async Task When_the_device_is_already_thawed_no_restart_is_needed_and_the_prior_mode_is_restored()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.SetModeAsync(RequestedMode.Thawed);
        await host.RebootAsync(); // thawed session

        BeginMaintenanceResult begin = await host.BeginMaintenanceAsync(30, r => r.Restart = new RestartRequest { When = RestartWhen.Now, DelaySeconds = 5 });

        Assert.True(begin.AlreadyThawed);
        Assert.Equal(MaintenancePhase.ThawedVerified, begin.Maintenance.Phase);
        Assert.False(begin.Restart.Scheduled);
        Assert.Equal("already_thawed", begin.Restart.DeferredReason);
        Assert.Empty(host.Restart.Scheduled);
        Assert.Equal(EffectiveState.Maintenance, (await host.StatusAsync()).EffectiveState);

        EndMaintenanceResult end = await host.EndMaintenanceAsync();
        Assert.Equal(RequestedMode.Thawed, end.RequestedMode);
        Assert.False(host.Uwf.FilterNext);
        Assert.False(end.RestartRequired);
    }

    [Fact]
    public async Task A_maintenance_session_keeps_the_next_session_thawed_across_restarts_during_the_tasks()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.BeginMaintenanceAsync(120);
        await host.RebootAsync();

        // A task needs a reboot: the machine must come back thawed or the installed software would be reverted.
        await host.RebootAsync();
        Assert.Equal(EffectiveState.Maintenance, (await host.StatusAsync()).EffectiveState);
        Assert.False(host.Uwf.FilterNext);
    }

    [Fact]
    public async Task The_prior_thaw_restart_counter_is_preserved_and_paused_during_maintenance()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.SetModeAsync(RequestedMode.ThawedRestarts, restarts: 3);

        await host.BeginMaintenanceAsync(60);
        Assert.Null(host.Engine.State.ThawRestartsRemaining);
        await host.RebootAsync();
        await host.RebootAsync();
        Assert.Equal(RequestedMode.Maintenance, host.Engine.State.RequestedMode); // reboots do not count down during maintenance

        EndMaintenanceResult end = await host.EndMaintenanceAsync();

        Assert.Equal(RequestedMode.ThawedRestarts, end.RequestedMode);
        Assert.Equal(3, end.ThawRestartsRemaining);
        Assert.Equal(3, host.Engine.State.ThawRestartsRemaining);
        Assert.False(host.Uwf.FilterNext);
    }

    [Theory]
    [InlineData("failed", MaintenancePhase.Failed)]
    [InlineData("cancelled", MaintenancePhase.Cancelled)]
    public async Task Failed_and_cancelled_sessions_also_return_to_the_prior_mode(string outcome, MaintenancePhase phase)
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.BeginMaintenanceAsync(60);

        EndMaintenanceResult end = await host.Engine.EndMaintenanceAsync(
            new EndMaintenanceRequest { Outcome = outcome, Error = "task blew up" }, CancellationToken.None);

        Assert.Equal(phase, end.FinalPhase);
        Assert.Equal(RequestedMode.Frozen, end.RequestedMode);
        Assert.True(host.Uwf.FilterNext);
        EngineEvent ended = host.AllEvents().Last(e => e.Type == "maintenance_ended");
        Assert.Equal(outcome == "failed" ? EventSeverity.Warning : EventSeverity.Info, ended.Severity);
    }

    [Fact]
    public async Task Maintenance_argument_validation()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.SetModeAsync(RequestedMode.Frozen);

        foreach (int minutes in new[] { 0, -5, 1441 })
        {
            await EngineTestExtensions.ThrowsAsync(() => host.BeginMaintenanceAsync(minutes), ErrorCodes.InvalidRequest);
        }

        await EngineTestExtensions.ThrowsAsync(() => host.BeginMaintenanceAsync(60, r => r.MaintenanceId = "not-a-uuid"), ErrorCodes.InvalidRequest);
        await EngineTestExtensions.ThrowsAsync(() => host.BeginMaintenanceAsync(60, r => r.TasksTotal = -1), ErrorCodes.InvalidRequest);
        await EngineTestExtensions.ThrowsAsync(() => host.BeginMaintenanceAsync(60, r => r.LockUsers = true), ErrorCodes.InvalidRequest);
        await EngineTestExtensions.ThrowsAsync(() => host.EndMaintenanceAsync("exploded"), ErrorCodes.InvalidRequest);

        // Both ends of the duration range are fine.
        await host.BeginMaintenanceAsync(1);
        await host.EndMaintenanceAsync();
        await host.BeginMaintenanceAsync(1440);
    }

    [Fact]
    public async Task Maintenance_ids_must_match_and_updates_need_a_session()
    {
        using var host = await TestEngineHost.CreateAsync();
        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.UpdateMaintenanceAsync(new UpdateMaintenanceRequest { TasksCompleted = 1 }, CancellationToken.None), ErrorCodes.MaintenanceNotFound);

        await host.SetModeAsync(RequestedMode.Frozen);
        BeginMaintenanceResult begin = await host.BeginMaintenanceAsync(60, r => r.MaintenanceId = Guid.NewGuid().ToString());

        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.UpdateMaintenanceAsync(new UpdateMaintenanceRequest { MaintenanceId = Guid.NewGuid().ToString(), TasksCompleted = 1 }, CancellationToken.None),
            ErrorCodes.MaintenanceNotFound);
        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.EndMaintenanceAsync(new EndMaintenanceRequest { MaintenanceId = Guid.NewGuid().ToString() }, CancellationToken.None),
            ErrorCodes.MaintenanceNotFound);
        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.UpdateMaintenanceAsync(new UpdateMaintenanceRequest(), CancellationToken.None), ErrorCodes.InvalidRequest);

        Assert.Equal(begin.Maintenance.Id, (await host.EndMaintenanceAsync()).MaintenanceId);
    }

    [Fact]
    public async Task Terminal_phases_cannot_be_set_through_update_maintenance()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.SetModeAsync(RequestedMode.Frozen);
        await host.BeginMaintenanceAsync(60);

        foreach (MaintenancePhase phase in new[] { MaintenancePhase.Completed, MaintenancePhase.Failed, MaintenancePhase.Cancelled, MaintenancePhase.TimedOut })
        {
            await EngineTestExtensions.ThrowsAsync(
                () => host.Engine.UpdateMaintenanceAsync(new UpdateMaintenanceRequest { Phase = phase }, CancellationToken.None), ErrorCodes.StateConflict);
        }
    }

    [Fact]
    public async Task Requiring_no_users_refuses_when_somebody_is_signed_in()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.SetModeAsync(RequestedMode.Frozen);
        host.Sessions.SignIn("alice");

        await EngineTestExtensions.ThrowsAsync(() => host.BeginMaintenanceAsync(60, r => r.RequireNoUsers = true), ErrorCodes.StateConflict);
        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task Beginning_maintenance_twice_with_the_same_command_id_does_it_once()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.SetModeAsync(RequestedMode.Frozen);

        BeginMaintenanceResult first = await host.BeginMaintenanceAsync(60, r => r.CommandId = "m-1");
        BeginMaintenanceResult second = await host.BeginMaintenanceAsync(60, r => r.CommandId = "m-1");

        Assert.True(second.Replayed);
        Assert.Equal(first.Maintenance.Id, second.Maintenance.Id);
        Assert.Equal(1, host.CountEvents("maintenance_started"));
    }

    [Fact]
    public async Task A_failed_provider_call_leaves_no_half_started_session()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.SetModeAsync(RequestedMode.Frozen);
        host.Uwf.Intercept = call => call == "configure_next" ? ProviderOpResult.Fail(ErrorCodes.InternalError, "nope") : null;

        await EngineTestExtensions.ThrowsAsync(() => host.BeginMaintenanceAsync(), ErrorCodes.InternalError);

        Assert.Null(host.Engine.State.Maintenance);
        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);
    }
}

public class EngineMaintenanceDeadlineTests
{
    [Fact]
    public async Task The_deadline_is_enforced_at_the_first_boot_after_it_passed_even_if_nobody_is_around()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        DateTimeOffset started = host.Clock.UtcNow;
        await host.BeginMaintenanceAsync(60);

        await host.RebootAsync(TimeSpan.FromMinutes(10)); // boot 1 inside the window: still maintenance
        Assert.Equal(RequestedMode.Maintenance, host.Engine.State.RequestedMode);
        Assert.False(host.HasEvent("maintenance_deadline_enforced"));

        host.Clock.UtcNow = started + TimeSpan.FromMinutes(90);
        ReconcileResult boot = await host.RebootAsync(TimeSpan.FromMinutes(1)); // boot 2 after the deadline

        Assert.True(boot.MaintenanceDeadlineEnforced);
        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);
        Assert.Null(host.Engine.State.Maintenance);
        Assert.True(host.Uwf.FilterNext);
        EngineEvent evt = host.AllEvents().Single(e => e.Type == "maintenance_deadline_enforced");
        Assert.Equal(EventSeverity.Warning, evt.Severity);

        // The default policy restarts when nobody is signed in.
        Assert.True(host.Restart.Scheduled.Count >= 1);
        await host.RebootAsync();
        Assert.Equal(EffectiveState.Protected, (await host.StatusAsync()).EffectiveState);
    }

    [Fact]
    public async Task The_deadline_is_enforced_while_the_service_runs()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.BeginMaintenanceAsync(60);
        await host.RebootAsync();

        host.Clock.Advance(TimeSpan.FromMinutes(57));
        Assert.False(await host.Engine.EnforceMaintenanceDeadlineAsync(CancellationToken.None));
        Assert.Equal(RequestedMode.Maintenance, host.Engine.State.RequestedMode);

        host.Clock.Advance(TimeSpan.FromMinutes(2));
        Assert.True(await host.Engine.EnforceMaintenanceDeadlineAsync(CancellationToken.None));

        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);
        Assert.True(host.Uwf.FilterNext);
        Assert.False(await host.Engine.EnforceMaintenanceDeadlineAsync(CancellationToken.None)); // nothing left to enforce
        Assert.Equal(1, host.CountEvents("maintenance_deadline_enforced"));
    }

    [Fact]
    public async Task The_restart_after_the_deadline_honours_only_if_no_users()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.BeginMaintenanceAsync(30, r => r.OnDeadline = new RestartRequest { When = RestartWhen.IfNoUsers, DelaySeconds = 60, Message = "Maintenance ended" });
        await host.RebootAsync();
        host.Sessions.SignIn("alice");

        host.Clock.Advance(TimeSpan.FromMinutes(31));
        await host.Engine.EnforceMaintenanceDeadlineAsync(CancellationToken.None);

        // Enforced (the next boot is protected) but no restart while Alice is working.
        Assert.True(host.Uwf.FilterNext);
        Assert.Empty(host.Restart.Scheduled);
        Assert.NotNull(host.Engine.State.PendingRestart);

        host.Sessions.Sessions.Clear();
        await host.Engine.ProcessPendingRestartAsync(CancellationToken.None);

        Assert.Equal((60, "Maintenance ended"), host.Restart.Scheduled.Single());
        Assert.Null(host.Engine.State.PendingRestart);
    }

    [Fact]
    public async Task A_deadline_policy_of_now_restarts_even_when_users_are_signed_in()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.BeginMaintenanceAsync(30, r => r.OnDeadline = new RestartRequest { When = RestartWhen.Now, DelaySeconds = 90 });
        await host.RebootAsync();
        host.Sessions.SignIn("alice");

        host.Clock.Advance(TimeSpan.FromMinutes(31));
        await host.Engine.EnforceMaintenanceDeadlineAsync(CancellationToken.None);

        Assert.Equal(90, host.Restart.Scheduled.Single().Delay);
    }

    [Fact]
    public async Task A_deadline_policy_of_none_never_restarts()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.BeginMaintenanceAsync(30, r => r.OnDeadline = new RestartRequest { When = RestartWhen.None });
        await host.RebootAsync();

        host.Clock.Advance(TimeSpan.FromMinutes(31));
        await host.Engine.EnforceMaintenanceDeadlineAsync(CancellationToken.None);

        Assert.True(host.Uwf.FilterNext);
        Assert.Empty(host.Restart.Scheduled);
        Assert.Null(host.Engine.State.PendingRestart);
    }

    [Fact]
    public async Task When_the_prior_mode_cannot_be_restored_the_session_stays_and_enforcement_is_retried()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.BeginMaintenanceAsync(30);
        await host.RebootAsync();
        host.Clock.Advance(TimeSpan.FromMinutes(31));
        host.Uwf.Intercept = call => call == "configure_next" ? ProviderOpResult.Fail(ErrorCodes.InternalError, "provider down") : null;

        Assert.False(await host.Engine.EnforceMaintenanceDeadlineAsync(CancellationToken.None));

        Assert.NotNull(host.Engine.State.Maintenance);
        Assert.Contains("deadline enforcement failed", host.Engine.State.Maintenance!.LastError);
        Assert.True(host.HasEvent("maintenance_deadline_failed"));
        Assert.False(host.HasEvent("maintenance_deadline_enforced"));

        host.Uwf.Intercept = null;
        Assert.True(await host.Engine.EnforceMaintenanceDeadlineAsync(CancellationToken.None));
        Assert.Null(host.Engine.State.Maintenance);
        Assert.True(host.Uwf.FilterNext);
    }

    [Fact]
    public async Task The_deadline_survives_a_service_restart_and_is_not_extended_by_it()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        BeginMaintenanceResult begin = await host.BeginMaintenanceAsync(45);
        DateTimeOffset deadline = begin.Maintenance.DeadlineAt;

        await host.RestartServiceAsync();
        host.Clock.Advance(TimeSpan.FromMinutes(20));
        await host.RestartServiceAsync();

        Assert.Equal(deadline, host.Engine.State.Maintenance!.DeadlineAt);
    }

    [Fact]
    public async Task Enforcement_restores_the_prior_thawed_mode_without_a_restart_request_for_a_thawed_device()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.SetModeAsync(RequestedMode.Thawed);
        await host.RebootAsync();
        await host.BeginMaintenanceAsync(10);

        host.Clock.Advance(TimeSpan.FromMinutes(11));
        await host.Engine.EnforceMaintenanceDeadlineAsync(CancellationToken.None);

        Assert.Equal(RequestedMode.Thawed, host.Engine.State.RequestedMode);
        Assert.False(host.Uwf.FilterNext);
        EngineEvent evt = host.AllEvents().Single(e => e.Type == "maintenance_deadline_enforced");
        Assert.Equal("thawed", evt.Details["prior_mode"]?.ToString());
    }

    [Fact]
    public async Task A_device_is_never_left_thawed_by_a_failed_maintenance_even_after_many_reboots_without_any_agent()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        DateTimeOffset started = host.Clock.UtcNow;
        await host.BeginMaintenanceAsync(60);

        // The agent and the server are gone. The machine reboots a few times inside the window ...
        for (int i = 0; i < 3; i++)
        {
            await host.RebootAsync(TimeSpan.FromMinutes(5));
            Assert.Equal(EffectiveState.Maintenance, (await host.StatusAsync()).EffectiveState);
        }

        // ... and once more after the deadline.
        host.Clock.UtcNow = started + TimeSpan.FromHours(3);
        await host.RebootAsync();
        Assert.True(host.Uwf.FilterNext, "the next session must be protected again");
        await host.RebootAsync();
        Assert.Equal(EffectiveState.Protected, (await host.StatusAsync()).EffectiveState);
    }
}
