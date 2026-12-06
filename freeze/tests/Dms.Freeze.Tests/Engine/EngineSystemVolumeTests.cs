using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Engine;

/// <summary>
/// Native protection of the system volume (PHASE6_DESIGN.md sections 3 to 5 and 8), end to end: the real engine and the real native provider over
/// fakes. Nothing here touches a driver, a registry, a disk, powercfg or a virtual disk.
/// </summary>
public class EngineSystemVolumeTests
{
    private static ProviderReport Native(ProtectionReport report) => Assert.Single(report.Providers, p => p.Id == "native");

    [Fact]
    public async Task A_first_freeze_prepares_the_system_volume_and_is_refused_until_a_restart_makes_it_ready()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();

        FreezeException? refused = await rig.TryConfigureAsync(rig.SystemConfig());

        // The refusal says why, with the readiness of THIS session.
        Assert.NotNull(refused);
        Assert.Equal(ErrorCodes.InvalidRequest, refused!.Code);
        Assert.Equal("system_volume_not_ready", refused.Details!["reason"]);
        var readiness = (IReadOnlyDictionary<string, object?>)refused.Details["readiness"]!;
        // The paging file Windows opened at boot is still in use until the restart; powercfg, System Restore and the task act at once.
        Assert.Equal(true, readiness["paging_file_on_volume"]);
        Assert.Equal(false, readiness["hibernation_enabled"]);
        Assert.Equal(false, readiness["fast_startup_enabled"]);
        Assert.Equal(false, readiness["system_restore_enabled"]);
        Assert.Equal(false, readiness["dedicated_dump_on_volume"]);
        Assert.Equal(false, readiness["defrag_task_enabled"]);
        Assert.Equal(true, refused.Details["restart_required"]);

        // The preparation was applied: it makes the NEXT session ready.
        var pagingFiles = (string[])rig.Registry.GetValue(SystemVolumePreparer.MemoryManagementKey, "PagingFiles")!;
        Assert.Equal(new[] { @"D:\pagefile.sys 0 0" }, pagingFiles);
        Assert.Equal(0, rig.Registry.GetDword(SystemVolumePreparer.PowerControlKey, "HibernateEnabled"));
        Assert.Equal(0, rig.Registry.GetDword(SystemVolumePreparer.FastStartupKey, "HiberbootEnabled"));
        Assert.False(rig.DefragEnabled);
        Assert.Equal(0, rig.Registry.GetDword(SystemVolumePreparer.DriverServiceKey, "Start"));
        Assert.Contains("DmsFreeze", (string[])rig.Registry.GetValue(SystemVolumePreparer.AgentServiceKey, "DependOnService")!);

        // The persistent area exists and the layout is published; nothing is frozen.
        Assert.True(rig.Files.FileExists(PersistentAreaPaths.Control(rig.System)));
        Assert.True(rig.Files.FileExists(PersistentAreaPaths.Overlay(rig.System)));
        Assert.True(rig.Files.FileExists(PersistentAreaPaths.State(rig.System)));
        byte[] blob = (byte[])rig.Registry.GetValue(PersistentAreaProvisioner.LayoutKey, rig.SystemId)!;
        Assert.True(NativeLayout.TryParse(blob, out NativeLayout? layout, out string? error), error);
        Assert.True(layout!.IsSystemVolume);
        Assert.Equal(NativeLayout.OverlayDisk, layout.OverlayType);
        Assert.Equal(4096u, layout.OverlayMb);
        var control = ControlBlock.Read(rig.Files.ReadAt(PersistentAreaPaths.Control(rig.System), 0, ControlBlock.RegionSize));
        Assert.Equal(ControlState.ModeThawed, control!.Value.State.Mode);
        Assert.Empty(rig.Client.NextStateCalls);
        Assert.Null(rig.Host.Engine.State.RequestedMode);
        Assert.Contains("DmsFreezeFlt", rig.Devices.GetUpperFilters(rig.SystemId)!);
    }

    [Fact]
    public async Task After_the_restart_the_state_is_moved_into_the_state_space_and_the_freeze_is_accepted()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Assert.NotNull(await rig.TryConfigureAsync(rig.SystemConfig()));

        await rig.RebootAsync();

        // The state migration finished at the start of the engine: junctions are in place and the content lives in the state space.
        foreach (StateLink link in rig.Provider.StateSpace!.Links())
        {
            Assert.True(rig.Dirs.IsJunction(link.Link, out string? target), link.Link);
            Assert.Equal(link.Target, target);
        }

        Assert.Equal("{}", rig.Dirs.ContentOf(rig.Host.Layout.StateDirectory, "state-a.json"));
        Assert.Equal("a", rig.Dirs.ContentOf(@"C:\ProgramData\DMS\Agent\state", "agent.json"));
        Assert.False(rig.Provider.StateSpace.MigrationPending);

        // Thawed, with the layout loaded by the driver.
        ProtectionReport thawed = await rig.Host.StatusAsync();
        VolumeReport volume = Assert.Single(thawed.Volumes, v => v.Volume == rig.System);
        Assert.False(volume.ProtectedCurrent);
        Assert.Equal(true, volume.IsSystem);
        Assert.Equal("disk", volume.OverlayType);
        Assert.Equal("thawed", volume.SessionMode);
        Assert.Equal("thawed", volume.NextMode);
        Assert.Equal(true, volume.OverlayEncrypted);
        Assert.Equal(true, volume.LayoutValid);

        // Everything is off in this session: the freeze is accepted.
        FreezeException? refused = await rig.TryConfigureAsync(rig.SystemConfig());
        Assert.Null(refused);
        NativeNextState call = Assert.Single(rig.Client.NextStateCalls);
        Assert.Equal(rig.SystemId, call.InstanceId);
        Assert.Equal(ControlState.ModeFrozen, call.Mode);

        ProtectionReport pending = await rig.Host.StatusAsync();
        Assert.True(pending.RestartRequired);
        VolumeReport next = Assert.Single(pending.Volumes, v => v.Volume == rig.System);
        Assert.False(next.ProtectedCurrent);
        Assert.True(next.ProtectedNext);
        Assert.Equal("frozen", next.NextMode);
    }

    [Fact]
    public async Task A_frozen_system_volume_is_protected_with_durable_engine_state_and_can_be_thawed_for_the_next_boot()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Assert.NotNull(await rig.TryConfigureAsync(rig.SystemConfig()));
        await rig.RebootAsync();
        Assert.Null(await rig.TryConfigureAsync(rig.SystemConfig()));
        await rig.RebootAsync();

        ProtectionReport frozen = await rig.Host.StatusAsync();

        Assert.Equal(EffectiveState.Protected, frozen.EffectiveState);
        Assert.False(frozen.RestartRequired);
        VolumeReport volume = Assert.Single(frozen.Volumes, v => v.Volume == rig.System);
        Assert.True(volume.ProtectedCurrent);
        Assert.Equal("frozen", volume.SessionMode);
        Assert.Equal("frozen", volume.NextMode);
        Assert.Equal("ok", volume.ControlStatus);
        Assert.True(volume.PassThroughMb > 4096);
        Assert.Equal("disk", frozen.Overlay!.Type);

        // The engine's directories are junctions into the state space: durable although the volume is frozen (no state_not_durable).
        Assert.DoesNotContain(frozen.Errors, e => e.Code == ErrorCodes.StateNotDurable);

        // A thaw while frozen: the next boot's mode is committed through the driver (the registry of a frozen volume would be reverted).
        rig.Client.NextStateCalls.Clear();
        SetModeResult result = await rig.Host.Engine.SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed }, CancellationToken.None);

        Assert.True(result.NextSessionVerified);
        NativeNextState call = Assert.Single(rig.Client.NextStateCalls);
        Assert.Equal(ControlState.ModeThawed, call.Mode);
        ProtectionReport afterThaw = await rig.Host.StatusAsync();
        VolumeReport thawing = Assert.Single(afterThaw.Volumes, v => v.Volume == rig.System);
        Assert.True(thawing.ProtectedCurrent);
        Assert.False(thawing.ProtectedNext);
        Assert.Equal("thawed", thawing.NextMode);
        Assert.True(afterThaw.RestartRequired);

        await rig.RebootAsync();
        ProtectionReport thawedNow = await rig.Host.StatusAsync();
        Assert.Equal(EffectiveState.Unprotected, thawedNow.EffectiveState);
    }

    [Fact]
    public async Task Readiness_comes_from_the_current_session_so_a_prepared_but_not_restarted_machine_is_not_ready()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Assert.NotNull(await rig.TryConfigureAsync(rig.SystemConfig()));

        // Prepared (configuration), but this session still has the paging file open and hiberfil.sys: the report says so.
        ProtectionReport report = await rig.Host.StatusAsync();

        var readiness = (Dictionary<string, object?>)(Native(report).Details["system_volume_readiness"]!);
        Assert.Equal(true, readiness["paging_file_on_volume"]);
        Assert.Equal(true, Native(report).Details["system_volume_supported"]);
        Assert.Equal(false, Native(report).Details["system_volume_ready"]);
        Assert.Equal(true, Native(report).Details["boot_start"]);
    }

    [Fact]
    public async Task Repeating_a_configuration_that_is_already_applied_changes_nothing()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Assert.NotNull(await rig.TryConfigureAsync(rig.SystemConfig()));
        await rig.RebootAsync();
        Assert.Null(await rig.TryConfigureAsync(rig.SystemConfig()));
        await rig.RebootAsync();
        rig.Registry.Writes.Clear();
        rig.Files.Calls.Clear();

        FreezeException? again = await rig.TryConfigureAsync(rig.SystemConfig());

        // A frozen system volume accepts the same rule again: no file is created, the layout and the registry are untouched.
        Assert.Null(again);
        Assert.DoesNotContain(rig.Files.Calls, c => c.StartsWith("create ") || c.StartsWith("delete "));
        Assert.DoesNotContain(rig.Registry.Writes, w => w.Contains("Layout", StringComparison.Ordinal));
        Assert.DoesNotContain(rig.Registry.Writes, w => w.Contains("PagingFiles", StringComparison.Ordinal));
    }

    [Fact]
    public async Task Changing_the_overlay_of_an_already_migrated_system_volume_does_not_ask_for_another_migration()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Assert.NotNull(await rig.TryConfigureAsync(rig.SystemConfig()));
        await rig.RebootAsync();
        Assert.False(rig.Provider.StateSpace!.MigrationPending);

        // Thawed session: a bigger disk overlay re-creates overlay.bin and republishes the layout; the state is already behind junctions.
        Assert.Null(await rig.TryConfigureAsync(rig.SystemConfig(adjust: r => r.Overlay = new OverlayConfig { Type = OverlayType.Disk, MaxSizeMb = 8192 })));

        Assert.Equal(8192L * 1024 * 1024, rig.Files.File(PersistentAreaPaths.Overlay(rig.System))!.Length);
        Assert.False(rig.Provider.StateSpace.MigrationPending);
        Assert.False(rig.Provider.StateSpace.NeedsMigration());
    }

    [Fact]
    public async Task A_driver_without_the_system_volume_capability_refuses_with_the_reason()
    {
        // Protocol 3 with a RAM overlay and nothing else.
        using Phase6Rig rig = await Phase6Rig.CreateAsync(capabilities: NativeDriverProtocol.CapRamOverlay);

        FreezeException? refused = await rig.TryConfigureAsync(rig.SystemConfig());

        Assert.Equal("driver_lacks_capability", refused!.Details!["reason"]);
        Assert.DoesNotContain(rig.Files.Paths, p => p.Contains("DMSFreeze"));
        Assert.DoesNotContain(rig.Registry.Writes, w => w.Contains("PagingFiles", StringComparison.Ordinal));
    }

    [Fact]
    public async Task A_protocol_2_driver_is_accepted_for_secondary_volumes_only()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync(protocol3: false, capabilities: NativeDriverProtocol.CapRamOverlay);

        FreezeException? system = await rig.TryConfigureAsync(rig.SystemConfig());
        Assert.Equal("driver_lacks_capability", system!.Details!["reason"]);

        // A secondary volume still gets the legacy RAM value (no layout, no control block).
        FreezeException? secondary = await rig.TryConfigureAsync(new ConfigureRequest
        {
            Provider = "native",
            Volumes = [new VolumeConfig { Volume = "D:", Protect = true }],
            ExclusionPresets = [],
            InitialMode = RequestedMode.Frozen,
        });
        Assert.Null(secondary);
        Assert.NotNull(rig.Registry.GetDword(NativeProtectionProvider.VolumesKey, FakeVolumeDeviceAccess.DataId));
        Assert.Empty(rig.Registry.GetValueNames(PersistentAreaProvisioner.LayoutKey));
    }

    [Fact]
    public async Task A_state_space_that_cannot_be_attached_fails_closed_and_says_so()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Assert.NotNull(await rig.TryConfigureAsync(rig.SystemConfig()));
        rig.Disks.AttachError = "the virtual disk service is not available";

        await rig.RebootAsync();

        Assert.True(rig.Host.Engine.IsStateSpaceUnavailable);
        ProtectionReport report = await rig.Host.StatusAsync();
        ReportError error = Assert.Single(report.Errors, e => e.Code == ErrorCodes.StateSpaceUnavailable);
        Assert.Equal(EventSeverity.Critical, error.Severity);
        Assert.DoesNotContain(report.Errors, e => e.Message.StartsWith("The engine state file is corrupt"));
        Assert.Equal(EffectiveState.Error, report.EffectiveState);

        // Every change is refused (the junctions lead nowhere; nothing is written next to them).
        FreezeException ex = await EngineTestExtensions.ThrowsAsync(
            () => rig.Host.Engine.SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed }, CancellationToken.None), ErrorCodes.StateConflict);
        Assert.Equal("state_space_unavailable", ex.Details!["reason"]);
    }

    [Fact]
    public async Task Native_protection_is_released_in_a_thawed_session_and_the_files_follow_at_the_next_start()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Assert.NotNull(await rig.TryConfigureAsync(rig.SystemConfig()));
        await rig.RebootAsync();
        string control = PersistentAreaPaths.Control(rig.System);
        string overlay = PersistentAreaPaths.Overlay(rig.System);

        FreezeException? released = await rig.TryConfigureAsync(new ConfigureRequest
        {
            Provider = "native",
            Volumes = [new VolumeConfig { Volume = rig.System, Protect = false, RemoveLayout = true }],
            ExclusionPresets = [],
        });

        Assert.Null(released);
        Assert.Empty(rig.Registry.GetValueNames(PersistentAreaProvisioner.LayoutKey));
        Assert.Equal(3, rig.Registry.GetDword(SystemVolumePreparer.DriverServiceKey, "Start"));
        Assert.DoesNotContain("DmsFreeze", (rig.Registry.GetValue(SystemVolumePreparer.AgentServiceKey, "DependOnService") as string[]) ?? []);

        // The driver in THIS session still writes to those clusters directly: the files stay until it no longer uses them.
        Assert.True(rig.Files.FileExists(control));
        Assert.True(rig.Files.FileExists(overlay));

        await rig.RebootAsync();

        Assert.False(rig.Files.FileExists(control));
        Assert.False(rig.Files.FileExists(overlay));
        Assert.True(rig.Files.FileExists(PersistentAreaPaths.State(rig.System)), "the state space is kept");
    }
}
