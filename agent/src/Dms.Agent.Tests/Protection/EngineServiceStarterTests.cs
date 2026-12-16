using Dms.Agent.Core.Protection;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>
/// The agent starts a stopped engine service (second line of defence after the service manager, which does not retry a start timeout).
/// It only starts, never stops, and is bounded in time and in number.
/// </summary>
public class EngineServiceStarterTests
{
    private sealed class FakeService : IEngineServiceControl
    {
        public EngineServiceInfo Info { get; set; } = new(true, "stopped", "automatic");
        public string? StartError { get; set; }
        public int Queries;
        public int Starts;
        public Action? OnStart;

        public EngineServiceInfo Query()
        {
            Queries++;
            return Info;
        }

        public string? Start(TimeSpan timeout)
        {
            Starts++;
            OnStart?.Invoke();
            return StartError;
        }
    }

    private sealed class Rig
    {
        public DateTimeOffset Now = new(2026, 12, 16, 8, 0, 0, TimeSpan.Zero);
        public bool Pipe;
        public readonly FakeService Service = new();
        public readonly List<(string Kind, string Detail)> Events = [];

        public EngineServiceStarter Starter => _starter ??= new EngineServiceStarter(
            Service,
            null,
            new EngineServiceStarterOptions
            {
                Clock = () => Now,
                PipeExists = () => Pipe,
                Delay = (t, _) =>
                {
                    Now += t;
                    return Task.CompletedTask;
                },
            },
            (kind, detail) => Events.Add((kind, detail)));

        private EngineServiceStarter? _starter;

        /// <summary>Looks twice, past the grace period, like two check-ins of a PC whose engine stays down.</summary>
        public async Task<EngineStartOutcome?> StayDownAsync()
        {
            await Starter.EnsureRunningAsync(CancellationToken.None);
            Now += TimeSpan.FromMinutes(2);
            return await Starter.EnsureRunningAsync(CancellationToken.None);
        }
    }

    [Fact]
    public async Task Nothing_happens_while_the_pipe_exists()
    {
        var rig = new Rig { Pipe = true };

        Assert.Null(await rig.Starter.EnsureRunningAsync(CancellationToken.None));
        Assert.Equal(0, rig.Service.Queries);
        Assert.Null(rig.Starter.LastOutcome);
    }

    [Fact]
    public async Task A_service_that_stays_stopped_is_started_and_the_outcome_is_recorded()
    {
        var rig = new Rig();
        rig.Service.OnStart = () => rig.Pipe = true;

        EngineStartOutcome? outcome = await rig.StayDownAsync();

        Assert.NotNull(outcome);
        Assert.Equal("started", outcome.Result);
        Assert.Equal(1, outcome.Attempt);
        Assert.Equal(1, rig.Service.Starts);
        Assert.Single(rig.Events, e => e.Kind == "engine_service_start" && e.Detail.StartsWith("started", StringComparison.Ordinal));
    }

    [Fact]
    public async Task A_stop_that_lasts_only_a_moment_is_not_touched()
    {
        var rig = new Rig();

        Assert.Null(await rig.Starter.EnsureRunningAsync(CancellationToken.None)); // first sight of the stopped service
        rig.Now += TimeSpan.FromSeconds(30);
        Assert.Null(await rig.Starter.EnsureRunningAsync(CancellationToken.None));

        Assert.Equal(0, rig.Service.Starts);
    }

    [Fact]
    public async Task Start_attempts_are_ten_minutes_apart_and_at_most_three()
    {
        var rig = new Rig { Service = { StartError = "access denied" } };
        await rig.StayDownAsync();
        Assert.Equal(1, rig.Service.Starts);

        rig.Now += TimeSpan.FromMinutes(5);
        await rig.Starter.EnsureRunningAsync(CancellationToken.None);
        Assert.Equal(1, rig.Service.Starts); // too soon

        for (int i = 0; i < 6; i++)
        {
            rig.Now += TimeSpan.FromMinutes(11);
            await rig.Starter.EnsureRunningAsync(CancellationToken.None);
        }

        Assert.Equal(3, rig.Service.Starts);
        Assert.Equal("start_failed", rig.Starter.LastOutcome!.Result);
        Assert.Contains("access denied", rig.Starter.LastOutcome.Detail, StringComparison.Ordinal);
    }

    [Fact]
    public async Task A_started_service_whose_pipe_does_not_come_up_is_reported_as_such()
    {
        var rig = new Rig();

        EngineStartOutcome? outcome = await rig.StayDownAsync();

        Assert.Equal("started_pipe_missing", outcome!.Result);
        Assert.True(outcome.Started);
    }

    [Theory]
    [InlineData("manual")]
    [InlineData("disabled")]
    public async Task A_service_that_is_not_automatic_is_left_alone(string startType)
    {
        var rig = new Rig { Service = { Info = new EngineServiceInfo(true, "stopped", startType) } };

        EngineStartOutcome? outcome = await rig.StayDownAsync();

        Assert.Equal("not_automatic", outcome!.Result);
        Assert.Equal(0, rig.Service.Starts);
    }

    [Fact]
    public async Task A_service_that_is_starting_is_never_started()
    {
        var rig = new Rig { Service = { Info = new EngineServiceInfo(true, "start_pending", "automatic") } };

        EngineStartOutcome? outcome = await rig.StayDownAsync();

        Assert.Equal("start_pending", outcome!.Result);
        Assert.Equal(0, rig.Service.Starts);
    }

    [Fact]
    public async Task A_running_service_whose_pipe_opens_within_three_minutes_is_not_a_finding()
    {
        var rig = new Rig { Service = { Info = new EngineServiceInfo(true, "running", "automatic") } };

        Assert.Null(await rig.Starter.EnsureRunningAsync(CancellationToken.None)); // a normal boot: the engine runs, the pipe is not up yet
        rig.Now += TimeSpan.FromSeconds(100);
        Assert.Null(await rig.Starter.EnsureRunningAsync(CancellationToken.None));
        rig.Pipe = true;
        rig.Now += TimeSpan.FromSeconds(30);
        Assert.Null(await rig.Starter.EnsureRunningAsync(CancellationToken.None));

        Assert.Null(rig.Starter.LastOutcome);
        Assert.Empty(rig.Events);
        Assert.Equal(0, rig.Service.Starts);
    }

    [Fact]
    public async Task A_running_service_whose_pipe_stays_missing_is_reported_after_three_minutes_and_never_started()
    {
        var rig = new Rig { Service = { Info = new EngineServiceInfo(true, "running", "automatic") } };

        await rig.Starter.EnsureRunningAsync(CancellationToken.None);
        rig.Now += TimeSpan.FromMinutes(2);
        Assert.Null(await rig.Starter.EnsureRunningAsync(CancellationToken.None));
        Assert.Empty(rig.Events);
        rig.Now += TimeSpan.FromMinutes(2);
        EngineStartOutcome? outcome = await rig.Starter.EnsureRunningAsync(CancellationToken.None);

        Assert.Equal("running_without_pipe", outcome!.Result);
        Assert.Single(rig.Events);
        Assert.Equal(0, rig.Service.Starts);
    }

    [Fact]
    public async Task A_finding_is_cleared_when_the_pipe_appears_but_a_start_the_agent_made_stays()
    {
        var rig = new Rig { Service = { Info = new EngineServiceInfo(true, "running", "automatic") } };
        await rig.Starter.EnsureRunningAsync(CancellationToken.None);
        rig.Now += TimeSpan.FromMinutes(5);
        await rig.Starter.EnsureRunningAsync(CancellationToken.None);
        Assert.NotNull(rig.Starter.LastOutcome);

        rig.Pipe = true;
        await rig.Starter.EnsureRunningAsync(CancellationToken.None);
        Assert.Null(rig.Starter.LastOutcome);
        var report = new ProtectionReport();
        rig.Starter.AddTo(report);
        Assert.Empty(report.Errors);

        var started = new Rig();
        started.Service.OnStart = () => started.Pipe = true;
        await started.StayDownAsync();
        await started.Starter.EnsureRunningAsync(CancellationToken.None); // the pipe is up
        Assert.Equal("started", started.Starter.LastOutcome!.Result);
    }

    [Fact]
    public async Task While_the_agent_installs_or_removes_the_engine_a_stopped_service_is_left_alone()
    {
        var rig = new Rig();
        using (EngineServiceStarter.Suspend())
        {
            await rig.StayDownAsync();
            rig.Now += TimeSpan.FromMinutes(30);
            await rig.Starter.EnsureRunningAsync(CancellationToken.None);
            Assert.True(EngineServiceStarter.IsSuspended);
        }

        Assert.False(EngineServiceStarter.IsSuspended);
        Assert.Equal(0, rig.Service.Starts);
        Assert.Equal(0, rig.Service.Queries);

        // After the script: the grace period starts again, so a stop that was the script's doing is not answered at once.
        Assert.Null(await rig.Starter.EnsureRunningAsync(CancellationToken.None));
        Assert.Equal(0, rig.Service.Starts);
    }

    [Fact]
    public async Task A_missing_service_is_not_an_error_and_not_reported()
    {
        var rig = new Rig { Service = { Info = new EngineServiceInfo(false, "missing", "other") } };

        EngineStartOutcome? outcome = await rig.StayDownAsync();

        Assert.Equal("not_installed", outcome!.Result);
        Assert.Empty(rig.Events);
        Assert.Equal(0, rig.Service.Starts);
    }

    [Fact]
    public async Task The_outcome_is_added_to_the_report_as_an_error_entry_for_an_hour()
    {
        var rig = new Rig { Service = { StartError = "boom" } };
        await rig.StayDownAsync();
        var report = new ProtectionReport();
        report.Errors.Add(new ReportError { Code = "engine_service_start", Message = "old" });

        rig.Starter.AddTo(report);
        rig.Starter.AddTo(report); // idempotent

        ReportError error = Assert.Single(report.Errors);
        Assert.Equal("engine_service_start", error.Code);
        Assert.Equal(EventSeverity.Warning, error.Severity);
        Assert.Contains("boom", error.Message, StringComparison.Ordinal);

        rig.Now += TimeSpan.FromHours(2);
        rig.Starter.AddTo(report);
        Assert.Empty(report.Errors);
    }

    [Fact]
    public async Task The_report_service_asks_the_starter_before_it_collects_and_attaches_the_outcome()
    {
        using var env = new TestEnv();
        var rig = new Rig { Service = { StartError = "denied" } };
        var source = new ScriptedReportSource { Handler = _ => new ProtectionReport { Source = ReportSource.AgentProbe, Engine = new EngineInfo { Installed = true } } };
        var service = new ProtectionReportService(
            new FakeEngine(env.Clock), source, null,
            new ProtectionReportServiceOptions { Clock = () => rig.Now, EnginePipeExists = () => rig.Pipe })
        {
            EngineStarter = rig.Starter,
        };

        await service.TryCollectAsync(CancellationToken.None, forceFresh: true); // first sight
        rig.Now += TimeSpan.FromMinutes(2);
        ProtectionReport? report = await service.TryCollectAsync(CancellationToken.None, forceFresh: true);

        Assert.Equal(1, rig.Service.Starts);
        Assert.Contains(report!.Errors, e => e.Code == "engine_service_start");
    }
}
