using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>The persistent area provisioner (PHASE6_DESIGN.md sections 2 and 3) over in-memory files and virtual disks.</summary>
public class PersistentAreaTests
{
    private const string Volume = "E:";
    private const string Id = FakeVolumeDeviceAccess.SecondId;

    private sealed class Rig
    {
        public FakePersistentAreaFiles Files { get; } = new();
        public FakeVirtualDiskService Disks { get; }
        public FakeRegistry Registry { get; } = new();
        public PersistentAreaProvisioner Provisioner { get; }

        public Rig()
        {
            Disks = new FakeVirtualDiskService(Files);
            Provisioner = new PersistentAreaProvisioner(Files, Disks, Registry);
        }

        public ProvisionRequest Request(
            uint overlay = NativeLayout.OverlayDisk, int overlayMb = 512, string? state = null, IReadOnlyList<PersistentSpaceDefinition>? spaces = null,
            bool inUse = false, ControlState? control = null) =>
            new(Volume, Id, IsSystemVolume: state is not null, overlay, overlayMb, state, spaces ?? [], control ?? new ControlState(ControlState.ModeThawed, 0, 0, 0), inUse);

        public Task<ProvisionOutcome> ProvisionAsync(ProvisionRequest request) => Provisioner.ProvisionAsync(request, CancellationToken.None);
    }

    [Fact]
    public async Task A_disk_overlay_volume_gets_a_control_file_an_overlay_file_and_a_published_layout()
    {
        var rig = new Rig();

        ProvisionOutcome outcome = await rig.ProvisionAsync(rig.Request());

        Assert.True(outcome.Success, outcome.Message);
        Assert.True(outcome.Changed);
        AreaFileNames(rig, out string control, out string overlay);
        Assert.Equal(1024 * 1024, rig.Files.File(control)!.Length);
        Assert.Equal(512L * 1024 * 1024, rig.Files.File(overlay)!.Length);

        // The control file is zero filled and then holds the first record; the overlay gets its valid data length the fast way.
        Assert.Equal(FillMethod.ZeroFill, rig.Files.File(control)!.Fill);
        Assert.Equal(FillMethod.ValidDataLength, rig.Files.File(overlay)!.Fill);
        Assert.Contains($"create {control} 1048576 ZeroFill", rig.Files.Calls);

        // Clusters of every file are protected while the engine holds the handles.
        Assert.True(rig.Files.IsProtected(control));
        Assert.True(rig.Files.IsProtected(overlay));

        byte[] blob = (byte[])rig.Registry.GetValue(PersistentAreaProvisioner.LayoutKey, Id)!;
        Assert.True(NativeLayout.TryParse(blob, out NativeLayout? layout, out string? error), error);
        Assert.Equal(2, layout!.Extents.Count);
        LayoutExtent controlExtent = Assert.Single(layout.Extents, e => e.Kind == LayoutExtentKind.Control);
        Assert.Equal(rig.Files.File(control)!.Extents[0].VolumeOffset, controlExtent.Offset);
        Assert.Equal(512u, layout.SectorSize);
        Assert.Equal(NativeLayout.FlagEncryptOverlay, layout.Flags);
        Assert.False(layout.IsSystemVolume);
    }

    private static void AreaFileNames(Rig rig, out string control, out string overlay)
    {
        control = PersistentAreaPaths.Control(Volume);
        overlay = PersistentAreaPaths.Overlay(Volume);
    }

    [Fact]
    public async Task The_first_control_record_is_written_through_the_file_before_the_layout_is_published()
    {
        var rig = new Rig();
        var order = new List<string>();
        var spy = new SpyRegistry(rig.Registry, order);
        var provisioner = new PersistentAreaProvisioner(rig.Files, rig.Disks, spy);
        rig.Files.Calls.Clear();

        ProvisionOutcome outcome = await provisioner.ProvisionAsync(rig.Request(control: new ControlState(ControlState.ModeFrozen, 0, 0, 0)), CancellationToken.None);

        Assert.True(outcome.Success, outcome.Message);
        int controlWrite = rig.Files.Calls.FindIndex(c => c.StartsWith("write ") && c.Contains("control.bin"));
        Assert.True(controlWrite >= 0, "the control record is written");
        Assert.Equal("set Layout", order.First(o => o.StartsWith("set ")));
        var region = ControlBlock.Read(rig.Files.ReadAt(PersistentAreaPaths.Control(Volume), 0, ControlBlock.RegionSize))!.Value;
        Assert.Equal(ControlState.ModeFrozen, region.State.Mode);
        Assert.Equal(1UL, region.Sequence);
    }

    private sealed class SpyRegistry : IRegistryAccess
    {
        private readonly FakeRegistry _inner;
        private readonly List<string> _order;

        public SpyRegistry(FakeRegistry inner, List<string> order)
        {
            _inner = inner;
            _order = order;
        }

        public bool KeyExists(string keyPath) => _inner.KeyExists(keyPath);

        public object? GetValue(string keyPath, string valueName) => _inner.GetValue(keyPath, valueName);

        public IReadOnlyList<string> GetSubKeyNames(string keyPath) => _inner.GetSubKeyNames(keyPath);

        public IReadOnlyList<string> GetValueNames(string keyPath) => _inner.GetValueNames(keyPath);

        public void SetValue(string keyPath, string valueName, object value, RegistryValueType type)
        {
            _order.Add("set " + (keyPath.EndsWith("Layout", StringComparison.Ordinal) ? "Layout" : keyPath));
            _inner.SetValue(keyPath, valueName, value, type);
        }

        public bool DeleteValue(string keyPath, string valueName) => _inner.DeleteValue(keyPath, valueName);
    }

    [Fact]
    public async Task A_file_system_that_refuses_cluster_protection_does_not_stop_provisioning_and_the_step_says_why()
    {
        var rig = new Rig();
        rig.Files.ProtectFails = true;

        ProvisionOutcome outcome = await rig.ProvisionAsync(rig.Request());

        Assert.True(outcome.Success, outcome.Message);
        Assert.Equal(0, rig.Provisioner.ProtectedFileCount);
        ProviderStep step = Assert.Single(outcome.Steps, s => s.Name == "protect_clusters");
        Assert.True(step.Ok);
        Assert.Contains("0 of 2 file(s)", step.Detail);
        Assert.Contains("scripted protect failure", step.Detail);
        Assert.Contains("extent check at start", step.Detail);
        Assert.NotNull(rig.Registry.GetValue(PersistentAreaProvisioner.LayoutKey, Id));
    }

    [Fact]
    public async Task The_legacy_value_of_the_volume_is_removed_when_the_layout_is_published()
    {
        var rig = new Rig();
        rig.Registry.Set(NativeProtectionProvider.VolumesKey, Id, 512);

        ProvisionOutcome outcome = await rig.ProvisionAsync(rig.Request());

        Assert.True(outcome.Success, outcome.Message);
        Assert.Null(rig.Registry.GetValue(NativeProtectionProvider.VolumesKey, Id));
        Assert.Contains(outcome.Steps, s => s.Name == "remove_legacy_value");
    }

    [Fact]
    public async Task Provisioning_again_changes_nothing_and_recreates_nothing()
    {
        var rig = new Rig();
        Assert.True((await rig.ProvisionAsync(rig.Request())).Success);
        rig.Registry.Writes.Clear();
        rig.Files.Calls.Clear();

        ProvisionOutcome again = await rig.ProvisionAsync(rig.Request());

        Assert.True(again.Success);
        Assert.False(again.Changed);
        Assert.Empty(rig.Registry.Writes);
        Assert.DoesNotContain(rig.Files.Calls, c => c.StartsWith("create ") || c.StartsWith("delete "));
    }

    [Fact]
    public async Task A_fragmented_overlay_contributes_every_run_but_the_control_file_only_its_first()
    {
        var rig = new Rig();
        rig.Files.Fragments[PersistentAreaPaths.Overlay(Volume)] = 5;
        rig.Files.Fragments[PersistentAreaPaths.Control(Volume)] = 4;

        ProvisionOutcome outcome = await rig.ProvisionAsync(rig.Request());

        Assert.True(outcome.Success, outcome.Message);
        Assert.Equal(5, outcome.Layout!.Extents.Count(e => e.Kind == LayoutExtentKind.Overlay));
        LayoutExtent control = Assert.Single(outcome.Layout.Extents, e => e.Kind == LayoutExtentKind.Control);
        Assert.Equal(rig.Files.File(PersistentAreaPaths.Control(Volume))!.Extents[0].Length, control.Length);
        Assert.True(control.Length >= NativeLayout.MinControlExtentBytes);
    }

    [Fact]
    public async Task A_control_file_whose_first_run_is_too_small_is_refused()
    {
        var rig = new Rig();
        rig.Files.Fragments[PersistentAreaPaths.Control(Volume)] = 1024; // 1 MiB in 1024 pieces of one cluster each

        ProvisionOutcome outcome = await rig.ProvisionAsync(rig.Request());

        Assert.False(outcome.Success);
        Assert.Equal("provisioning_failed", outcome.Reason);
        Assert.Contains("contiguous", outcome.Message);
        Assert.Empty(rig.Registry.GetValueNames(PersistentAreaProvisioner.LayoutKey));
    }

    [Fact]
    public async Task More_than_1024_extents_are_refused_before_anything_is_published()
    {
        var rig = new Rig();
        rig.Files.Fragments[PersistentAreaPaths.Overlay(Volume)] = 1030;

        ProvisionOutcome outcome = await rig.ProvisionAsync(rig.Request(overlayMb: 4096));

        Assert.False(outcome.Success);
        Assert.Contains("1024", outcome.Message);
        Assert.Empty(rig.Registry.GetValueNames(PersistentAreaProvisioner.LayoutKey));
    }

    [Fact]
    public async Task Insufficient_free_space_is_refused_before_a_file_is_created()
    {
        var rig = new Rig();
        rig.Files.Geometries[Volume] = new VolumeGeometry(Volume, 4096, 512, 10UL << 30, 1UL << 30, "NTFS");

        ProvisionOutcome outcome = await rig.ProvisionAsync(rig.Request(overlayMb: 2048));

        Assert.False(outcome.Success);
        Assert.Equal("insufficient_space", outcome.Reason);
        Assert.DoesNotContain(rig.Files.Calls, c => c.StartsWith("create "));
    }

    [Fact]
    public async Task Only_ntfs_volumes_are_accepted()
    {
        var rig = new Rig();
        rig.Files.Geometries[Volume] = new VolumeGeometry(Volume, 4096, 512, 10UL << 30, 5UL << 30, "FAT32");

        ProvisionOutcome outcome = await rig.ProvisionAsync(rig.Request());

        Assert.Equal("filesystem_not_supported", outcome.Reason);
    }

    [Fact]
    public async Task A_file_that_comes_out_sparse_is_refused()
    {
        var rig = new Rig();
        rig.Files.SparseOnCreate.Add(PersistentAreaPaths.Overlay(Volume));

        ProvisionOutcome outcome = await rig.ProvisionAsync(rig.Request());

        Assert.False(outcome.Success);
        Assert.Equal("provisioning_failed", outcome.Reason);
        Assert.Contains("sparse", outcome.Message);
        Assert.Empty(rig.Registry.GetValueNames(PersistentAreaProvisioner.LayoutKey));
    }

    [Fact]
    public async Task A_file_that_cannot_be_created_fails_the_provisioning_without_publishing_a_layout()
    {
        var rig = new Rig();
        rig.Files.FailCreate.Add(PersistentAreaPaths.Overlay(Volume));

        ProvisionOutcome outcome = await rig.ProvisionAsync(rig.Request());

        Assert.False(outcome.Success);
        Assert.Equal("provisioning_failed", outcome.Reason);
        Assert.Contains("scripted create failure", outcome.Message);
        Assert.Empty(rig.Registry.GetValueNames(PersistentAreaProvisioner.LayoutKey));
    }

    [Fact]
    public async Task A_volume_that_is_frozen_now_cannot_get_new_files_but_may_be_verified()
    {
        var rig = new Rig();
        Assert.True((await rig.ProvisionAsync(rig.Request())).Success);

        // Same plan, volume in use: nothing to create, nothing to publish: fine.
        Assert.True((await rig.ProvisionAsync(rig.Request(inUse: true))).Success);

        // A plan that needs a new file while frozen: refused, with the reason the engine reports.
        ProvisionOutcome space = await rig.ProvisionAsync(rig.Request(inUse: true, spaces: [new PersistentSpaceDefinition { Id = "data", Label = "Data", SizeMb = 128, DriveLetter = "P:" }]));
        Assert.False(space.Success);
        Assert.Equal("persistent_space_requires_thawed", space.Reason);

        ProvisionOutcome resize = await rig.ProvisionAsync(rig.Request(inUse: true, overlayMb: 1024));
        Assert.False(resize.Success);
        Assert.Equal("provisioning_requires_thawed", resize.Reason);
    }

    [Fact]
    public async Task A_persistent_space_is_a_fixed_vhdx_that_is_attached_formatted_and_mounted_and_listed_in_the_layout()
    {
        var rig = new Rig();
        var space = new PersistentSpaceDefinition { Id = "data", Label = "Work data", SizeMb = 128, DriveLetter = "P:" };

        ProvisionOutcome outcome = await rig.ProvisionAsync(rig.Request(spaces: [space]));

        Assert.True(outcome.Success, outcome.Message);
        string path = PersistentAreaPaths.Space(Volume, "data");
        Assert.Contains($"create {path} {128L * 1024 * 1024}", rig.Disks.Calls);
        Assert.Contains("attach " + path, rig.Disks.Calls);
        Assert.Contains("format " + path + " Work data", rig.Disks.Calls);
        Assert.Equal("P:", rig.Disks.Mounts[path].DriveLetter);
        Assert.Contains(outcome.Layout!.Extents, e => e.Kind == LayoutExtentKind.PersistentSpace);
        Assert.True(rig.Files.IsProtected(path));
        PersistentSpaceManifest manifest = rig.Provisioner.ReadManifest(Volume);
        Assert.Equal("data", Assert.Single(manifest.Spaces).Id);
    }

    [Fact]
    public async Task A_space_that_cannot_be_formatted_fails_the_provisioning_and_publishes_no_layout()
    {
        var rig = new Rig { };
        rig.Disks.FormatError = "formatting failed";

        ProvisionOutcome outcome = await rig.ProvisionAsync(rig.Request(spaces: [new PersistentSpaceDefinition { Id = "data", Label = "d", SizeMb = 128, Hidden = true }]));

        Assert.False(outcome.Success);
        Assert.Contains("formatting failed", outcome.Message);
        Assert.Empty(rig.Registry.GetValueNames(PersistentAreaProvisioner.LayoutKey));
    }

    [Fact]
    public async Task A_hidden_space_has_no_access_path()
    {
        var rig = new Rig();

        ProvisionOutcome outcome = await rig.ProvisionAsync(rig.Request(spaces: [new PersistentSpaceDefinition { Id = "vault", Label = "v", SizeMb = 64, Hidden = true }]));

        Assert.True(outcome.Success, outcome.Message);
        MountSpec mount = rig.Disks.Mounts[PersistentAreaPaths.Space(Volume, "vault")];
        Assert.Null(mount.DriveLetter);
        Assert.Null(mount.FolderPath);
    }

    [Fact]
    public async Task A_space_cannot_shrink_or_grow_by_provisioning()
    {
        var rig = new Rig();
        var small = new PersistentSpaceDefinition { Id = "data", Label = "d", SizeMb = 256, Hidden = true };
        Assert.True((await rig.ProvisionAsync(rig.Request(spaces: [small]))).Success);

        ProvisionOutcome bigger = await rig.ProvisionAsync(rig.Request(spaces: [small with { SizeMb = 512 }]));

        Assert.False(bigger.Success);
        Assert.Contains("resizing", bigger.Message);
    }

    [Fact]
    public async Task Verifying_finds_a_file_that_moved_and_a_file_that_vanished()
    {
        var rig = new Rig();
        Assert.True((await rig.ProvisionAsync(rig.Request())).Success);
        Assert.Equal(LayoutVerificationState.Ok, rig.Provisioner.Verify(Volume, Id).State);

        rig.Files.Move(PersistentAreaPaths.Overlay(Volume));
        LayoutVerification moved = rig.Provisioner.Verify(Volume, Id);
        Assert.Equal(LayoutVerificationState.Moved, moved.State);

        rig.Files.Delete(PersistentAreaPaths.Overlay(Volume));
        LayoutVerification gone = rig.Provisioner.Verify(Volume, Id);
        Assert.Equal(LayoutVerificationState.Moved, gone.State);
        Assert.Contains("missing", gone.Message);
    }

    [Fact]
    public async Task Verifying_holds_the_cluster_protection_again_after_a_restart_of_the_engine()
    {
        var rig = new Rig();
        Assert.True((await rig.ProvisionAsync(rig.Request())).Success);
        var restarted = new PersistentAreaProvisioner(rig.Files, rig.Disks, rig.Registry);
        rig.Files.Calls.Clear();

        Assert.True(restarted.Verify(Volume, Id).IsOk);
        Assert.Equal(0, restarted.ProtectedFileCount); // a status read only reads

        LayoutVerification verification = restarted.Verify(Volume, Id, protect: true);

        Assert.True(verification.IsOk);
        Assert.Equal(2, restarted.ProtectedFileCount);
        Assert.Contains(rig.Files.Calls, c => c.StartsWith("protect ") && c.Contains("overlay.bin"));
    }

    [Fact]
    public async Task A_rebuilt_layout_after_a_move_is_published_when_the_volume_is_thawed_and_refused_when_it_is_frozen()
    {
        var rig = new Rig();
        Assert.True((await rig.ProvisionAsync(rig.Request())).Success);
        rig.Files.Move(PersistentAreaPaths.Overlay(Volume));

        ProvisionOutcome frozen = await rig.ProvisionAsync(rig.Request(inUse: true));
        Assert.False(frozen.Success);
        Assert.Equal("layout_moved", frozen.Reason);

        ProvisionOutcome thawed = await rig.ProvisionAsync(rig.Request());
        Assert.True(thawed.Success, thawed.Message);
        Assert.True(thawed.Changed);
        Assert.True(rig.Provisioner.Verify(Volume, Id).IsOk);
    }

    [Fact]
    public async Task The_state_space_is_created_attached_formatted_and_mounted_at_the_persist_folder()
    {
        var rig = new Rig();

        ProvisionOutcome outcome = await rig.ProvisionAsync(rig.Request(overlay: NativeLayout.OverlayRam, overlayMb: 1024, state: @"C:\ProgramData\DMS\Persist"));

        Assert.True(outcome.Success, outcome.Message);
        string state = PersistentAreaPaths.State(Volume);
        Assert.Equal(PersistentAreaPaths.StateSpaceBytes + 4 * 1024 * 1024, rig.Files.File(state)!.Length);
        Assert.Equal(@"C:\ProgramData\DMS\Persist", rig.Disks.Mounts[state].FolderPath);
        Assert.Contains(outcome.Layout!.Extents, e => e.Kind == LayoutExtentKind.StateSpace);
        Assert.True(outcome.Layout.IsSystemVolume);
        Assert.False(outcome.Layout.IsDiskOverlay);
    }
}
