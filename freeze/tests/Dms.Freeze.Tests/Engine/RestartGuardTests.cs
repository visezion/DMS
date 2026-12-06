using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Tests.Providers;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Engine;

/// <summary>
/// The generic restart-loop guard (4 restarts per 60 minutes, <see cref="FreezeEngineOptions.MaxRestartsPerWindow"/>) after the 0.5.2 lab run: it held back the transition session's
/// "refreeze: start the new frozen session" restart and left the PC parked there. 0.5.3: the refreeze completion is exempt (the dedicated refreeze-loop guard bounds it), a blocked restart is
/// reported (<c>details.pending_restart</c>, <c>restart_pending</c>), and only restarts the engine itself scheduled are counted.
/// </summary>
public class RestartGuardTests
{
    private static Task<ScheduleRestartResult> RestartAsync(TestEngineHost host, RestartWhen when = RestartWhen.Now, bool force = false) =>
        host.Engine.ScheduleRestartAsync(new ScheduleRestartRequest { When = when, DelaySeconds = 10, Force = force, Message = "test restart" }, CancellationToken.None);

    private static async Task FillTheGuardAsync(TestEngineHost host)
    {
        for (int i = 0; i < 4; i++)
        {
            Assert.True((await RestartAsync(host)).Restart.Scheduled, $"restart {i + 1}");
            host.Clock.Advance(TimeSpan.FromMinutes(1));
        }
    }

    /// <summary>The transition session after step 2: phase idle, so the provider asks for the restart into the new frozen session.</summary>
    private static async Task<(TestEngineHost Host, VhdxRig Rig)> TransitionHostAsync()
    {
        var rig = new VhdxRig();
        rig.Options.ReserveMb = 0;
        await rig.BootAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest())).Success);
        await rig.BootAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.FrozenRequest())).Success);
        rig.World.Boot(); // R
        rig.NewService();
        await rig.Provider.OnEngineStartAsync(CancellationToken.None);
        Assert.Equal(VhdxPhase.Idle, rig.Control().Phase);
        Assert.Equal("transition.vhdx", rig.RunningName);
        TestEngineHost host = await TestEngineHost.CreateAsync(h => h.NativeOverride = rig.Provider);
        return (host, rig);
    }

    [Fact]
    public async Task The_refreeze_completion_restart_is_not_held_back_by_the_generic_guard_and_is_not_counted()
    {
        (TestEngineHost host, VhdxRig rig) = await TransitionHostAsync();
        using (host)
        {
            await FillTheGuardAsync(host);
            int before = host.Restart.Scheduled.Count;
            Assert.False((await RestartAsync(host)).Restart.Scheduled); // the generic guard is closed for everything else

            rig.Clock.Advance(TimeSpan.FromMinutes(10));
            await host.Engine.VerifyStateAsync(CancellationToken.None); // the upkeep: the provider asks for the restart
            Assert.NotNull(host.Engine.State.PendingRestart);
            Assert.True(host.Engine.State.PendingRestart!.Exempt);

            await host.Engine.ProcessPendingRestartAsync(CancellationToken.None);

            Assert.Equal(before + 1, host.Restart.Scheduled.Count);
            Assert.Null(host.Engine.State.PendingRestart);
            Assert.Equal(4, host.Engine.State.RestartAttempts.Count); // the exempt restart was not counted: the guard's budget is unchanged
        }
    }

    [Fact]
    public async Task A_restart_the_guard_blocks_is_reported_with_its_reason_and_cleared_by_the_next_boot()
    {
        using var host = await TestEngineHost.CreateAsync();
        await FillTheGuardAsync(host);

        ScheduleRestartResult blocked = await RestartAsync(host);

        Assert.Equal("restart_loop_guard", blocked.Restart.DeferredReason);
        Assert.NotNull(host.Engine.State.BlockedRestart);
        ProtectionReport report = await host.StatusAsync();
        ReportError error = Assert.Single(report.Errors, e => e.Code == ErrorCodes.RestartPending);
        Assert.Equal(EventSeverity.Warning, error.Severity);
        Assert.StartsWith("The PC must restart to finish restart requested.", error.Message);
        Assert.Contains("restart-loop guard", error.Message);
        ProviderReport active = report.Providers.Single(p => p.Id == report.ActiveProvider);
        var pending = Assert.IsType<Dictionary<string, object?>>(active.Details["pending_restart"]);
        Assert.Equal("restart requested", pending["reason"]);
        Assert.Equal("restart_loop_guard", pending["blocked_by"]);
        Assert.NotNull(pending["since"]);

        await host.RebootAsync();

        Assert.Null(host.Engine.State.BlockedRestart);
        Assert.DoesNotContain((await host.StatusAsync()).Errors, e => e.Code == ErrorCodes.RestartPending);
    }

    [Fact]
    public async Task A_blocked_restart_keeps_its_original_since_and_a_scheduled_one_clears_the_report()
    {
        using var host = await TestEngineHost.CreateAsync();
        await FillTheGuardAsync(host);
        await RestartAsync(host);
        DateTimeOffset since = host.Engine.State.BlockedRestart!.Since;
        host.Clock.Advance(TimeSpan.FromMinutes(5));
        await RestartAsync(host);
        Assert.Equal(since, host.Engine.State.BlockedRestart!.Since);

        host.Clock.Advance(TimeSpan.FromMinutes(61)); // the window passed
        Assert.True((await RestartAsync(host)).Restart.Scheduled);

        Assert.Null(host.Engine.State.BlockedRestart);
        Assert.DoesNotContain((await host.StatusAsync()).Errors, e => e.Code == ErrorCodes.RestartPending);
    }

    [Fact]
    public async Task A_restart_that_waits_for_the_users_is_reported_as_pending_too()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.Sessions.SignIn("alice");
        await RestartAsync(host, RestartWhen.IfNoUsers);

        ProtectionReport report = await host.StatusAsync();

        Assert.Contains(report.Errors, e => e.Code == ErrorCodes.RestartPending && e.Message.Contains("nobody is signed in"));
        var pending = Assert.IsType<Dictionary<string, object?>>(report.Providers.Single(p => p.Id == report.ActiveProvider).Details["pending_restart"]);
        Assert.Equal("users_signed_in", pending["blocked_by"]);
    }

    [Fact]
    public async Task Forced_restarts_are_not_counted_by_the_guard()
    {
        using var host = await TestEngineHost.CreateAsync();
        for (int i = 0; i < 6; i++)
        {
            Assert.True((await RestartAsync(host, force: true)).Restart.Scheduled);
        }

        Assert.Empty(host.Engine.State.RestartAttempts);
        for (int i = 0; i < 4; i++)
        {
            Assert.True((await RestartAsync(host)).Restart.Scheduled, $"restart {i + 1}"); // the whole budget is still there
        }

        Assert.False((await RestartAsync(host)).Restart.Scheduled);
    }

    [Fact]
    public async Task Restarts_of_the_user_or_the_os_are_never_counted()
    {
        using var host = await TestEngineHost.CreateAsync();
        for (int i = 0; i < 6; i++)
        {
            host.Clock.Advance(TimeSpan.FromMinutes(2));
            await host.RebootAsync(); // the machine restarted (a user, Windows Update, the power button): the engine only sees a new boot
        }

        Assert.Empty(host.Engine.State.RestartAttempts);
        Assert.True((await RestartAsync(host)).Restart.Scheduled);
        Assert.Single(host.Engine.State.RestartAttempts);
    }

    [Fact]
    public async Task The_guard_numbers_are_four_restarts_in_sixty_minutes()
    {
        var options = new FreezeEngineOptions();
        Assert.Equal(4, options.MaxRestartsPerWindow);
        Assert.Equal(TimeSpan.FromMinutes(60), options.RestartGuardWindow);
        await Task.CompletedTask;
    }

    [Fact]
    public async Task The_vhdx_provider_exempts_only_the_refreeze_completion()
    {
        var rig = new VhdxRig();
        Assert.True(rig.Provider.IsRestartGuardExempt("refreeze: start the new frozen session"));
        Assert.False(rig.Provider.IsRestartGuardExempt("host volume critically low: a restart discards this session"));
        await Task.CompletedTask;
    }
}
