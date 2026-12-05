using ProvisionRequest = Dms.Freeze.Core.Providers.Vhdx.ProvisionRequest;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>An offline baseline over the world: opening it attaches it, setting the DWORD modifies the disk (its identifier changes), closing detaches it.</summary>
public sealed class FakeOfflineImage : IOfflineImage
{
    private readonly VhdxWorld _world;

    public FakeOfflineImage(VhdxWorld world) => _world = world;

    public bool Attached { get; private set; }

    public int Opens { get; private set; }

    public string? OpenError { get; set; }

    public string? DwordError { get; set; }

    public string? CloseError { get; set; }

    public string? MountedDevicesError { get; set; }

    /// <summary>How many times the drive letters (MountedDevices) were set.</summary>
    public int MountedDevicesSet { get; private set; }

    /// <summary>The host volume root the drive letters were set for.</summary>
    public string? MountedDevicesHostRoot { get; private set; }

    public List<string> Dwords { get; } = new();

    public const string Root = @"M:\mnt";

    public Task<OfflineSession> OpenAsync(string vhdPath, CancellationToken cancellationToken)
    {
        Opens++;
        if (OpenError is not null)
        {
            return Task.FromResult(new OfflineSession(null, OpenError));
        }

        Attached = true;
        return Task.FromResult(new OfflineSession(Root, null));
    }

    public Task<string?> SetSystemDwordAsync(OfflineSession session, string keyBelowControlSet, string name, int value, CancellationToken cancellationToken)
    {
        if (DwordError is not null)
        {
            return Task.FromResult<string?>(DwordError);
        }

        Dwords.Add($@"{keyBelowControlSet}\{name}={value}");
        Registry[$@"{keyBelowControlSet}\{name}"] = value;
        _world.ModifyOffline(_world.Version(1));
        return Task.FromResult<string?>(null);
    }

    /// <summary>The offline SYSTEM hive's DWORDs (current control set), by <c>key\name</c>.</summary>
    public Dictionary<string, int> Registry { get; } = new(StringComparer.OrdinalIgnoreCase);

    public string? ReadError { get; set; }

    public string? DeleteError { get; set; }

    public List<string> Deleted { get; } = new();

    public Task<(int? Value, string? Error)> ReadSystemDwordAsync(OfflineSession session, string keyBelowControlSet, string name, CancellationToken cancellationToken) =>
        Task.FromResult<(int? Value, string? Error)>(ReadError is not null ? (null, ReadError) : (Registry.TryGetValue($@"{keyBelowControlSet}\{name}", out int v) ? v : null, null));

    public Task<string?> DeleteSystemValueAsync(OfflineSession session, string keyBelowControlSet, string name, CancellationToken cancellationToken)
    {
        if (DeleteError is not null)
        {
            return Task.FromResult<string?>(DeleteError);
        }

        Deleted.Add($@"{keyBelowControlSet}\{name}");
        Registry.Remove($@"{keyBelowControlSet}\{name}");
        _world.ModifyOffline(_world.Version(1));
        return Task.FromResult<string?>(null);
    }

    public Task<string?> SetMountedDevicesAsync(OfflineSession session, string hostVolumeRoot, CancellationToken cancellationToken)
    {
        if (MountedDevicesError is not null)
        {
            return Task.FromResult<string?>(MountedDevicesError);
        }

        MountedDevicesSet++;
        MountedDevicesHostRoot = hostVolumeRoot;
        _world.ModifyOffline(_world.Version(1));
        return Task.FromResult<string?>(null);
    }

    /// <summary>How many times the host drive was hidden from users in the baseline.</summary>
    public int HostDriveHidden { get; private set; }

    public Task<string?> HideHostDriveAsync(OfflineSession session, CancellationToken cancellationToken)
    {
        HostDriveHidden++;
        _world.ModifyOffline(_world.Version(1));
        return Task.FromResult<string?>(null);
    }

    public Task<string?> CloseAsync(OfflineSession session, string vhdPath, CancellationToken cancellationToken)
    {
        if (CloseError is null)
        {
            Attached = false;
        }

        return Task.FromResult(CloseError);
    }
}

public sealed class StubVirtualDisks : IVirtualDiskService
{
    private readonly FakeOfflineImage _offline;

    public StubVirtualDisks(FakeOfflineImage offline) => _offline = offline;

    public bool AttachedExternally { get; set; }

    public string? CreateFixed(string path, long sizeBytes) => throw new NotSupportedException();

    public VirtualDiskStatus Attach(string path) => throw new NotSupportedException();

    public VirtualDiskStatus Query(string path) =>
        new(_offline.Attached || AttachedExternally ? VirtualDiskAttachState.Attached : VirtualDiskAttachState.NotAttached);

    public Task<string?> FormatNewAsync(string path, string label, CancellationToken cancellationToken) => throw new NotSupportedException();

    public Task<string?> MountAsync(string path, MountSpec mount, CancellationToken cancellationToken) => throw new NotSupportedException();

    public string? Detach(string path) => throw new NotSupportedException();
}

public sealed class FakeProvisionHost : IProvisionHost
{
    private readonly VhdxWorld _world;

    public FakeProvisionHost(VhdxWorld world) => _world = world;

    public string? GuidPath { get; set; } = @"\\?\Volume{11111111-2222-3333-4444-555555555555}\";

    public HashSet<string> InUse { get; } = new(StringComparer.OrdinalIgnoreCase);

    public Task<string?> GetVolumeGuidPathAsync(string driveLetter, CancellationToken cancellationToken) => Task.FromResult(GuidPath);

    public bool IsFileInUse(string path) => InUse.Contains(path);

    public IReadOnlyList<string> ListVhdx(string directory) =>
        _world.DiskPaths.Where(p => string.Equals(Path.GetDirectoryName(p), directory.TrimEnd('\\'), StringComparison.OrdinalIgnoreCase)).ToList();
}

/// <summary>The service OS (physical Windows C:) with a baseline VHDX on E:, ready to be provisioned.</summary>
public sealed class ProvisionRig
{
    public const string Source = @"E:\Images\win11-base.vhdx";

    public VhdxWorld World { get; } = new() { HostRoot = @"E:\" };

    public FakeClock Clock { get; } = new();

    public FakeSystemInfo Info { get; }

    public FakeOfflineImage Offline { get; }

    public StubVirtualDisks Disks { get; }

    public FakeProvisionHost Host { get; }

    public FakeStateDirectoryOps Dirs { get; } = new();

    public FakeHostSecurity Security { get; } = new();

    public string ServiceOs { get; }

    public VhdxProvisioner Provisioner { get; private set; } = null!;

    public ProvisionRig(string loaderPath = @"\Windows\system32\winload.efi")
    {
        Info = new FakeSystemInfo(Clock);
        Info.Volumes["E:"] = new VolumeFacts("E:", true, "NTFS", 500L << 30, 200L << 30, true);
        Info.BitLocker = new Dictionary<string, string> { ["E:"] = "off" };
        Offline = new FakeOfflineImage(World);
        Disks = new StubVirtualDisks(Offline);
        Host = new FakeProvisionHost(World);
        World.AddBaseDisk(Source);
        ServiceOs = World.Bcd.AddLoader("Windows 11 (service OS)", "partition=C:", path: loaderPath);
        World.Bcd.Timeout = 30;
        World.Running = null; // the physical Windows
        Rebuild();
    }

    public void Rebuild() =>
        Provisioner = new VhdxProvisioner(World.CrashingBcd, World, Disks, World, Host, Offline, Dirs, Info, Clock, new VhdxOptions(), StatusManager(), Security);

    private VhdxSessionManager StatusManager() =>
        new(World.CrashingBcd, World, World, Info, new FakeRegistry(), new FakePlatform(), Clock, null, new VhdxOptions());

    public Task<ProvisionResult> ProvisionAsync(ProvisionRequest? request = null) =>
        Provisioner.ProvisionAsync(request ?? new ProvisionRequest { BasePath = Source }, CancellationToken.None);

    public VhdxPaths Paths => new(@"E:\");

    public VhdxControl? Control() => new VhdxControlStore(World, Paths).Load().Value;

    public static string Status(ProvisionResult result, string name) => result.Steps.Last(s => s.Name == name).Status;
}

public sealed class VhdxProvisioningTests
{
    private static readonly string LayoutBase = @"E:\DMSNative\base\base-v1.vhdx";

    [Fact]
    public async Task Provisioning_builds_the_whole_layout_and_the_machine_then_boots_a_clean_frozen_child()
    {
        var rig = new ProvisionRig();
        ProvisionResult result = await rig.ProvisionAsync();

        Assert.True(result.Ok, result.Error);
        Assert.All(new[] { "move_base", "offline_prepare", "seal", "child_a", "entry_frozen", "entry_thaw", "entry_transition", "control", "default_entry", "menu_order", "menu_timeout", "lock_folder" },
            name => Assert.Equal("performed", ProvisionRig.Status(result, name)));

        // 2. the base is in the layout, the original path is empty
        Assert.True(rig.World.Exists(LayoutBase));
        Assert.False(rig.World.Exists(ProvisionRig.Source));
        // 3. offline preparation: the DWORD, the junctions inside the image, the baseline detached afterwards
        Assert.Equal(1, rig.Offline.Opens);
        Assert.Equal(@"Services\FsDepends\Parameters\VirtualDiskExpandOnMount=4", Assert.Single(rig.Offline.Dwords));
        Assert.Equal(1, rig.Offline.MountedDevicesSet); // the source PC's drive letter mapping would give the VHDX D:
        Assert.False(string.IsNullOrEmpty(rig.Offline.MountedDevicesHostRoot), "the host partition is given its letter by volume GUID path");
        Assert.Equal(1, rig.Offline.HostDriveHidden); // users do not see D: from the first frozen session on
        Assert.False(rig.Offline.Attached);
        string stateLink = Path.Combine(FakeOfflineImage.Root, "ProgramData", "DMS", "Freeze", "state");
        Assert.True(rig.Dirs.IsJunction(stateLink, out string? target));
        Assert.EndsWith(@"DMSNative\persist\freeze\state", target);
        Assert.StartsWith(@"\\?\Volume{", target);
        Assert.True(rig.Dirs.IsJunction(Path.Combine(FakeOfflineImage.Root, "ProgramData", "DMS", "Agent", "state"), out _));
        // 5. child-a
        Assert.Equal(LayoutBase, rig.World.ParentOf(rig.World.P("child-a.vhdx")));
        // 4 + 6 + 7. entries, control, default, menu
        BootStoreSnapshot bcd = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        VhdxControl control = rig.Control()!;
        Assert.Equal("child-a.vhdx", Path.GetFileName(bcd.Find(control.EntryFrozen!)!.OsDeviceVhd!.Path));
        Assert.Equal("v2.vhdx", Path.GetFileName(bcd.Find(control.EntryThaw!)!.OsDeviceVhd!.Path));
        Assert.Equal("transition.vhdx", Path.GetFileName(bcd.Find(control.EntryTransition!)!.OsDeviceVhd!.Path));
        Assert.Equal(control.EntryFrozen, bcd.Manager.DefaultId);
        Assert.Equal(0, bcd.Manager.TimeoutSeconds);
        Assert.Equal(new[] { control.EntryFrozen }, bcd.Manager.DisplayOrder.ToArray()); // no menu: only the frozen entry
        Assert.NotNull(bcd.Find(rig.ServiceOs)); // the service OS entry stays in the store
        Assert.True(rig.Security.Locked);
        Assert.Equal(rig.ServiceOs, control.EntryOriginal);
        Assert.Equal(1, control.CurrentVersion);
        Assert.Equal("frozen", control.Mode);
        Assert.Equal(VhdxPhase.Idle, control.Phase);
        Assert.Equal("a", control.FrozenChild);
        Assert.Equal("base-v1.vhdx", control.Versions.Single().File);
        // the baseline's identifier was sealed AFTER the offline modification, so the child accepts it
        Assert.Equal(rig.World.GetIdentifiers(LayoutBase).Identifier.ToString(), control.Versions.Single().Identifier);

        // the machine boots it and the provider takes over
        rig.World.Boot();
        Assert.EndsWith("child-a.vhdx", rig.World.Running);
        var manager = new VhdxSessionManager(rig.World.CrashingBcd, rig.World, rig.World, rig.Info, RegistryWithExpand(), new FakePlatform(), rig.Clock,
            DurableLinks(rig), new VhdxOptions());
        var provider = new VhdxProtectionProvider(manager, new FakePlatform(), rig.Info);
        await provider.OnEngineStartAsync(CancellationToken.None);
        Core.Providers.ProviderState state = await provider.ReadStateAsync(["C:"], CancellationToken.None);
        Assert.True(state.FilterCurrent);
        Assert.True(state.FilterNext);
        Assert.True(state.Boot!.NextChildReady);
        Assert.Equal(0, rig.World.RunningTouches);
    }

    private static FakeRegistry RegistryWithExpand() => new FakeRegistry().Set(VhdxOptions.RegistryKey, VhdxOptions.ExpandOnMountValue, 4);

    private static VhdxStateLinks DurableLinks(ProvisionRig rig)
    {
        var links = new VhdxStateLinks(rig.Dirs, @"C:\ProgramData\DMS\Freeze", @"C:\ProgramData\DMS\Agent\state");
        links.EnsureAsync(@"E:\DMSNative\persist", CancellationToken.None).GetAwaiter().GetResult();
        return links;
    }

    [Fact]
    public async Task A_second_run_changes_nothing()
    {
        var rig = new ProvisionRig();
        await rig.ProvisionAsync();
        int ops = rig.World.Ops;
        int creates = rig.World.Creates;
        VhdxControl first = rig.Control()!;

        ProvisionResult again = await rig.ProvisionAsync(new ProvisionRequest { BasePath = LayoutBase });

        Assert.True(again.Ok, again.Error);
        Assert.Equal(ops, rig.World.Ops);
        Assert.Equal(creates, rig.World.Creates);
        Assert.Equal(1, rig.Offline.Opens); // the baseline is never opened again once the layout is built
        Assert.DoesNotContain(again.Steps, s => s.Status is "performed" or "planned");
        Assert.Equal(first.EntryFrozen, rig.Control()!.EntryFrozen);
        Assert.Equal(4, (await rig.World.Bcd.ReadAsync(CancellationToken.None)).Entries.Count(e => e.Kind == BootEntryKind.OsLoader)); // service OS + 3
    }

    [Fact]
    public async Task Running_again_with_the_original_path_after_the_base_was_moved_continues_from_the_layout()
    {
        var rig = new ProvisionRig();
        await rig.ProvisionAsync();
        ProvisionResult again = await rig.ProvisionAsync(); // the same command line as the first time
        Assert.True(again.Ok, again.Error);
        Assert.Equal("done", ProvisionRig.Status(again, "move_base"));
    }

    [Fact]
    public async Task Power_loss_at_every_step_of_the_provisioning_is_repaired_by_running_it_again()
    {
        int steps;
        {
            var probe = new ProvisionRig();
            await probe.ProvisionAsync();
            steps = probe.World.Ops;
        }

        Assert.True(steps >= 10);
        for (int crash = 1; crash <= steps; crash++)
        {
            var rig = new ProvisionRig();
            rig.World.CrashAt = crash;
            try
            {
                await rig.ProvisionAsync();
            }
            catch (PowerLossException)
            {
                // the machine restarts in the service OS
            }

            rig.World.CrashAt = null;
            rig.Offline.CloseError = null;
            ProvisionResult result = await rig.ProvisionAsync();
            Assert.True(result.Ok, $"crash {crash}: {result.Error}");

            VhdxControl control = rig.Control()!;
            Assert.Equal(1, control.CurrentVersion);
            BootStoreSnapshot bcd = await rig.World.Bcd.ReadAsync(CancellationToken.None);
            Assert.Equal(control.EntryFrozen, bcd.Manager.DefaultId);
            Assert.Equal(4, bcd.Entries.Count(e => e.Kind == BootEntryKind.OsLoader)); // no duplicate entries after a repeated run
            rig.World.Boot(); // chain valid: the child still accepts the (re-prepared) baseline
            Assert.EndsWith("child-a.vhdx", rig.World.Running, StringComparison.OrdinalIgnoreCase);
        }
    }

    // ---------------------------------------------------------------------------- dry run

    [Fact]
    public async Task Dry_run_prints_the_plan_and_changes_nothing()
    {
        var rig = new ProvisionRig();
        int ops = rig.World.Ops;

        ProvisionResult plan = await rig.ProvisionAsync(new ProvisionRequest { BasePath = ProvisionRig.Source, DryRun = true });

        Assert.True(plan.Ok, plan.Error);
        Assert.True(plan.DryRun);
        Assert.Equal(ops, rig.World.Ops);
        Assert.Equal(0, rig.Offline.Opens);
        Assert.True(rig.World.Exists(ProvisionRig.Source));
        Assert.False(rig.World.Exists(LayoutBase));
        Assert.Null(rig.Control());
        BootStoreSnapshot bcd = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Equal(rig.ServiceOs, bcd.Manager.DefaultId);
        Assert.Equal(30, bcd.Manager.TimeoutSeconds);
        Assert.False(rig.Security.Locked);
        Assert.Equal(1, bcd.Entries.Count(e => e.Kind == BootEntryKind.OsLoader));
        Assert.All(new[] { "move_base", "offline_prepare", "child_a", "entry_frozen", "entry_thaw", "entry_transition", "control", "default_entry", "menu_timeout" },
            name => Assert.Equal("planned", ProvisionRig.Status(plan, name)));
        Assert.Contains("set FsDepends", plan.Steps.Single(s => s.Name == "offline_prepare").Detail);
    }

    [Fact]
    public async Task A_dry_run_after_provisioning_reports_everything_done()
    {
        var rig = new ProvisionRig();
        await rig.ProvisionAsync();
        ProvisionResult plan = await rig.ProvisionAsync(new ProvisionRequest { BasePath = LayoutBase, DryRun = true });
        Assert.True(plan.Ok, plan.Error);
        Assert.DoesNotContain(plan.Steps, s => s.Status == "planned");
    }

    [Fact]
    public async Task A_dry_run_does_not_need_an_elevated_prompt_but_the_real_run_does()
    {
        var rig = new ProvisionRig();
        rig.Info.Elevated = false;
        Assert.True((await rig.ProvisionAsync(new ProvisionRequest { BasePath = ProvisionRig.Source, DryRun = true })).Ok);
        ProvisionResult real = await rig.ProvisionAsync();
        Assert.False(real.Ok);
        Assert.Contains("elevated", real.Error);
    }

    // ---------------------------------------------------------------------------- refusals

    public static IEnumerable<object[]> Refusals()
    {
        yield return ["missing base", (Action<ProvisionRig>)(r => r.World.DeleteFile(ProvisionRig.Source)), "does not exist"];
        yield return ["BitLocker", (Action<ProvisionRig>)(r => r.Info.BitLocker = new Dictionary<string, string> { ["E:"] = "on" }), "BitLocker"];
        yield return ["not NTFS", (Action<ProvisionRig>)(r => r.Info.Volumes["E:"] = new VolumeFacts("E:", true, "exFAT", 500L << 30, 200L << 30, true)), "NTFS"];
        yield return ["low space", (Action<ProvisionRig>)(r => r.Info.Volumes["E:"] = new VolumeFacts("E:", true, "NTFS", 500L << 30, 2L << 30, true)), "MB free"];
        yield return ["in use", (Action<ProvisionRig>)(r => r.Host.InUse.Add(ProvisionRig.Source)), "in use"];
        yield return ["attached", (Action<ProvisionRig>)(r => r.Disks.AttachedExternally = true), "attached"];
        yield return ["layout base exists", (Action<ProvisionRig>)(r => r.World.AddBaseDisk(LayoutBase)), "already exists"];
        yield return ["no volume guid", (Action<ProvisionRig>)(r => r.Host.GuidPath = null), "GUID"];
        yield return ["a child elsewhere", (Action<ProvisionRig>)(r => r.World.CreateDifferencing(@"E:\Images\child.vhdx", ProvisionRig.Source)), "differencing child"];
    }

    [Theory]
    [MemberData(nameof(Refusals))]
    public async Task Provisioning_refuses_and_changes_nothing_when_a_precondition_fails(string label, Action<ProvisionRig> break_, string expected)
    {
        var rig = new ProvisionRig();
        break_(rig);
        int ops = rig.World.Ops;
        bool baseThere = rig.World.Exists(ProvisionRig.Source);

        ProvisionResult result = await rig.ProvisionAsync();

        Assert.False(result.Ok, label);
        Assert.Contains(expected, result.Error, StringComparison.OrdinalIgnoreCase);
        Assert.Equal(ops, rig.World.Ops);
        Assert.Equal(baseThere, rig.World.Exists(ProvisionRig.Source));
        Assert.Equal(0, rig.Offline.Opens);
        Assert.Equal(rig.ServiceOs, (await rig.World.Bcd.ReadAsync(CancellationToken.None)).Manager.DefaultId);
    }

    [Fact]
    public async Task A_differencing_disk_cannot_be_the_baseline_and_a_relative_or_wrong_path_is_refused()
    {
        var rig = new ProvisionRig();
        rig.World.CreateDifferencing(@"E:\Images\diff.vhdx", ProvisionRig.Source);
        Assert.Contains("differencing", (await rig.ProvisionAsync(new ProvisionRequest { BasePath = @"E:\Images\diff.vhdx" })).Error);
        Assert.Contains("full path", (await rig.ProvisionAsync(new ProvisionRequest { BasePath = "base.vhdx" })).Error);
        Assert.Contains("full path", (await rig.ProvisionAsync(new ProvisionRequest { BasePath = @"E:\x.vhd" })).Error);
    }

    [Fact]
    public async Task A_recovery_environment_entry_is_not_copied_unless_a_source_entry_is_given()
    {
        var rig = new ProvisionRig();
        string winre = rig.World.Bcd.AddLoader("Windows RE", "ramdisk=[boot]\\sources\\boot.wim");
        // a loader whose path is not winload (WinPE) and that is the running entry
        rig.World.Bcd.CurrentId = winre;
        rig.World.Bcd.DefaultId = winre;
        BootStoreSnapshot before = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.NotNull(before.Find(winre));

        // the fake loaders all have a winload path; make the usable one explicit and prove --source-entry is honoured
        ProvisionResult result = await rig.ProvisionAsync(new ProvisionRequest { BasePath = ProvisionRig.Source, SourceEntry = rig.ServiceOs });
        Assert.True(result.Ok, result.Error);
        Assert.Equal(rig.ServiceOs, rig.Control()!.EntryOriginal);

        var none = new ProvisionRig();
        Assert.Contains("--source-entry", (await none.ProvisionAsync(new ProvisionRequest { BasePath = ProvisionRig.Source, SourceEntry = "{99999999-9999-9999-9999-999999999999}" })).Error);
    }

    [Fact]
    public async Task A_failed_offline_preparation_leaves_the_baseline_detached_and_creates_no_child_or_entry()
    {
        var rig = new ProvisionRig();
        rig.Offline.DwordError = "the SYSTEM hive could not be loaded";

        ProvisionResult result = await rig.ProvisionAsync();

        Assert.False(result.Ok);
        Assert.Contains("hive", result.Error);
        Assert.False(rig.Offline.Attached);
        Assert.False(rig.World.Exists(rig.World.P("child-a.vhdx")));
        Assert.Equal(1, (await rig.World.Bcd.ReadAsync(CancellationToken.None)).Entries.Count(e => e.Kind == BootEntryKind.OsLoader));
        Assert.Null(rig.Control());

        rig.Offline.DwordError = null; // the retry works from the layout
        Assert.True((await rig.ProvisionAsync()).Ok);
    }

    [Fact]
    public async Task A_baseline_that_cannot_be_attached_or_detached_is_reported()
    {
        var rig = new ProvisionRig();
        rig.Offline.OpenError = "the baseline could not be attached: no Windows partition";
        Assert.Contains("attached", (await rig.ProvisionAsync()).Error);

        var other = new ProvisionRig();
        other.Offline.CloseError = "still attached";
        ProvisionResult result = await other.ProvisionAsync();
        Assert.False(result.Ok);
        Assert.Contains("detached", result.Error);
        Assert.False(other.World.Exists(other.World.P("child-a.vhdx"))); // nothing continues with an open baseline
    }

    [Fact]
    public async Task A_baseline_that_changed_after_it_was_sealed_stops_the_run()
    {
        var rig = new ProvisionRig();
        await rig.ProvisionAsync();
        rig.World.ModifyOffline(LayoutBase); // somebody booted or mounted it read-write

        ProvisionResult again = await rig.ProvisionAsync(new ProvisionRequest { BasePath = LayoutBase });
        Assert.False(again.Ok);
        Assert.Contains("changed since it was sealed", again.Error);
    }

    [Fact]
    public async Task The_staging_folder_is_copied_into_the_baseline_when_given()
    {
        var rig = new ProvisionRig();
        rig.Dirs.WithDirectory(@"D:\setup", ("install-engine.ps1", "x"));
        ProvisionResult result = await rig.ProvisionAsync(new ProvisionRequest { BasePath = ProvisionRig.Source, StageDirectory = @"D:\setup" });
        Assert.True(result.Ok, result.Error);
        Assert.Contains(rig.Dirs.Calls, c => c.Contains(@"ProgramData\DMS\Setup"));
    }

    // ---------------------------------------------------------------------------- undo

    [Fact]
    public async Task Undo_restores_the_boot_menu_removes_the_dms_entries_and_never_touches_the_base()
    {
        var rig = new ProvisionRig();
        await rig.ProvisionAsync();
        VhdxControl control = rig.Control()!;
        string installState = rig.World.P(Dms.Freeze.Core.Providers.Vhdx.Install.InstallStateStore.FileName);
        rig.World.WriteAllBytes(installState, System.Text.Encoding.UTF8.GetBytes("{\"phase\":\"done\"}"));

        ProvisionResult undo = await rig.Provisioner.UndoAsync("E:", dryRun: false, CancellationToken.None);

        Assert.True(undo.Ok, undo.Error);
        Assert.False(rig.World.Exists(installState), "a left-behind install record with phase done would block the next install (E-lab-5)");
        BootStoreSnapshot bcd = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Equal(rig.ServiceOs, bcd.Manager.DefaultId);
        Assert.Equal(30, bcd.Manager.TimeoutSeconds);
        Assert.Null(bcd.Find(control.EntryFrozen!));
        Assert.Null(bcd.Find(control.EntryThaw!));
        Assert.Null(bcd.Find(control.EntryTransition!));
        Assert.NotNull(bcd.Find(rig.ServiceOs));
        Assert.True(rig.World.Exists(LayoutBase), "the base is never deleted");
        Assert.False(rig.World.Exists(rig.World.P("child-a.vhdx")));
        Assert.Null(rig.Control());
        Assert.Contains(undo.Steps, s => s.Name == "base_files" && s.Status == "skipped");

        // idempotent: a second undo finds nothing to do, and provisioning can be run again from the layout
        ProvisionResult second = await rig.Provisioner.UndoAsync("E:", false, CancellationToken.None);
        Assert.True(second.Ok);
        Assert.Equal("skipped", ProvisionRig.Status(second, "undo"));
        Assert.True((await rig.ProvisionAsync(new ProvisionRequest { BasePath = LayoutBase })).Ok);
    }

    [Fact]
    public async Task Undo_dry_run_changes_nothing()
    {
        var rig = new ProvisionRig();
        await rig.ProvisionAsync();
        int ops = rig.World.Ops;

        ProvisionResult plan = await rig.Provisioner.UndoAsync("E:", dryRun: true, CancellationToken.None);

        Assert.True(plan.Ok, plan.Error);
        Assert.Equal(ops, rig.World.Ops);
        Assert.Contains(plan.Steps, s => s.Name == "default_entry" && s.Status == "planned");
        Assert.Contains(plan.Steps, s => s.Name == "remove_entry" && s.Status == "planned");
        Assert.NotNull(rig.Control());
    }

    [Fact]
    public async Task Undo_is_refused_while_a_dms_child_is_in_use_and_without_a_record()
    {
        var rig = new ProvisionRig();
        Assert.Equal("skipped", ProvisionRig.Status(await rig.Provisioner.UndoAsync("E:", false, CancellationToken.None), "undo"));

        await rig.ProvisionAsync();
        rig.Host.InUse.Add(rig.World.P("child-a.vhdx"));
        ProvisionResult refused = await rig.Provisioner.UndoAsync("E:", false, CancellationToken.None);
        Assert.False(refused.Ok);
        Assert.Contains("in use", refused.Error);
        Assert.NotNull(rig.Control());
    }

    [Fact]
    public async Task Undo_leaves_a_default_that_the_administrator_already_changed()
    {
        var rig = new ProvisionRig();
        await rig.ProvisionAsync();
        string other = rig.World.Bcd.AddLoader("Another OS", "partition=D:");
        await rig.World.Bcd.SetDefaultAsync(other, CancellationToken.None);

        ProvisionResult undo = await rig.Provisioner.UndoAsync("E:", false, CancellationToken.None);

        Assert.True(undo.Ok, undo.Error);
        Assert.Equal(other, (await rig.World.Bcd.ReadAsync(CancellationToken.None)).Manager.DefaultId);
        Assert.Contains(undo.Steps, s => s.Name == "default_entry" && s.Status == "done");
    }

    // ---------------------------------------------------------------------------- status

    [Fact]
    public async Task Status_reports_control_entries_files_chain_and_readiness_without_changing_anything()
    {
        var rig = new ProvisionRig();
        await rig.ProvisionAsync();
        int ops = rig.World.Ops;

        VhdxStatus status = await rig.Provisioner.StatusAsync(CancellationToken.None);

        Assert.Equal(ops, rig.World.Ops);
        Assert.Equal("ok", status.ControlStatus);
        Assert.Equal("other", status.Running); // the service OS, not a DMS session
        Assert.Equal(rig.Control()!.EntryFrozen, status.Default);
        Assert.Equal(0, status.Timeout);
        Assert.Equal(4, status.Entries.Count);
        Assert.Contains(status.Files, f => f.Path.EndsWith("child-a.vhdx") && f.Exists && f.Parent!.EndsWith("base-v1.vhdx"));
        Assert.Contains(status.Files, f => f.Path.EndsWith("v2.vhdx") && !f.Exists);
        Assert.NotNull(status.Record);
        Assert.Equal(rig.ServiceOs, status.Record!.SourceEntry);
        Assert.Contains(status.Readiness, c => c.Id == "native_boot" && c.Ok == false); // not running from the layout (yet)
        Assert.Empty(status.Findings);
    }

    [Fact]
    public async Task Status_of_an_unprovisioned_machine_says_so()
    {
        var rig = new ProvisionRig();
        VhdxStatus status = await rig.Provisioner.StatusAsync(CancellationToken.None);
        Assert.Equal("empty", status.ControlStatus);
        Assert.Null(status.Control);
    }

    // ---------------------------------------------------------------------------- source entry detection (lab 0.4.1)

    [Fact]
    public async Task A_service_OS_entry_with_an_upper_case_path_is_found_and_copied()
    {
        var rig = new ProvisionRig(@"\WINDOWS\system32\winload.efi");
        ProvisionResult result = await rig.ProvisionAsync();
        Assert.True(result.Ok, result.Error);
        Assert.Equal(rig.ServiceOs, rig.Control()!.EntryOriginal);
    }

    [Fact]
    public async Task Re_provisioning_after_undo_finds_the_service_OS_entry_without_source_entry()
    {
        var rig = new ProvisionRig(@"\WINDOWS\system32\winload.efi");
        Assert.True((await rig.ProvisionAsync()).Ok);
        Assert.True((await rig.Provisioner.UndoAsync("E:", false, CancellationToken.None)).Ok);

        // after the undo the running entry is not known to the store (the {current} quirk) and the default may be anything
        rig.World.Bcd.CurrentId = null;
        ProvisionResult again = await rig.ProvisionAsync(new ProvisionRequest { BasePath = LayoutBase });

        Assert.True(again.Ok, again.Error);
        Assert.Equal(rig.ServiceOs, rig.Control()!.EntryOriginal);
    }

    [Fact]
    public async Task A_current_entry_that_is_not_in_the_store_falls_back_to_the_single_physical_loader()
    {
        var rig = new ProvisionRig();
        rig.World.Bcd.CurrentId = "{99999999-9999-9999-9999-999999999999}";
        Assert.True((await rig.ProvisionAsync()).Ok);
    }

    [Fact]
    public async Task With_two_candidate_loaders_and_no_usable_current_entry_the_error_lists_them()
    {
        var rig = new ProvisionRig();
        string second = rig.World.Bcd.AddLoader("Windows 10 (other)", "partition=D:");
        rig.World.Bcd.CurrentId = null;
        rig.World.Bcd.DefaultId = null;

        ProvisionResult result = await rig.ProvisionAsync();

        Assert.False(result.Ok);
        Assert.Contains("2 candidate", result.Error);
        Assert.Contains(second, result.Error);
        Assert.Contains("--source-entry", result.Error);
    }

    [Fact]
    public async Task The_bcdedit_store_resolves_the_current_entry_when_bcdedit_prints_the_alias()
    {
        const string All = "Windows Boot Manager\r\n--------------------\r\nidentifier              {9dea862c-5cdd-4e70-acc1-f32b344d4795}\r\ndefault                 {11111111-1111-1111-1111-111111111111}\r\n"
            + "displayorder            {11111111-1111-1111-1111-111111111111}\r\ntimeout                 30\r\n\r\n"
            + "Windows Boot Loader\r\n-------------------\r\nidentifier              {11111111-1111-1111-1111-111111111111}\r\ndevice                  partition=C:\r\n"
            + "path                    \\WINDOWS\\system32\\winload.efi\r\ndescription             Windows 11\r\nosdevice                partition=C:\r\n\r\n";
        const string Current = "Windows Boot Loader\r\n-------------------\r\nidentifier              {current}\r\ndevice                  partition=C:\r\n"
            + "path                    \\WINDOWS\\system32\\winload.efi\r\ndescription             Windows 11\r\nosdevice                partition=C:\r\n";
        var runner = new FakeProcessRunner();
        runner.When(r => r.Arguments.Count > 1 && r.Arguments[1] == "all", ProcessResult.Ok(All));
        runner.When(r => r.Arguments.Count > 1 && r.Arguments[1] == "{current}", ProcessResult.Ok(Current));
        var store = new BcdEditBootConfigurationStore(runner, new FakePlatform());

        BootStoreSnapshot snapshot = await store.ReadAsync(CancellationToken.None);

        Assert.Equal("{11111111-1111-1111-1111-111111111111}", snapshot.CurrentId);
        Assert.Equal(@"\WINDOWS\system32\winload.efi", snapshot.Find(snapshot.CurrentId!)!.Path);
    }

    // ---------------------------------------------------------------------------- control ownership (lab 0.4.2, A)

    private static VhdxControl ForeignControl(ProvisionRig rig, string mode = "thawed")
    {
        // what an engine booted from the baseline used to write: mode thawed, no entries, the base as version 1
        var foreign = new VhdxControl { Mode = mode, Phase = VhdxPhase.Idle, CurrentVersion = 1, KeepVersions = 2 };
        foreign.Versions.Add(new VhdxVersion { N = 1, File = "base-v1.vhdx", CreatedAt = rig.Clock.UtcNow });
        return foreign;
    }

    [Fact]
    public async Task Provisioning_replaces_a_foreign_control_after_saving_it_as_control_prev_json()
    {
        var rig = new ProvisionRig();
        // the baseline was booted directly and something wrote control into the layout (mode thawed, no entry ids)
        Assert.Null(new VhdxControlStore(rig.World, rig.Paths).Write(ForeignControl(rig)));
        rig.World.AddBaseDisk(LayoutBase); // already in the layout, as after the first provisioning stage
        rig.World.DeleteFile(ProvisionRig.Source);

        ProvisionResult result = await rig.ProvisionAsync(new ProvisionRequest { BasePath = LayoutBase });

        Assert.True(result.Ok, result.Error);
        Assert.Equal("performed", ProvisionRig.Status(result, "control"));
        VhdxControl control = rig.Control()!;
        Assert.Equal("frozen", control.Mode);
        Assert.Equal(VhdxPhase.Idle, control.Phase);
        Assert.Equal(1, control.CurrentVersion);
        Assert.NotNull(control.EntryFrozen);
        Assert.NotNull(control.EntryThaw);
        Assert.NotNull(control.EntryTransition);
        Assert.Equal(rig.World.GetIdentifiers(LayoutBase).Identifier.ToString(), control.Versions.Single().Identifier);
        byte[] prev = rig.World.ReadAllBytes(@"E:\DMSNative\control.prev.json")!;
        Assert.Contains("\"mode\":\"thawed\"", System.Text.Encoding.UTF8.GetString(prev).Replace(" ", string.Empty));
        // control was written BEFORE the default was set
        BootStoreSnapshot bcd = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Equal(control.EntryFrozen, bcd.Manager.DefaultId);
    }

    [Fact]
    public async Task A_control_with_matching_entry_ids_but_the_wrong_mode_is_replaced_too()
    {
        var rig = new ProvisionRig();
        await rig.ProvisionAsync();
        VhdxControl control = rig.Control()!;
        control.Mode = "thawed"; // the damage of the lab: control says thawed while the BCD default is frozen
        var store = new VhdxControlStore(rig.World, rig.Paths);
        store.Load();
        store.Write(control);

        ProvisionResult again = await rig.ProvisionAsync(new ProvisionRequest { BasePath = LayoutBase });

        Assert.True(again.Ok, again.Error);
        Assert.Equal("performed", ProvisionRig.Status(again, "control"));
        Assert.Equal("frozen", rig.Control()!.Mode);
    }

    [Fact]
    public async Task A_control_with_history_is_never_overwritten_by_provisioning()
    {
        var rig = new ProvisionRig();
        await rig.ProvisionAsync();
        VhdxControl control = rig.Control()!;
        control.Versions.Add(new VhdxVersion { N = 2, File = "v2.vhdx", Parent = 1, CreatedAt = rig.Clock.UtcNow });
        control.CurrentVersion = 2;
        var store = new VhdxControlStore(rig.World, rig.Paths);
        store.Load();
        store.Write(control);

        ProvisionResult again = await rig.ProvisionAsync(new ProvisionRequest { BasePath = LayoutBase });

        Assert.False(again.Ok);
        Assert.Contains("history", again.Error);
        Assert.Equal(2, rig.Control()!.CurrentVersion);
    }

    [Fact]
    public async Task A_dry_run_announces_the_control_replacement()
    {
        var rig = new ProvisionRig();
        await rig.ProvisionAsync();
        VhdxControl control = rig.Control()!;
        control.Mode = "thawed";
        var store = new VhdxControlStore(rig.World, rig.Paths);
        store.Load();
        store.Write(control);

        ProvisionResult plan = await rig.ProvisionAsync(new ProvisionRequest { BasePath = LayoutBase, DryRun = true });
        Assert.Equal("planned", ProvisionRig.Status(plan, "control"));
        Assert.Contains("control.prev.json", plan.Steps.Single(s => s.Name == "control").Detail);
        Assert.Equal("thawed", rig.Control()!.Mode); // nothing changed
    }

    [Fact]
    public async Task A_stale_control_does_not_make_provisioning_skip_the_offline_preparation()
    {
        var rig = new ProvisionRig();
        Assert.Null(new VhdxControlStore(rig.World, rig.Paths).Write(ForeignControl(rig)));

        ProvisionResult result = await rig.ProvisionAsync();

        Assert.True(result.Ok, result.Error);
        Assert.Equal("performed", ProvisionRig.Status(result, "offline_prepare"));
        Assert.Equal(1, rig.Offline.Opens);
    }
}
