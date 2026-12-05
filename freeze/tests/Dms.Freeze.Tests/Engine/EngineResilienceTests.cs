using System.Text.RegularExpressions;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Engine;

public class EngineStatePersistenceTests
{
    private static string[] StateFiles(TestEngineHost host) => Directory.GetFiles(host.Layout.StateDirectory, "state.*.json");

    private static long Sequence(string file) =>
        long.Parse(Regex.Match(File.ReadAllText(file), "\"seq\":(\\d+)").Groups[1].Value);

    [Fact]
    public async Task A_corrupt_state_file_never_changes_protection_and_is_reported_as_an_error()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        int before = host.Uwf.MutatingCalls.Count();
        bool filterNext = host.Uwf.FilterNext == true;

        foreach (string file in StateFiles(host))
        {
            File.WriteAllBytes(file, File.ReadAllBytes(file)[..40]);
        }

        await host.RestartServiceAsync(); // also runs boot reconciliation

        Assert.True(host.Engine.IsStateCorrupt);
        ProtectionReport report = await host.StatusAsync();
        Assert.Equal(EffectiveState.Error, report.EffectiveState);
        Assert.Contains(report.Errors, e => e.Code == ErrorCodes.InternalError && e.Severity == EventSeverity.Critical && e.Message.Contains("corrupt"));
        Assert.True(host.HasEvent("state_corrupt"));

        await host.Engine.VerifyStateAsync(CancellationToken.None);
        await host.Engine.ReconcileBootAsync(CancellationToken.None);
        await host.Engine.EnforceMaintenanceDeadlineAsync(CancellationToken.None);
        await host.Engine.MonitorOverlayAsync(CancellationToken.None);

        // Protection configuration is exactly as it was: nothing was reset, enabled or disabled.
        Assert.Equal(before, host.Uwf.MutatingCalls.Count());
        Assert.Equal(filterNext, host.Uwf.FilterNext == true);
        Assert.True(host.Uwf.FilterCurrent);
    }

    [Fact]
    public async Task While_the_state_is_corrupt_mutations_are_refused_and_nothing_reaches_the_provider()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        foreach (string file in StateFiles(host))
        {
            File.WriteAllText(file, "garbage");
        }

        await host.RestartServiceAsync();
        int before = host.Uwf.MutatingCalls.Count();

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(() => host.SetModeAsync(RequestedMode.Thawed), ErrorCodes.StateConflict);
        Assert.Contains("recover_from_corrupt_state", ex.Message);
        await EngineTestExtensions.ThrowsAsync(() => host.BeginMaintenanceAsync(), ErrorCodes.StateConflict);
        await EngineTestExtensions.ThrowsAsync(() => host.ConfigureAsync(RequestedMode.Thawed), ErrorCodes.StateConflict);
        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.ScheduleRestartAsync(new ScheduleRestartRequest { When = RestartWhen.Now }, CancellationToken.None), ErrorCodes.StateConflict);

        Assert.Equal(before, host.Uwf.MutatingCalls.Count());
        Assert.Empty(host.Restart.Scheduled);
    }

    [Fact]
    public async Task An_operator_can_explicitly_recover_and_the_damaged_files_are_kept()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        foreach (string file in StateFiles(host))
        {
            File.WriteAllText(file, "garbage");
        }

        await host.RestartServiceAsync();
        Assert.True(host.Engine.IsStateCorrupt);

        SetModeResult result = await host.Engine.SetModeAsync(
            new SetModeRequest { Mode = RequestedMode.Frozen, RecoverFromCorruptState = true }, CancellationToken.None);

        Assert.Equal(RequestedMode.Frozen, result.RequestedMode);
        Assert.False(host.Engine.IsStateCorrupt);
        Assert.Equal(2, Directory.GetFiles(host.Layout.StateDirectory, "state.*.json.corrupt-*").Length);
        Assert.True(host.HasEvent("state_recovered"));

        await host.RestartServiceAsync();
        Assert.False(host.Engine.IsStateCorrupt);
        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task A_damaged_newest_slot_falls_back_to_the_previous_generation_and_says_so()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.ConfigureAsync();
        await host.SetModeAsync(RequestedMode.Thawed);
        await host.SetModeAsync(RequestedMode.Frozen); // newest generation

        string newest = StateFiles(host).OrderByDescending(Sequence).First();
        File.WriteAllBytes(newest, File.ReadAllBytes(newest)[..30]);
        int before = host.Uwf.MutatingCalls.Count();

        await host.RestartServiceAsync();

        Assert.False(host.Engine.IsStateCorrupt);
        Assert.Equal(RequestedMode.Thawed, host.Engine.State.RequestedMode); // the previous generation
        Assert.True(host.HasEvent("state_slot_recovered"));
        Assert.NotEmpty(host.Engine.StateProblems);

        // Reconcile saw "requested thawed" but the provider says frozen next: drift correction aligns the provider with
        // the recovered state, which is the last state the engine knew about (this is the designed behaviour).
        Assert.False(host.Uwf.FilterNext);
        Assert.True(host.Uwf.MutatingCalls.Count() > before);
    }

    [Fact]
    public async Task Diagnostics_flag_a_corrupt_state_as_a_failing_check()
    {
        using var host = await TestEngineHost.CreateAsync();
        foreach (string file in StateFiles(host))
        {
            File.WriteAllText(file, "garbage");
        }

        await host.RestartServiceAsync();
        DiagnosticsResult diagnostics = await host.Engine.DiagnosticsAsync(new DiagnosticsRequest(), CancellationToken.None);

        PreflightCheck check = diagnostics.Preflight.Single(c => c.Check == "state_store");
        Assert.Equal("fail", check.Status);
    }

    [Fact]
    public async Task Each_commit_goes_to_the_other_slot_so_the_previous_generation_always_survives()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.SetModeAsync(RequestedMode.Thawed);
        long seq1 = StateFiles(host).Max(Sequence);
        await host.SetModeAsync(RequestedMode.Frozen);
        long seq2 = StateFiles(host).Max(Sequence);

        Assert.Equal(2, StateFiles(host).Length);
        Assert.True(seq2 > seq1);
        Assert.Equal(2, StateFiles(host).Select(Sequence).Distinct().Count());
    }
}

public class EngineDriftAndOverlayTests
{
    [Fact]
    public async Task Somebody_disabling_the_filter_by_hand_is_noticed_and_corrected()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        host.Uwf.FilterNext = false; // `uwfmgr filter disable` run on the device

        bool corrected = await host.Engine.VerifyStateAsync(CancellationToken.None);

        Assert.True(corrected);
        Assert.True(host.Uwf.FilterNext);
        Assert.True(host.HasEvent("configuration_drift_detected"));
        Assert.True(host.HasEvent("configuration_drift_corrected"));
        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task A_removed_engine_exclusion_is_restored_before_it_can_cost_the_engine_its_state()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        host.Uwf.FilesNext.RemoveAll(p => p.EndsWith("state", StringComparison.OrdinalIgnoreCase));
        host.Uwf.FilterNext = false;

        Assert.True(await host.Engine.VerifyStateAsync(CancellationToken.None));

        Assert.Contains(host.Uwf.FilesNext, p => p.EndsWith("state", StringComparison.OrdinalIgnoreCase));
    }

    [Fact]
    public async Task A_thawed_mode_is_not_overridden_by_somebody_enabling_the_filter()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.SetModeAsync(RequestedMode.Thawed);
        host.Uwf.FilterNext = true;
        host.Uwf.VolumesNext["C:"] = true;

        Assert.True(await host.Engine.VerifyStateAsync(CancellationToken.None));

        Assert.False(host.Uwf.FilterNext);
        Assert.Empty(host.Uwf.VolumesNext);
    }

    [Fact]
    public async Task An_unreadable_state_is_reported_and_never_blindly_corrected()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        int mutations = host.Uwf.MutatingCalls.Count();

        host.Uwf.ReadFails = true;
        Assert.False(await host.Engine.VerifyStateAsync(CancellationToken.None));
        Assert.Equal(mutations, host.Uwf.MutatingCalls.Count());
        Assert.True(host.HasEvent("verification_failed"));

        host.Uwf.ReadFails = false;
        host.Uwf.FilterNextUnknown = true;
        host.Clock.Advance(TimeSpan.FromHours(1));
        Assert.False(await host.Engine.VerifyStateAsync(CancellationToken.None));
        Assert.Equal(mutations, host.Uwf.MutatingCalls.Count());
    }

    [Fact]
    public async Task Verification_failure_events_are_throttled()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        host.Uwf.ReadFails = true;

        for (int i = 0; i < 10; i++)
        {
            await host.Engine.VerifyStateAsync(CancellationToken.None);
        }

        Assert.Equal(1, host.CountEvents("verification_failed"));
    }

    [Fact]
    public async Task A_failed_probe_with_the_engine_installed_is_an_error_never_unprotected()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        host.Uwf.ReadFails = true;

        ProtectionReport report = await host.StatusAsync();

        Assert.Equal(EffectiveState.Error, report.EffectiveState);
        Assert.NotEqual(EffectiveState.Unprotected, report.EffectiveState);
        Assert.All(report.Volumes, v =>
        {
            Assert.Null(v.ProtectedCurrent);
            Assert.Null(v.ProtectedNext);
        });
        Assert.Contains(report.Errors, e => e.Code == ErrorCodes.VerificationFailed && e.Severity == EventSeverity.Critical);
    }

    [Fact]
    public async Task Overlay_thresholds_become_events_once_per_change_and_survive_a_restart()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.Engine.ConfigureAsync(new ConfigureRequest
        {
            ExclusionPresets = [],
            InitialMode = RequestedMode.Frozen,
            Overlay = new OverlayConfig { Type = OverlayType.Disk, MaxSizeMb = 4096, WarningThresholdMb = 3072, CriticalThresholdMb = 3584 },
        }, CancellationToken.None);
        await host.RebootAsync();

        host.Uwf.OverlayConsumption = 100;
        Assert.Equal(OverlayStatus.Normal, await host.Engine.MonitorOverlayAsync(CancellationToken.None));
        Assert.Equal(0, host.CountEvents("overlay_warning"));

        host.Uwf.OverlayConsumption = 3100;
        Assert.Equal(OverlayStatus.Warning, await host.Engine.MonitorOverlayAsync(CancellationToken.None));
        await host.Engine.MonitorOverlayAsync(CancellationToken.None);
        Assert.Equal(1, host.CountEvents("overlay_warning"));
        Assert.Equal(EventSeverity.Warning, host.AllEvents().Single(e => e.Type == "overlay_warning").Severity);

        await host.RestartServiceAsync();
        await host.Engine.MonitorOverlayAsync(CancellationToken.None);
        Assert.Equal(1, host.CountEvents("overlay_warning")); // not repeated after a service restart

        host.Uwf.OverlayConsumption = 3600;
        Assert.Equal(OverlayStatus.Critical, await host.Engine.MonitorOverlayAsync(CancellationToken.None));
        Assert.Equal(EventSeverity.Critical, host.AllEvents().Single(e => e.Type == "overlay_critical").Severity);

        host.Uwf.OverlayConsumption = 4096;
        Assert.Equal(OverlayStatus.Exhausted, await host.Engine.MonitorOverlayAsync(CancellationToken.None));
        Assert.Equal(1, host.CountEvents("overlay_exhausted"));
        ProtectionReport exhausted = await host.StatusAsync();
        Assert.Equal(EffectiveState.Error, exhausted.EffectiveState);
        Assert.Contains(exhausted.Errors, e => e.Code == ErrorCodes.OverlayExhausted);
        Assert.Equal(OverlayStatus.Exhausted, exhausted.Overlay!.Status);

        host.Uwf.OverlayConsumption = 10;
        Assert.Equal(OverlayStatus.Normal, await host.Engine.MonitorOverlayAsync(CancellationToken.None));
        Assert.Equal(1, host.CountEvents("overlay_normal"));
    }

    [Fact]
    public async Task The_overlay_report_carries_consumption_available_space_and_thresholds()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        host.Uwf.OverlayConsumption = 312.5;
        host.Uwf.OverlayAvailable = 700;
        host.Uwf.WarningThreshold = 600;
        host.Uwf.CriticalThreshold = 900;

        OverlayReport overlay = (await host.StatusAsync()).Overlay!;

        Assert.Equal("ram", overlay.Type);
        Assert.Equal(1024, overlay.MaxSizeMb);
        Assert.Equal(312.5, overlay.UsedMb);
        Assert.Equal(700, overlay.AvailableMb);
        Assert.Equal(600, overlay.WarningThresholdMb);
        Assert.Equal(900, overlay.CriticalThresholdMb);
        Assert.Equal(OverlayStatus.Normal, overlay.Status);
    }
}

public class EngineRestartTests
{
    private static async Task<ScheduleRestartResult> RestartAsync(TestEngineHost host, RestartWhen when = RestartWhen.Now, bool force = false, int delay = 10) =>
        await host.Engine.ScheduleRestartAsync(new ScheduleRestartRequest { When = when, DelaySeconds = delay, Force = force, Message = "test restart" }, CancellationToken.None);

    [Fact]
    public async Task The_reboot_loop_guard_blocks_the_fifth_restart_within_the_window()
    {
        using var host = await TestEngineHost.CreateAsync();

        for (int i = 0; i < 4; i++)
        {
            ScheduleRestartResult ok = await RestartAsync(host);
            Assert.True(ok.Restart.Scheduled, $"restart {i + 1}");
            host.Clock.Advance(TimeSpan.FromMinutes(1));
        }

        ScheduleRestartResult blocked = await RestartAsync(host);
        Assert.False(blocked.Restart.Scheduled);
        Assert.Equal("restart_loop_guard", blocked.Restart.DeferredReason);
        Assert.Equal(4, host.Restart.Scheduled.Count);
        Assert.True(host.HasEvent("restart_blocked_by_guard"));

        ScheduleRestartResult forced = await RestartAsync(host, force: true);
        Assert.True(forced.Restart.Scheduled);

        host.Clock.Advance(TimeSpan.FromMinutes(61));
        Assert.True((await RestartAsync(host)).Restart.Scheduled); // the window passed
    }

    [Fact]
    public async Task The_guard_survives_a_service_restart()
    {
        using var host = await TestEngineHost.CreateAsync();
        for (int i = 0; i < 4; i++)
        {
            await RestartAsync(host);
        }

        await host.RestartServiceAsync();

        Assert.Equal("restart_loop_guard", (await RestartAsync(host)).Restart.DeferredReason);
    }

    [Fact]
    public async Task A_custom_guard_limit_is_honoured()
    {
        using var host = await TestEngineHost.CreateAsync(h => h.Options = new FreezeEngineOptions { MaxRestartsPerWindow = 1 });

        Assert.True((await RestartAsync(host)).Restart.Scheduled);
        Assert.False((await RestartAsync(host)).Restart.Scheduled);
    }

    [Fact]
    public async Task If_no_users_waits_for_the_last_user_to_leave_and_then_restarts()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.Sessions.SignIn("alice");

        ScheduleRestartResult deferred = await RestartAsync(host, RestartWhen.IfNoUsers, delay: 45);

        Assert.False(deferred.Restart.Scheduled);
        Assert.Equal("users_signed_in", deferred.Restart.DeferredReason);
        Assert.Empty(host.Restart.Scheduled);
        Assert.NotNull(host.Engine.State.PendingRestart);

        await host.Engine.ProcessPendingRestartAsync(CancellationToken.None);
        Assert.Empty(host.Restart.Scheduled); // Alice is still there

        host.Sessions.Sessions.Clear();
        await host.Engine.ProcessPendingRestartAsync(CancellationToken.None);

        Assert.Equal(45, host.Restart.Scheduled.Single().Delay);
        Assert.Null(host.Engine.State.PendingRestart);
    }

    [Fact]
    public async Task A_disconnected_session_still_counts_as_a_user()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.Sessions.Sessions.Add(new UserSession(2, "bob", "PC", SessionConnectState.Disconnected, true));

        Assert.False((await RestartAsync(host, RestartWhen.IfNoUsers)).Restart.Scheduled);
    }

    [Fact]
    public async Task The_services_own_session_zero_and_users_without_a_name_do_not_count()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.Sessions.Sessions.Add(new UserSession(0, null, null, SessionConnectState.Active, false));
        host.Sessions.Sessions.Add(new UserSession(65536, null, null, SessionConnectState.Other, false));

        Assert.True((await RestartAsync(host, RestartWhen.IfNoUsers)).Restart.Scheduled);
    }

    [Fact]
    public async Task A_stale_pending_restart_is_dropped_and_a_boot_clears_it()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.Sessions.SignIn("alice");
        await RestartAsync(host, RestartWhen.IfNoUsers);
        Assert.NotNull(host.Engine.State.PendingRestart);

        host.Clock.Advance(TimeSpan.FromHours(25));
        host.Sessions.Sessions.Clear();
        await host.Engine.ProcessPendingRestartAsync(CancellationToken.None);
        Assert.Null(host.Engine.State.PendingRestart);
        Assert.Empty(host.Restart.Scheduled);
        Assert.True(host.HasEvent("restart_intent_expired"));

        host.Sessions.SignIn("alice");
        await RestartAsync(host, RestartWhen.IfNoUsers);
        await host.RebootAsync();
        Assert.Null(host.Engine.State.PendingRestart);
    }

    [Fact]
    public async Task Restarts_are_never_scheduled_when_the_sessions_cannot_be_enumerated_for_if_no_users()
    {
        using var host = await TestEngineHost.CreateAsync();
        var engine = new FreezeEngine(new EngineDependencies
        {
            Clock = host.Clock, ProcessRunner = host.Runner, Registry = host.Registry, FileSystem = host.FileSystem,
            Platform = host.Platform, SystemInfo = host.SystemInfo, Providers = [host.Uwf, host.Native], Layout = host.Layout,
            SecretProtector = new FakeSecretProtector(), RestartExecutor = host.Restart, Sessions = null,
        });
        await engine.InitializeAsync(CancellationToken.None);

        ScheduleRestartResult result = await engine.ScheduleRestartAsync(new ScheduleRestartRequest { When = RestartWhen.IfNoUsers }, CancellationToken.None);

        Assert.False(result.Restart.Scheduled);
        Assert.Equal("users_signed_in", result.Restart.DeferredReason);
    }

    [Fact]
    public async Task A_nearly_full_overlay_is_restarted_through_the_write_filter_not_the_normal_way()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        host.Uwf.OverlayConsumption = 1100; // above the 1024 MB maximum: exhausted

        ScheduleRestartResult result = await RestartAsync(host, delay: 120);

        Assert.True(result.Restart.Scheduled);
        Assert.Equal("provider", result.Restart.Via);
        Assert.Contains("safe_restart", host.Uwf.Calls);
        Assert.Empty(host.Restart.Scheduled);
        Assert.True(host.HasEvent("restart_via_provider"));
    }

    [Fact]
    public async Task A_normal_overlay_is_restarted_with_shutdown()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        host.Uwf.OverlayConsumption = 100;

        ScheduleRestartResult result = await RestartAsync(host, delay: 120);

        Assert.Equal("shutdown", result.Restart.Via);
        Assert.Equal(120, host.Restart.Scheduled.Single().Delay);
        Assert.DoesNotContain("safe_restart", host.Uwf.Calls);
    }

    [Fact]
    public async Task A_failing_executor_is_reported_and_does_not_count_against_the_guard()
    {
        using var host = await TestEngineHost.CreateAsync(h => h.Restart.Result = new RestartExecution(false, false, "shutdown.exe failed"));

        ScheduleRestartResult result = await RestartAsync(host);

        Assert.False(result.Restart.Scheduled);
        Assert.Equal("failed", result.Restart.DeferredReason);
        Assert.Equal("shutdown.exe failed", result.Restart.Error);
        Assert.Empty(host.Engine.State.RestartAttempts);
        Assert.True(host.HasEvent("restart_failed"));
    }

    [Fact]
    public async Task A_restart_that_was_already_scheduled_counts_as_scheduled()
    {
        using var host = await TestEngineHost.CreateAsync(h => h.Restart.Result = new RestartExecution(true, true, null));
        Assert.True((await RestartAsync(host)).Restart.Scheduled);
    }

    [Fact]
    public async Task Cancelling_aborts_the_shutdown_and_drops_a_deferred_intent()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.Sessions.SignIn("alice");
        await RestartAsync(host, RestartWhen.IfNoUsers);

        CancelRestartResult result = await host.Engine.CancelRestartAsync(CancellationToken.None);

        Assert.True(result.Cancelled);
        Assert.True(result.DeferredIntentCleared);
        Assert.Equal(1, host.Restart.CancelCalls);
        Assert.Null(host.Engine.State.PendingRestart);
    }

    [Fact]
    public async Task Without_a_restart_executor_the_outcome_says_so()
    {
        using var host = await TestEngineHost.CreateAsync();
        var engine = new FreezeEngine(new EngineDependencies
        {
            Clock = host.Clock, ProcessRunner = host.Runner, Registry = host.Registry, FileSystem = host.FileSystem,
            Platform = host.Platform, SystemInfo = host.SystemInfo, Providers = [host.Uwf, host.Native], Layout = host.Layout,
            SecretProtector = new FakeSecretProtector(), RestartExecutor = null, Sessions = host.Sessions,
        });
        await engine.InitializeAsync(CancellationToken.None);

        ScheduleRestartResult result = await engine.ScheduleRestartAsync(new ScheduleRestartRequest { When = RestartWhen.Now }, CancellationToken.None);

        Assert.Equal("executor_unavailable", result.Restart.DeferredReason);
    }

    [Fact]
    public async Task Restart_none_is_not_a_scheduled_restart()
    {
        using var host = await TestEngineHost.CreateAsync();
        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.ScheduleRestartAsync(new ScheduleRestartRequest { When = RestartWhen.None }, CancellationToken.None), ErrorCodes.InvalidRequest);
    }
}
