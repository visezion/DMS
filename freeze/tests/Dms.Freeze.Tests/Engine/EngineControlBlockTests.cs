using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Engine;

/// <summary>
/// Modes through the control block (PHASE6_DESIGN.md section 4), a disk overlay on a secondary volume, and the persistent spaces (section 6): the
/// real engine and native provider over fakes of the driver, the files and the virtual disks.
/// </summary>
public class EngineControlBlockTests
{
    private const string Data = Phase6Rig.SecondVolume;
    private const string DataId = FakeVolumeDeviceAccess.SecondId;

    private static ConfigureRequest DiskConfig(Action<ConfigureRequest>? adjust = null)
    {
        var request = new ConfigureRequest
        {
            Provider = "native",
            Volumes = [new VolumeConfig { Volume = Data, Protect = true }],
            ExclusionPresets = [],
            Overlay = new OverlayConfig { Type = OverlayType.Disk, MaxSizeMb = 512 },
            InitialMode = RequestedMode.Frozen,
        };
        adjust?.Invoke(request);
        return request;
    }

    private static async Task<Phase6Rig> FrozenDataVolumeAsync(Action<ConfigureRequest>? adjust = null)
    {
        Phase6Rig rig = await Phase6Rig.CreateAsync();
        FreezeException? refused = await rig.TryConfigureAsync(DiskConfig(adjust));
        Assert.True(refused is null, refused?.Message);
        await rig.RebootAsync();
        return rig;
    }

    // ------------------------------------------------------------------------------------------------------------
    // Disk overlay
    // ------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task A_disk_overlay_on_a_secondary_volume_uses_a_layout_a_control_block_and_an_overlay_file()
    {
        using Phase6Rig rig = await FrozenDataVolumeAsync();

        Assert.True(rig.Files.FileExists(PersistentAreaPaths.Overlay(Data)));
        Assert.Equal(512L * 1024 * 1024, rig.Files.File(PersistentAreaPaths.Overlay(Data))!.Length);
        Assert.Null(rig.Registry.GetValue(NativeProtectionProvider.VolumesKey, DataId));

        ProtectionReport report = await rig.Host.StatusAsync();
        Assert.Equal(EffectiveState.Protected, report.EffectiveState);
        VolumeReport volume = Assert.Single(report.Volumes, v => v.Volume == Data);
        Assert.True(volume.ProtectedCurrent);
        Assert.Equal("disk", volume.OverlayType);
        Assert.Equal(true, volume.OverlayEncrypted);
        Assert.Equal(false, volume.IsSystem);
        Assert.Equal("frozen", volume.SessionMode);
        Assert.Equal("disk", report.Overlay!.Type);
        Assert.Equal(512, report.Overlay.MaxSizeMb);
    }

    [Fact]
    public async Task The_overlay_budget_of_a_disk_overlay_is_the_overlay_file_size_and_cannot_change_while_frozen()
    {
        using Phase6Rig rig = await FrozenDataVolumeAsync();

        FreezeException? bigger = await rig.TryConfigureAsync(DiskConfig(r => r.Overlay = new OverlayConfig { Type = OverlayType.Disk, MaxSizeMb = 1024 }));

        // Frozen: a different size is a state conflict (the overlay file is part of the baseline), the same size is fine.
        Assert.Equal(ErrorCodes.StateConflict, bigger!.Code);
        Assert.Null(await rig.TryConfigureAsync(DiskConfig()));
    }

    [Fact]
    public async Task A_new_budget_resizes_the_overlay_file_while_the_volume_is_thawed()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Assert.Null(await rig.TryConfigureAsync(DiskConfig()));
        Assert.Equal(512L * 1024 * 1024, rig.Files.File(PersistentAreaPaths.Overlay(Data))!.Length);

        Assert.Null(await rig.TryConfigureAsync(DiskConfig(r => r.Overlay = new OverlayConfig { Type = OverlayType.Disk, MaxSizeMb = 1024 })));

        Assert.Equal(1024L * 1024 * 1024, rig.Files.File(PersistentAreaPaths.Overlay(Data))!.Length);
        var blob = (byte[])rig.Registry.GetValue(PersistentAreaProvisioner.LayoutKey, DataId)!;
        Assert.True(NativeLayout.TryParse(blob, out NativeLayout? layout, out _));
        Assert.Equal(1024u, layout!.OverlayMb);
    }

    [Fact]
    public async Task A_disk_overlay_needs_the_disk_overlay_capability()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync(capabilities: NativeDriverProtocol.CapRamOverlay | NativeDriverProtocol.CapsForLayout);

        FreezeException? refused = await rig.TryConfigureAsync(DiskConfig());

        Assert.Equal(ErrorCodes.InvalidRequest, refused!.Code);
        Assert.Equal("driver_lacks_capability", refused.Details!["reason"]);
        Assert.Empty(rig.Registry.GetValueNames(PersistentAreaProvisioner.LayoutKey));
    }

    [Fact]
    public async Task A_ram_overlay_stays_the_default_of_a_secondary_volume()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();

        Assert.Null(await rig.TryConfigureAsync(DiskConfig(r => r.Overlay = new OverlayConfig { Type = OverlayType.Ram, MaxSizeMb = 256 })));

        Assert.Equal(256, rig.Registry.GetDword(NativeProtectionProvider.VolumesKey, DataId));
        Assert.Empty(rig.Registry.GetValueNames(PersistentAreaProvisioner.LayoutKey));
        Assert.DoesNotContain(rig.Files.Paths, p => p.Contains(PersistentAreaPaths.DirectoryName));
    }

    // ------------------------------------------------------------------------------------------------------------
    // The control block carries the mode
    // ------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task Thawed_restarts_is_mode_3_in_the_control_block_and_the_driver_counts_the_boots()
    {
        using Phase6Rig rig = await FrozenDataVolumeAsync();
        rig.Client.NextStateCalls.Clear();

        SetModeResult result = await rig.Host.Engine.SetModeAsync(new SetModeRequest { Mode = RequestedMode.ThawedRestarts, Restarts = 3 }, CancellationToken.None);

        Assert.True(result.NextSessionVerified);
        NativeNextState call = Assert.Single(rig.Client.NextStateCalls);
        Assert.Equal(ControlState.ModeThawedRestarts, call.Mode);
        Assert.Equal(3u, call.ThawRestarts);
        ProtectionReport pending = await rig.Host.StatusAsync();
        VolumeReport volume = Assert.Single(pending.Volumes, v => v.Volume == Data);
        Assert.Equal("thawed_restarts", volume.NextMode);
        Assert.Equal(3, volume.ThawRestartsRemaining);
        Assert.Equal(3, pending.ThawRestartsRemaining);

        // Boot 1: thawed, the driver commits 2; the engine ADOPTS the driver's number instead of counting the boot itself.
        ReconcileResult first = await RebootAsync(rig);
        Assert.True(first.ThawRestartsDecremented);
        Assert.Equal(2, rig.Host.Engine.State.ThawRestartsRemaining);
        ProtectionReport thawed = await rig.Host.StatusAsync();
        Assert.Equal(EffectiveState.Unprotected, thawed.EffectiveState);
        VolumeReport now = Assert.Single(thawed.Volumes, v => v.Volume == Data);
        Assert.Equal("thawed_restarts", now.SessionMode); // thawed, and the driver is counting restarts
        Assert.Equal(2, now.ThawRestartsRemaining);
        Assert.Contains(rig.Host.Engine.GetEvents(new GetEventsRequest()), e => e.Event.Type == "thaw_restarts_decremented" && (string)e.Event.Details["counted_by"]! == "driver");
    }

    private static Task<ReconcileResult> RebootAsync(Phase6Rig rig) => RebootAndReconcileAsync(rig);

    private static async Task<ReconcileResult> RebootAndReconcileAsync(Phase6Rig rig)
    {
        await rig.RebootAsync();
        // Phase6Rig.RebootAsync reconciles inside the host; read the result from the events of that boot.
        return new ReconcileResult { ThawRestartsDecremented = rig.Host.Engine.GetEvents(new GetEventsRequest { Limit = 1000 }).Any(e => e.Event.Type == "thaw_restarts_decremented") };
    }

    [Fact]
    public async Task A_boot_is_never_counted_twice_when_the_engine_was_not_running_for_some_of_the_boots()
    {
        using Phase6Rig rig = await FrozenDataVolumeAsync();
        await rig.Host.Engine.SetModeAsync(new SetModeRequest { Mode = RequestedMode.ThawedRestarts, Restarts = 5 }, CancellationToken.None);

        // Two boots happen while the engine does not run its reconciliation (the driver counts them: 5 -> 4 -> 3) ...
        rig.Client.Reboot(rig.Registry, rig.Devices);
        rig.Client.Reboot(rig.Registry, rig.Devices);
        // ... and then the engine starts on the third boot (driver: 3 -> 2). Engine-only counting would say 4.
        await rig.RebootAsync();

        Assert.Equal(RequestedMode.ThawedRestarts, rig.Host.Engine.State.RequestedMode);
        Assert.Equal(2, rig.Host.Engine.State.ThawRestartsRemaining);
    }

    [Fact]
    public async Task When_the_driver_has_counted_down_to_frozen_the_engine_re_freezes_without_asking_the_driver_again()
    {
        using Phase6Rig rig = await FrozenDataVolumeAsync();
        await rig.Host.Engine.SetModeAsync(new SetModeRequest { Mode = RequestedMode.ThawedRestarts, Restarts = 1 }, CancellationToken.None);
        rig.Client.NextStateCalls.Clear();

        await rig.RebootAsync(); // thawed boot; the driver committed "frozen" for the next one

        Assert.Equal(RequestedMode.Frozen, rig.Host.Engine.State.RequestedMode);
        Assert.Null(rig.Host.Engine.State.ThawRestartsRemaining);
        Assert.Contains(rig.Host.Engine.GetEvents(new GetEventsRequest()), e => e.Event.Type == "thaw_restarts_completed");
        Assert.Empty(rig.Client.NextStateCalls);
        ProtectionReport report = await rig.Host.StatusAsync();
        VolumeReport volume = Assert.Single(report.Volumes, v => v.Volume == Data);
        Assert.Equal("frozen", volume.NextMode);
        Assert.True(volume.ProtectedNext);

        await rig.RebootAsync();
        Assert.Equal(EffectiveState.Protected, (await rig.Host.StatusAsync()).EffectiveState);
    }

    [Fact]
    public async Task A_maintenance_thaw_uses_the_same_path_and_sets_the_maintenance_flag()
    {
        using Phase6Rig rig = await FrozenDataVolumeAsync();
        rig.Client.NextStateCalls.Clear();

        await rig.Host.Engine.BeginMaintenanceAsync(new BeginMaintenanceRequest { DurationMinutes = 30 }, CancellationToken.None);

        NativeNextState call = Assert.Single(rig.Client.NextStateCalls);
        Assert.Equal(ControlState.ModeThawed, call.Mode);
        Assert.Equal(ControlState.FlagMaintenance, call.Flags);

        // Ending it restores the prior mode: frozen again for the next boot.
        rig.Client.NextStateCalls.Clear();
        await rig.Host.Engine.EndMaintenanceAsync(new EndMaintenanceRequest(), CancellationToken.None);
        Assert.Equal(ControlState.ModeFrozen, Assert.Single(rig.Client.NextStateCalls).Mode);
    }

    [Fact]
    public async Task Thawing_is_possible_without_the_driver_by_writing_the_control_block_through_the_file()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Assert.Null(await rig.TryConfigureAsync(DiskConfig())); // layout published, control block frozen, driver not yet running this volume
        string control = PersistentAreaPaths.Control(Data);
        Assert.Equal(ControlState.ModeFrozen, ControlBlock.Read(rig.Files.ReadAt(control, 0, ControlBlock.RegionSize))!.Value.State.Mode);
        Assert.Empty(rig.Client.NextStateCalls);

        await rig.Host.Engine.SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed }, CancellationToken.None);

        var now = ControlBlock.Read(rig.Files.ReadAt(control, 0, ControlBlock.RegionSize))!.Value;
        Assert.Equal(ControlState.ModeThawed, now.State.Mode);
        Assert.True(now.Sequence >= 2, "a second record was committed to the other slot");
        Assert.Empty(rig.Client.NextStateCalls);
    }

    [Fact]
    public async Task A_driver_that_refuses_SET_NEXT_STATE_makes_the_change_fail_instead_of_pretending()
    {
        using Phase6Rig rig = await FrozenDataVolumeAsync();
        rig.Client.SetNextStateError = "STATUS_INVALID_DEVICE_STATE";

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(
            () => rig.Host.Engine.SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed }, CancellationToken.None), ErrorCodes.ProviderUnavailable);

        Assert.Contains("STATUS_INVALID_DEVICE_STATE", ex.Message);
        Assert.Equal(RequestedMode.Frozen, rig.Host.Engine.State.RequestedMode);
    }

    // ------------------------------------------------------------------------------------------------------------
    // The layout is verified at every start
    // ------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task A_file_that_moved_is_a_critical_error_and_a_frozen_volume_refuses_to_be_frozen_again_until_a_thawed_session_rebuilds_the_layout()
    {
        using Phase6Rig rig = await FrozenDataVolumeAsync();
        rig.Files.Move(PersistentAreaPaths.Overlay(Data));

        await rig.Host.RestartServiceAsync();

        ProtectionReport report = await rig.Host.StatusAsync();
        ReportError error = Assert.Single(report.Errors, e => e.Code == ErrorCodes.LayoutMoved);
        Assert.Equal(EventSeverity.Critical, error.Severity);
        VolumeReport volume = Assert.Single(report.Volumes, v => v.Volume == Data);
        Assert.False(volume.LayoutValid is null && volume.NextMode is null);

        FreezeException? again = await rig.TryConfigureAsync(DiskConfig());
        Assert.Equal("layout_moved", again!.Details!["reason"]);

        // Thawing is still possible (it does not need the layout to be right).
        await rig.Host.Engine.SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed }, CancellationToken.None);
        await rig.RebootAsync();

        // In the thawed session the same configuration rebuilds the layout and the error is gone.
        Assert.Null(await rig.TryConfigureAsync(DiskConfig()));
        Assert.DoesNotContain((await rig.Host.StatusAsync()).Errors, e => e.Code == ErrorCodes.LayoutMoved);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Persistent spaces
    // ------------------------------------------------------------------------------------------------------------

    private static PersistentSpaceConfig Space(string id = "data", string letter = "P:", int mb = 128, bool hidden = false) =>
        new() { Id = id, Label = id + " space", SizeMb = mb, DriveLetter = hidden ? null : letter, Hidden = hidden };

    [Fact]
    public async Task A_persistent_space_is_created_attached_and_reported_with_its_host_and_kind()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();

        Assert.Null(await rig.TryConfigureAsync(DiskConfig(r => r.PersistentSpaces = [Space()])));

        string path = PersistentAreaPaths.Space(Data, "data");
        Assert.True(rig.Files.FileExists(path));
        Assert.Contains(path, rig.Disks.Attached);
        Assert.Equal("P:", rig.Disks.Mounts[path].DriveLetter);

        ProtectionReport report = await rig.Host.StatusAsync();
        PersistentSpaceReport space = Assert.Single(report.PersistentSpaces, s => s.Id == "data");
        Assert.Equal("user", space.Kind);
        Assert.Equal(Data, space.HostVolume);
        Assert.Equal(128, space.SizeMb);
        Assert.Equal("P:", space.DriveLetter);
        Assert.Equal("data space", space.Label);
        Assert.False(space.Hidden);
        Assert.Equal(PersistentSpaceStatus.Attached, space.Status);
    }

    [Fact]
    public async Task A_persistent_space_changes_only_while_the_host_volume_is_thawed()
    {
        using Phase6Rig rig = await FrozenDataVolumeAsync(r => r.PersistentSpaces = [Space()]);

        // The same list again: nothing changes, so it is accepted while frozen.
        Assert.Null(await rig.TryConfigureAsync(DiskConfig(r => r.PersistentSpaces = [Space()])));

        // A second space, and the deletion of the first: both change the layout.
        FreezeException? add = await rig.TryConfigureAsync(DiskConfig(r => r.PersistentSpaces = [Space(), Space("more", "Q:")]));
        Assert.Equal(ErrorCodes.StateConflict, add!.Code);
        Assert.Equal("persistent_space_requires_thawed", add.Details!["reason"]);

        FreezeException? delete = await rig.TryConfigureAsync(DiskConfig(r => r.PersistentSpaces = []));
        Assert.Equal("persistent_space_requires_thawed", delete!.Details!["reason"]);
        Assert.True(rig.Files.FileExists(PersistentAreaPaths.Space(Data, "data")));
    }

    [Fact]
    public async Task A_persistent_space_that_is_not_in_the_list_any_more_is_deleted_in_a_thawed_session()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Assert.Null(await rig.TryConfigureAsync(DiskConfig(r =>
        {
            r.InitialMode = RequestedMode.Thawed;
            r.PersistentSpaces = [Space(), Space("keep", "Q:", 64)];
        })));
        string data = PersistentAreaPaths.Space(Data, "data");
        string keep = PersistentAreaPaths.Space(Data, "keep");
        Assert.True(rig.Files.FileExists(data) && rig.Files.FileExists(keep));

        Assert.Null(await rig.TryConfigureAsync(DiskConfig(r =>
        {
            r.InitialMode = RequestedMode.Thawed;
            r.PersistentSpaces = [Space("keep", "Q:", 64)];
        })));

        Assert.False(rig.Files.FileExists(data));
        Assert.True(rig.Files.FileExists(keep));
        Assert.DoesNotContain(data, rig.Disks.Attached);
        var blob = (byte[])rig.Registry.GetValue(PersistentAreaProvisioner.LayoutKey, DataId)!;
        Assert.True(NativeLayout.TryParse(blob, out NativeLayout? layout, out _));
        Assert.Single(layout!.Extents, e => e.Kind == LayoutExtentKind.PersistentSpace);
        ProtectionReport report = await rig.Host.StatusAsync();
        Assert.DoesNotContain(report.PersistentSpaces, s => s.Id == "data");
    }

    [Fact]
    public async Task A_space_is_attached_again_when_the_engine_starts()
    {
        using Phase6Rig rig = await FrozenDataVolumeAsync(r => r.PersistentSpaces = [Space(hidden: true)]);
        string path = PersistentAreaPaths.Space(Data, "data");
        rig.Disks.Attached.Remove(path); // the machine restarted and this attachment did not come back

        await rig.RebootAsync();

        Assert.Contains(path, rig.Disks.Attached);
        PersistentSpaceReport space = Assert.Single((await rig.Host.StatusAsync()).PersistentSpaces, s => s.Id == "data");
        Assert.Equal(PersistentSpaceStatus.Attached, space.Status);
        Assert.True(space.Hidden);
        Assert.Null(space.DriveLetter);
    }

    [Fact]
    public async Task A_space_that_is_not_attached_or_whose_file_is_gone_is_reported_as_such()
    {
        using Phase6Rig rig = await FrozenDataVolumeAsync(r => r.PersistentSpaces = [Space(), Space("lost", "Q:", 64)]);
        rig.Disks.Attached.Remove(PersistentAreaPaths.Space(Data, "data"));
        rig.Files.Delete(PersistentAreaPaths.Space(Data, "lost"));

        ProtectionReport report = await rig.Host.StatusAsync();

        Assert.Equal(PersistentSpaceStatus.Detached, Assert.Single(report.PersistentSpaces, s => s.Id == "data").Status);
        Assert.Equal(PersistentSpaceStatus.Missing, Assert.Single(report.PersistentSpaces, s => s.Id == "lost").Status);
    }

    [Fact]
    public async Task Persistent_spaces_need_the_pass_through_capability_and_a_valid_definition()
    {
        using (Phase6Rig lacking = await Phase6Rig.CreateAsync(capabilities: NativeDriverProtocol.CapRamOverlay | NativeDriverProtocol.CapDiskOverlay))
        {
            FreezeException? refused = await lacking.TryConfigureAsync(DiskConfig(r => r.PersistentSpaces = [Space()]));
            Assert.Equal("driver_lacks_capability", refused!.Details!["reason"]);
        }

        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        foreach (PersistentSpaceConfig bad in new[]
        {
            Space(id: "bad id"), Space(id: "state"), Space(mb: 32), Space(mb: 2_000_000), Space(letter: "PP"),
        })
        {
            FreezeException ex = await EngineTestExtensions.ThrowsAsync(
                () => rig.Host.Engine.ConfigureAsync(DiskConfig(r => r.PersistentSpaces = [bad]), CancellationToken.None), ErrorCodes.InvalidRequest);
            Assert.Contains("persistent_spaces", ex.Message);
        }

        Assert.Equal(ErrorCodes.InvalidRequest, (await rig.TryConfigureAsync(DiskConfig(r => r.PersistentSpaces = [Space("a", "P:"), Space("b", "P:")])))!.Code);
        Assert.Equal(ErrorCodes.InvalidRequest, (await rig.TryConfigureAsync(DiskConfig(r => r.PersistentSpaces = [Space("a", "P:"), Space("a", "Q:")])))!.Code);
    }

    [Fact]
    public async Task The_uwf_provider_still_refuses_persistent_spaces()
    {
        using var host = await TestEngineHost.CreateAsync();

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.ConfigureAsync(new ConfigureRequest
            {
                Provider = "uwf",
                Volumes = [new VolumeConfig { Volume = "C:", Protect = true }],
                ExclusionPresets = [],
                PersistentSpaces = [Space()],
            }, CancellationToken.None), ErrorCodes.ProviderUnavailable);

        Assert.Equal("persistent_spaces_not_supported", ex.Details!["reason"]);
        Assert.Empty(host.Uwf.MutatingCalls);
    }
}
