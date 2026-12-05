using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Engine;

public class EngineDiscardMaintenanceTests
{
    [Fact]
    public async Task Discard_ends_the_maintenance_session_asks_the_provider_to_forget_the_changes_and_requests_frozen()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.BeginMaintenanceAsync(60);
        await host.RebootAsync();

        DiscardMaintenanceResult result = await host.Engine.DiscardMaintenanceAsync(
            new DiscardMaintenanceRequest { Restart = new RestartRequest { When = RestartWhen.Now, DelaySeconds = 5 } }, CancellationToken.None);

        Assert.Contains("discard_thaw", host.Uwf.Calls);
        Assert.Equal(RequestedMode.Frozen, result.RequestedMode);
        Assert.True(result.NextSessionVerified);
        Assert.NotNull(result.MaintenanceId);
        Assert.Null(host.Engine.State.Maintenance);
        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);
        Assert.True(host.HasEvent("maintenance_discarded"));
    }

    [Fact]
    public async Task Discard_of_a_protected_device_without_a_session_is_a_state_conflict()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();

        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.DiscardMaintenanceAsync(new DiscardMaintenanceRequest(), CancellationToken.None), ErrorCodes.StateConflict);
        Assert.DoesNotContain("discard_thaw", host.Uwf.Calls);
    }

    [Fact]
    public async Task Discard_with_the_wrong_maintenance_id_is_refused_and_changes_nothing()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.BeginMaintenanceAsync(60);

        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.DiscardMaintenanceAsync(new DiscardMaintenanceRequest { MaintenanceId = Guid.NewGuid().ToString() }, CancellationToken.None),
            ErrorCodes.MaintenanceNotFound);
        Assert.NotNull(host.Engine.State.Maintenance);
    }

    [Fact]
    public async Task A_provider_failure_keeps_the_session_and_is_reported()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.BeginMaintenanceAsync(60);
        host.Uwf.Intercept = op => op == "discard_thaw" ? ProviderOpResult.Fail(ErrorCodes.StateConflict, "The layout is not prepared.") : null;

        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.DiscardMaintenanceAsync(new DiscardMaintenanceRequest(), CancellationToken.None), ErrorCodes.StateConflict);
        Assert.NotNull(host.Engine.State.Maintenance);
    }

    [Fact]
    public async Task A_command_id_makes_the_discard_idempotent()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.BeginMaintenanceAsync(60);

        DiscardMaintenanceResult first = await host.Engine.DiscardMaintenanceAsync(new DiscardMaintenanceRequest { CommandId = "c-1" }, CancellationToken.None);
        DiscardMaintenanceResult second = await host.Engine.DiscardMaintenanceAsync(new DiscardMaintenanceRequest { CommandId = "c-1" }, CancellationToken.None);

        Assert.Null(first.Replayed);
        Assert.True(second.Replayed);
        Assert.Single(host.Uwf.Calls, c => c == "discard_thaw");
    }
}
