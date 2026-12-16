using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Protocol;
using Dms.Freeze.Service.Hosting;
using Dms.Freeze.Service.Logging;
using Dms.Freeze.Service.Pipe;
using Dms.Freeze.Service.Platform;
using Dms.Freeze.Tests.Engine;
using Dms.Freeze.Tests.Support;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Hosting;
using Microsoft.Extensions.Logging;
using Microsoft.Extensions.Logging.Abstractions;
using Xunit;

namespace Dms.Freeze.Tests.Service;

public class ServiceLoopsTests
{
    private static readonly ServiceTimings Timings = new()
    {
        Tick = TimeSpan.FromMilliseconds(20),
        DeadlineInterval = TimeSpan.FromSeconds(30),
        OverlayInterval = TimeSpan.FromSeconds(60),
        VerifyInterval = TimeSpan.FromMinutes(5),
        PendingRestartInterval = TimeSpan.FromSeconds(15),
    };

    private static ServiceLoops LoopsFor(TestEngineHost host, ILogger? logger = null) =>
        new(host.Engine, host.Clock, Timings, logger ?? NullLogger.Instance);

    [Fact]
    public async Task The_four_jobs_exist_and_none_is_due_at_the_start()
    {
        using var host = await TestEngineHost.CreateAsync();
        ServiceLoops loops = LoopsFor(host);

        Assert.Equal(new[] { "maintenance_deadline", "overlay_monitor", "state_verification", "pending_restart" }, loops.JobNames);

        await loops.TickAsync(CancellationToken.None);

        Assert.All(loops.RunCounts.Values, count => Assert.Equal(0, count));
    }

    [Fact]
    public async Task Jobs_run_when_their_interval_has_passed_and_not_before()
    {
        using var host = await TestEngineHost.CreateAsync();
        ServiceLoops loops = LoopsFor(host);

        host.Clock.Advance(TimeSpan.FromSeconds(16));
        await loops.TickAsync(CancellationToken.None);
        Assert.Equal(1, loops.RunCounts["pending_restart"]);
        Assert.Equal(0, loops.RunCounts["maintenance_deadline"]);

        host.Clock.Advance(TimeSpan.FromSeconds(15));
        await loops.TickAsync(CancellationToken.None);
        Assert.Equal(2, loops.RunCounts["pending_restart"]);
        Assert.Equal(1, loops.RunCounts["maintenance_deadline"]);
        Assert.Equal(0, loops.RunCounts["overlay_monitor"]);

        host.Clock.Advance(TimeSpan.FromSeconds(30));
        await loops.TickAsync(CancellationToken.None);
        Assert.Equal(1, loops.RunCounts["overlay_monitor"]);
        Assert.Equal(0, loops.RunCounts["state_verification"]);

        host.Clock.Advance(TimeSpan.FromMinutes(5));
        await loops.TickAsync(CancellationToken.None);
        Assert.Equal(1, loops.RunCounts["state_verification"]);
    }

    [Fact]
    public async Task A_job_does_not_run_twice_for_one_interval()
    {
        using var host = await TestEngineHost.CreateAsync();
        ServiceLoops loops = LoopsFor(host);
        host.Clock.Advance(TimeSpan.FromMinutes(6));

        await loops.TickAsync(CancellationToken.None);
        await loops.TickAsync(CancellationToken.None);
        await loops.TickAsync(CancellationToken.None);

        Assert.All(loops.RunCounts.Values, count => Assert.Equal(1, count));
    }

    [Fact]
    public async Task A_clock_that_jumps_backwards_makes_jobs_due_again_instead_of_waiting_for_the_old_time()
    {
        using var host = await TestEngineHost.CreateAsync();
        ServiceLoops loops = LoopsFor(host);
        host.Clock.Advance(TimeSpan.FromMinutes(6));
        await loops.TickAsync(CancellationToken.None);
        Assert.Equal(1, loops.RunCounts["overlay_monitor"]);

        host.Clock.Advance(TimeSpan.FromHours(-5)); // an NTP correction, a manual change
        await loops.TickAsync(CancellationToken.None);

        Assert.Equal(2, loops.RunCounts["overlay_monitor"]);
    }

    [Fact]
    public async Task An_overdue_maintenance_window_is_ended_by_the_deadline_job()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.Engine.BeginMaintenanceAsync(new BeginMaintenanceRequest { DurationMinutes = 5 }, CancellationToken.None);
        await host.RebootAsync(); // now in the thawed maintenance session
        ServiceLoops loops = LoopsFor(host);

        host.Clock.Advance(TimeSpan.FromMinutes(6));
        await loops.TickAsync(CancellationToken.None);

        Assert.True(host.HasEvent("maintenance_deadline_enforced"));
        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);
        Assert.True(host.Uwf.FilterNext);
    }

    [Fact]
    public async Task The_verification_job_corrects_drift()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.SetModeAsync(RequestedMode.Frozen);
        host.Uwf.FilterNext = false; // somebody switched the filter off behind the engine's back
        ServiceLoops loops = LoopsFor(host);

        host.Clock.Advance(TimeSpan.FromMinutes(6));
        await loops.TickAsync(CancellationToken.None);

        Assert.True(host.Uwf.FilterNext);
    }

    [Fact]
    public async Task A_failing_job_is_contained_and_the_others_still_run()
    {
        using var host = await TestEngineHost.CreateAsync();
        var logger = new ListLogger();
        ServiceLoops loops = LoopsFor(host, logger);
        host.Uwf.ReadFails = false;

        // An engine that was never initialised throws from every job; use a second loops object over such an engine.
        using var broken = await TestEngineHost.CreateAsync();
        var crashing = new ServiceLoops(
            new FreezeEngine(new EngineDependencies
            {
                Clock = broken.Clock,
                ProcessRunner = broken.Runner,
                Registry = broken.Registry,
                FileSystem = broken.FileSystem,
                Platform = broken.Platform,
                SystemInfo = broken.SystemInfo,
                Providers = [broken.Uwf],
                Layout = broken.Layout,
                SecretProtector = new FakeSecretProtector(),
            }),
            broken.Clock, Timings, logger);

        broken.Clock.Advance(TimeSpan.FromMinutes(6));
        await crashing.TickAsync(CancellationToken.None); // must not throw

        Assert.All(crashing.RunCounts.Values, count => Assert.Equal(0, count));
        Assert.Equal(4, logger.Entries.Count(e => e.Level == LogLevel.Error)); // one per job, each logged once
        Assert.NotNull(loops);
    }

    [Fact]
    public async Task A_job_that_keeps_failing_is_logged_at_most_every_ten_minutes()
    {
        using var broken = await TestEngineHost.CreateAsync();
        var logger = new ListLogger();
        var crashing = new ServiceLoops(
            new FreezeEngine(new EngineDependencies
            {
                Clock = broken.Clock,
                ProcessRunner = broken.Runner,
                Registry = broken.Registry,
                FileSystem = broken.FileSystem,
                Platform = broken.Platform,
                SystemInfo = broken.SystemInfo,
                Providers = [broken.Uwf],
                Layout = broken.Layout,
                SecretProtector = new FakeSecretProtector(),
            }),
            broken.Clock, Timings, logger);

        for (int minute = 0; minute < 9; minute++)
        {
            broken.Clock.Advance(TimeSpan.FromMinutes(1));
            await crashing.TickAsync(CancellationToken.None);
        }

        // 9 minutes: the pending-restart job failed ~36 times, but was logged once.
        Assert.Equal(4, logger.Entries.Count(e => e.Level == LogLevel.Error));

        broken.Clock.Advance(TimeSpan.FromMinutes(11));
        await crashing.TickAsync(CancellationToken.None);
        Assert.True(logger.Entries.Count(e => e.Level == LogLevel.Error) > 4);
    }

    [Fact]
    public async Task Cancellation_stops_the_loop_without_an_error()
    {
        using var host = await TestEngineHost.CreateAsync();
        ServiceLoops loops = LoopsFor(host);
        using var cancellation = new CancellationTokenSource(TimeSpan.FromMilliseconds(150));

        await loops.RunAsync(cancellation.Token); // returns normally when cancelled

        Assert.True(cancellation.IsCancellationRequested);
    }

    [Fact]
    public async Task The_loop_ticks_on_its_own_and_runs_due_jobs()
    {
        using var host = await TestEngineHost.CreateAsync();
        ServiceLoops loops = LoopsFor(host);
        host.Clock.Advance(TimeSpan.FromMinutes(6)); // everything is due
        using var cancellation = new CancellationTokenSource();

        Task run = loops.RunAsync(cancellation.Token);
        var deadline = DateTime.UtcNow.AddSeconds(10);
        while (loops.RunCounts.Values.Any(c => c == 0) && DateTime.UtcNow < deadline)
        {
            await Task.Delay(20);
        }

        await cancellation.CancelAsync();
        await run;
        Assert.All(loops.RunCounts.Values, count => Assert.True(count >= 1));
    }

    [Fact]
    public void The_production_timings_are_the_documented_ones()
    {
        var production = new ServiceTimings();

        Assert.Equal(TimeSpan.FromSeconds(30), production.DeadlineInterval);
        Assert.Equal(TimeSpan.FromSeconds(60), production.OverlayInterval);
        Assert.Equal(TimeSpan.FromMinutes(5), production.VerifyInterval);
        Assert.Equal(TimeSpan.FromSeconds(15), production.PendingRestartInterval);
        Assert.Equal(TimeSpan.FromSeconds(5), production.Tick);
    }
}

internal sealed class ListLogger : ILogger
{
    public List<(LogLevel Level, string Message, Exception? Error)> Entries { get; } = new();

    public IDisposable? BeginScope<TState>(TState state)
        where TState : notnull => null;

    public bool IsEnabled(LogLevel logLevel) => true;

    public void Log<TState>(LogLevel logLevel, EventId eventId, TState state, Exception? exception, Func<TState, Exception?, string> formatter) =>
        Entries.Add((logLevel, formatter(state, exception), exception));
}

public class FileLoggerTests
{
    private static ILogger Logger(FileLoggerProvider provider) => provider.CreateLogger("Dms.Freeze.Service.Hosting.EngineWorker");

    [Fact]
    public void Lines_have_a_utc_timestamp_a_level_a_short_category_and_the_message()
    {
        using var temp = new TempDirectory();
        var clock = new FakeClock(new DateTimeOffset(2026, 11, 27, 10, 30, 15, 123, TimeSpan.Zero));
        using var provider = new FileLoggerProvider(temp.Path, clock: clock);

        Logger(provider).LogInformation("Engine started with {Count} volumes", 2);

        string[] tail = provider.Tail(10).ToArray();
        Assert.Equal("2026-11-27T10:30:15.123Z [INF] EngineWorker: Engine started with 2 volumes", Assert.Single(tail));
        string file = Path.Combine(temp.Path, "dmsfreeze-20261127.log");
        Assert.Equal(tail[0], File.ReadAllText(file).TrimEnd());
    }

    [Fact]
    public void Entries_below_the_minimum_level_are_dropped()
    {
        using var temp = new TempDirectory();
        using var provider = new FileLoggerProvider(temp.Path, LogLevel.Warning);

        Logger(provider).LogInformation("hidden");
        Logger(provider).LogWarning("shown");
        Logger(provider).LogError("also shown");

        Assert.Equal(2, provider.Tail(10).Count);
        Assert.DoesNotContain(provider.Tail(10), l => l.Contains("hidden", StringComparison.Ordinal));
    }

    [Fact]
    public void An_entry_is_always_one_line_even_when_the_message_or_exception_has_several()
    {
        using var temp = new TempDirectory();
        using var provider = new FileLoggerProvider(temp.Path);

        Logger(provider).LogError(new InvalidOperationException("first\r\nsecond"), "boom\nsecond line\r\nthird");

        string line = Assert.Single(provider.Tail(10));
        Assert.DoesNotContain('\n', line);
        Assert.DoesNotContain('\r', line);
        Assert.Contains("InvalidOperationException: first | second", line, StringComparison.Ordinal);
        Assert.Single(File.ReadAllLines(Directory.GetFiles(temp.Path)[0]));
    }

    [Fact]
    public void The_tail_is_bounded_and_returns_the_newest_lines_oldest_first()
    {
        using var temp = new TempDirectory();
        using var provider = new FileLoggerProvider(temp.Path, tailCapacity: 5);

        for (int i = 0; i < 12; i++)
        {
            Logger(provider).LogInformation("line {Number}", i);
        }

        IReadOnlyList<string> tail = provider.Tail(100);
        Assert.Equal(5, tail.Count);
        Assert.EndsWith("line 7", tail[0], StringComparison.Ordinal);
        Assert.EndsWith("line 11", tail[^1], StringComparison.Ordinal);
        Assert.Equal(2, provider.Tail(2).Count);
        Assert.Empty(provider.Tail(0));
    }

    [Fact]
    public void A_file_that_grows_past_the_limit_is_moved_aside()
    {
        using var temp = new TempDirectory();
        using var provider = new FileLoggerProvider(temp.Path, maxFileBytes: 200);

        for (int i = 0; i < 30; i++)
        {
            Logger(provider).LogInformation("a reasonably long line number {Number} to fill the file up", i);
        }

        string[] files = Directory.GetFiles(temp.Path, "dmsfreeze-*.log");
        Assert.True(files.Length > 1, string.Join(", ", files));
        Assert.Contains(files, f => Path.GetFileName(f).Contains(".1.log", StringComparison.Ordinal));
        Assert.Equal(30, files.Sum(f => File.ReadAllLines(f).Length));
    }

    [Fact]
    public void Files_older_than_the_retention_are_deleted_once_a_day()
    {
        using var temp = new TempDirectory();
        string old = Path.Combine(temp.Path, "dmsfreeze-20260101.log");
        string recent = Path.Combine(temp.Path, "dmsfreeze-20261120.log");
        string unrelated = Path.Combine(temp.Path, "notes.txt");
        File.WriteAllText(old, "x");
        File.WriteAllText(recent, "x");
        File.WriteAllText(unrelated, "x");
        var clock = new FakeClock(new DateTimeOffset(2026, 11, 27, 10, 0, 0, TimeSpan.Zero));
        File.SetLastWriteTimeUtc(old, clock.UtcNow.UtcDateTime.AddDays(-40));
        File.SetLastWriteTimeUtc(recent, clock.UtcNow.UtcDateTime.AddDays(-3));
        File.SetLastWriteTimeUtc(unrelated, clock.UtcNow.UtcDateTime.AddDays(-400));
        using var provider = new FileLoggerProvider(temp.Path, clock: clock, retentionDays: 14);

        Logger(provider).LogInformation("hello");

        Assert.False(File.Exists(old));
        Assert.True(File.Exists(recent));
        Assert.True(File.Exists(unrelated)); // only the engine's own log files are ever touched
    }

    [Fact]
    public void A_log_directory_that_cannot_be_written_never_throws()
    {
        using var temp = new TempDirectory();
        string blocked = Path.Combine(temp.Path, "blocked");
        File.WriteAllText(blocked, "this is a file where the log directory should be");
        using var provider = new FileLoggerProvider(Path.Combine(blocked, "logs"));

        Logger(provider).LogError("still fine");

        Assert.Single(provider.Tail(10)); // kept in memory for diagnostics
    }

    [Fact]
    public async Task Concurrent_writers_do_not_lose_or_interleave_lines()
    {
        using var temp = new TempDirectory();
        using var provider = new FileLoggerProvider(temp.Path, tailCapacity: 1000);

        await Task.WhenAll(Enumerable.Range(0, 8).Select(t => Task.Run(() =>
        {
            for (int i = 0; i < 50; i++)
            {
                Logger(provider).LogInformation("writer {Writer} line {Line}", t, i);
            }
        })));

        string[] lines = File.ReadAllLines(Directory.GetFiles(temp.Path)[0]);
        Assert.Equal(400, lines.Length);
        Assert.All(lines, l => Assert.Matches(@"^\d{4}-\d\d-\d\dT[\d:.]+Z \[INF\] EngineWorker: writer \d line \d+$", l));
    }
}

public class WtsSessionEnumeratorTests
{
    [Theory]
    [InlineData(1, 0, "alice", true)]   // active console session
    [InlineData(2, 1, "bob", true)]     // connected
    [InlineData(3, 4, "carol", true)]   // disconnected (still signed in)
    [InlineData(4, 3, "dave", true)]    // shadow
    [InlineData(0, 0, "SYSTEM", false)] // session 0 is services
    [InlineData(1, 0, "", false)]       // no user yet (logon screen)
    [InlineData(1, 0, null, false)]
    [InlineData(65536, 6, "", false)]   // listener
    [InlineData(5, 5, "erin", false)]   // idle
    [InlineData(6, 9, "frank", false)]  // initialising
    [InlineData(7, 7, "gina", false)]   // reset
    public void Only_real_signed_in_sessions_count_as_users(int sessionId, int state, string? user, bool expected)
    {
        Assert.Equal(expected, WtsSessionEnumerator.IsInteractive(sessionId, state, user));
    }

    [Theory]
    [InlineData(0, SessionConnectState.Active)]
    [InlineData(1, SessionConnectState.Connected)]
    [InlineData(4, SessionConnectState.Disconnected)]
    [InlineData(6, SessionConnectState.Other)]
    [InlineData(9, SessionConnectState.Other)]
    public void Connection_states_are_mapped(int wtsState, SessionConnectState expected)
    {
        Assert.Equal(expected, WtsSessionEnumerator.Map(wtsState));
    }

    [VmFact]
    public void The_real_enumeration_works_and_never_reports_session_zero_as_a_user()
    {
        IReadOnlyList<UserSession> sessions = new WtsSessionEnumerator().GetSessions();

        Assert.NotEmpty(sessions);
        Assert.DoesNotContain(sessions, s => s.SessionId == 0 && s.IsInteractive);
    }
}

public class ServiceCompositionTests
{
    private static RequestLogEntry Entry(string op, bool ok, string? code = null) =>
        new("id", op, "PC\\bob", CallerKind.Administrator, ok, code, TimeSpan.FromMilliseconds(12));

    [Theory]
    [InlineData("hello")]
    [InlineData("get_status")]
    [InlineData("get_events")]
    [InlineData("diagnostics")]
    [InlineData("recovery_challenge")]
    public void Routine_reads_are_not_logged(string op)
    {
        var logger = new ListLogger();

        ServiceComposition.LogRequest(logger, Entry(op, ok: true));

        Assert.Empty(logger.Entries);
    }

    [Theory]
    [InlineData("set_mode")]
    [InlineData("configure")]
    [InlineData("begin_maintenance")]
    [InlineData("recovery_redeem")]
    [InlineData("schedule_restart")]
    public void Changes_are_logged_at_information_level(string op)
    {
        var logger = new ListLogger();

        ServiceComposition.LogRequest(logger, Entry(op, ok: true));

        (LogLevel level, string message, _) = Assert.Single(logger.Entries);
        Assert.Equal(LogLevel.Information, level);
        Assert.Contains(op, message, StringComparison.Ordinal);
        Assert.Contains("PC\\bob", message, StringComparison.Ordinal);
    }

    [Theory]
    [InlineData("get_status", "unauthorized")]
    [InlineData("hello", "not_elevated")]
    [InlineData("set_mode", "state_conflict")]
    public void Refusals_and_failures_are_always_logged_as_warnings_even_for_reads(string op, string code)
    {
        var logger = new ListLogger();

        ServiceComposition.LogRequest(logger, Entry(op, ok: false, code));

        (LogLevel level, string message, _) = Assert.Single(logger.Entries);
        Assert.Equal(LogLevel.Warning, level);
        Assert.Contains(code, message, StringComparison.Ordinal);
    }

    [Fact]
    public void The_whole_service_graph_resolves_over_a_temporary_directory_without_starting_anything()
    {
        using var temp = new TempDirectory();
        string root = temp.Combine("Freeze");
        string pipe = "dms-freeze-test-" + Guid.NewGuid().ToString("N");
        HostApplicationBuilder builder = Host.CreateApplicationBuilder();
        builder.Services.AddFreezeEngine(builder.Logging, interactive: false, dataRoot: root, pipeName: pipe);

        using IHost host = builder.Build(); // built, never started

        IHostedService worker = Assert.Single(host.Services.GetServices<IHostedService>());
        Assert.IsType<EngineWorker>(worker);
        FreezeEngine engine = host.Services.GetRequiredService<FreezeEngine>();
        Assert.Equal(ServiceComposition.Version, engine.Version);
        Assert.Equal(root, engine.Layout.Root);
        Assert.Same(engine, host.Services.GetRequiredService<FreezeEngine>());
        Assert.NotNull(host.Services.GetRequiredService<OpDispatcher>());
        Assert.NotNull(host.Services.GetRequiredService<ICallerVerifier>());
        Assert.Equal(pipe, host.Services.GetRequiredService<PipeServer>().PipeName);
        Assert.Equal(4, host.Services.GetRequiredService<ServiceLoops>().JobNames.Count);
        Assert.Equal(TimeSpan.FromSeconds(5), host.Services.GetRequiredService<ServiceTimings>().Tick);

        // The data layout and the log exist (the log directory is prepared before logging starts); the pipe does not.
        Assert.True(Directory.Exists(engine.Layout.StateDirectory));
        Assert.True(Directory.Exists(engine.Layout.SecretsDirectory));
        Assert.False(Dms.Freeze.Client.NamedPipeTransport.PipeExists(pipe));
    }

    [Fact]
    public async Task The_graph_logs_to_the_engine_log_directory_and_diagnostics_can_read_the_tail()
    {
        using var temp = new TempDirectory();
        HostApplicationBuilder builder = Host.CreateApplicationBuilder();
        builder.Services.AddFreezeEngine(builder.Logging, interactive: false, dataRoot: temp.Combine("Freeze"), pipeName: "dms-freeze-test-" + Guid.NewGuid().ToString("N"));
        using IHost host = builder.Build();

        // The slow bootstrap (and with it the log file) runs when the engine is first needed; the worker does that as its first step.
        FreezeEngine engine = host.Services.GetRequiredService<FreezeEngine>();
        host.Services.GetRequiredService<ILoggerFactory>().CreateLogger("Test").LogWarning("hello from the composition test");
        FileLoggerProvider fileLog = host.Services.GetRequiredService<FileLoggerProvider>();

        Assert.Contains(fileLog.Tail(10), line => line.Contains("hello from the composition test", StringComparison.Ordinal));
        string[] files = Directory.GetFiles(engine.Layout.LogsDirectory, "dmsfreeze-*.log");
        Assert.Single(files);
        Assert.Contains("hello from the composition test", await File.ReadAllTextAsync(files[0]), StringComparison.Ordinal);
    }

    [Fact]
    public void The_service_identity_and_version_are_stable()
    {
        Assert.Equal("DmsFreeze", ServiceComposition.ServiceName);
        Assert.Equal("DMS Freeze Engine", ServiceComposition.DisplayName);
        Assert.Equal("DMS Freeze", ServiceComposition.EventSourceName);
        Assert.Matches(@"^\d+\.\d+\.\d+", ServiceComposition.Version);
        Assert.DoesNotContain('+', ServiceComposition.Version);
    }
}
