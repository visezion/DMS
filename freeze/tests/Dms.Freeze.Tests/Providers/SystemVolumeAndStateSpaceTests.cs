using System.Text;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>The system volume preparer and readiness (PHASE6_DESIGN.md section 8) and the state space with its migration (section 5).</summary>
public class SystemVolumeAndStateSpaceTests
{
    // ------------------------------------------------------------------------------------------------------------
    // Readiness and preparation
    // ------------------------------------------------------------------------------------------------------------

    private sealed class PrepRig
    {
        public FakeRegistry Registry { get; } = new();
        public FakeProcessRunner Runner { get; } = new();
        public FakePlatform Platform { get; } = new();
        public FakePersistentAreaFiles Files { get; } = new();
        public bool DefragEnabled { get; set; } = true;
        public int PowercfgExit { get; set; }
        public SystemVolumePreparer Preparer { get; }

        public PrepRig(bool unprepared = true)
        {
            Preparer = new SystemVolumePreparer(Registry, Runner, Platform, Files);
            if (unprepared)
            {
                Registry.Set(SystemVolumePreparer.MemoryManagementKey, "PagingFiles", new[] { @"C:\pagefile.sys 1024 4096" });
                Registry.Set(SystemVolumePreparer.MemoryManagementKey, "ExistingPageFiles", new[] { @"\??\C:\pagefile.sys" });
                Registry.Set(SystemVolumePreparer.PowerControlKey, "HibernateEnabled", 1);
                Registry.Set(SystemVolumePreparer.FastStartupKey, "HiberbootEnabled", 1);
                Registry.Set(SystemVolumePreparer.SppClientsKey, SystemVolumePreparer.SppSystemRestoreClient, new[] { @"\\?\Volume{1}\:(C%3A)" });
                Registry.Set(SystemVolumePreparer.CrashControlKey, "DedicatedDumpFile", @"C:\dedicated.dmp");
            }
            else
            {
                Registry.Set(SystemVolumePreparer.MemoryManagementKey, "PagingFiles", new[] { @"D:\pagefile.sys 0 0" });
                Registry.Set(SystemVolumePreparer.MemoryManagementKey, "ExistingPageFiles", new[] { @"\??\D:\pagefile.sys" });
                Registry.Set(SystemVolumePreparer.PowerControlKey, "HibernateEnabled", 0);
                Registry.Set(SystemVolumePreparer.FastStartupKey, "HiberbootEnabled", 0);
                Registry.Set(SystemVolumePreparer.SppClientsKey, SystemVolumePreparer.SppSystemRestoreClient, Array.Empty<string>());
                Registry.AddKey(SystemVolumePreparer.CrashControlKey);
                DefragEnabled = false;
            }

            Runner.When(r => r.FileName.EndsWith("schtasks.exe") && r.Arguments.Contains("/Query"),
                _ => new ProcessResult(0, $"\"{SystemVolumePreparer.DefragTask}\",\"N/A\",\"{(DefragEnabled ? "Ready" : "Disabled")}\"\r\n", string.Empty));
            Runner.When(r => r.FileName.EndsWith("schtasks.exe") && r.Arguments.Contains("/Change"), _ =>
            {
                DefragEnabled = false;
                return ProcessResult.Ok();
            });
            Runner.When(r => r.FileName.EndsWith("powercfg.exe"), _ =>
            {
                if (PowercfgExit != 0)
                {
                    return new ProcessResult(PowercfgExit, string.Empty, "hibernation is not supported");
                }

                Registry.Set(SystemVolumePreparer.PowerControlKey, "HibernateEnabled", 0);
                return ProcessResult.Ok();
            });
            Runner.When(r => FakeProcessRunner.IsPowerShell(r), _ => FakeProcessRunner.PowerShellOutput(new { ok = true }));
        }
    }

    [Fact]
    public async Task Readiness_of_a_prepared_machine_is_all_off_and_of_an_unprepared_one_all_on()
    {
        SystemVolumeReadiness unprepared = await new PrepRig().Preparer.ReadReadinessAsync("C:", CancellationToken.None);
        Assert.Equal(new SystemVolumeReadiness(true, true, true, true, true, true), unprepared);
        Assert.False(unprepared.IsReady);
        Assert.Equal(6, unprepared.Blocking().Count);

        SystemVolumeReadiness prepared = await new PrepRig(unprepared: false).Preparer.ReadReadinessAsync("C:", CancellationToken.None);
        Assert.Equal(new SystemVolumeReadiness(false, false, false, false, false, false), prepared);
        Assert.True(prepared.IsReady);
        Assert.Empty(prepared.Blocking());
    }

    [Fact]
    public async Task Readiness_never_turns_unknown_into_off()
    {
        var rig = new PrepRig(unprepared: false);
        var empty = new FakeRegistry();
        var preparer = new SystemVolumePreparer(empty, new FakeProcessRunner(), rig.Platform, rig.Files);

        SystemVolumeReadiness readiness = await preparer.ReadReadinessAsync("C:", CancellationToken.None);

        Assert.Null(readiness.PagingFileOnVolume);
        Assert.Null(readiness.HibernationEnabled);
        Assert.Null(readiness.FastStartupEnabled);
        Assert.Null(readiness.SystemRestoreEnabled);
        Assert.Null(readiness.DedicatedDumpOnVolume);
        Assert.Null(readiness.DefragTaskEnabled);
        Assert.Null(readiness.IsReady);
        Assert.Equal(6, readiness.Unknown().Count);

        // One "on" among unknowns is still "not ready".
        Assert.False((readiness with { FastStartupEnabled = true }).IsReady);
    }

    [Fact]
    public async Task A_group_policy_that_forces_fast_startup_on_keeps_the_machine_not_ready()
    {
        var rig = new PrepRig(unprepared: false);
        rig.Registry.Set(SystemVolumePreparer.FastStartupPolicyKey, "HiberbootEnabled", 1);

        Assert.True((await rig.Preparer.ReadReadinessAsync("C:", CancellationToken.None)).FastStartupEnabled);
    }

    [Fact]
    public async Task A_hiberfil_or_a_pagefile_that_exists_counts_even_when_the_registry_says_off()
    {
        var rig = new PrepRig(unprepared: false);
        rig.Files.Add(@"C:\hiberfil.sys", 1024);
        rig.Files.Add(@"C:\swapfile.sys", 1024);

        SystemVolumeReadiness readiness = await rig.Preparer.ReadReadinessAsync("C:", CancellationToken.None);

        Assert.True(readiness.HibernationEnabled);
        Assert.True(readiness.PagingFileOnVolume);
    }

    [Fact]
    public async Task A_defrag_task_that_does_not_exist_is_not_enabled_and_one_that_cannot_be_queried_is_unknown()
    {
        var rig = new PrepRig(unprepared: false);
        var missing = new FakeProcessRunner();
        missing.When(_ => true, new ProcessResult(1, string.Empty, "ERROR: The system cannot find the file specified."));
        Assert.False((await new SystemVolumePreparer(rig.Registry, missing, rig.Platform, rig.Files).ReadReadinessAsync("C:", CancellationToken.None)).DefragTaskEnabled);

        var broken = new FakeProcessRunner();
        Assert.Null((await new SystemVolumePreparer(rig.Registry, broken, rig.Platform, rig.Files).ReadReadinessAsync("C:", CancellationToken.None)).DefragTaskEnabled);
    }

    [Fact]
    public async Task Preparation_moves_the_paging_file_to_an_unprotected_volume_and_turns_everything_else_off()
    {
        var rig = new PrepRig();
        rig.Files.Geometries.Remove("E:"); // D: and C: remain

        PreparationResult result = await rig.Preparer.PrepareAsync("C:", ["C:"], CancellationToken.None);

        Assert.True(result.Success, result.Error);
        Assert.Equal("D:", result.PagingTarget);
        Assert.Equal(new[] { @"D:\pagefile.sys 0 0" }, (string[])rig.Registry.GetValue(SystemVolumePreparer.MemoryManagementKey, "PagingFiles")!);
        Assert.Equal(0, rig.Registry.GetDword(SystemVolumePreparer.PowerControlKey, "HibernateEnabled"));
        Assert.Equal(0, rig.Registry.GetDword(SystemVolumePreparer.FastStartupKey, "HiberbootEnabled"));
        Assert.False(rig.DefragEnabled);
        Assert.Null(rig.Registry.GetValue(SystemVolumePreparer.CrashControlKey, "DedicatedDumpFile"));
        Assert.Contains(rig.Runner.Requests, r => r.FileName.EndsWith("powercfg.exe") && r.Arguments.SequenceEqual(["/h", "off"]));
        Assert.Contains(rig.Runner.Requests, r => r.FileName.EndsWith("schtasks.exe") && r.Arguments.Contains("/Disable"));
        Assert.Contains(rig.Runner.Requests, r => FakeProcessRunner.IsPowerShell(r) && FakeProcessRunner.ScriptOf(r).Contains("Disable-ComputerRestore"));
        Assert.Contains(rig.Runner.Requests, r => FakeProcessRunner.IsPowerShell(r) && FakeProcessRunner.ScriptOf(r).Contains("AutomaticManagedPagefile"));
        Assert.Contains(result.Steps, s => s.Name == "paging_file" && s.Detail!.Contains("D:"));
    }

    [Fact]
    public async Task A_volume_that_will_be_protected_or_has_too_little_room_never_takes_the_paging_file()
    {
        var rig = new PrepRig();
        rig.Files.Geometries["D:"] = new VolumeGeometry("D:", 4096, 512, 200UL << 30, 1UL << 30, "NTFS"); // 1 GiB free
        rig.Files.Geometries["E:"] = new VolumeGeometry("E:", 4096, 512, 50UL << 30, 40UL << 30, "NTFS");

        PreparationResult result = await rig.Preparer.PrepareAsync("C:", ["C:", "E:"], CancellationToken.None);

        Assert.True(result.Success);
        Assert.Null(result.PagingTarget);
        Assert.Empty((string[])rig.Registry.GetValue(SystemVolumePreparer.MemoryManagementKey, "PagingFiles")!);
        Assert.Contains(result.Steps, s => s.Name == "paging_file" && s.Detail!.Contains("disabled"));
    }

    [Fact]
    public async Task Preparing_a_prepared_machine_touches_nothing()
    {
        var rig = new PrepRig(unprepared: false);
        rig.Registry.Set(SystemVolumePreparer.DriverServiceKey, "Start", 0);
        rig.Registry.AddKey(SystemVolumePreparer.AgentServiceKey);
        rig.Registry.Set(SystemVolumePreparer.AgentServiceKey, "DependOnService", new[] { "DmsFreeze" });
        rig.Registry.Writes.Clear();
        rig.Runner.Requests.Clear();

        PreparationResult result = await rig.Preparer.PrepareAsync("C:", ["C:"], CancellationToken.None);

        Assert.True(result.Success);
        Assert.False(result.Changed);
        Assert.Empty(rig.Registry.Writes);
        Assert.DoesNotContain(rig.Runner.Requests, r => r.FileName.EndsWith("powercfg.exe"));
        Assert.DoesNotContain(rig.Runner.Requests, r => FakeProcessRunner.IsPowerShell(r));
    }

    [Fact]
    public async Task The_agent_service_dependency_is_added_without_losing_the_existing_ones_and_can_be_removed()
    {
        var rig = new PrepRig(unprepared: false);
        rig.Registry.AddKey(SystemVolumePreparer.AgentServiceKey);
        rig.Registry.Set(SystemVolumePreparer.AgentServiceKey, "DependOnService", new[] { "Tcpip", "Dnscache" });

        await rig.Preparer.PrepareAsync("C:", ["C:"], CancellationToken.None);

        Assert.Equal(new[] { "Tcpip", "Dnscache", "DmsFreeze" }, (string[])rig.Registry.GetValue(SystemVolumePreparer.AgentServiceKey, "DependOnService")!);

        rig.Preparer.RemoveDependency(SystemVolumePreparer.AgentServiceKey, "DmsFreeze");
        Assert.Equal(new[] { "Tcpip", "Dnscache" }, (string[])rig.Registry.GetValue(SystemVolumePreparer.AgentServiceKey, "DependOnService")!);
    }

    [Fact]
    public async Task A_failing_step_stops_the_preparation_and_says_which()
    {
        var rig = new PrepRig { PowercfgExit = 1 };

        PreparationResult result = await rig.Preparer.PrepareAsync("C:", ["C:"], CancellationToken.None);

        Assert.False(result.Success);
        Assert.Contains("powercfg /h off failed", result.Error);
    }

    // ------------------------------------------------------------------------------------------------------------
    // The state space
    // ------------------------------------------------------------------------------------------------------------

    private sealed class StateRig
    {
        public FakeRegistry Registry { get; } = new();
        public FakePersistentAreaFiles Files { get; } = new();
        public FakeVirtualDiskService Disks { get; }
        public FakeStateDirectoryOps Dirs { get; } = new();
        public FakePlatform Platform { get; } = new();
        public StateSpaceManager Manager { get; }

        public const string Root = @"C:\ProgramData\DMS\Freeze";
        public const string Vhdx = @"C:\DMSFreeze\state.vhdx";

        public StateRig(bool configured = true, bool markerPresent = true)
        {
            Disks = new FakeVirtualDiskService(Files);
            Manager = new StateSpaceManager(Registry, Disks, Files, Dirs, Platform, Root, TimeSpan.FromMilliseconds(40), TimeSpan.FromMilliseconds(2));
            if (configured)
            {
                Files.AddVirtualDisk(Vhdx, PersistentAreaPaths.StateSpaceBytes);
                Manager.Record(Vhdx);
            }

            if (markerPresent)
            {
                Files.WriteAll(Manager.MountPath + @"\" + StateSpaceManager.MarkerFile, [1]);
            }

            foreach (string name in new[] { "state", "events", "logs", "secrets" })
            {
                Dirs.WithDirectory(Root + @"\" + name, (name + ".dat", "old-" + name));
            }

            Dirs.WithDirectory(@"C:\ProgramData\DMS\Agent\state", ("agent.json", "agent")).WithDirectory(@"C:\ProgramData\DMS\Agent");
        }
    }

    [Fact]
    public async Task Without_a_state_space_the_engine_starts_normally()
    {
        var rig = new StateRig(configured: false);

        StateSpaceInfo info = await rig.Manager.BootstrapAsync(CancellationToken.None);

        Assert.Equal(StateSpaceInfo.NotConfigured, info.Status);
        Assert.False(info.IsUnavailable);
        Assert.Empty(rig.Disks.Calls);
    }

    [Fact]
    public async Task The_state_space_is_attached_first_and_its_mount_is_checked_by_the_marker_file()
    {
        var rig = new StateRig();

        StateSpaceInfo info = await rig.Manager.BootstrapAsync(CancellationToken.None);

        Assert.Equal(StateSpaceInfo.Attached, info.Status);
        Assert.Equal(StateRig.Vhdx, info.Path);
        Assert.Equal(@"C:\ProgramData\DMS\Persist", info.MountPath);
        Assert.Equal("attach " + StateRig.Vhdx, rig.Disks.Calls[0]);
        Assert.Equal(256, info.SizeMb);
    }

    [Theory]
    [InlineData("missing_file")]
    [InlineData("attach_fails")]
    [InlineData("not_mounted")]
    public async Task A_state_space_that_cannot_be_used_is_unavailable_with_the_reason(string problem)
    {
        var rig = new StateRig(markerPresent: problem != "not_mounted");
        if (problem == "missing_file")
        {
            rig.Files.Delete(StateRig.Vhdx);
        }

        if (problem == "attach_fails")
        {
            rig.Disks.AttachError = "the virtual disk service is not running";
        }

        StateSpaceInfo info = await rig.Manager.BootstrapAsync(CancellationToken.None);

        Assert.True(info.IsUnavailable);
        Assert.NotNull(info.Detail);
        if (problem == "not_mounted")
        {
            // The access path is offered once more before giving up.
            Assert.Contains(rig.Disks.Calls, c => c.StartsWith("mount "));
        }
    }

    [Fact]
    public async Task A_pending_migration_is_finished_at_start_junctions_made_and_the_old_copies_removed()
    {
        var rig = new StateRig();
        rig.Manager.PrepareMigration();
        Assert.True(rig.Manager.MigrationPending);
        // The engine wrote something after the first copy: the final sync brings it along.
        rig.Dirs.WithDirectory(StateRig.Root + @"\state", ("state.dat", "newer"));

        StateSpaceInfo info = await rig.Manager.BootstrapAsync(CancellationToken.None);

        Assert.Equal(StateSpaceInfo.Attached, info.Status);
        Assert.False(info.MigrationPending);
        Assert.False(rig.Manager.MigrationPending);
        foreach (StateLink link in rig.Manager.Links())
        {
            Assert.True(rig.Dirs.IsJunction(link.Link, out string? target), link.Link);
            Assert.Equal(link.Target, target);
            Assert.False(rig.Dirs.DirectoryExists(link.Link + ".premigrate"), "the renamed copy is deleted after the junction was verified");
        }

        Assert.Equal("newer", rig.Dirs.ContentOf(StateRig.Root + @"\state", "state.dat"));
        Assert.Equal("old-events", rig.Dirs.ContentOf(StateRig.Root + @"\events", "events.dat"));
        Assert.Equal("agent", rig.Dirs.ContentOf(@"C:\ProgramData\DMS\Agent\state", "agent.json"));
    }

    [Fact]
    public async Task A_directory_that_is_in_use_stays_as_it_is_and_the_migration_stays_pending()
    {
        var rig = new StateRig();
        rig.Manager.PrepareMigration();
        rig.Dirs.Busy.Add(@"C:\ProgramData\DMS\Agent\state");

        StateSpaceInfo info = await rig.Manager.BootstrapAsync(CancellationToken.None);

        Assert.True(info.MigrationPending);
        Assert.Contains("retried at the next start", info.Detail);
        Assert.True(rig.Manager.MigrationPending);
        Assert.False(rig.Dirs.IsJunction(@"C:\ProgramData\DMS\Agent\state", out _));
        Assert.Equal("agent", rig.Dirs.ContentOf(@"C:\ProgramData\DMS\Agent\state", "agent.json"));
        Assert.True(rig.Dirs.IsJunction(StateRig.Root + @"\state", out _), "the others were done");
    }

    [Fact]
    public async Task A_junction_that_cannot_be_created_is_rolled_back_to_the_old_directory()
    {
        var rig = new StateRig();
        rig.Manager.PrepareMigration();
        rig.Dirs.JunctionError = "mklink failed";

        MigrationResult result = await rig.Manager.FinalizeMigrationAsync(CancellationToken.None);

        Assert.False(result.Complete);
        Assert.Equal(5, result.Pending.Count);
        foreach (StateLink link in rig.Manager.Links())
        {
            Assert.False(rig.Dirs.IsJunction(link.Link, out _));
            Assert.True(rig.Dirs.DirectoryExists(link.Link), "the original directory is back: " + link.Link);
        }

        Assert.Equal("old-state", rig.Dirs.ContentOf(StateRig.Root + @"\state", "state.dat"));
        Assert.True(rig.Manager.MigrationPending);
    }

    [Fact]
    public async Task A_junction_to_the_wrong_target_is_not_accepted_as_migrated()
    {
        var rig = new StateRig();
        rig.Manager.PrepareMigration();
        rig.Dirs.JunctionPointsTo = @"C:\somewhere\else";

        MigrationResult result = await rig.Manager.FinalizeMigrationAsync(CancellationToken.None);

        Assert.False(result.Complete);
        Assert.NotEmpty(result.Problems);
        Assert.False(rig.Manager.IsMigrated(StateRig.Root + @"\state"));
    }

    [Fact]
    public async Task A_migration_is_not_finished_in_a_frozen_session()
    {
        var rig = new StateRig();
        rig.Manager.PrepareMigration();

        StateSpaceInfo info = await rig.Manager.BootstrapAsync(CancellationToken.None, allowMigration: false);

        Assert.True(info.MigrationPending);
        Assert.Contains("frozen", info.Detail);
        Assert.False(rig.Dirs.IsJunction(StateRig.Root + @"\state", out _));
    }

    [Fact]
    public async Task Durable_paths_are_the_verified_junctions_only()
    {
        var rig = new StateRig();
        Assert.Empty(rig.Manager.DurablePaths());

        rig.Manager.PrepareMigration();
        await rig.Manager.FinalizeMigrationAsync(CancellationToken.None);

        Assert.Equal(5, rig.Manager.DurablePaths().Count);
        Assert.Contains(StateRig.Root + @"\secrets", rig.Manager.DurablePaths());
    }

    [Fact]
    public async Task An_agent_that_is_not_installed_has_nothing_to_move()
    {
        var rig = new StateRig();
        var dirs = new FakeStateDirectoryOps();
        foreach (string name in new[] { "state", "events", "logs", "secrets" })
        {
            dirs.WithDirectory(StateRig.Root + @"\" + name, (name + ".dat", "x"));
        }

        var manager = new StateSpaceManager(rig.Registry, rig.Disks, rig.Files, dirs, rig.Platform, StateRig.Root);
        manager.PrepareMigration();

        MigrationResult result = await manager.FinalizeMigrationAsync(CancellationToken.None);

        Assert.True(result.Complete);
        Assert.False(dirs.IsJunction(@"C:\ProgramData\DMS\Agent\state", out _));
    }

    // ------------------------------------------------------------------------------------------------------------
    // Capabilities recorded at install
    // ------------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task The_capabilities_of_the_bundled_driver_are_recorded_when_the_engine_installs_it()
    {
        const string Dir = @"C:\Program Files\DMS\Freeze\driver";
        var registry = new FakeRegistry().Set(NativeProtectionProvider.EngineSettingsKey, "Dummy", 1);
        var files = new FakePersistentAreaFiles();
        files.WriteAll(Dir + @"\driver.json", Encoding.UTF8.GetBytes("""{"name":"DmsFreezeFlt","protocol_version":3,"capabilities":["ram_overlay","disk_overlay","system_volume","pass_through_ranges","control_block","overlay_encryption"]}"""));
        var runner = new FakeProcessRunner();
        var client = new FakeNativeDriverClient { Service = NativeServiceState.NotInstalled };
        runner.When(r => r.FileName.EndsWith("pnputil.exe"), _ =>
        {
            client.Service = NativeServiceState.Stopped;
            return ProcessResult.Ok();
        });
        var fileSystem = new FakeFileSystem().WithFile(Dir + @"\DmsFreezeFlt.inf").WithFile(Dir + @"\DmsFreezeFlt.sys").WithFile(@"C:\Windows\System32\drivers\DmsFreezeFlt.sys");
        registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Control", "SystemStartOptions", "TESTSIGNING");
        var provider = new NativeProtectionProvider(registry, new FakePlatform(), client, new FakeVolumeDeviceAccess(), runner, fileSystem, Dir,
            new NativePersistenceServices(files, new FakeVirtualDiskService(files), new FakeStateDirectoryOps(), StateRig.Root));

        ProviderOpResult result = await provider.EnsureFeatureInstalledAsync(CancellationToken.None);

        Assert.True(result.Success, result.Message);
        Assert.Equal(3, registry.GetDword(NativeProtectionProvider.EngineSettingsKey, NativeProtectionProvider.DriverProtocolValue));
        Assert.Equal(0x7E, registry.GetDword(NativeProtectionProvider.EngineSettingsKey, NativeProtectionProvider.DriverCapabilitiesValue));
        ProviderCapability capability = await provider.DetectAsync(CancellationToken.None);
        Assert.Equal(true, capability.Details["system_volume_supported"]);
        Assert.Equal(new[] { "ram", "disk" }, (string[])capability.Details["overlay_types"]!);
    }

    [Fact]
    public async Task The_provider_details_carry_the_protocol_3_fields()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();

        ProviderCapability capability = await rig.Provider.DetectAsync(CancellationToken.None);

        Assert.True(capability.Available);
        Assert.Equal(true, capability.Details["system_volume_supported"]);
        Assert.Equal(new[] { "ram", "disk" }, (string[])capability.Details["overlay_types"]!);
        Assert.Equal(false, capability.Details["boot_start"]);
        Assert.Equal(new[] { "ram_overlay", "disk_overlay", "system_volume", "pass_through_ranges", "control_block", "overlay_encryption" },
            (string[])capability.Details["capabilities"]!);
        var state = (IReadOnlyDictionary<string, object?>)capability.Details["state_space"]!;
        Assert.Equal("not_configured", state["status"]);
        var readiness = (IReadOnlyDictionary<string, object?>)capability.Details["system_volume_readiness"]!;
        Assert.Equal(
            new[] { "paging_file_on_volume", "hibernation_enabled", "fast_startup_enabled", "system_restore_enabled", "dedicated_dump_on_volume", "defrag_task_enabled" }.Order(),
            readiness.Keys.Order());
    }
}
