using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Security;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Engine;

internal static class EngineTestExtensions
{
    public static async Task<FreezeException> ThrowsAsync(Func<Task> action, string expectedCode)
    {
        FreezeException ex = await Assert.ThrowsAsync<FreezeException>(action);
        Assert.Equal(expectedCode, ex.Code);
        return ex;
    }

    public static IReadOnlyList<EngineEvent> AllEvents(this TestEngineHost host) =>
        host.Engine.GetEvents(new GetEventsRequest { Limit = 1000, IncludeAcked = true }).Select(e => e.Event).ToList();

    public static bool HasEvent(this TestEngineHost host, string type) => host.AllEvents().Any(e => e.Type == type);

    public static int CountEvents(this TestEngineHost host, string type) => host.AllEvents().Count(e => e.Type == type);

    public static Task<SetModeResult> SetModeAsync(this TestEngineHost host, RequestedMode mode, int? restarts = null, RestartRequest? restart = null, string? commandId = null) =>
        host.Engine.SetModeAsync(new SetModeRequest { Mode = mode, Restarts = restarts, Restart = restart, CommandId = commandId }, CancellationToken.None);

    public static Task<BeginMaintenanceResult> BeginMaintenanceAsync(this TestEngineHost host, int minutes = 60, Action<BeginMaintenanceRequest>? adjust = null)
    {
        var request = new BeginMaintenanceRequest { DurationMinutes = minutes };
        adjust?.Invoke(request);
        return host.Engine.BeginMaintenanceAsync(request, CancellationToken.None);
    }

    public static Task<EndMaintenanceResult> EndMaintenanceAsync(this TestEngineHost host, string outcome = "completed", RestartRequest? restart = null) =>
        host.Engine.EndMaintenanceAsync(new EndMaintenanceRequest { Outcome = outcome, Restart = restart }, CancellationToken.None);

    /// <summary>Configures with initial mode frozen and reboots into the protected session.</summary>
    public static async Task FreezeAndRebootAsync(this TestEngineHost host)
    {
        await host.ConfigureAsync(RequestedMode.Frozen);
        await host.RebootAsync();
    }
}

public class EngineBasicsTests
{
    [Fact]
    public async Task A_fresh_engine_reports_no_mode_and_a_confirmed_unprotected_state()
    {
        using var host = await TestEngineHost.CreateAsync();

        ProtectionReport report = await host.StatusAsync();

        Assert.Null(report.RequestedMode);
        Assert.Equal(EffectiveState.Unprotected, report.EffectiveState);
        Assert.False(report.RestartRequired);
        Assert.Null(report.Pending);
        Assert.Equal("uwf", report.ActiveProvider);
        Assert.Equal(ReportSource.Engine, report.Source);
        Assert.True(report.Engine.Installed);
        Assert.True(report.Engine.Reachable);
        Assert.Equal("0.1.0-test", report.Engine.Version);
        Assert.Equal(1, report.Engine.ApiVersion);
        Assert.True(Guid.TryParse(report.Engine.InstallId, out _));
        Assert.Equal("standalone", report.Engine.OperatingMode);
        Assert.True(report.StateRevision >= 1);
    }

    [Fact]
    public async Task The_install_id_and_revision_survive_a_service_restart()
    {
        using var host = await TestEngineHost.CreateAsync();
        string id = host.Engine.State.InstallId;
        await host.SetModeAsync(RequestedMode.Thawed);
        long revision = host.Engine.State.StateRevision;

        await host.RestartServiceAsync();

        Assert.Equal(id, host.Engine.State.InstallId);
        Assert.True(host.Engine.State.StateRevision >= revision);
        Assert.Equal(RequestedMode.Thawed, host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task Hello_describes_the_engine()
    {
        using var host = await TestEngineHost.CreateAsync();

        HelloResult hello = host.Engine.Hello(1_048_576, ["hello", "get_status"]);

        Assert.Equal("0.1.0-test", hello.Version);
        Assert.Equal(1, hello.ApiVersion);
        Assert.Equal(host.Engine.State.InstallId, hello.InstallId);
        Assert.Equal(1_048_576, hello.MaxRequestBytes);
        Assert.False(hello.PasswordConfigured);
        Assert.Contains("frozen", hello.SupportedModes);
        Assert.DoesNotContain("thawed_locked", hello.SupportedModes);
        Assert.DoesNotContain("audit_only", hello.SupportedModes);
    }

    [Fact]
    public async Task Without_a_provider_the_device_is_unsupported_and_nothing_can_be_changed()
    {
        using var host = await TestEngineHost.CreateAsync(h =>
        {
            h.Uwf.Capability = new ProviderCapability("uwf", false, ProviderReason.EditionUnsupported);
            h.Native.Capability = new ProviderCapability("native", false, ProviderReason.DriverNotInstalled);
        });

        ProtectionReport report = await host.StatusAsync();

        Assert.Equal(EffectiveState.Unsupported, report.EffectiveState);
        Assert.Null(report.ActiveProvider);
        Assert.Equal(new[] { "uwf", "native" }, report.Providers.Select(p => p.Id).ToArray());
        Assert.Equal("edition_unsupported", FreezeJson.Serialize(report.Providers[0].Reason).Trim('"'));

        await EngineTestExtensions.ThrowsAsync(() => host.SetModeAsync(RequestedMode.Frozen), ErrorCodes.EditionUnsupported);
        Assert.Empty(host.Uwf.MutatingCalls);
    }
}

public class EngineConfigureAndModeTests
{
    [Fact]
    public async Task Configuring_to_frozen_excludes_the_engine_directories_BEFORE_enabling_the_filter()
    {
        using var host = await TestEngineHost.CreateAsync();

        await host.ConfigureAsync(RequestedMode.Frozen);

        int exclusions = host.Uwf.Calls.FindIndex(c => c.StartsWith("add_exclusions", StringComparison.Ordinal));
        int enable = host.Uwf.Calls.FindIndex(c => c.StartsWith("configure_next filter=True", StringComparison.Ordinal));
        Assert.True(exclusions >= 0 && enable >= 0, string.Join("\n", host.Uwf.Calls));
        Assert.True(exclusions < enable, "exclusions must be in place before the filter is enabled");

        foreach (string directory in host.Layout.PersistentDirectories)
        {
            Assert.Contains(host.Uwf.FilesNext, p => string.Equals(p, directory, StringComparison.OrdinalIgnoreCase));
        }
    }

    [Fact]
    public async Task A_frozen_request_is_pending_until_the_restart_and_only_then_protected()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.ConfigureAsync(RequestedMode.Frozen);

        ProtectionReport before = await host.StatusAsync();

        Assert.Equal(RequestedMode.Frozen, before.RequestedMode);
        Assert.Equal(EffectiveState.Unprotected, before.EffectiveState);
        Assert.True(before.RestartRequired);
        Assert.NotNull(before.Pending);
        Assert.Equal(RequestedMode.Frozen, before.Pending!.Mode);
        VolumeReport volume = before.Volumes.Single(v => v.Volume == "C:");
        Assert.False(volume.ProtectedCurrent);
        Assert.True(volume.ProtectedNext);

        await host.RebootAsync();
        ProtectionReport after = await host.StatusAsync();

        Assert.Equal(EffectiveState.Protected, after.EffectiveState);
        Assert.False(after.RestartRequired);
        Assert.Null(after.Pending);
        Assert.True(after.Volumes.Single(v => v.Volume == "C:").ProtectedCurrent);
    }

    [Fact]
    public async Task The_engine_never_enables_the_filter_when_its_exclusions_cannot_be_confirmed()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.Uwf.IgnoreExclusionWrites = true;

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(() => host.ConfigureAsync(RequestedMode.Frozen), ErrorCodes.VerificationFailed);

        Assert.Contains("not in place", ex.Message);
        Assert.DoesNotContain(host.Uwf.Calls, c => c.StartsWith("configure_next", StringComparison.Ordinal));
        Assert.Null(host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task A_provider_failure_while_adding_exclusions_stops_before_the_filter_is_touched()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.Uwf.Intercept = call => call == "add_exclusions" ? ProviderOpResult.Fail(ErrorCodes.InternalError, "boom") : null;

        await EngineTestExtensions.ThrowsAsync(() => host.SetModeAsync(RequestedMode.Frozen), ErrorCodes.InternalError);

        Assert.DoesNotContain(host.Uwf.Calls, c => c.StartsWith("configure_next", StringComparison.Ordinal));
    }

    [Fact]
    public async Task A_provider_that_accepts_but_does_not_apply_fails_verification_and_leaves_the_state_alone()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.ConfigureAsync(); // exclusions in place, no mode yet
        host.Uwf.IgnoreWrites = true;

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(() => host.SetModeAsync(RequestedMode.Frozen), ErrorCodes.VerificationFailed);

        Assert.Contains("next session", ex.Message);
        Assert.Null(host.Engine.State.RequestedMode);
        Assert.Null(host.Engine.State.ThawRestartsRemaining);
    }

    [Fact]
    public async Task An_unreadable_next_session_is_a_failure_never_a_pass()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.ConfigureAsync();
        host.Uwf.FilterNextUnknown = true;

        await EngineTestExtensions.ThrowsAsync(() => host.SetModeAsync(RequestedMode.Frozen), ErrorCodes.VerificationFailed);
        Assert.Null(host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task Thawing_turns_the_filter_off_for_the_next_session_and_unprotects_the_volumes()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();

        SetModeResult result = await host.SetModeAsync(RequestedMode.Thawed);

        Assert.True(result.NextSessionVerified);
        Assert.True(result.RestartRequired);
        Assert.False(host.Uwf.FilterNext);
        Assert.Empty(host.Uwf.VolumesNext);

        // "Accepted and verified for next session" is not "effective now".
        ProtectionReport now = await host.StatusAsync();
        Assert.Equal(EffectiveState.Protected, now.EffectiveState);
        Assert.True(now.RestartRequired);
        Assert.Equal(RequestedMode.Thawed, now.Pending!.Mode);

        await host.RebootAsync();
        Assert.Equal(EffectiveState.Unprotected, (await host.StatusAsync()).EffectiveState);
    }

    [Fact]
    public async Task A_restart_request_is_carried_out_after_the_state_is_committed()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.ConfigureAsync();

        SetModeResult result = await host.SetModeAsync(RequestedMode.Frozen, restart: new RestartRequest { When = RestartWhen.Now, DelaySeconds = 30, Message = "Protecting this PC" });

        Assert.True(result.Restart.Scheduled);
        Assert.Equal("shutdown", result.Restart.Via);
        Assert.Equal((30, "Protecting this PC"), host.Restart.Scheduled.Single());
        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);
        Assert.True(host.HasEvent("restart_scheduled"));
    }

    [Fact]
    public async Task Configuration_never_changes_an_existing_mode()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.SetModeAsync(RequestedMode.Thawed);

        await host.ConfigureAsync(RequestedMode.Frozen); // initial_mode applies only to an engine that never had a mode

        Assert.Equal(RequestedMode.Thawed, host.Engine.State.RequestedMode);
        Assert.False(host.Uwf.FilterNext);
    }

    [Fact]
    public async Task Initial_mode_applies_only_the_first_time()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.ConfigureAsync(RequestedMode.Thawed);
        Assert.Equal(RequestedMode.Thawed, host.Engine.State.RequestedMode);

        await host.SetModeAsync(RequestedMode.Frozen);
        await host.ConfigureAsync(RequestedMode.Thawed);

        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);
        Assert.True(host.Uwf.FilterNext);
    }

    [Fact]
    public async Task Re_applying_the_configuration_protects_a_newly_added_volume_without_changing_the_mode()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.SystemInfo.Volumes["D:"] = new VolumeFacts("D:", true, "NTFS", 1000, 500, true);
        await host.FreezeAndRebootAsync();

        await host.ConfigureAsync(adjust: r => r.Volumes = [new VolumeConfig { Volume = "C:", Protect = true }, new VolumeConfig { Volume = "D:", Protect = true }]);

        Assert.True(host.Uwf.VolumesNext["D:"]);
        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);
    }

    [Theory]
    [InlineData(RequestedMode.ThawedLocked)]
    [InlineData(RequestedMode.AuditOnly)]
    public async Task Modes_this_build_cannot_enforce_are_refused_truthfully(RequestedMode mode)
    {
        using var host = await TestEngineHost.CreateAsync();

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(() => host.SetModeAsync(mode), ErrorCodes.InvalidRequest);

        Assert.Contains("not supported in this build", ex.Message);
        Assert.Empty(host.Uwf.MutatingCalls);
    }

    [Theory]
    [InlineData(RequestedMode.Maintenance)]
    [InlineData(RequestedMode.EmergencyRecovery)]
    public async Task Maintenance_and_emergency_recovery_cannot_be_requested_with_set_mode(RequestedMode mode)
    {
        using var host = await TestEngineHost.CreateAsync();
        await EngineTestExtensions.ThrowsAsync(() => host.SetModeAsync(mode), ErrorCodes.InvalidRequest);
    }

    [Theory]
    [InlineData(null)]
    [InlineData(0)]
    [InlineData(51)]
    public async Task Thawed_restarts_needs_a_count_between_1_and_50(int? restarts)
    {
        using var host = await TestEngineHost.CreateAsync();
        await EngineTestExtensions.ThrowsAsync(() => host.SetModeAsync(RequestedMode.ThawedRestarts, restarts), ErrorCodes.InvalidRequest);
    }

    [Fact]
    public async Task A_restart_count_is_rejected_for_every_other_mode()
    {
        using var host = await TestEngineHost.CreateAsync();
        await EngineTestExtensions.ThrowsAsync(() => host.SetModeAsync(RequestedMode.Frozen, 3), ErrorCodes.InvalidRequest);
    }

    [Fact]
    public async Task Both_ends_of_the_restart_range_are_accepted()
    {
        using var host = await TestEngineHost.CreateAsync();
        Assert.Equal(1, (await host.SetModeAsync(RequestedMode.ThawedRestarts, 1)).ThawRestartsRemaining);
        Assert.Equal(50, (await host.SetModeAsync(RequestedMode.ThawedRestarts, 50)).ThawRestartsRemaining);
    }

    [Theory]
    [InlineData(-1, null)]
    [InlineData(3601, null)]
    public async Task Restart_delay_must_be_between_0_and_3600_seconds(int delay, string? message)
    {
        using var host = await TestEngineHost.CreateAsync();
        var restart = new RestartRequest { When = RestartWhen.Now, DelaySeconds = delay, Message = message };
        await EngineTestExtensions.ThrowsAsync(() => host.SetModeAsync(RequestedMode.Thawed, restart: restart), ErrorCodes.InvalidRequest);
    }
}

public class EngineThawRestartsTests
{
    [Fact]
    public async Task Boots_1_to_N_after_the_command_are_thawed_and_boot_N_plus_1_is_frozen()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync(); // protected session

        await host.SetModeAsync(RequestedMode.ThawedRestarts, restarts: 3);
        Assert.Equal(3, host.Engine.State.ThawRestartsRemaining);

        // The session in which the command was given is not counted.
        Assert.Equal(EffectiveState.Protected, (await host.StatusAsync()).EffectiveState);

        ReconcileResult boot1 = await host.RebootAsync();
        Assert.True(boot1.NewBoot);
        Assert.Equal(EffectiveState.Unprotected, (await host.StatusAsync()).EffectiveState);
        Assert.Equal(2, host.Engine.State.ThawRestartsRemaining);
        Assert.Equal(RequestedMode.ThawedRestarts, host.Engine.State.RequestedMode);

        await host.RebootAsync();
        Assert.Equal(EffectiveState.Unprotected, (await host.StatusAsync()).EffectiveState);
        Assert.Equal(1, host.Engine.State.ThawRestartsRemaining);

        ReconcileResult boot3 = await host.RebootAsync();
        Assert.True(boot3.RefrozenAfterThawRestarts);
        ProtectionReport third = await host.StatusAsync();
        Assert.Equal(EffectiveState.Unprotected, third.EffectiveState); // boot 3 is still thawed ...
        Assert.Equal(RequestedMode.Frozen, third.RequestedMode);         // ... but the engine has re-requested frozen
        Assert.Null(third.ThawRestartsRemaining);
        Assert.True(third.RestartRequired);
        Assert.True(host.Uwf.FilterNext);

        await host.RebootAsync(); // boot N+1
        Assert.Equal(EffectiveState.Protected, (await host.StatusAsync()).EffectiveState);
        Assert.True(host.HasEvent("thaw_restarts_completed"));
        Assert.Equal(3, host.CountEvents("thaw_restarts_decremented"));
    }

    [Fact]
    public async Task One_restart_means_thawed_for_exactly_one_boot()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.SetModeAsync(RequestedMode.ThawedRestarts, restarts: 1);

        await host.RebootAsync(); // boot 1: thawed, counter hits zero, frozen re-requested
        Assert.Equal(EffectiveState.Unprotected, (await host.StatusAsync()).EffectiveState);
        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);

        await host.RebootAsync(); // boot 2: frozen
        Assert.Equal(EffectiveState.Protected, (await host.StatusAsync()).EffectiveState);
    }

    [Fact]
    public async Task A_service_restart_inside_the_same_boot_does_not_use_up_a_restart()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.SetModeAsync(RequestedMode.ThawedRestarts, restarts: 2);
        await host.RebootAsync(); // boot 1
        Assert.Equal(1, host.Engine.State.ThawRestartsRemaining);

        await host.RestartServiceAsync();
        await host.RestartServiceAsync();
        await host.Engine.ReconcileBootAsync(CancellationToken.None);

        Assert.Equal(1, host.Engine.State.ThawRestartsRemaining);
        Assert.Equal(RequestedMode.ThawedRestarts, host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task A_new_boot_is_detected_from_the_boot_time_or_an_uptime_that_went_backwards()
    {
        using var host = await TestEngineHost.CreateAsync();
        var saved = new BootRecord { BootTime = host.Clock.UtcNow - TimeSpan.FromHours(1), UptimeSeconds = 3600 };

        Assert.False(host.Engine.IsNewBoot(saved, new BootInfo(saved.BootTime + TimeSpan.FromSeconds(3), TimeSpan.FromSeconds(3700))));
        Assert.True(host.Engine.IsNewBoot(saved, new BootInfo(saved.BootTime + TimeSpan.FromMinutes(5), TimeSpan.FromSeconds(60))));
        Assert.True(host.Engine.IsNewBoot(saved, new BootInfo(saved.BootTime, TimeSpan.FromSeconds(120)))); // same boot time but uptime went backwards
        Assert.True(host.Engine.IsNewBoot(null, new BootInfo(saved.BootTime, TimeSpan.FromSeconds(120))));
    }

    [Fact]
    public async Task The_same_boot_is_not_counted_twice_even_when_reconcile_runs_repeatedly()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.SetModeAsync(RequestedMode.ThawedRestarts, restarts: 5);
        await host.RebootAsync();

        for (int i = 0; i < 5; i++)
        {
            ReconcileResult repeat = await host.Engine.ReconcileBootAsync(CancellationToken.None);
            Assert.False(repeat.NewBoot);
        }

        Assert.Equal(4, host.Engine.State.ThawRestartsRemaining);
    }

    [Fact]
    public async Task When_the_refreeze_cannot_be_applied_at_boot_the_engine_keeps_frozen_requested_and_retries()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.SetModeAsync(RequestedMode.ThawedRestarts, restarts: 1);
        host.Uwf.Intercept = call => call == "configure_next" ? ProviderOpResult.Fail(ErrorCodes.InternalError, "provider hiccup") : null;

        await host.RebootAsync();

        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);
        Assert.False(host.Uwf.FilterNext);
        Assert.True(host.HasEvent("provider_error"));

        host.Uwf.Intercept = null;
        Assert.True(await host.Engine.VerifyStateAsync(CancellationToken.None));
        Assert.True(host.Uwf.FilterNext);
        Assert.True(host.HasEvent("configuration_drift_corrected"));
    }
}

public class EngineIdempotencyTests
{
    [Fact]
    public async Task A_repeated_command_id_returns_the_original_outcome_without_doing_the_work_again()
    {
        using var host = await TestEngineHost.CreateAsync();

        SetModeResult first = await host.SetModeAsync(RequestedMode.Thawed, commandId: "cmd-1");
        int calls = host.Uwf.Calls.Count;
        long revision = host.Engine.State.StateRevision;

        SetModeResult second = await host.SetModeAsync(RequestedMode.Thawed, commandId: "cmd-1");

        Assert.Null(first.Replayed);
        Assert.True(second.Replayed);
        Assert.Equal(first.StateRevision, second.StateRevision);
        Assert.Equal(calls, host.Uwf.Calls.Count);
        Assert.Equal(revision, host.Engine.State.StateRevision);
    }

    [Fact]
    public async Task A_repeated_command_id_is_recognised_for_a_different_request_body_too()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.SetModeAsync(RequestedMode.Thawed, commandId: "cmd-1");

        // The command id identifies the command: the original outcome comes back, the new body is not executed.
        SetModeResult replay = await host.SetModeAsync(RequestedMode.Frozen, commandId: "cmd-1");

        Assert.True(replay.Replayed);
        Assert.Equal(RequestedMode.Thawed, replay.RequestedMode);
        Assert.Equal(RequestedMode.Thawed, host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task Remembered_commands_survive_a_service_restart_and_a_reboot()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.SetModeAsync(RequestedMode.Thawed, commandId: "cmd-persist");

        await host.RestartServiceAsync();
        Assert.True((await host.SetModeAsync(RequestedMode.Thawed, commandId: "cmd-persist")).Replayed);

        await host.RebootAsync();
        Assert.True((await host.SetModeAsync(RequestedMode.Thawed, commandId: "cmd-persist")).Replayed);
    }

    [Fact]
    public async Task A_new_command_id_is_executed()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.SetModeAsync(RequestedMode.Thawed, commandId: "a");

        SetModeResult second = await host.SetModeAsync(RequestedMode.Frozen, commandId: "b");

        Assert.Null(second.Replayed);
        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task Failed_commands_are_not_remembered_so_a_retry_runs_again()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.Uwf.Intercept = call => call == "configure_next" ? ProviderOpResult.Fail(ErrorCodes.InternalError, "transient") : null;
        await EngineTestExtensions.ThrowsAsync(() => host.SetModeAsync(RequestedMode.Thawed, commandId: "retry-me"), ErrorCodes.InternalError);

        host.Uwf.Intercept = null;
        SetModeResult retry = await host.SetModeAsync(RequestedMode.Thawed, commandId: "retry-me");

        Assert.Null(retry.Replayed);
        Assert.Equal(RequestedMode.Thawed, host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task A_command_with_an_id_marks_the_engine_as_managed()
    {
        using var host = await TestEngineHost.CreateAsync();
        Assert.Equal("standalone", host.Engine.State.OperatingMode);

        await host.SetModeAsync(RequestedMode.Thawed);
        Assert.Equal("standalone", host.Engine.State.OperatingMode);

        await host.SetModeAsync(RequestedMode.Frozen, commandId: "from-the-server");
        Assert.Equal("managed", host.Engine.State.OperatingMode);
        Assert.Equal("managed", (await host.StatusAsync()).Engine.OperatingMode);
    }

    [Fact]
    public async Task The_command_history_is_bounded()
    {
        using var host = await TestEngineHost.CreateAsync(h => h.Options = new FreezeEngineOptions { MaxRecentCommands = 5 });
        for (int i = 0; i < 12; i++)
        {
            await host.SetModeAsync(i % 2 == 0 ? RequestedMode.Thawed : RequestedMode.Frozen, commandId: "c" + i);
        }

        Assert.Equal(5, host.Engine.State.RecentCommands.Count);
        Assert.Equal("c11", host.Engine.State.RecentCommands[^1].CommandId);
    }

    [Fact]
    public async Task Old_commands_expire()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.SetModeAsync(RequestedMode.Thawed, commandId: "old");
        host.Clock.Advance(TimeSpan.FromDays(15));
        await host.SetModeAsync(RequestedMode.Frozen, commandId: "new");

        Assert.DoesNotContain(host.Engine.State.RecentCommands, c => c.CommandId == "old");
    }
}

public class EngineValidationTests
{
    [Fact]
    public async Task Invalid_transitions_are_state_conflicts_or_their_specific_codes()
    {
        using var host = await TestEngineHost.CreateAsync();

        await EngineTestExtensions.ThrowsAsync(() => host.BeginMaintenanceAsync(), ErrorCodes.StateConflict);              // never had a mode
        await EngineTestExtensions.ThrowsAsync(() => host.EndMaintenanceAsync(), ErrorCodes.MaintenanceNotFound);

        await host.SetModeAsync(RequestedMode.Frozen);
        await host.BeginMaintenanceAsync();
        await EngineTestExtensions.ThrowsAsync(() => host.BeginMaintenanceAsync(), ErrorCodes.MaintenanceActive);
        await EngineTestExtensions.ThrowsAsync(() => host.SetModeAsync(RequestedMode.Thawed), ErrorCodes.MaintenanceActive);
    }

    [Theory]
    [InlineData("""{"provider":"bogus"}""")]
    [InlineData("""{"volumes":[{"volume":"ZZ:","protect":true}]}""")]
    [InlineData("""{"volumes":[{"volume":"","protect":true}]}""")]
    [InlineData("""{"volumes":[{"volume":"C:","protect":true},{"volume":"c","protect":false}]}""")]
    [InlineData("""{"overlay":{"type":"disk","max_size_mb":64}}""")]
    [InlineData("""{"overlay":{"type":"disk","max_size_mb":2000000}}""")]
    [InlineData("""{"overlay":{"warning_threshold_mb":2048,"critical_threshold_mb":1024}}""")]
    [InlineData("""{"overlay":{"max_size_mb":1024,"critical_threshold_mb":2048}}""")]
    [InlineData("""{"overlay":{"warning_threshold_mb":10}}""")]
    [InlineData("""{"file_exclusions":[""]}""")]
    [InlineData("""{"exclusion_presets":["not_a_preset"]}""")]
    [InlineData("""{"initial_mode":"maintenance"}""")]
    [InlineData("""{"initial_mode":"emergency_recovery"}""")]
    [InlineData("""{"initial_mode":"thawed_restarts"}""")]
    [InlineData("""{"initial_mode":"frozen","volumes":[{"volume":"C:","protect":false}]}""")]
    [InlineData("""{"initial_mode":"thawed_locked"}""")]
    public async Task Invalid_configurations_are_rejected_before_the_provider_is_touched(string json)
    {
        using var host = await TestEngineHost.CreateAsync();
        ConfigureRequest request = FreezeJson.Deserialize<ConfigureRequest>(json)!;

        await EngineTestExtensions.ThrowsAsync(() => host.Engine.ConfigureAsync(request, CancellationToken.None), ErrorCodes.InvalidRequest);

        Assert.Empty(host.Uwf.MutatingCalls);
    }

    [Fact]
    public async Task Persistent_spaces_need_the_native_provider()
    {
        using var host = await TestEngineHost.CreateAsync();
        ConfigureRequest request = FreezeJson.Deserialize<ConfigureRequest>("""{"persistent_spaces":[{"id":"x","size_mb":128,"drive_letter":"P:"}]}""")!;

        await EngineTestExtensions.ThrowsAsync(() => host.Engine.ConfigureAsync(request, CancellationToken.None), ErrorCodes.ProviderUnavailable);
        Assert.Empty(host.Uwf.MutatingCalls);
    }

    [Theory]
    [InlineData(@"C:\Windows\System32")]
    [InlineData(@"C:\")]
    [InlineData(@"C:\ProgramData\DMS\Security")]
    [InlineData(@"C:\Program Files\DMS Freeze")]
    public async Task A_denied_file_exclusion_fails_the_whole_configuration_before_anything_is_applied(string path)
    {
        using var host = await TestEngineHost.CreateAsync();

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(
            () => host.ConfigureAsync(RequestedMode.Frozen, r => r.FileExclusions = [@"C:\ProgramData\DMS\Telemetry", path]),
            ErrorCodes.ExclusionDenied);

        Assert.Contains(path.TrimEnd('\\'), ex.Message, StringComparison.OrdinalIgnoreCase);
        Assert.Empty(host.Uwf.MutatingCalls);
        Assert.Null(host.Engine.State.RequestedMode);
    }

    [Theory]
    [InlineData(@"HKLM\SYSTEM\CurrentControlSet\Services\Evil")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Run")]
    [InlineData(@"HKCU\Software\X")]
    public async Task A_denied_registry_exclusion_fails_the_whole_configuration(string key)
    {
        using var host = await TestEngineHost.CreateAsync();

        await EngineTestExtensions.ThrowsAsync(
            () => host.ConfigureAsync(null, r => r.RegistryExclusions = [key]), ErrorCodes.ExclusionDenied);

        Assert.Empty(host.Uwf.MutatingCalls);
    }

    [Fact]
    public async Task Volume_spellings_are_normalised()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.ConfigureAsync(null, r => r.Volumes = [new VolumeConfig { Volume = "c", Protect = true }]);

        Assert.Equal("C:", host.Engine.State.Configuration!.Volumes.Single().Volume);
    }

    [Fact]
    public async Task The_default_presets_create_the_DMS_directories_and_exclude_them()
    {
        using var host = await TestEngineHost.CreateAsync();

        await host.ConfigureAsync(null, r => r.ExclusionPresets = null);

        Assert.Contains(@"C:\ProgramData\DMS\Telemetry", host.FileSystem.CreatedDirectories);
        Assert.Contains(host.Uwf.FilesNext, p => p == @"C:\ProgramData\DMS\Telemetry");
        Assert.Contains(host.Uwf.FilesNext, p => p == @"C:\ProgramData\DMS\Agent\state");
        Assert.DoesNotContain(host.Uwf.FilesNext, p => p.Contains("Security", StringComparison.OrdinalIgnoreCase));
        Assert.False(host.Uwf.PersistDomainNext);
    }

    [Fact]
    public async Task On_a_domain_joined_device_the_domain_trust_preset_is_on_by_default()
    {
        using var host = await TestEngineHost.CreateAsync(h => h.SystemInfo.Facts = h.SystemInfo.Facts with { DomainJoined = true });

        await host.ConfigureAsync(null, r => r.ExclusionPresets = null);

        Assert.True(host.Uwf.PersistDomainNext);
        Assert.Contains(host.Uwf.RegistryNext, p => p == @"HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC");
    }

    [Fact]
    public async Task Exclusions_the_engine_added_earlier_are_removed_when_no_longer_wanted_but_foreign_ones_stay()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.Uwf.FilesNext.Add(@"C:\SomebodyElses\Folder");
        await host.ConfigureAsync(null, r => r.FileExclusions = [@"C:\ProgramData\DMS\Custom"]);
        Assert.Contains(host.Uwf.FilesNext, p => p == @"C:\ProgramData\DMS\Custom");

        await host.ConfigureAsync(null, r => r.FileExclusions = []);

        Assert.DoesNotContain(host.Uwf.FilesNext, p => p == @"C:\ProgramData\DMS\Custom");
        Assert.Contains(host.Uwf.FilesNext, p => p == @"C:\SomebodyElses\Folder");
        foreach (string directory in host.Layout.PersistentDirectories)
        {
            Assert.Contains(host.Uwf.FilesNext, p => string.Equals(p, directory, StringComparison.OrdinalIgnoreCase));
        }
    }

    [Fact]
    public async Task Fast_startup_is_disabled_on_request_and_verified()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.Registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power", "HiberbootEnabled", 1);

        ConfigureResult first = await host.Engine.ConfigureAsync(new ConfigureRequest { ExclusionPresets = [], DisableFastStartup = true }, CancellationToken.None);

        Assert.Contains("fast startup disabled", first.Applied);
        Assert.Contains(host.Registry.Writes, w => w.EndsWith("HiberbootEnabled=0"));

        int writes = host.Registry.Writes.Count;
        ConfigureResult second = await host.Engine.ConfigureAsync(new ConfigureRequest { ExclusionPresets = [], DisableFastStartup = true }, CancellationToken.None);
        Assert.Contains("fast startup already disabled", second.Applied);
        Assert.Equal(writes, host.Registry.Writes.Count);
    }

    [Fact]
    public async Task A_group_policy_that_forces_fast_startup_on_is_reported()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.Registry.Set(@"HKLM\SOFTWARE\Policies\Microsoft\Windows\System", "HiberbootEnabled", 1);

        ConfigureResult result = await host.Engine.ConfigureAsync(new ConfigureRequest { ExclusionPresets = [], DisableFastStartup = true }, CancellationToken.None);

        Assert.Contains(result.Warnings, w => w.Contains("Group Policy"));
    }

    [Fact]
    public async Task Overlay_type_and_size_cannot_change_while_the_filter_is_active()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();

        await EngineTestExtensions.ThrowsAsync(
            () => host.ConfigureAsync(null, r => r.Overlay = new OverlayConfig { Type = OverlayType.Disk, MaxSizeMb = 4096 }),
            ErrorCodes.StateConflict);
    }

    [Fact]
    public async Task Overlay_settings_are_applied_and_read_back_while_the_filter_is_off()
    {
        using var host = await TestEngineHost.CreateAsync();

        ConfigureResult result = await host.Engine.ConfigureAsync(new ConfigureRequest
        {
            ExclusionPresets = [],
            Overlay = new OverlayConfig { Type = OverlayType.Disk, MaxSizeMb = 4096, WarningThresholdMb = 3072, CriticalThresholdMb = 3584 },
        }, CancellationToken.None);

        Assert.Contains("overlay", result.Applied);
        Assert.Equal(OverlayType.Disk, host.Uwf.OverlayTypeNext);
        Assert.Equal(4096, host.Uwf.OverlayMaxNext);
        Assert.Equal(3072, host.Uwf.WarningThreshold);
        Assert.Equal(3584, host.Uwf.CriticalThreshold);
        Assert.Empty(result.Warnings);

        ProtectionReport report = await host.StatusAsync();
        Assert.Equal("ram", report.Overlay!.Type);                 // current session is unchanged ...
        Assert.Equal("disk", report.Overlay.NextType);             // ... the next one differs
        Assert.Equal(4096, report.Overlay.NextMaxSizeMb);
        Assert.True(report.RestartRequired);
    }

    [Fact]
    public async Task An_overlay_the_provider_did_not_apply_fails_verification()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.ConfigureAsync();
        host.Uwf.IgnoreWrites = true;

        await EngineTestExtensions.ThrowsAsync(
            () => host.ConfigureAsync(null, r => r.Overlay = new OverlayConfig { Type = OverlayType.Disk, MaxSizeMb = 4096 }),
            ErrorCodes.VerificationFailed);
    }

    [Fact]
    public async Task A_missing_uwf_feature_on_a_supported_edition_triggers_installation_and_reports_the_restart()
    {
        using var host = await TestEngineHost.CreateAsync(h => h.Uwf.Capability = new ProviderCapability("uwf", false, ProviderReason.FeatureNotInstalled));

        await EngineTestExtensions.ThrowsAsync(() => host.ConfigureAsync(RequestedMode.Frozen), ErrorCodes.RestartRequired);

        Assert.Contains("install_feature", host.Uwf.Calls);
        Assert.DoesNotContain(host.Uwf.Calls, c => c.StartsWith("configure_next", StringComparison.Ordinal));
        Assert.True(host.HasEvent("feature_install_requested"));
    }

    [Fact]
    public async Task Servicing_mode_is_set_for_the_next_session_and_verified()
    {
        using var host = await TestEngineHost.CreateAsync();

        ConfigureResult result = await host.Engine.ConfigureAsync(new ConfigureRequest { ExclusionPresets = [], ServicingMode = true }, CancellationToken.None);

        Assert.Contains(result.Applied, a => a.Contains("servicing mode enabled"));
        Assert.True(host.Uwf.ServicingNext);
    }
}

public class EngineCommitTests
{
    [Fact]
    public async Task A_commit_into_a_protected_system_location_is_denied()
    {
        using var host = await TestEngineHost.CreateAsync();

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.CommitFileAsync(new CommitFileRequest { Path = @"C:\Windows\System32\evil.dll" }, CancellationToken.None),
            ErrorCodes.ExclusionDenied);

        Assert.Contains("maintenance session", ex.Message);
        Assert.DoesNotContain(host.Uwf.Calls, c => c.StartsWith("commit_file", StringComparison.Ordinal));
    }

    [Fact]
    public async Task A_commit_of_an_ordinary_file_goes_to_the_provider()
    {
        using var host = await TestEngineHost.CreateAsync();

        CommitResult result = await host.Engine.CommitFileAsync(new CommitFileRequest { Path = @"c:\data\settings.json" }, CancellationToken.None);

        Assert.True(result.Committed);
        Assert.Equal(@"C:\data\settings.json", result.Target);
        Assert.Contains(@"commit_file C:\data\settings.json", host.Uwf.Calls);
        Assert.True(host.HasEvent("file_committed"));
    }

    [Fact]
    public async Task A_registry_commit_is_validated_and_forwarded()
    {
        using var host = await TestEngineHost.CreateAsync();

        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.CommitRegistryAsync(new CommitRegistryRequest { Key = @"HKLM\SYSTEM\CurrentControlSet\Services\Evil" }, CancellationToken.None),
            ErrorCodes.ExclusionDenied);

        CommitResult ok = await host.Engine.CommitRegistryAsync(new CommitRegistryRequest { Key = @"HKEY_LOCAL_MACHINE\SOFTWARE\Vendor", Value = "Setting" }, CancellationToken.None);
        Assert.Equal(@"HKLM\SOFTWARE\Vendor\Setting", ok.Target);
        Assert.Contains(@"commit_registry HKLM\SOFTWARE\Vendor Setting", host.Uwf.Calls);
    }

    [Fact]
    public async Task A_provider_without_commit_support_reports_it()
    {
        using var host = await TestEngineHost.CreateAsync(h =>
            h.Uwf.Capability = new ProviderCapability("uwf", true, ProviderReason.Ok, null, ProviderFeatures.VolumeProtection));

        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.CommitFileAsync(new CommitFileRequest { Path = @"C:\data\x.json" }, CancellationToken.None), ErrorCodes.ProviderUnavailable);
    }

    [Fact]
    public async Task While_the_filter_is_active_and_the_engine_directories_are_not_yet_excluded_state_writes_are_committed()
    {
        using var host = await TestEngineHost.CreateAsync();
        // The device is protected in the CURRENT session, but this session's exclusion list does not cover the engine's directories.
        host.Uwf.FilterCurrent = true;
        host.Uwf.FilterNext = true;
        host.Uwf.Protect(host.LayoutDrive, current: true, next: true);
        host.Uwf.FilesCurrent.Clear();

        await host.SetModeAsync(RequestedMode.Frozen);

        Assert.Contains(host.Uwf.Calls, c => c.StartsWith("commit_file", StringComparison.Ordinal) && c.Contains("state."));
    }

    [Fact]
    public async Task When_the_exclusions_are_in_force_no_commit_is_needed()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync(); // exclusions are now part of the current session
        host.Uwf.Calls.Clear();

        await host.SetModeAsync(RequestedMode.ThawedRestarts, restarts: 2);

        Assert.DoesNotContain(host.Uwf.Calls, c => c.StartsWith("commit_file", StringComparison.Ordinal));
    }
}

public class EngineEventAndKeyTests
{
    [Fact]
    public async Task The_recovery_key_is_delivered_only_when_asked_for_and_only_until_acknowledged()
    {
        using var host = await TestEngineHost.CreateAsync();

        Assert.Null((await host.StatusAsync(includeKey: false)).RecoveryKey);

        RecoveryKeyReport key = (await host.StatusAsync(includeKey: true)).RecoveryKey!;
        Assert.Equal(32, Convert.FromBase64String(key.SecretB64).Length);
        Assert.True(Guid.TryParse(key.KeyId, out _));

        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.AckRecoveryKeyAsync(new AckRecoveryKeyRequest { KeyId = "wrong" }, CancellationToken.None), ErrorCodes.InvalidRequest);
        Assert.NotNull((await host.StatusAsync(includeKey: true)).RecoveryKey);

        Assert.True((await host.Engine.AckRecoveryKeyAsync(new AckRecoveryKeyRequest { KeyId = key.KeyId }, CancellationToken.None)).Acknowledged);
        Assert.Null((await host.StatusAsync(includeKey: true)).RecoveryKey);

        await host.RestartServiceAsync();
        Assert.Null((await host.StatusAsync(includeKey: true)).RecoveryKey);
    }

    [Fact]
    public async Task Unacknowledged_events_ride_in_the_report_at_most_100_at_a_time_until_acknowledged()
    {
        using var host = await TestEngineHost.CreateAsync();
        for (int i = 0; i < 130; i++)
        {
            host.Engine.RecoveryChallenge(new RecoveryChallengeRequest { Purpose = RecoveryPurposes.ThawNextRestart });
        }

        ProtectionReport first = await host.StatusAsync();
        Assert.Equal(100, first.Events.Count);
        Assert.All(first.Events, e => Assert.True(Guid.TryParse(e.Id, out _)));

        AckEventsResult ack = await host.Engine.AckEventsAsync(new AckEventsRequest { Ids = first.Events.Select(e => e.Id).ToList() }, CancellationToken.None);
        Assert.Equal(100, ack.Acked);

        ProtectionReport second = await host.StatusAsync();
        Assert.True(second.Events.Count >= 30);
        Assert.DoesNotContain(second.Events, e => first.Events.Any(f => f.Id == e.Id));
    }

    [Fact]
    public async Task Events_can_be_left_out_of_the_report()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.Engine.RecoveryChallenge(new RecoveryChallengeRequest { Purpose = RecoveryPurposes.ThawNextRestart });

        ProtectionReport report = await host.Engine.GetStatusAsync(new StatusRequest { IncludeEvents = false }, CancellationToken.None);

        Assert.Empty(report.Events);
    }

    [Fact]
    public async Task Acknowledging_nothing_is_an_invalid_request()
    {
        using var host = await TestEngineHost.CreateAsync();
        await EngineTestExtensions.ThrowsAsync(() => host.Engine.AckEventsAsync(new AckEventsRequest(), CancellationToken.None), ErrorCodes.InvalidRequest);
    }
}
