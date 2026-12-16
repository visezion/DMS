using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>
/// A frozen session that starts in a child an earlier session already used (its rotation did not run to the end) is reported as
/// <c>boot.child_reused</c>. TESTPC: the engine missed a session, the next boot ran the same child again.
/// </summary>
public class VhdxChildReuseTests
{
    private sealed class ScriptedDisks : IDifferencingDiskService
    {
        private readonly VhdxWorld _inner;

        public ScriptedDisks(VhdxWorld inner) => _inner = inner;

        public bool FailCreates { get; set; }

        public string? CreateDifferencing(string childPath, string parentPath) =>
            FailCreates ? "the disk could not be created (scripted)" : _inner.CreateDifferencing(childPath, parentPath);

        public VirtualDiskParentInfo GetParentInfo(string path) => _inner.GetParentInfo(path);

        public VirtualDiskIdentifiers GetIdentifiers(string path) => _inner.GetIdentifiers(path);
    }

    private static async Task BootWithEngineAsync(VhdxRig rig)
    {
        rig.Clock.Advance(TimeSpan.FromMinutes(10));
        rig.World.Boot();
        rig.Info.NewBoot();
        rig.NewService();
        await rig.Provider.OnEngineStartAsync(CancellationToken.None);
    }

    [Fact]
    public async Task Normal_sessions_start_in_a_fresh_child_and_are_not_reported_as_reused()
    {
        var rig = new VhdxRig();
        for (int i = 0; i < 4; i++)
        {
            await BootWithEngineAsync(rig);
            ProviderState state = await rig.ReadAsync();
            Assert.False(state.Boot!.ChildReused, $"boot {i + 1}");
            Assert.True(state.Boot.NextChildReady, $"boot {i + 1}");
        }
    }

    [Fact]
    public async Task A_session_whose_rotation_failed_makes_the_next_boot_report_a_reused_child()
    {
        var rig = new VhdxRig();
        var disks = new ScriptedDisks(rig.World);
        rig.DiskOverride = disks;
        await BootWithEngineAsync(rig); // child A, rotation prepares B
        Assert.False((await rig.ReadAsync()).Boot!.ChildReused);

        disks.FailCreates = true;
        await BootWithEngineAsync(rig); // child B, the rotation fails: the entry still points at B
        ProviderState failed = await rig.ReadAsync();
        Assert.False(failed.Boot!.ChildReused);
        Assert.False(failed.Boot.NextChildReady);

        disks.FailCreates = false;
        await BootWithEngineAsync(rig); // the default entry boots B again
        ProviderState reused = await rig.ReadAsync();
        Assert.Equal("child_b", reused.Boot!.BootedFrom);
        Assert.True(reused.Boot.ChildReused);
        Assert.True(rig.Control().SessionChildReused);

        await BootWithEngineAsync(rig); // this time the rotation worked: the next session is clean again
        Assert.False((await rig.ReadAsync()).Boot!.ChildReused);
    }

    [Fact]
    public async Task A_restart_of_the_engine_inside_the_same_boot_is_not_a_reuse()
    {
        var rig = new VhdxRig();
        await BootWithEngineAsync(rig);
        rig.Clock.Advance(TimeSpan.FromMinutes(3)); // same boot (Info.BootTime unchanged)
        rig.NewService();
        await rig.Provider.OnEngineStartAsync(CancellationToken.None);

        Assert.False((await rig.ReadAsync()).Boot!.ChildReused);
    }

    [Fact]
    public async Task The_report_says_nothing_before_the_engine_has_started_in_this_boot()
    {
        var rig = new VhdxRig();
        await BootWithEngineAsync(rig);
        rig.Clock.Advance(TimeSpan.FromMinutes(10));
        rig.World.Boot();
        rig.Info.NewBoot();
        rig.NewService(); // booted, the engine has not started yet

        Assert.Null((await rig.ReadAsync()).Boot!.ChildReused);
    }
}

/// <summary>The boot identity: the per-boot counter of the running Windows decides "same boot", not the wall clock.</summary>
public class VhdxBootIdentityTests
{
    private const string BootIdKey = @"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Memory Management\PrefetchParameters";

    private sealed class ScriptedDisks : IDifferencingDiskService
    {
        private readonly VhdxWorld _inner;

        public ScriptedDisks(VhdxWorld inner) => _inner = inner;

        public bool FailCreates { get; set; }

        public string? CreateDifferencing(string childPath, string parentPath) =>
            FailCreates ? "the disk could not be created (scripted)" : _inner.CreateDifferencing(childPath, parentPath);

        public VirtualDiskParentInfo GetParentInfo(string path) => _inner.GetParentInfo(path);

        public VirtualDiskIdentifiers GetIdentifiers(string path) => _inner.GetIdentifiers(path);
    }

    private static async Task BootAsync(VhdxRig rig, int? bootId, bool newBootTime = true)
    {
        rig.Clock.Advance(TimeSpan.FromMinutes(10));
        rig.World.Boot();
        if (newBootTime)
        {
            rig.Info.NewBoot();
        }

        if (bootId is { } id)
        {
            rig.Registry.SetValue(BootIdKey, "BootId", id, RegistryValueType.DWord);
        }

        rig.NewService();
        await rig.Provider.OnEngineStartAsync(CancellationToken.None);
    }

    [Fact]
    public async Task A_clock_correction_inside_one_boot_is_not_a_reuse()
    {
        var rig = new VhdxRig();
        await BootAsync(rig, 100);

        // NTP or the RTC moves the clock by five minutes; the engine restarts (a crash, an upgrade, the agent starting it) inside the same boot.
        rig.Info.BootTime += TimeSpan.FromMinutes(5);
        rig.Clock.Advance(TimeSpan.FromMinutes(3));
        rig.NewService();
        await rig.Provider.OnEngineStartAsync(CancellationToken.None);

        Assert.False((await rig.ReadAsync()).Boot!.ChildReused);
        Assert.Equal(100, rig.Control().SessionBootId);
    }

    [Fact]
    public async Task The_same_clock_boot_time_but_a_new_boot_counter_is_a_new_boot()
    {
        var rig = new VhdxRig();
        var disks = new ScriptedDisks(rig.World);
        rig.DiskOverride = disks;
        await BootAsync(rig, 100); // child A, rotation prepares B
        disks.FailCreates = true;
        await BootAsync(rig, 101); // child B, its rotation fails
        disks.FailCreates = false;
        await BootAsync(rig, 102, newBootTime: false); // B again; the clock-based boot time did not even change

        Assert.True((await rig.ReadAsync()).Boot!.ChildReused);
        Assert.Equal(102, rig.Control().SessionBootId);
    }

    [Fact]
    public async Task Two_children_with_the_same_boot_counter_are_not_confused()
    {
        var rig = new VhdxRig();
        await BootAsync(rig, 100); // child A
        await BootAsync(rig, 100); // child B, from the same baseline, so it has the same counter value

        Assert.False((await rig.ReadAsync()).Boot!.ChildReused);
    }

    [Fact]
    public async Task Without_a_readable_boot_counter_the_boot_time_decides_as_before()
    {
        var rig = new VhdxRig(); // no BootId in the registry
        await BootAsync(rig, null);
        rig.Clock.Advance(TimeSpan.FromMinutes(3));
        rig.NewService();
        await rig.Provider.OnEngineStartAsync(CancellationToken.None); // same boot time

        ProviderState state = await rig.ReadAsync();
        Assert.False(state.Boot!.ChildReused);
        Assert.Null(rig.Control().SessionBootId);
    }

    [Fact]
    public async Task A_control_without_preparation_times_gives_an_unknown_not_a_fresh_child()
    {
        var log = new VhdxChildBootLogTests.FakeBootLog { Fixed = 1 };
        var rig = new VhdxRig { BootEventLog = log };
        VhdxControl control = rig.Control();
        control.ChildAPreparedAt = null; // a control written before the times were recorded
        control.ChildBPreparedAt = null;
        rig.SaveControl(control);

        await BootAsync(rig, 100);

        Assert.Null((await rig.ReadAsync()).Boot!.ChildReused);
    }
}

/// <summary>The running child's own System event log counts its boots: the signal that works even when the engine did not run in a session.</summary>
public class VhdxChildBootLogTests
{
    internal sealed class FakeBootLog : IBootEventLog
    {
        public List<DateTimeOffset> Events { get; } = [];
        public bool Fail { get; set; }
        public int? Fixed { get; set; }
        public List<DateTimeOffset> Asked { get; } = [];

        public Task<BootEventCount> CountOsStartsAsync(DateTimeOffset after, int maxEvents, TimeSpan timeout, CancellationToken cancellationToken)
        {
            Asked.Add(after);
            if (Fail)
            {
                return Task.FromResult(new BootEventCount(null, "wevtutil exit code 1: scripted"));
            }

            return Task.FromResult(new BootEventCount(Fixed ?? Math.Min(maxEvents, Events.Count(e => e > after))));
        }
    }

    internal static List<string>? AttachLog;

    private static async Task BootWithEngineAsync(VhdxRig rig)
    {
        rig.Clock.Advance(TimeSpan.FromMinutes(10));
        rig.World.Boot();
        rig.Info.NewBoot();
        rig.NewService();
        if (AttachLog is { } sink)
        {
            rig.Provider.Manager.Log = sink.Add;
        }

        await rig.Provider.OnEngineStartAsync(CancellationToken.None);
    }

    [Fact]
    public async Task A_child_with_one_start_since_it_was_created_is_fresh()
    {
        var log = new FakeBootLog { Fixed = 1 };
        var rig = new VhdxRig { BootEventLog = log };

        await BootWithEngineAsync(rig);

        Assert.False((await rig.ReadAsync()).Boot!.ChildReused);
        Assert.NotNull(rig.Control().ChildAPreparedAt);
        Assert.NotNull(rig.Control().ChildBPreparedAt); // the rotation of this session prepared B
    }

    [Fact]
    public async Task A_child_with_two_starts_since_it_was_created_was_used_before_even_when_the_engine_saw_only_this_one()
    {
        var log = new FakeBootLog { Fixed = 2 };
        var rig = new VhdxRig { BootEventLog = log };

        await BootWithEngineAsync(rig); // the first engine start in this child, so the stamp has nothing to say

        Assert.True((await rig.ReadAsync()).Boot!.ChildReused);
    }

    [Fact]
    public async Task A_log_that_cannot_be_read_leaves_the_field_absent_never_reused()
    {
        var log = new FakeBootLog { Fail = true };
        var rig = new VhdxRig { BootEventLog = log };

        await BootWithEngineAsync(rig);

        Assert.Null((await rig.ReadAsync()).Boot!.ChildReused);
    }

    [Fact]
    public async Task An_unreadable_log_does_not_hide_the_stamp_finding()
    {
        var log = new FakeBootLog { Fail = true };
        var rig = new VhdxRig { BootEventLog = log };
        await BootWithEngineAsync(rig);
        var disks = new VhdxChildReuseTestsHelpers.FailOnce(rig.World);
        rig.DiskOverride = disks;
        await BootWithEngineAsync(rig); // child B; its rotation fails
        await BootWithEngineAsync(rig); // B again

        Assert.True((await rig.ReadAsync()).Boot!.ChildReused);
    }

    [Fact]
    public async Task Events_from_before_the_child_was_created_are_not_counted()
    {
        var log = new FakeBootLog();
        var rig = new VhdxRig { BootEventLog = log };
        DateTimeOffset prepared = rig.Clock.UtcNow;
        log.Events.Add(prepared - TimeSpan.FromDays(30)); // copied from the baseline
        log.Events.Add(prepared - TimeSpan.FromMinutes(5));
        log.Events.Add(prepared + TimeSpan.FromMinutes(10)); // this boot

        await BootWithEngineAsync(rig);

        Assert.False((await rig.ReadAsync()).Boot!.ChildReused);
        Assert.Equal(prepared - TimeSpan.FromSeconds(60), log.Asked[0]); // counting starts a minute BEFORE the preparation time
    }

    [Fact]
    public async Task A_first_boot_a_few_seconds_after_the_preparation_counts_as_one_and_is_fresh()
    {
        var log = new FakeBootLog();
        var rig = new VhdxRig { BootEventLog = log };
        DateTimeOffset prepared = rig.Clock.UtcNow;
        log.Events.Add(prepared - TimeSpan.FromMinutes(20)); // the parent's own boot
        log.Events.Add(prepared + TimeSpan.FromSeconds(5)); // the engine prepared the child and asked for the restart seconds later

        await BootWithEngineAsync(rig);

        Assert.False((await rig.ReadAsync()).Boot!.ChildReused);
    }

    [Fact]
    public async Task A_second_boot_of_a_child_prepared_seconds_before_its_first_boot_is_reused()
    {
        var log = new FakeBootLog();
        var rig = new VhdxRig { BootEventLog = log };
        DateTimeOffset prepared = rig.Clock.UtcNow;
        log.Events.Add(prepared + TimeSpan.FromSeconds(5));
        log.Events.Add(prepared + TimeSpan.FromMinutes(30));

        await BootWithEngineAsync(rig);

        Assert.True((await rig.ReadAsync()).Boot!.ChildReused);
    }

    [Fact]
    public async Task A_baseline_event_older_than_a_minute_before_the_preparation_is_ignored()
    {
        var log = new FakeBootLog();
        var rig = new VhdxRig { BootEventLog = log };
        DateTimeOffset prepared = rig.Clock.UtcNow;
        log.Events.Add(prepared - TimeSpan.FromSeconds(61));
        log.Events.Add(prepared - TimeSpan.FromHours(3));
        log.Events.Add(prepared + TimeSpan.FromSeconds(10));

        await BootWithEngineAsync(rig);

        Assert.False((await rig.ReadAsync()).Boot!.ChildReused);
    }

    [Fact]
    public async Task Every_frozen_start_writes_one_stamp_line_with_the_reason_when_the_log_is_unreadable()
    {
        var log = new FakeBootLog { Fail = true };
        var rig = new VhdxRig { BootEventLog = log };
        var lines = new List<string>();
        VhdxChildBootLogTests.AttachLog = lines;
        rig.Registry.SetValue(@"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Memory Management\PrefetchParameters", "BootId", 7, RegistryValueType.DWord);

        await BootWithEngineAsync(rig);
        VhdxChildBootLogTests.AttachLog = null;

        string line = Assert.Single(lines, l => l.StartsWith("Session stamp:", StringComparison.Ordinal));
        Assert.Contains("child a", line, StringComparison.Ordinal);
        Assert.Contains("prepared at ", line, StringComparison.Ordinal);
        Assert.Contains("unreadable: wevtutil exit code 1: scripted", line, StringComparison.Ordinal);
        Assert.Contains("boot id 7", line, StringComparison.Ordinal);
        Assert.Contains("stamp match no -> reused=unknown", line, StringComparison.Ordinal);
    }

    [Fact]
    public async Task An_unreadable_log_is_tried_again_at_the_upkeep_and_then_decides()
    {
        var log = new FakeBootLog { Fail = true };
        var rig = new VhdxRig { BootEventLog = log };
        await BootWithEngineAsync(rig);
        Assert.Null((await rig.ReadAsync()).Boot!.ChildReused);

        log.Fail = false;
        log.Fixed = 1;
        rig.Clock.Advance(TimeSpan.FromMinutes(10));
        await rig.Provider.MaintainAsync(CancellationToken.None);

        Assert.False((await rig.ReadAsync()).Boot!.ChildReused);
    }

    [Fact]
    public async Task Two_events_after_the_preparation_count_as_reused()
    {
        var log = new FakeBootLog();
        var rig = new VhdxRig { BootEventLog = log };
        DateTimeOffset prepared = rig.Clock.UtcNow;
        log.Events.Add(prepared - TimeSpan.FromMinutes(5));
        log.Events.Add(prepared + TimeSpan.FromMinutes(10));
        log.Events.Add(prepared + TimeSpan.FromMinutes(40));

        await BootWithEngineAsync(rig);

        Assert.True((await rig.ReadAsync()).Boot!.ChildReused);
    }

    private sealed class ScriptedRunner : IProcessRunner
    {
        public ProcessResult Result { get; set; } = ProcessResult.Ok();

        public Task<ProcessResult> RunAsync(ProcessRequest request, CancellationToken cancellationToken) => Task.FromResult(Result);
    }

    [Theory]
    [InlineData(1, "access denied", false, null, "wevtutil exit code 1: access denied")]
    [InlineData(-1, "", true, null, "did not finish within 45 seconds")]
    [InlineData(0, "", false, "no such file", "could not be started: no such file")]
    public async Task A_failing_wevtutil_says_why_and_never_counts(int exit, string stderr, bool timedOut, string? startError, string expected)
    {
        var runner = new ScriptedRunner { Result = new ProcessResult(exit, string.Empty, stderr, timedOut, startError) };
        var reader = new WindowsBootEventLog(runner, new FakePlatform());

        BootEventCount result = await reader.CountOsStartsAsync(DateTimeOffset.UtcNow, 50, TimeSpan.FromSeconds(45), CancellationToken.None);

        Assert.Null(result.Count);
        Assert.Contains(expected, result.Problem, StringComparison.Ordinal);
    }

    [Fact]
    public async Task A_long_stderr_is_cut_to_two_hundred_characters()
    {
        var runner = new ScriptedRunner { Result = new ProcessResult(5, string.Empty, new string('x', 500)) };
        var reader = new WindowsBootEventLog(runner, new FakePlatform());

        BootEventCount result = await reader.CountOsStartsAsync(DateTimeOffset.UtcNow, 50, TimeSpan.FromSeconds(45), CancellationToken.None);

        Assert.Equal("wevtutil exit code 5: " + new string('x', 200), result.Problem);
    }

    [Fact]
    public void The_wevtutil_query_and_its_event_count_are_exact()
    {
        string query = WindowsBootEventLog.Query(new DateTimeOffset(2026, 12, 16, 10, 30, 5, TimeSpan.FromHours(2)));

        Assert.Contains("Provider[@Name='Microsoft-Windows-Kernel-General']", query, StringComparison.Ordinal);
        Assert.Contains("EventID=12", query, StringComparison.Ordinal);
        Assert.Contains("@SystemTime>'2026-12-16T08:30:05.000Z'", query, StringComparison.Ordinal);
        Assert.Equal(0, WindowsBootEventLog.CountEvents(string.Empty));
        Assert.Equal(2, WindowsBootEventLog.CountEvents("<Event xmlns='x'><System/></Event>\r\n<Event xmlns='x'><System/></Event>"));
    }
}

internal static class VhdxChildReuseTestsHelpers
{
    internal sealed class FailOnce : IDifferencingDiskService
    {
        private readonly VhdxWorld _inner;
        private bool _failed;

        public FailOnce(VhdxWorld inner) => _inner = inner;

        public string? CreateDifferencing(string childPath, string parentPath)
        {
            if (!_failed)
            {
                _failed = true;
                return "the disk could not be created (scripted)";
            }

            return _inner.CreateDifferencing(childPath, parentPath);
        }

        public VirtualDiskParentInfo GetParentInfo(string path) => _inner.GetParentInfo(path);

        public VirtualDiskIdentifiers GetIdentifiers(string path) => _inner.GetIdentifiers(path);
    }
}
