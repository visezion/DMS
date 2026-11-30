using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Tests.Engine;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>The host-exhaustion guard (engine 0.5.1): reserve file, Windows Update pause in persisting sessions, thaw start threshold, discard at any level.</summary>
public class HostGuardTests
{
    private const long Warning = 20480;
    private const long Critical = 10240;
    private static string Reserve(VhdxRig rig) => rig.World.P("reserve.bin");

    private static string PauseRecord(VhdxRig rig) => rig.World.P("persist\\" + VhdxHostGuard.PauseRecordName);

    private static void SetFree(VhdxRig rig, long freeMb) =>
        rig.Info.Volumes["E:"] = new VolumeFacts("E:", true, "NTFS", 500L << 30, freeMb * 1024 * 1024, true);

    private static async Task<VhdxRig> FrozenAsync(long reserveMb = 0)
    {
        var rig = new VhdxRig();
        rig.Options.ReserveMb = reserveMb;
        await rig.BootAsync();
        return rig;
    }

    private static async Task<VhdxRig> ThawedAsync(long reserveMb = 0)
    {
        VhdxRig rig = await FrozenAsync(reserveMb);
        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest())).Success);
        await rig.BootAsync();
        return rig;
    }

    private static async Task<List<ProviderEventNote>> EventsAsync(VhdxRig rig) => [.. await rig.Provider.TakeEventsAsync(CancellationToken.None)];

    private static Task Upkeep(VhdxRig rig) => rig.Provider.MaintainAsync(CancellationToken.None);

    // ---------------------------------------------------------------------------------------------------------------- the reserve

    [Fact]
    public async Task The_reserve_is_created_when_free_space_stays_at_least_the_warning_level_and_reported_as_present()
    {
        VhdxRig rig = await FrozenAsync(reserveMb: 1024);

        Assert.True(rig.World.Exists(Reserve(rig)));
        Assert.Equal(1024L * 1024 * 1024, rig.World.GetFileFact(Reserve(rig))!.Length);
        ProviderCapability capability = await rig.Provider.DetectAsync(CancellationToken.None);
        var space = Assert.IsType<Dictionary<string, object?>>(capability.Details["host_space"]);
        Assert.Equal(1024L, space["reserve_mb"]);
        Assert.Equal(true, space["reserve_mb_present"]);
    }

    [Fact]
    public async Task The_reserve_is_not_created_below_warning_plus_reserve_and_is_created_exactly_at_it()
    {
        VhdxRig rig = await FrozenAsync(reserveMb: 1024);
        rig.World.DeleteFile(Reserve(rig));

        SetFree(rig, Warning + 1024 - 1);
        await Upkeep(rig);
        Assert.False(rig.World.Exists(Reserve(rig)));

        SetFree(rig, Warning + 1024);
        await Upkeep(rig);
        Assert.True(rig.World.Exists(Reserve(rig)));
    }

    [Fact]
    public async Task A_reserve_of_zero_is_off_and_removes_an_existing_file_and_a_new_size_replaces_it()
    {
        VhdxRig rig = await FrozenAsync(reserveMb: 1024);
        Assert.True(rig.World.Exists(Reserve(rig)));

        rig.Options.ReserveMb = 2048;
        await Upkeep(rig);
        Assert.Equal(2048L * 1024 * 1024, rig.World.GetFileFact(Reserve(rig))!.Length);

        rig.Options.ReserveMb = 0;
        await Upkeep(rig);
        Assert.False(rig.World.Exists(Reserve(rig)));
        Assert.Equal(false, ((Dictionary<string, object?>)(await rig.Provider.DetectAsync(CancellationToken.None)).Details["host_space"]!)["reserve_mb_present"]);
    }

    [Theory]
    [InlineData("frozen")]
    [InlineData("thaw")]
    public async Task The_reserve_is_released_below_critical_in_any_session_with_one_critical_event_and_comes_back_only_at_warning_plus_reserve(string session)
    {
        VhdxRig rig = session == "frozen" ? await FrozenAsync(1024) : await ThawedAsync(1024);
        Assert.True(rig.World.Exists(Reserve(rig)));
        await EventsAsync(rig);

        SetFree(rig, Critical - 1);
        await Upkeep(rig);

        Assert.False(rig.World.Exists(Reserve(rig)));
        ProviderEventNote released = Assert.Single(await EventsAsync(rig), e => e.Type == "host_volume_reserve_released");
        Assert.Equal(EventSeverity.Critical, released.Severity);
        Assert.Equal(1024L, released.Details["released_mb"]);
        await Upkeep(rig);
        Assert.DoesNotContain(await EventsAsync(rig), e => e.Type == "host_volume_reserve_released"); // once

        SetFree(rig, Warning + 1024 - 1); // recovered, but not by enough
        await Upkeep(rig);
        Assert.False(rig.World.Exists(Reserve(rig)));

        SetFree(rig, Warning + 1024);
        await Upkeep(rig);
        Assert.True(rig.World.Exists(Reserve(rig)));
    }

    [Fact]
    public async Task The_reserve_is_never_counted_as_free_in_the_report()
    {
        VhdxRig rig = await FrozenAsync(reserveMb: 1024);
        SetFree(rig, 15000); // what the volume reports, the reserve already excluded

        ProviderState state = await rig.ReadAsync();

        Assert.Contains(state.Problems, p => p.Code == ErrorCodes.HostVolumeLowSpace && p.Message.Contains("15000"));
    }

    [Fact]
    public async Task A_baseline_booted_directly_and_the_service_os_are_not_touched_by_the_guard()
    {
        VhdxRig rig = await FrozenAsync(reserveMb: 1024);
        rig.World.DeleteFile(Reserve(rig));
        rig.World.Running = rig.World.Version(1); // the baseline itself
        rig.NewService();

        await Upkeep(rig);

        Assert.False(rig.World.Exists(Reserve(rig)));
    }

    // ---------------------------------------------------------------------------------------------------------------- Windows Update in a thaw session

    [Fact]
    public async Task Below_warning_in_a_thaw_session_windows_update_is_paused_services_stopped_and_one_warning_raised()
    {
        VhdxRig rig = await ThawedAsync();
        rig.Registry.Set(VhdxHostGuard.PolicyKey, "NoAutoUpdate", 0);
        SetFree(rig, 15000);

        await Upkeep(rig);

        Assert.Equal(1, rig.Registry.GetDword(VhdxHostGuard.PolicyKey, "NoAutoUpdate"));
        string expiry = Assert.IsType<string>(rig.Registry.GetValue(VhdxHostGuard.UxKey, "PauseUpdatesExpiryTime"));
        Assert.Equal(rig.Clock.UtcNow.AddHours(24).UtcDateTime.ToString("yyyy-MM-ddTHH:mm:ss'Z'"), expiry);
        Assert.NotNull(rig.Registry.GetValue(VhdxHostGuard.UxKey, "PauseQualityUpdatesStartTime"));
        Assert.True(rig.World.Exists(PauseRecord(rig)));
        Assert.Contains("wuauserv", rig.Security.StoppedServices);
        Assert.Contains("BITS", rig.Security.StoppedServices);

        List<ProviderEventNote> events = await EventsAsync(rig);
        ProviderEventNote paused = Assert.Single(events);
        Assert.Equal("maintenance_updates_paused", paused.Type);
        Assert.Equal(EventSeverity.Warning, paused.Severity);
        Assert.Contains("24 hours", (string)paused.Details["message"]!);
        Assert.Equal(true, ((Dictionary<string, object?>)(await rig.Provider.DetectAsync(CancellationToken.None)).Details["host_space"]!)["updates_paused"]);

        await Upkeep(rig);
        Assert.Empty(await EventsAsync(rig)); // once per episode
        ProviderState state = await rig.ReadAsync();
        Assert.Contains(state.Problems, p => p.Code == ErrorCodes.MaintenanceUpdatesPaused && !p.Critical);
    }

    [Fact]
    public async Task Below_critical_in_a_thaw_session_a_critical_low_space_event_with_the_advice_is_raised_once()
    {
        VhdxRig rig = await ThawedAsync();
        SetFree(rig, 5000);

        await Upkeep(rig);

        List<ProviderEventNote> events = await EventsAsync(rig);
        ProviderEventNote low = Assert.Single(events, e => e.Type == ErrorCodes.HostVolumeLowSpace);
        Assert.Equal(EventSeverity.Critical, low.Severity);
        Assert.Contains("refreeze or discard maintenance now; an update in maintenance can fill the disk", (string)low.Details["message"]!);
        Assert.Contains(events, e => e.Type == "maintenance_updates_paused");
        await Upkeep(rig);
        Assert.Empty(await EventsAsync(rig));

        ProviderState state = await rig.ReadAsync();
        Assert.Contains(state.Problems, p => p.Code == ErrorCodes.HostVolumeLowSpace && p.Critical && p.Message.Contains("Refreeze or discard"));
    }

    [Fact]
    public async Task When_the_space_recovers_exactly_what_the_guard_wrote_is_put_back()
    {
        VhdxRig rig = await ThawedAsync();
        rig.Registry.Set(VhdxHostGuard.PolicyKey, "NoAutoUpdate", 0);
        rig.Registry.Set(VhdxHostGuard.UxKey, "PauseQualityUpdatesEndTime", "2026-01-01T00:00:00Z");
        SetFree(rig, 15000);
        await Upkeep(rig);
        await EventsAsync(rig);

        SetFree(rig, Warning + 1);
        await Upkeep(rig);

        Assert.Equal(0, rig.Registry.GetDword(VhdxHostGuard.PolicyKey, "NoAutoUpdate"));
        Assert.Equal("2026-01-01T00:00:00Z", rig.Registry.GetValue(VhdxHostGuard.UxKey, "PauseQualityUpdatesEndTime"));
        Assert.Null(rig.Registry.GetValue(VhdxHostGuard.UxKey, "PauseUpdatesExpiryTime"));
        Assert.False(rig.World.Exists(PauseRecord(rig)));
        ProviderEventNote resumed = Assert.Single(await EventsAsync(rig));
        Assert.Equal("maintenance_updates_resumed", resumed.Type);
    }

    [Fact]
    public async Task The_refreeze_puts_the_pause_back_so_that_it_never_becomes_part_of_the_next_baseline()
    {
        VhdxRig rig = await ThawedAsync();
        SetFree(rig, 15000); // between critical and warning: the refreeze is allowed
        await Upkeep(rig);
        Assert.Equal(1, rig.Registry.GetDword(VhdxHostGuard.PolicyKey, "NoAutoUpdate"));

        ProviderOpResult refreeze = await rig.ConfigureAsync(VhdxRig.FrozenRequest());

        Assert.True(refreeze.Success, refreeze.Message);
        Assert.Null(rig.Registry.GetValue(VhdxHostGuard.PolicyKey, "NoAutoUpdate"));
        Assert.Null(rig.Registry.GetValue(VhdxHostGuard.UxKey, "PauseUpdatesExpiryTime"));
        Assert.False(rig.World.Exists(PauseRecord(rig)));
    }

    [Fact]
    public async Task A_frozen_session_is_not_paused_and_not_warned_about_updates()
    {
        VhdxRig rig = await FrozenAsync();
        SetFree(rig, 15000);

        await Upkeep(rig);

        Assert.Null(rig.Registry.GetValue(VhdxHostGuard.PolicyKey, "NoAutoUpdate"));
        Assert.Empty(rig.Security.StoppedServices);
        Assert.DoesNotContain(await EventsAsync(rig), e => e.Type is "maintenance_updates_paused" or "host_volume_low_space");
    }

    [Fact]
    public async Task Plenty_of_space_in_a_thaw_session_changes_nothing()
    {
        VhdxRig rig = await ThawedAsync();
        await Upkeep(rig);

        Assert.Empty(await EventsAsync(rig));
        Assert.DoesNotContain(rig.Registry.Writes, w => w.Contains("WindowsUpdate", StringComparison.OrdinalIgnoreCase));
    }

    // ---------------------------------------------------------------------------------------------------------------- thaw start and discard

    [Fact]
    public async Task A_thaw_does_not_start_below_the_warning_level_and_starts_at_it()
    {
        VhdxRig rig = await FrozenAsync();
        SetFree(rig, Warning - 1); // above critical: the old rule would have allowed it

        ProviderOpResult refused = await rig.ConfigureAsync(VhdxRig.ThawRequest());

        Assert.False(refused.Success);
        Assert.Equal(ErrorCodes.StateConflict, refused.ErrorCode);
        Assert.Equal("host_space", refused.Details!["reason"]);
        Assert.Equal(VhdxPhase.Idle, rig.Control().Phase);

        SetFree(rig, Warning);
        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest())).Success);
    }

    [Fact]
    public async Task A_thaw_does_not_start_below_the_critical_level_either()
    {
        VhdxRig rig = await FrozenAsync();
        SetFree(rig, Critical - 1);

        ProviderOpResult refused = await rig.ConfigureAsync(VhdxRig.ThawRequest());

        Assert.False(refused.Success);
        Assert.Equal(ErrorCodes.StateConflict, refused.ErrorCode);
    }

    [Fact]
    public async Task A_refreeze_below_critical_is_still_refused()
    {
        VhdxRig rig = await ThawedAsync();
        SetFree(rig, Critical - 1);

        ProviderOpResult refused = await rig.ConfigureAsync(VhdxRig.FrozenRequest());

        Assert.False(refused.Success);
        Assert.Equal("host_space", refused.Details!["reason"]);
    }

    [Theory]
    [InlineData(0L)]
    [InlineData(50L)]
    [InlineData(5000L)]
    [InlineData(15000L)]
    public async Task Discarding_the_thaw_is_allowed_at_any_free_level(long freeMb)
    {
        VhdxRig rig = await ThawedAsync();
        SetFree(rig, freeMb);

        ProviderOpResult discard = await rig.Provider.DiscardThawAsync(CancellationToken.None);

        Assert.True(discard.Success, discard.Message);
        Assert.Equal(VhdxPhase.Idle, rig.Control().Phase);
        Assert.Equal("frozen", rig.Control().Mode);
    }

    private sealed class FlakyDisks(VhdxWorld inner) : IDifferencingDiskService
    {
        public int FailCreates { get; set; }

        public string? CreateDifferencing(string childPath, string parentPath)
        {
            if (FailCreates > 0)
            {
                FailCreates--;
                return "no space left on the host volume (scripted)";
            }

            return inner.CreateDifferencing(childPath, parentPath);
        }

        public VirtualDiskParentInfo GetParentInfo(string path) => inner.GetParentInfo(path);

        public VirtualDiskIdentifiers GetIdentifiers(string path) => inner.GetIdentifiers(path);
    }

    [Fact]
    public async Task A_discard_that_has_no_room_for_its_child_gives_up_the_reserve_and_succeeds()
    {
        VhdxRig rig = await ThawedAsync(reserveMb: 1024);
        Assert.True(rig.World.Exists(Reserve(rig)));
        rig.DiskOverride = new FlakyDisks(rig.World) { FailCreates = 1 };
        rig.NewService();

        ProviderOpResult discard = await rig.Provider.DiscardThawAsync(CancellationToken.None);

        Assert.True(discard.Success, discard.Message);
        Assert.False(rig.World.Exists(Reserve(rig)));
    }

    [Fact]
    public async Task Without_a_reserve_the_same_discard_fails_for_lack_of_space()
    {
        VhdxRig rig = await ThawedAsync(reserveMb: 0);
        rig.DiskOverride = new FlakyDisks(rig.World) { FailCreates = 1 };
        rig.NewService();

        Assert.False((await rig.Provider.DiscardThawAsync(CancellationToken.None)).Success);
    }

    // ---------------------------------------------------------------------------------------------------------------- policy

    [Fact]
    public async Task The_reserve_size_comes_from_the_policy_and_is_validated()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        using TestEngineHost host = await TestEngineHost.CreateAsync(h => h.NativeOverride = rig.Provider);

        await host.Engine.ConfigureAsync(new ConfigureRequest { HostSpace = new HostSpaceConfig { ReserveMb = 2048 } }, CancellationToken.None);
        Assert.Equal(2048, rig.Options.ReserveMb);
        await host.Engine.ConfigureAsync(new ConfigureRequest { HostSpace = new HostSpaceConfig { ReserveMb = 0 } }, CancellationToken.None);
        Assert.Equal(0, rig.Options.ReserveMb);
        await host.Engine.ConfigureAsync(new ConfigureRequest(), CancellationToken.None);
        Assert.Equal(4096, rig.Options.ReserveMb); // the default

        foreach (long bad in new long[] { 100, 255, 1_048_577, -1 })
        {
            await EngineTestExtensions.ThrowsAsync(
                () => host.Engine.ConfigureAsync(new ConfigureRequest { HostSpace = new HostSpaceConfig { ReserveMb = bad } }, CancellationToken.None), ErrorCodes.InvalidConfig);
        }

        ConfigureRequest parsed = FreezeJson.Deserialize<ConfigureRequest>("""{"host_space":{"warning_free_mb":9000,"critical_free_mb":4096,"reserve_mb":512}}""")!;
        Assert.Equal(512, parsed.HostSpace!.ReserveMb);
    }

    [Fact]
    public async Task The_engine_records_the_guard_events_at_its_upkeep()
    {
        var rig = new VhdxRig();
        rig.Options.ReserveMb = 0;
        await rig.BootAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest())).Success);
        await rig.BootAsync();
        SetFree(rig, 5000);
        using TestEngineHost host = await TestEngineHost.CreateAsync(h => h.NativeOverride = rig.Provider);

        await host.Engine.VerifyStateAsync(CancellationToken.None);

        IReadOnlyList<EventListItem> events = host.Engine.GetEvents(new GetEventsRequest { IncludeAcked = true, Limit = 100 });
        Assert.Contains(events, e => e.Event.Type == "maintenance_updates_paused" && e.Event.Severity == EventSeverity.Warning);
        Assert.Contains(events, e => e.Event.Type == "host_volume_low_space" && e.Event.Severity == EventSeverity.Critical);
    }
}
