using Dms.Agent.Core.Protection;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>The agent waits for the engine (bounded) before it touches its state directory, and only when an engine is there to wait for.</summary>
public class EngineReadyGateTests
{
    private sealed class Service(EngineServiceInfo info) : IEngineServiceControl
    {
        public EngineServiceInfo Info { get; set; } = info;

        public EngineServiceInfo Query() => Info;

        public string? Start(TimeSpan timeout) => throw new InvalidOperationException("the gate never starts the engine");
    }

    private sealed class Rig
    {
        public DateTimeOffset Now = new(2026, 12, 16, 8, 0, 0, TimeSpan.Zero);
        public int ReadyAfterPolls = int.MaxValue;
        public int Polls;
        public Action? EachDelay;
        public Service Service = new(new EngineServiceInfo(true, "running", "automatic"));

        public EngineReadyGate Gate(List<string>? warnings = null) => new(
            Service,
            warnings is null ? null : warnings.Add,
            new EngineReadyGateOptions
            {
                Clock = () => Now,
                EngineReady = () => Polls >= ReadyAfterPolls,
                Delay = (time, _) =>
                {
                    Now += time;
                    Polls++;
                    EachDelay?.Invoke();
                    return Task.CompletedTask;
                },
            });
    }

    [Fact]
    public async Task No_engine_installed_means_no_wait()
    {
        var rig = new Rig { Service = new Service(new EngineServiceInfo(false, "missing", "other")) };

        EngineReadyOutcome outcome = await rig.Gate().WaitAsync(CancellationToken.None);

        Assert.Equal("no_engine", outcome.Result);
        Assert.Equal(0, rig.Polls);
        Assert.False(outcome.Problem);
    }

    [Theory]
    [InlineData("manual")]
    [InlineData("disabled")]
    public async Task A_service_that_is_not_automatic_means_no_wait(string startType)
    {
        var rig = new Rig { Service = new Service(new EngineServiceInfo(true, "running", startType)) };

        EngineReadyOutcome outcome = await rig.Gate().WaitAsync(CancellationToken.None);

        Assert.Equal("not_automatic", outcome.Result);
        Assert.Equal(0, rig.Polls);
    }

    [Fact]
    public async Task A_stopped_engine_means_no_wait()
    {
        var rig = new Rig { Service = new Service(new EngineServiceInfo(true, "stopped", "automatic")) };

        EngineReadyOutcome outcome = await rig.Gate().WaitAsync(CancellationToken.None);

        Assert.Equal("engine_stopped", outcome.Result);
        Assert.Equal(0, rig.Polls);
        Assert.False(outcome.Problem);
    }

    [Fact]
    public async Task An_engine_that_is_ready_at_once_is_not_waited_for()
    {
        var rig = new Rig { ReadyAfterPolls = 0 };

        EngineReadyOutcome outcome = await rig.Gate().WaitAsync(CancellationToken.None);

        Assert.Equal("ready", outcome.Result);
        Assert.Equal(TimeSpan.Zero, outcome.Waited);
        Assert.Equal(0, rig.Polls);
    }

    [Fact]
    public async Task A_starting_engine_is_waited_for_until_it_is_ready()
    {
        var rig = new Rig { ReadyAfterPolls = 7, Service = new Service(new EngineServiceInfo(true, "start_pending", "automatic")) };

        EngineReadyOutcome outcome = await rig.Gate().WaitAsync(CancellationToken.None);

        Assert.Equal("ready", outcome.Result);
        Assert.Equal(7, rig.Polls);
        Assert.Equal(TimeSpan.FromSeconds(7), outcome.Waited);
    }

    [Fact]
    public async Task An_engine_that_never_gets_ready_times_out_after_two_minutes_with_a_warning()
    {
        var rig = new Rig();
        var warnings = new List<string>();

        EngineReadyOutcome outcome = await rig.Gate(warnings).WaitAsync(CancellationToken.None);

        Assert.Equal("timed_out", outcome.Result);
        Assert.True(outcome.Problem);
        Assert.Equal(TimeSpan.FromSeconds(120), outcome.Waited);
        Assert.Contains("not ready after 120 seconds", Assert.Single(warnings), StringComparison.Ordinal);
        Assert.Same(outcome, EngineReadyGate.Last);
    }

    [Fact]
    public async Task An_engine_that_stops_while_the_agent_waits_ends_the_wait()
    {
        var rig = new Rig();
        rig.EachDelay = () =>
        {
            if (rig.Polls == 3)
            {
                rig.Service.Info = new EngineServiceInfo(true, "stopped", "automatic");
            }
        };

        EngineReadyOutcome outcome = await rig.Gate().WaitAsync(CancellationToken.None);

        Assert.Equal("stopped_while_waiting", outcome.Result);
        Assert.True(outcome.Problem);
        Assert.Equal(3, rig.Polls);
    }

    [Fact]
    public async Task A_cancelled_wait_stops_at_once()
    {
        var rig = new Rig();
        using var cts = new CancellationTokenSource();
        var gate = new EngineReadyGate(rig.Service, null, new EngineReadyGateOptions
        {
            EngineReady = () => false,
            Delay = (_, token) =>
            {
                cts.Cancel();
                token.ThrowIfCancellationRequested();
                return Task.CompletedTask;
            },
        });

        await Assert.ThrowsAnyAsync<OperationCanceledException>(() => gate.WaitAsync(cts.Token));
    }

    [Fact]
    public async Task A_wait_that_timed_out_is_reported_in_the_next_protection_report()
    {
        using var env = new TestEnv();
        var rig = new Rig();
        EngineReadyOutcome timedOut = await rig.Gate().WaitAsync(CancellationToken.None);
        var source = new ScriptedReportSource { Handler = _ => new ProtectionReport { Source = ReportSource.AgentProbe } };
        var service = new ProtectionReportService(
            new FakeEngine(env.Clock), source, null,
            new ProtectionReportServiceOptions { Clock = () => timedOut.At, EnginePipeExists = () => true })
        {
            EngineReady = () => timedOut,
        };

        ProtectionReport? report = await service.TryCollectAsync(CancellationToken.None, forceFresh: true);

        ReportError error = Assert.Single(report!.Errors, e => e.Code == "engine_not_ready_at_agent_start");
        Assert.Equal(EventSeverity.Warning, error.Severity);

        service.EngineReady = () => new EngineReadyOutcome(timedOut.At, "ready", TimeSpan.Zero, "ok");
        report = await service.TryCollectAsync(CancellationToken.None, forceFresh: true);
        Assert.DoesNotContain(report!.Errors, e => e.Code == "engine_not_ready_at_agent_start");
    }
}
