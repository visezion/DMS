using Dms.Agent.Core.Protection.Maintenance;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Protection;

public class DiscardMaintenanceHandlerTests
{
    [Fact]
    public async Task Discard_ForAWindowTheAgentDoesNotKnow_AsksTheEngineToDiscard()
    {
        using var h = new MaintenanceHarness(e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.RequestedMode = RequestedMode.Maintenance;
            e.Engine.Session = new FakeSession
            {
                Id = Envelopes.NewId(), Phase = MaintenancePhase.Executing, PriorMode = RequestedMode.Frozen,
                StartedAt = e.Clock.Now, DeadlineAt = e.Clock.Now.AddHours(1),
            };
        });
        var handler = new ProtectionDiscardMaintenanceHandler(h.Env.Runtime, h.Orchestrator);
        string commandId = Envelopes.NewId();

        var run = await HandlerRun.RunAsync(handler, new { command_id = commandId, restart = new { when = "now", delay_seconds = 60 } });

        Assert.Equal("success", run.Status);
        Assert.Equal("frozen", run.Result.Str("requested_mode"));
        Assert.Null(h.Engine.Session);
        DiscardMaintenanceRequest sent = Assert.Single(h.Engine.Requests.OfType<DiscardMaintenanceRequest>());
        Assert.Equal(commandId, sent.CommandId);
        Assert.Equal(RestartWhen.Now, sent.Restart!.When);
        Assert.True(run.Result.Has("protection"));
    }

    [Fact]
    public async Task Discard_WhileTheAgentStillRunsAMaintenanceRun_IsRefusedAndTheEngineIsNotCalled()
    {
        using var h = new MaintenanceHarness();
        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId()));
        var handler = new ProtectionDiscardMaintenanceHandler(h.Env.Runtime, h.Orchestrator);

        var run = await HandlerRun.RunAsync(handler, new { command_id = Envelopes.NewId() });

        Assert.Equal("failed", run.Status);
        Assert.Equal("maintenance_active", run.Result.Str("error_code"));
        Assert.Empty(h.Engine.Requests.OfType<DiscardMaintenanceRequest>());
    }

    [Fact]
    public async Task Discard_OfAProtectedDevice_FailsWithTheEnginesStateConflict()
    {
        using var h = new MaintenanceHarness();
        var handler = new ProtectionDiscardMaintenanceHandler(h.Env.Runtime, h.Orchestrator);

        var run = await HandlerRun.RunAsync(handler, new { command_id = Envelopes.NewId() });

        Assert.Equal("failed", run.Status);
        Assert.Equal("state_conflict", run.Result.Str("error_code"));
    }

    [Fact]
    public async Task Discard_RejectsABadMaintenanceId()
    {
        using var h = new MaintenanceHarness();
        var handler = new ProtectionDiscardMaintenanceHandler(h.Env.Runtime, h.Orchestrator);

        var run = await HandlerRun.RunAsync(handler, new { maintenance_id = "nope" });

        Assert.Equal("invalid_request", run.Result.Str("error_code"));
    }
}
