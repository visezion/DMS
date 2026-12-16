using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Core.Reporting;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>
/// A provisioned machine over fakes: the DMSNative layout (baseline version 1, frozen child A), the BCD with the original entry and the three engine
/// entries, control, the host volume with free space, the state junctions. <see cref="BootAsync"/> boots the default entry like the boot manager,
/// starts a fresh provider (a service start) and runs the upkeep that follows it.
/// </summary>
public sealed class VhdxRig
{
    public const string Frozen = "frozen";

    public VhdxWorld World { get; } = new();

    public FakeClock Clock { get; } = new();

    public FakeSystemInfo Info { get; }

    public FakeRegistry Registry { get; } = new();

    public FakeStateDirectoryOps Dirs { get; } = new();

    public FakePlatform Platform { get; } = new();

    public FakeRestartExecutor Restart { get; } = new();

    public VhdxOptions Options { get; } = new() { ReserveMb = 0 }; // the reserve file is tested on its own (HostGuardTests)

    public FakeHostSecurity Security { get; } = new() { Locked = true };

    /// <summary>Replaces the disk service the provider uses (failure injection).</summary>
    public IDifferencingDiskService? DiskOverride { get; set; }

    /// <summary>Replaces the boot configuration store the provider uses (an older engine that does not touch the display order).</summary>
    public IBootConfigurationStore? BcdOverride { get; set; }

    public VhdxProtectionProvider Provider { get; private set; } = null!;

    public string OriginalEntry { get; private set; } = string.Empty;

    public VhdxPaths Paths => new(World.HostRoot);

    public VhdxRig(bool provisioned = true, bool durableState = true)
    {
        Info = new FakeSystemInfo(Clock);
        Info.Volumes["E:"] = new VolumeFacts("E:", true, "NTFS", 500L * 1024 * 1024 * 1024, 200L * 1024 * 1024 * 1024, true);
        Info.BitLocker = new Dictionary<string, string> { ["E:"] = "off" };
        Registry.Set(VhdxOptions.RegistryKey, VhdxOptions.ExpandOnMountValue, 4);
        NewService();
        if (durableState)
        {
            Links().EnsureAsync(Paths.PersistDirectory, CancellationToken.None).GetAwaiter().GetResult();
        }

        if (provisioned)
        {
            Provision();
        }
    }

    private VhdxStateLinks Links() => new(Dirs, @"C:\ProgramData\DMS\Freeze", @"C:\ProgramData\DMS\Agent\state");

    /// <summary>A service start: new objects over the same machine.</summary>
    /// <summary>The running child's System event log (the boot counter); <c>null</c> = not wired.</summary>
    public IBootEventLog? BootEventLog { get; set; }

    public void NewService()
    {
        var manager = new VhdxSessionManager(BcdOverride ?? World.CrashingBcd, DiskOverride ?? World, World, Info, Registry, Platform, Clock, Links(), Options, Security, BootEventLog);
        Provider = new VhdxProtectionProvider(manager, Platform, Info, Restart);
    }

    /// <summary>The state the conversion leaves: base-v1, child A, the original entry plus the three engine entries, control.</summary>
    private void Provision()
    {
        World.AddBaseDisk(World.Version(1));
        World.CreateDifferencing(World.P("child-a.vhdx"), World.Version(1));
        OriginalEntry = World.Bcd.AddLoader("Windows 11", "partition=C:"); // the service OS loader: a physical partition
        string frozen = World.Bcd.AddLoader("DMS Native Protection (frozen)", @"vhd=[E:]\DMSNative\child-a.vhdx");
        string thaw = World.Bcd.AddLoader("DMS Native Protection (thaw)", @"vhd=[E:]\DMSNative\base\base-v1.vhdx");
        string transition = World.Bcd.AddLoader("DMS Native Protection (transition)", @"vhd=[E:]\DMSNative\base\base-v1.vhdx");
        World.Bcd.DefaultId = frozen;
        World.Bcd.DisplayOrder.Clear(); // no boot menu: only the entry that boots next, no timeout
        World.Bcd.DisplayOrder.Add(frozen);
        World.Bcd.Timeout = 0;
        var control = new VhdxControl
        {
            Mode = Frozen,
            Phase = VhdxPhase.Idle,
            ChildAPreparedAt = Clock.UtcNow,
            CurrentVersion = 1,
            FrozenChild = "a",
            EntryFrozen = frozen,
            EntryThaw = thaw,
            EntryTransition = transition,
            EntryOriginal = OriginalEntry,
            KeepVersions = Options.KeepVersions,
        };
        control.Versions.Add(new VhdxVersion { N = 1, File = "base-v1.vhdx", CreatedAt = Clock.UtcNow });
        Assert.Null(new VhdxControlStore(World, Paths).Write(control));
    }

    public VhdxControl Control() => new VhdxControlStore(World, Paths).Load().Value!;

    public void SaveControl(VhdxControl control)
    {
        var store = new VhdxControlStore(World, Paths);
        store.Load();
        Assert.Null(store.Write(control));
    }

    /// <summary>Boots the default entry, starts the service and runs the upkeep. Returns the restart reason the upkeep asked for, if any.</summary>
    public async Task<string?> BootAsync()
    {
        World.Boot();
        NewService();
        await Provider.OnEngineStartAsync(CancellationToken.None);
        Clock.Advance(TimeSpan.FromMinutes(10));
        return await Provider.MaintainAsync(CancellationToken.None);
    }

    /// <summary>Boots, and boots again while the provider asks for a restart (the second refreeze step), at most <paramref name="max"/> times.</summary>
    public async Task<int> BootUntilStableAsync(int max = 6)
    {
        int boots = 0;
        string? reason;
        do
        {
            reason = await BootAsync();
            boots++;
        }
        while (reason is not null && boots < max);
        return boots;
    }

    public static NextSessionRequest FrozenRequest() =>
        new(true, new Dictionary<string, bool> { ["C:"] = true }) { Mode = RequestedMode.Frozen };

    public static NextSessionRequest ThawRequest(int? restarts = null) =>
        new(false, new Dictionary<string, bool> { ["C:"] = false }) { Mode = restarts is null ? RequestedMode.Thawed : RequestedMode.ThawedRestarts, ThawRestarts = restarts };

    public Task<ProviderOpResult> ConfigureAsync(NextSessionRequest request) => Provider.ConfigureNextSessionAsync(request, CancellationToken.None);

    public Task<ProviderState> ReadAsync() => Provider.ReadStateAsync(["C:"], CancellationToken.None);

    public string RunningName => Path.GetFileName(World.Running!);

    public HashSet<string> VisibleNow() => World.Visible(World.Running!);

    /// <summary>Marks the number of counted steps so a crash can be placed relative to "now".</summary>
    public void CrashAfter(int steps) => World.CrashAt = World.Ops + steps;
}

public sealed class VhdxProviderTests
{
    // ------------------------------------------------------------------ frozen sessions

    [Fact]
    public async Task A_frozen_session_recreates_the_other_child_first_thing_and_points_the_frozen_entry_at_it()
    {
        var rig = new VhdxRig();
        string? reason = await rig.BootAsync();

        Assert.Null(reason);
        Assert.Equal("child-a.vhdx", rig.RunningName);
        VhdxControl control = rig.Control();
        Assert.Equal("b", control.FrozenChild);
        Assert.True(rig.World.Exists(rig.World.P("child-b.vhdx")));
        Assert.Equal(rig.World.Version(1), rig.World.ParentOf(rig.World.P("child-b.vhdx")));
        BootStoreSnapshot bcd = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Equal(control.EntryFrozen, bcd.Manager.DefaultId);
        Assert.Equal("child-b.vhdx", Path.GetFileName(bcd.Find(control.EntryFrozen!)!.OsDeviceVhd!.Path));
        Assert.Equal(0, rig.World.RunningTouches);
    }

    [Fact]
    public async Task Every_boot_is_clean_and_the_children_alternate()
    {
        var rig = new VhdxRig();
        var running = new List<string>();
        for (int i = 0; i < 5; i++)
        {
            await rig.BootAsync();
            running.Add(rig.RunningName);
            Assert.DoesNotContain("session-mark", rig.VisibleNow()); // nothing of an earlier session survives
            rig.World.Write("session-mark");
        }

        Assert.Equal(new[] { "child-a.vhdx", "child-b.vhdx", "child-a.vhdx", "child-b.vhdx", "child-a.vhdx" }, running.ToArray());
        Assert.Equal(0, rig.World.RunningTouches);
    }

    [Fact]
    public async Task A_service_restart_in_the_middle_of_a_session_does_not_recreate_anything()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        int opsBefore = rig.World.Ops;

        rig.NewService();
        await rig.Provider.OnEngineStartAsync(CancellationToken.None);

        Assert.Equal(opsBefore, rig.World.Ops); // the prepared other child is kept
        Assert.Equal(0, rig.World.RunningTouches);
    }

    [Fact]
    public async Task Power_loss_at_every_step_of_the_frozen_rotation_still_boots_a_clean_child()
    {
        int steps;
        {
            var probe = new VhdxRig();
            int before = probe.World.Ops;
            await probe.BootAsync();
            steps = probe.World.Ops - before;
        }

        Assert.True(steps >= 3);
        for (int crash = 1; crash <= steps; crash++)
        {
            var rig = new VhdxRig();
            rig.World.Boot();
            rig.World.Write("dirty-before");
            rig.NewService();
            rig.CrashAfter(crash);
            try
            {
                await rig.Provider.OnEngineStartAsync(CancellationToken.None);
                rig.Clock.Advance(TimeSpan.FromMinutes(10));
                await rig.Provider.MaintainAsync(CancellationToken.None);
            }
            catch (PowerLossException)
            {
                // power lost somewhere in the start or the upkeep
            }

            rig.World.CrashAt = null;

            // Power is back: whatever the default entry says boots (the window before the rotation may boot the same child once more) ...
            string? reason = await rig.BootAsync();
            Assert.Null(reason);
            VhdxControl control = rig.Control();
            Assert.True(rig.World.Exists(rig.Paths.Child(control.FrozenChild[0])), $"crash {crash}: the next child exists");

            // ... and the session after that is clean.
            await rig.BootAsync();
            Assert.DoesNotContain("dirty-before", rig.VisibleNow());
            Assert.Equal(0, rig.World.RunningTouches);
        }
    }

    [Fact]
    public async Task A_rotation_that_fails_is_reported_and_leaves_the_boot_target_untouched()
    {
        var rig = new VhdxRig();
        rig.World.Boot();
        rig.World.Write("keep");
        rig.NewService();
        // The disk service refuses (no space): the entry still points at the running child, which is reported, never silently fine.
        rig.Info.Volumes["E:"] = new VolumeFacts("E:", true, "NTFS", 500L << 30, 1L << 30, true);
        var failing = new FailingDisks(rig.World);
        var manager = new VhdxSessionManager(rig.World.CrashingBcd, failing, rig.World, rig.Info, rig.Registry, rig.Platform, rig.Clock, null, rig.Options);
        await new VhdxProtectionProvider(manager, rig.Platform, rig.Info, rig.Restart).OnEngineStartAsync(CancellationToken.None);

        ProviderState state = await rig.ReadAsync();
        Assert.Contains(state.Problems, p => p.Code == ErrorCodes.ChildRotationFailed && p.Critical);
        Assert.Contains("no space", rig.Control().LastRotationError);
        Assert.Equal(0, rig.World.RunningTouches);
    }

    private sealed class FailingDisks : IDifferencingDiskService
    {
        private readonly VhdxWorld _inner;

        public FailingDisks(VhdxWorld inner) => _inner = inner;

        public string? CreateDifferencing(string childPath, string parentPath) => "no space left on the host volume";

        public VirtualDiskParentInfo GetParentInfo(string path) => _inner.GetParentInfo(path);

        public VirtualDiskIdentifiers GetIdentifiers(string path) => _inner.GetIdentifiers(path);
    }

    // ------------------------------------------------------------------ thaw

    [Fact]
    public async Task Thaw_creates_T_as_a_child_of_the_current_version_and_boots_it()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        ProviderOpResult result = await rig.ConfigureAsync(VhdxRig.ThawRequest());

        Assert.True(result.Success, result.Message);
        VhdxControl control = rig.Control();
        Assert.Equal(VhdxPhase.ThawPending, control.Phase);
        Assert.Equal("thawed", control.Mode);
        Assert.Equal(rig.World.Version(1), rig.World.ParentOf(rig.World.Version(2)));
        ProviderState before = await rig.ReadAsync();
        Assert.True(before.FilterCurrent);
        Assert.False(before.FilterNext); // the next session is thawed: a restart is required
        Assert.True(Core.Providers.ProviderStateAnalysis.RestartRequired(before));

        await rig.BootAsync();
        Assert.Equal("v2.vhdx", rig.RunningName);
        Assert.Equal(VhdxPhase.Thawed, rig.Control().Phase);
        ProviderState thawed = await rig.ReadAsync();
        Assert.False(thawed.FilterCurrent);
        Assert.False(thawed.FilterNext);
        Assert.Equal("thawed", thawed.Boot!.Session);
        Assert.Equal(0, rig.World.RunningTouches);
    }

    [Fact]
    public async Task T_is_kept_across_thawed_restarts_and_the_countdown_is_the_engines()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest(restarts: 2))).Success);
        Assert.Equal(2, rig.Control().ThawRestarts);

        await rig.BootAsync();
        rig.World.Write("installed-app");

        // The engine counts the restarts down and repeats the request with the new count; the thaw child stays.
        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest(restarts: 1))).Success);
        await rig.BootAsync();
        Assert.Equal("v2.vhdx", rig.RunningName);
        Assert.Contains("installed-app", rig.VisibleNow());
        Assert.Equal(1, rig.Control().ThawRestarts);
        Assert.Equal(0, rig.World.RunningTouches);
    }

    [Fact]
    public async Task A_thaw_requested_twice_before_it_boots_reuses_the_untouched_T()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        int creates = rig.World.Creates;
        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest())).Success);

        Assert.Equal(creates, rig.World.Creates); // T is not recreated: it was never booted, nothing is in it
    }

    [Fact]
    public async Task A_pending_thaw_is_cancelled_by_a_frozen_request_and_T_is_deleted_at_the_next_frozen_start()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        await rig.ConfigureAsync(VhdxRig.ThawRequest());

        Assert.True((await rig.ConfigureAsync(VhdxRig.FrozenRequest())).Success);
        VhdxControl control = rig.Control();
        Assert.Equal(VhdxPhase.Idle, control.Phase);
        Assert.NotNull(control.ThawVersion); // names the file deleted at the next frozen start
        BootStoreSnapshot bcd = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Equal(control.EntryFrozen, bcd.Manager.DefaultId);

        await rig.BootAsync();
        Assert.False(rig.World.Exists(rig.World.Version(2)));
        Assert.Equal(0, rig.World.RunningTouches);
    }

    // ------------------------------------------------------------------ refreeze

    private static async Task<VhdxRig> ThawedRigAsync()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        rig.World.Write("frozen-session-change");
        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest())).Success);
        await rig.BootAsync();
        rig.World.Write("maintenance-change");
        return rig;
    }

    [Fact]
    public async Task Refreeze_runs_in_two_steps_and_promotes_the_thaw_child_to_the_next_version()
    {
        VhdxRig rig = await ThawedRigAsync();

        ProviderOpResult step1 = await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        Assert.True(step1.Success, step1.Message);
        VhdxControl pending = rig.Control();
        Assert.Equal(VhdxPhase.RefreezePending, pending.Phase);
        Assert.Equal(rig.World.Version(1), rig.World.ParentOf(rig.World.P("transition.vhdx")));
        Assert.True((await rig.ReadAsync()).FilterNext); // the next boot (R) is disposable

        string? reason = await rig.BootAsync(); // R: step 2 runs at start
        Assert.Equal("transition.vhdx", rig.RunningName);
        Assert.NotNull(reason);              // one more restart, into the new frozen child
        VhdxControl done = rig.Control();
        Assert.Equal(2, done.CurrentVersion);
        Assert.Equal(VhdxPhase.Idle, done.Phase);
        Assert.Equal(0, rig.World.ChainMoves); // promotion is a control change only
        Assert.True(rig.World.Exists(rig.World.Version(2)));
        Assert.Equal(rig.World.Version(2), rig.World.ParentOf(rig.World.P("child-a.vhdx")));
        Assert.Equal(rig.World.Version(1), rig.World.ParentOf(rig.World.Version(2)));

        string? last = await rig.BootAsync();
        Assert.Null(last);
        Assert.Equal("child-a.vhdx", rig.RunningName);
        Assert.Contains("maintenance-change", rig.VisibleNow());           // the thaw is part of the baseline now
        Assert.DoesNotContain("frozen-session-change", rig.VisibleNow());  // a frozen session's changes never are
        Assert.False(rig.World.Exists(rig.World.P("transition.vhdx")));   // R is gone
        Assert.Equal(0, rig.World.RunningTouches);

        ProviderState state = await rig.ReadAsync();
        Assert.True(state.FilterCurrent);
        Assert.True(state.FilterNext);
        Assert.Equal(2, state.Boot!.Baseline!.Version);
        Assert.Equal(2, state.Boot.ChainDepth);
    }

    [Fact]
    public async Task Power_loss_at_every_step_of_a_refreeze_never_loses_the_thaw_and_always_ends_frozen()
    {
        int steps;
        {
            VhdxRig probe = await ThawedRigAsync();
            int before = probe.World.Ops;
            Assert.True((await probe.ConfigureAsync(VhdxRig.FrozenRequest())).Success);
            await probe.BootUntilStableAsync();
            steps = probe.World.Ops - before;
        }

        Assert.True(steps >= 10, $"only {steps} steps");
        for (int crash = 1; crash <= steps + 1; crash++)
        {
            VhdxRig rig = await ThawedRigAsync();
            rig.CrashAfter(crash);
            try
            {
                await rig.ConfigureAsync(VhdxRig.FrozenRequest());
                // the crash may also fall in a later boot of the loop below
                await rig.BootUntilStableAsync();
            }
            catch (PowerLossException)
            {
                // power is back: the machine boots, the engine (which still wants frozen) asks again, and the loop runs to the end
            }

            rig.World.CrashAt = null;
            string? reason = await RecoverAsync(rig);
            Assert.Null(reason);
            Assert.Contains("child-", rig.RunningName);
            Assert.Contains("maintenance-change", rig.VisibleNow());
            Assert.DoesNotContain("frozen-session-change", rig.VisibleNow());
            VhdxControl control = rig.Control();
            Assert.Equal(VhdxPhase.Idle, control.Phase);
            Assert.Equal(2, control.CurrentVersion);
            Assert.True(rig.World.Exists(rig.World.Version(2)), $"crash {crash}: the promoted version exists");
            Assert.Equal(0, rig.World.ChainMoves);
            Assert.Equal(0, rig.World.RunningTouches);
        }
    }

    /// <summary>After a power loss: boot, let the engine ask for frozen again when the session is thawed, then follow the restarts to the end.</summary>
    private static async Task<string?> RecoverAsync(VhdxRig rig)
    {
        string? reason = null;
        for (int i = 0; i < 8; i++)
        {
            reason = await rig.BootAsync();
            if (rig.RunningName == "v2.vhdx")
            {
                // the engine's desired mode is frozen: it repeats the request (drift correction); the restart is then done by the user or the engine
                await rig.ConfigureAsync(VhdxRig.FrozenRequest());
                continue;
            }

            if (reason is null)
            {
                return null;
            }
        }

        return reason;
    }

    [Fact]
    public async Task A_refreeze_that_could_not_create_the_new_child_is_retried_by_the_upkeep()
    {
        VhdxRig rig = await ThawedRigAsync();
        await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        rig.World.Boot(); // R
        rig.Options.MaintainInterval = TimeSpan.Zero;
        var flaky = new FlakyDisks(rig.World) { FailCreates = 1 };
        rig.DiskOverride = flaky;
        rig.NewService();

        await rig.Provider.OnEngineStartAsync(CancellationToken.None); // step 2: T is promoted, the new frozen child cannot be created
        VhdxControl stuck = rig.Control();
        Assert.Equal(2, stuck.CurrentVersion);
        Assert.Equal(VhdxPhase.RefreezePending, stuck.Phase);
        Assert.NotNull(stuck.LastRotationError);
        Assert.False(rig.World.Exists(rig.World.P("child-a.vhdx")));

        string? reason = await rig.Provider.MaintainAsync(CancellationToken.None); // the upkeep retries
        Assert.NotNull(reason);
        Assert.Equal(VhdxPhase.Idle, rig.Control().Phase);
        Assert.Null(rig.Control().LastRotationError);
        Assert.Equal(2, rig.Control().Versions.Count);
        await rig.BootUntilStableAsync();
        Assert.Contains("maintenance-change", rig.VisibleNow());
    }

    private sealed class FlakyDisks : IDifferencingDiskService
    {
        private readonly VhdxWorld _inner;

        public FlakyDisks(VhdxWorld inner) => _inner = inner;

        public int FailCreates { get; set; }

        public string? CreateDifferencing(string childPath, string parentPath)
        {
            if (FailCreates > 0)
            {
                FailCreates--;
                return "the disk could not be created (scripted)";
            }

            return _inner.CreateDifferencing(childPath, parentPath);
        }

        public VirtualDiskParentInfo GetParentInfo(string path) => _inner.GetParentInfo(path);

        public VirtualDiskIdentifiers GetIdentifiers(string path) => _inner.GetIdentifiers(path);
    }

    [Fact]
    public async Task A_thaw_request_during_the_transition_session_is_refused()
    {
        VhdxRig rig = await ThawedRigAsync();
        await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        rig.World.Boot();
        rig.NewService();

        ProviderOpResult result = await rig.ConfigureAsync(VhdxRig.ThawRequest());
        Assert.False(result.Success);
        Assert.Equal("refreeze_in_progress", result.Details!["reason"]);
        Assert.True((await rig.ConfigureAsync(VhdxRig.FrozenRequest())).Success); // frozen is already in progress
    }

    [Fact]
    public async Task A_refreeze_request_can_be_taken_back_by_a_thaw_request_before_the_restart()
    {
        VhdxRig rig = await ThawedRigAsync();
        await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest())).Success);

        VhdxControl control = rig.Control();
        Assert.Equal(VhdxPhase.Thawed, control.Phase);
        BootStoreSnapshot bcd = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Equal(control.EntryThaw, bcd.Manager.DefaultId);
        await rig.BootAsync();
        Assert.Equal("v2.vhdx", rig.RunningName);
        Assert.Contains("maintenance-change", rig.VisibleNow());
    }

    // ------------------------------------------------------------------ discard and rollback

    [Fact]
    public async Task Discard_from_the_thawed_session_goes_back_to_frozen_children_and_forgets_the_thaw()
    {
        VhdxRig rig = await ThawedRigAsync();

        ProviderOpResult result = await rig.Provider.DiscardThawAsync(CancellationToken.None);
        Assert.True(result.Success, result.Message);
        VhdxControl control = rig.Control();
        Assert.Equal(VhdxPhase.Idle, control.Phase);
        Assert.Equal(1, control.CurrentVersion);

        await rig.BootAsync();
        Assert.Equal("child-a.vhdx", rig.RunningName);
        Assert.DoesNotContain("maintenance-change", rig.VisibleNow());
        Assert.False(rig.World.Exists(rig.World.Version(2)));
        Assert.Equal(0, rig.World.RunningTouches);
    }

    [Fact]
    public async Task Discard_is_refused_from_the_transition_session()
    {
        VhdxRig rig = await ThawedRigAsync();
        await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        rig.World.Boot();
        rig.NewService();

        Assert.False((await rig.Provider.DiscardThawAsync(CancellationToken.None)).Success);
    }

    private static async Task<VhdxRig> TwoVersionsAsync(int keep = 2)
    {
        var rig = new VhdxRig();
        rig.Options.KeepVersions = keep;
        await rig.BootAsync();
        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        await rig.BootAsync();
        rig.World.Write("v2-change");
        await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        await rig.BootUntilStableAsync();
        Assert.Equal(2, rig.Control().CurrentVersion);
        return rig;
    }

    [Fact]
    public async Task Baseline_rollback_creates_a_child_of_the_older_version_and_boots_it()
    {
        VhdxRig rig = await TwoVersionsAsync();
        Assert.Contains("v2-change", rig.VisibleNow());

        ProviderOpResult result = await rig.Provider.RollbackBaselineAsync(1, CancellationToken.None);
        Assert.True(result.Success, result.Message);
        Assert.Equal(1, rig.Control().CurrentVersion);

        await rig.BootAsync();
        Assert.DoesNotContain("v2-change", rig.VisibleNow());
        Assert.Equal(rig.World.Version(1), rig.World.ParentOf(rig.World.Running!));
        Assert.Equal(0, rig.World.RunningTouches);
        Assert.Equal(1, (await rig.ReadAsync()).Boot!.Baseline!.Version);
    }

    [Fact]
    public async Task Baseline_rollback_refuses_the_current_version_unknown_versions_and_a_thawed_session()
    {
        VhdxRig rig = await TwoVersionsAsync();
        Assert.False((await rig.Provider.RollbackBaselineAsync(2, CancellationToken.None)).Success);
        Assert.False((await rig.Provider.RollbackBaselineAsync(9, CancellationToken.None)).Success);
        Assert.Equal(new[] { 1 }, VhdxSessionManager.RollbackTargets(rig.Control()).ToArray());

        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        await rig.BootAsync();
        ProviderOpResult wrong = await rig.Provider.RollbackBaselineAsync(1, CancellationToken.None);
        Assert.False(wrong.Success);
        Assert.Equal("wrong_session", wrong.Details!["reason"]);
    }

    [Fact]
    public async Task After_a_rollback_the_next_promotion_gets_a_new_number_and_abandoned_versions_are_pruned_by_keep_versions()
    {
        VhdxRig rig = await TwoVersionsAsync(keep: 2);
        Assert.True((await rig.Provider.RollbackBaselineAsync(1, CancellationToken.None)).Success);
        rig.Options.KeepVersions = 1; // the policy is tightened afterwards
        await rig.BootAsync();
        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        await rig.BootAsync();
        rig.World.Write("v3-change");
        await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        await rig.BootUntilStableAsync();

        VhdxControl control = rig.Control();
        Assert.Equal(3, control.CurrentVersion);
        Assert.Equal(1, control.Find(3)!.Parent);
        Assert.False(rig.World.Exists(rig.World.Version(2)), "the abandoned branch is pruned with keep_versions = 1");
        Assert.True(rig.World.Exists(rig.World.Version(1)), "an ancestor is never pruned");
        Assert.Equal(0, rig.World.RunningTouches);
    }

    [Fact]
    public async Task With_keep_versions_two_the_abandoned_version_is_kept_as_a_rollback_target()
    {
        VhdxRig rig = await TwoVersionsAsync(keep: 2);
        await rig.Provider.RollbackBaselineAsync(1, CancellationToken.None);
        await rig.BootAsync();
        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        await rig.BootAsync();
        await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        await rig.BootUntilStableAsync();

        Assert.True(rig.World.Exists(rig.World.Version(2)));
        Assert.Contains(2, VhdxSessionManager.RollbackTargets(rig.Control()));
    }

    // ------------------------------------------------------------------ tamper and integrity

    [Fact]
    public async Task A_changed_default_entry_is_restored_and_reported()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        VhdxControl control = rig.Control();
        await rig.World.Bcd.SetDefaultAsync(rig.OriginalEntry, CancellationToken.None); // somebody boots the baseline directly

        ProviderState before = await rig.ReadAsync();
        Assert.Contains(before.Problems, p => p.Code == ErrorCodes.BootConfigurationTampered && p.Critical);
        Assert.False(before.Boot!.BootEntries.Consistent);

        rig.Clock.Advance(TimeSpan.FromMinutes(5));
        await rig.Provider.MaintainAsync(CancellationToken.None);
        BootStoreSnapshot bcd = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Equal(control.EntryFrozen, bcd.Manager.DefaultId);
        ProviderState after = await rig.ReadAsync();
        Assert.Contains(after.Problems, p => p.Code == ErrorCodes.BootConfigurationTampered && !p.Critical); // restored: a warning
        Assert.True(after.Boot!.BootEntries.Consistent);
    }

    [Fact]
    public async Task A_frozen_entry_pointed_at_the_baseline_and_a_foreign_bootsequence_are_restored()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        VhdxControl control = rig.Control();
        await rig.World.Bcd.SetVhdDeviceAsync(control.EntryFrozen!, new VhdReference("E:", @"\DMSNative\base\base-v1.vhdx"), CancellationToken.None);
        string foreign = rig.World.Bcd.AddLoader("Foreign OS", "partition=D:");
        await rig.World.Bcd.SetBootSequenceAsync([foreign], CancellationToken.None);

        rig.Clock.Advance(TimeSpan.FromMinutes(5));
        await rig.Provider.MaintainAsync(CancellationToken.None);

        BootStoreSnapshot bcd = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Equal($"child-{control.FrozenChild}.vhdx", Path.GetFileName(bcd.Find(control.EntryFrozen!)!.OsDeviceVhd!.Path));
        Assert.Empty(bcd.Manager.BootSequence);
    }

    [Fact]
    public async Task A_different_drive_letter_for_the_same_file_is_not_tampering()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        VhdxControl control = rig.Control();
        await rig.World.Bcd.SetVhdDeviceAsync(control.EntryFrozen!, new VhdReference("C:", $@"\DMSNative\child-{control.FrozenChild}.vhdx"), CancellationToken.None);

        ProviderState state = await rig.ReadAsync();
        Assert.True(state.Boot!.BootEntries.Consistent);
        Assert.DoesNotContain(state.Problems, p => p.Code == ErrorCodes.BootConfigurationTampered);
    }

    [Fact]
    public async Task The_upkeep_never_points_an_entry_at_a_file_that_does_not_exist()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        VhdxControl control = rig.Control();
        rig.World.DeleteFile(rig.Paths.Child(control.FrozenChild[0])); // the prepared child vanished
        await rig.World.Bcd.SetDefaultAsync(rig.OriginalEntry, CancellationToken.None);
        rig.World.CrashAt = null;

        rig.Clock.Advance(TimeSpan.FromMinutes(5));
        await rig.Provider.MaintainAsync(CancellationToken.None);

        BootStoreSnapshot bcd = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Equal(rig.OriginalEntry, bcd.Manager.DefaultId); // left alone rather than bricked
        ProviderState state = await rig.ReadAsync();
        Assert.Contains(state.Problems, p => p.Code == ErrorCodes.BootConfigurationTampered && p.Critical);
    }

    [Fact]
    public async Task A_baseline_file_that_changed_after_it_was_sealed_is_reported()
    {
        var rig = new VhdxRig();
        await rig.BootAsync(); // the upkeep seals version 1 (the baseline is closed in a frozen session)
        Assert.NotNull(rig.Control().Current!.Identifier);
        Assert.True((await rig.ReadAsync()).Boot!.Integrity.BaselineUnchangedSinceFreeze);

        rig.World.TouchOffline(rig.World.Version(1), 999_999);
        ProviderState state = await rig.ReadAsync();
        Assert.Contains(state.Problems, p => p.Code == ErrorCodes.BaselineIntegrityFailed && p.Critical);
        Assert.False(state.Boot!.Integrity.BaselineUnchangedSinceFreeze);
    }

    [Fact]
    public async Task A_missing_baseline_version_is_reported()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        // an unreferenced older version disappears
        rig.World.AddBaseDisk(rig.World.Version(5));
        VhdxControl control = rig.Control();
        control.Versions.Add(new VhdxVersion { N = 5, File = "v5.vhdx", Parent = 1, CreatedAt = rig.Clock.UtcNow });
        rig.SaveControl(control);
        rig.World.DeleteFile(rig.World.Version(5));

        ProviderState state = await rig.ReadAsync();
        Assert.Contains(state.Problems, p => p.Code == ErrorCodes.BaselineIntegrityFailed && p.Message.Contains("missing"));
    }

    // ------------------------------------------------------------------ exhaustion

    [Fact]
    public async Task A_host_volume_below_the_critical_level_is_an_error_and_a_frozen_session_asks_for_a_restart()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        rig.Info.Volumes["E:"] = new VolumeFacts("E:", true, "NTFS", 500L << 30, 5L << 30, true);

        string? reason = await rig.Provider.MaintainAsync(CancellationToken.None);
        Assert.Contains("critically low", reason);
        ProviderState state = await rig.ReadAsync();
        Assert.Contains(state.Problems, p => p.Code == ErrorCodes.HostVolumeLowSpace && p.Critical);
        Assert.Equal(OverlayStatus.Critical, OverlayAnalysis_Status(state));

        ProviderOpResult restart = await rig.Provider.SafeRestartAsync(CancellationToken.None);
        Assert.True(restart.Success);
        Assert.Equal(0, rig.Restart.Scheduled.Single().Delay);
    }

    private static OverlayStatus OverlayAnalysis_Status(ProviderState state) => Core.Engine.OverlayAnalysis.Status(state.Overlay);

    [Fact]
    public async Task Low_space_is_a_warning_between_the_thresholds_and_no_restart_is_asked_in_a_thawed_session()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        rig.Info.Volumes["E:"] = new VolumeFacts("E:", true, "NTFS", 500L << 30, 15L << 30, true);
        ProviderState warning = await rig.ReadAsync();
        Assert.Contains(warning.Problems, p => p.Code == ErrorCodes.HostVolumeLowSpace && !p.Critical);
        Assert.Null(await rig.Provider.MaintainAsync(CancellationToken.None));

        rig.Info.Volumes["E:"] = new VolumeFacts("E:", true, "NTFS", 500L << 30, 200L << 30, true);
        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        await rig.BootAsync();
        rig.Info.Volumes["E:"] = new VolumeFacts("E:", true, "NTFS", 500L << 30, 5L << 30, true);
        Assert.Null(await rig.Provider.MaintainAsync(CancellationToken.None)); // a restart would not discard a thaw
    }

    [Fact]
    public async Task No_child_is_created_when_the_host_volume_is_below_the_critical_level()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        rig.Info.Volumes["E:"] = new VolumeFacts("E:", true, "NTFS", 500L << 30, 2L << 30, true);

        ProviderOpResult result = await rig.ConfigureAsync(VhdxRig.ThawRequest());
        Assert.False(result.Success);
        Assert.Equal("host_space", result.Details!["reason"]);
        Assert.False(rig.World.Exists(rig.World.Version(2)));
    }

    // ------------------------------------------------------------------ readiness

    [Fact]
    public async Task Windows_not_running_from_the_layout_is_refused_and_reported()
    {
        var rig = new VhdxRig();
        rig.World.Running = null; // a physical install
        rig.NewService();

        ProviderCapability capability = await rig.Provider.DetectAsync(CancellationToken.None);
        Assert.False(capability.Available);
        Assert.Equal(ProviderReason.BootEnvironmentNotReady, capability.Reason);

        ProviderOpResult result = await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        Assert.False(result.Success);
        Assert.Equal(ErrorCodes.ProviderUnavailable, result.ErrorCode);
        Assert.Equal("native_boot_not_active", result.Details!["reason"]);
        ProviderState state = await rig.ReadAsync();
        Assert.Contains(state.Problems, p => p.Code == ErrorCodes.NativeBootNotActive);
        Assert.False(state.FilterCurrent);
    }

    [Fact]
    public async Task Detect_is_available_in_a_native_boot_session_and_names_the_provider()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        ProviderCapability capability = await rig.Provider.DetectAsync(CancellationToken.None);

        Assert.True(capability.Available);
        Assert.Equal("DMS Native Protection Provider", capability.Details["display_name"]);
        Assert.Equal("experimental", capability.Details["stability"]);
        Assert.Equal(false, capability.Details["bitlocker_compatible"]);
        Assert.True(capability.Features.HasFlag(ProviderFeatures.VolumeProtection));
        Assert.False(((IProtectionProvider)rig.Provider).SupportsExclusions);
        Assert.Null(ProviderCatalog.Find("vhdx")!.AutoOrder); // never in auto
    }

    [Fact]
    public async Task Home_edition_and_unreadable_boot_facts_make_the_provider_unavailable()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        rig.Info.Facts = rig.Info.Facts with { EditionId = "Core" };
        Assert.Equal(ProviderReason.EditionUnsupported, (await rig.Provider.DetectAsync(CancellationToken.None)).Reason);

        rig.Info.Facts = rig.Info.Facts with { EditionId = "Professional" };
        rig.World.BootFactsUnreadable = true;
        Assert.Equal(ProviderReason.ProbeFailed, (await rig.Provider.DetectAsync(CancellationToken.None)).Reason);
        Assert.Equal(ProbeOutcome.Failed, (await rig.ReadAsync()).Outcome);
    }

    public static IEnumerable<object[]> Refusals()
    {
        yield return ["expand_on_mount", (Action<VhdxRig>)(r => r.Registry.Set(VhdxOptions.RegistryKey, VhdxOptions.ExpandOnMountValue, 0))];
        yield return ["hibernation", (Action<VhdxRig>)(r => r.Info.Facts = r.Info.Facts with { HibernationEnabled = true })];
        yield return ["bitlocker_host", (Action<VhdxRig>)(r => r.Info.BitLocker = new Dictionary<string, string> { ["E:"] = "on" })];
        yield return ["host_space", (Action<VhdxRig>)(r => r.Info.Volumes["E:"] = new VolumeFacts("E:", true, "NTFS", 500L << 30, 1L << 30, true))];
        yield return ["edition", (Action<VhdxRig>)(r => r.Info.Facts = r.Info.Facts with { EditionId = "CoreSingleLanguage" })];
    }

    [Theory]
    [MemberData(nameof(Refusals))]
    public async Task Freezing_is_refused_in_a_frozen_session_when_a_readiness_check_fails(string check, Action<VhdxRig> break_)
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        break_(rig);

        ProviderOpResult preflight = await rig.Provider.PreflightProtectionAsync(["C:"], CancellationToken.None);
        ProviderOpResult configure = await rig.ConfigureAsync(VhdxRig.FrozenRequest());

        Assert.False(preflight.Success);
        Assert.False(configure.Success);
        Assert.Equal(check, configure.Details!["reason"]);
        Assert.Contains(check, (string[])configure.Details["failed_checks"]!);
        ProviderState state = await rig.ReadAsync();
        Assert.False(state.Boot!.Readiness.Single(c => c.Id == check).Ok);
    }

    [Fact]
    public async Task State_directories_that_are_not_junctions_into_the_host_volume_block_freezing_in_a_frozen_session()
    {
        var rig = new VhdxRig(durableState: false);
        await rig.BootAsync();

        ProviderOpResult result = await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        Assert.False(result.Success);
        Assert.Equal("state_durable", result.Details!["reason"]);
        Assert.Empty((await rig.ReadAsync()).DurablePathsCurrent);
    }

    [Fact]
    public async Task A_thawed_session_prepares_ExpandOnMount_and_the_state_junctions_and_then_freezes()
    {
        var rig = new VhdxRig(durableState: false);
        rig.Registry.Set(VhdxOptions.RegistryKey, VhdxOptions.ExpandOnMountValue, 0);
        await rig.BootAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest())).Success);
        await rig.BootAsync(); // T

        Assert.True((await rig.Provider.PreflightProtectionAsync(["C:"], CancellationToken.None)).Success); // preparable items do not block here
        ProviderOpResult freeze = await rig.ConfigureAsync(VhdxRig.FrozenRequest());

        Assert.True(freeze.Success, freeze.Message);
        Assert.Equal(4, rig.Registry.GetDword(VhdxOptions.RegistryKey, VhdxOptions.ExpandOnMountValue));
        Assert.Contains(freeze.Steps, s => s.Name == "expand_on_mount" && s.Ok);
        ProviderState state = await rig.ReadAsync();
        Assert.Equal(5, state.DurablePathsCurrent.Count);
        Assert.True(rig.Provider.CanPersistEngineData(@"C:\ProgramData\DMS\Freeze\state"));
        Assert.False(rig.Provider.CanPersistEngineData(@"C:\Windows"));
    }

    [Fact]
    public async Task The_report_names_the_state_directories_the_provider_keeps_durable_including_the_agent_state()
    {
        var rig = new VhdxRig(durableState: false);
        rig.Registry.Set(VhdxOptions.RegistryKey, VhdxOptions.ExpandOnMountValue, 0);
        await rig.BootAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest())).Success);
        await rig.BootAsync(); // T
        Assert.True((await rig.ConfigureAsync(VhdxRig.FrozenRequest())).Success);
        ProviderState state = await rig.ReadAsync();
        ProviderCapability capability = await rig.Provider.DetectAsync(CancellationToken.None);

        ProtectionReport report = ReportBuilder.Build(new ReportInputs
        {
            Now = DateTimeOffset.UnixEpoch,
            Source = ReportSource.Engine,
            Engine = new EngineInfo(),
            Capabilities = [capability],
            ActiveCapability = capability,
            ProviderState = state,
        });

        Assert.Empty(report.Exclusions.FilesCurrent!);
        Assert.Equal(5, report.Exclusions.DurablePathsCurrent!.Count);
        Assert.Contains(report.Exclusions.DurablePathsCurrent, p => string.Equals(p, @"C:\ProgramData\DMS\Agent\state", StringComparison.OrdinalIgnoreCase));
        Assert.Contains("\"durable_paths_current\":[", FreezeJson.Serialize(report.Exclusions).Replace(" ", string.Empty));
    }

    [Fact]
    public async Task Only_the_system_volume_can_be_protected()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();

        ProviderOpResult result = await rig.ConfigureAsync(new NextSessionRequest(true, new Dictionary<string, bool> { ["C:"] = true, ["D:"] = true }));
        Assert.False(result.Success);
        Assert.Equal(ErrorCodes.InvalidRequest, result.ErrorCode);
        Assert.False((await rig.Provider.PreflightProtectionAsync(["D:"], CancellationToken.None)).Success);
    }

    // ------------------------------------------------------------------ baseline session and control

    [Fact]
    public async Task Booted_from_the_baseline_the_provider_only_reports_it_writes_no_control_and_touches_no_bcd()
    {
        var rig = new VhdxRig(provisioned: false);
        rig.World.AddBaseDisk(rig.World.Version(1));
        rig.World.Bcd.AddLoader("Windows 11", @"vhd=[E:]\DMSNative\base\base-v1.vhdx");
        rig.World.Boot();
        rig.Registry.Set(VhdxOptions.RegistryKey, VhdxOptions.ExpandOnMountValue, 0);
        rig.NewService();
        int ops = rig.World.Ops;

        await rig.Provider.OnEngineStartAsync(CancellationToken.None);
        Assert.Equal(VhdxControlStatus.Empty, new VhdxControlStore(rig.World, rig.Paths).Load().Status); // control is the provisioning's, never created from the baseline

        ProviderOpResult freeze = await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        Assert.False(freeze.Success);
        Assert.Equal("baseline_booted_directly", freeze.Details!["reason"]);
        ProviderOpResult thaw = await rig.ConfigureAsync(VhdxRig.ThawRequest());
        Assert.True(thaw.Success, thaw.Message); // nothing to do: nothing is protected

        Assert.Null(await rig.Provider.MaintainAsync(CancellationToken.None));
        await rig.Provider.Manager.BootstrapStateLinksAsync(CancellationToken.None);

        Assert.Equal(ops, rig.World.Ops); // no file, disk or BCD write at all
        Assert.Equal(VhdxControlStatus.Empty, new VhdxControlStore(rig.World, rig.Paths).Load().Status);
        Assert.Equal(0, rig.Registry.GetDword(VhdxOptions.RegistryKey, VhdxOptions.ExpandOnMountValue)); // the registry is not changed either

        ProviderState state = await rig.ReadAsync();
        Assert.False(state.FilterCurrent);
        Assert.Contains(state.Problems, p => p.Code == ErrorCodes.BaselineIntegrityFailed && p.Critical);
        Assert.Equal("base", state.Boot!.BootedFrom);
    }

    [Fact]
    public async Task A_control_record_that_exists_is_not_written_while_the_baseline_is_booted_directly()
    {
        var rig = new VhdxRig(); // provisioned: control says frozen
        VhdxControl before = rig.Control();
        rig.World.Bcd.DefaultId = rig.World.Bcd.AddLoader("base direct", @"vhd=[E:]\DMSNative\base\base-v1.vhdx");
        rig.World.Boot();
        rig.NewService();
        int ops = rig.World.Ops;

        await rig.Provider.OnEngineStartAsync(CancellationToken.None);
        rig.Clock.Advance(TimeSpan.FromMinutes(10));
        await rig.Provider.MaintainAsync(CancellationToken.None);
        await rig.ConfigureAsync(VhdxRig.ThawRequest());

        Assert.Equal(ops, rig.World.Ops);
        VhdxControl after = rig.Control();
        Assert.Equal(before.Mode, after.Mode);
        Assert.Equal(before.UpdatedAt, after.UpdatedAt);
        Assert.Equal(before.EntryFrozen, (await rig.World.Bcd.ReadAsync(CancellationToken.None)).Find(before.EntryFrozen!)!.Id); // the BCD still has its entries
    }

    // ------------------------------------------------------------------ the entries already exist (lab 0.4.2, B)

    [Fact]
    public async Task In_the_vhdx_os_with_existing_entries_set_mode_frozen_needs_no_loader_to_copy()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        // Inside the VHDX OS {current} is the DMS frozen entry and the service OS entry is a partition loader with an upper-case path.
        string serviceOs = rig.World.Bcd.AddLoader("Windows 11 (service OS)", "partition=E:", path: @"\WINDOWS\system32\winload.efi");
        VhdxControl control = rig.Control();
        control.EntryOriginal = null; // an older record without the original entry
        rig.SaveControl(control);
        rig.World.Bcd.CurrentId = control.EntryFrozen;
        int copies = rig.World.Bcd.Calls.Count(c => c.StartsWith("copy", StringComparison.Ordinal));

        ProviderOpResult result = await rig.ConfigureAsync(VhdxRig.FrozenRequest());

        Assert.True(result.Success, result.Message);
        Assert.Equal(copies, rig.World.Bcd.Calls.Count(c => c.StartsWith("copy", StringComparison.Ordinal)));
        Assert.NotNull(serviceOs);
    }

    [Fact]
    public async Task A_control_without_entry_ids_adopts_the_existing_dms_entries_by_description_and_copies_nothing()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        VhdxControl control = rig.Control();
        string[] ids = [control.EntryFrozen!, control.EntryThaw!, control.EntryTransition!];
        control.EntryFrozen = null;
        control.EntryThaw = null;
        control.EntryTransition = null;
        control.EntryOriginal = null;
        rig.SaveControl(control);
        int copies = rig.World.Bcd.Calls.Count(c => c.StartsWith("copy", StringComparison.Ordinal));

        ProviderOpResult result = await rig.ConfigureAsync(VhdxRig.FrozenRequest());

        Assert.True(result.Success, result.Message);
        VhdxControl adopted = rig.Control();
        Assert.Equal(ids[0], adopted.EntryFrozen);
        Assert.Equal(ids[1], adopted.EntryThaw);
        Assert.Equal(ids[2], adopted.EntryTransition);
        Assert.Equal(copies, rig.World.Bcd.Calls.Count(c => c.StartsWith("copy", StringComparison.Ordinal)));
        BootStoreSnapshot bcd = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Equal(4, bcd.OsLoaders.Count()); // service OS + the three, no duplicates
    }

    [Fact]
    public async Task Missing_entries_are_copied_from_the_service_OS_loader_even_when_the_running_entry_is_a_dms_entry()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        VhdxControl control = rig.Control();
        await rig.World.Bcd.DeleteEntryAsync(control.EntryThaw!, CancellationToken.None);
        await rig.World.Bcd.DeleteEntryAsync(control.EntryTransition!, CancellationToken.None);
        rig.World.Bcd.CurrentId = control.EntryFrozen; // the running entry is a DMS entry: it must not be the copy source
        control.EntryOriginal = null;
        rig.SaveControl(control);

        ProviderOpResult result = await rig.ConfigureAsync(VhdxRig.FrozenRequest());

        Assert.True(result.Success, result.Message);
        VhdxControl after = rig.Control();
        BootStoreSnapshot bcd = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.NotNull(bcd.Find(after.EntryThaw!));
        Assert.Equal(rig.OriginalEntry, after.EntryOriginal);
    }

    [Fact]
    public async Task A_repaired_tamper_is_reported_as_a_warning_that_says_repaired_at_and_the_entries_are_consistent()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        await rig.World.Bcd.SetDefaultAsync(rig.OriginalEntry, CancellationToken.None);
        rig.Clock.Advance(TimeSpan.FromMinutes(5));
        await rig.Provider.MaintainAsync(CancellationToken.None);

        ProviderState state = await rig.ReadAsync();
        ProviderProblem problem = Assert.Single(state.Problems, p => p.Code == ErrorCodes.BootConfigurationTampered);
        Assert.False(problem.Critical);
        Assert.Contains("repaired at", problem.Message);
        Assert.True(state.Boot!.BootEntries.Consistent);
    }

    [Fact]
    public async Task A_missing_control_in_a_child_session_refuses_changes_and_a_corrupt_one_is_never_reinitialised()
    {
        var rig = new VhdxRig(provisioned: false);
        rig.World.AddBaseDisk(rig.World.Version(1));
        rig.World.CreateDifferencing(rig.World.P("child-a.vhdx"), rig.World.Version(1));
        rig.World.Bcd.DefaultId = rig.World.Bcd.AddLoader("DMS", @"vhd=[E:]\DMSNative\child-a.vhdx");
        rig.World.Boot();
        rig.NewService();

        ProviderOpResult missing = await rig.ConfigureAsync(VhdxRig.ThawRequest());
        Assert.False(missing.Success);
        Assert.Equal("layout_not_prepared", missing.Details!["reason"]);

        rig.World.WriteAllBytes(rig.Paths.ControlSlot("a"), System.Text.Encoding.ASCII.GetBytes("garbage"));
        ProviderOpResult corrupt = await rig.ConfigureAsync(VhdxRig.ThawRequest());
        Assert.Equal("control_corrupt", corrupt.Details!["reason"]);
        await rig.Provider.OnEngineStartAsync(CancellationToken.None);
        Assert.Equal(VhdxControlStatus.Corrupt, new VhdxControlStore(rig.World, rig.Paths).Load().Status);
    }

    [Fact]
    public async Task Control_survives_a_torn_write_by_falling_back_to_the_previous_generation()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        VhdxControl control = rig.Control();
        control.TamperDetail = "good generation";
        rig.SaveControl(control);

        control.TamperDetail = "torn generation";
        rig.World.TearNextWrite = true;
        var store = new VhdxControlStore(rig.World, rig.Paths);
        store.Load();
        Assert.Throws<PowerLossException>(() => store.Write(control));

        VhdxControlLoad load = new VhdxControlStore(rig.World, rig.Paths).Load();
        Assert.Equal(VhdxControlStatus.Ok, load.Status);
        Assert.Equal("good generation", load.Value!.TamperDetail);
        Assert.NotEmpty(load.Problems);
    }

    // ------------------------------------------------------------------ the report

    [Fact]
    public async Task The_boot_object_describes_the_session_the_next_boot_and_the_chain()
    {
        VhdxRig rig = await TwoVersionsAsync();
        ProviderState state = await rig.ReadAsync();
        BootReport boot = state.Boot!;

        Assert.Equal("vhdx", boot.Provider);
        Assert.Equal("child_a", boot.BootedFrom);
        Assert.Equal("frozen", boot.Session);
        Assert.Equal("child_b", boot.NextBoot);
        Assert.True(boot.NextChildReady);
        Assert.Equal(VhdxPhase.Idle, boot.Phase);
        Assert.Equal(2, boot.Baseline!.Version);
        Assert.Equal(new[] { 2, 1 }, boot.Baselines.Select(b => b.Version).ToArray());
        Assert.Contains(boot.Baselines, b => b.Version == 1 && b.RollbackTarget);
        Assert.Equal(2, boot.ChainDepth);
        Assert.False(boot.ConsolidationRecommended);
        Assert.Equal("frozen", boot.BootEntries.Default);
        Assert.True(boot.BootEntries.Consistent);
        Assert.True(boot.HostFreeMb > 100_000);
        Assert.NotNull(boot.Rotation.LastAt);
        Assert.Null(boot.Rotation.Error);
        Assert.All(boot.Readiness, c => Assert.NotEqual(false, c.Ok));

        Assert.True(state.FilterCurrent);
        Assert.True(state.FilterNext);
        Assert.Equal(ProbeOutcome.Ok, state.Outcome);
        VolumeProviderState volume = state.FindVolume("C:")!;
        Assert.True(volume.ProtectedCurrent);
        Assert.True(volume.ProtectedNext);
        Assert.Equal(OverlayType.Disk, state.Overlay!.CurrentType);
        Assert.Equal(OverlayStatus.Normal, Core.Engine.OverlayAnalysis.Status(state.Overlay));
        Assert.False(Core.Providers.ProviderStateAnalysis.RestartRequired(state));
    }

    [Fact]
    public async Task The_report_never_claims_protection_when_the_boot_configuration_cannot_be_read()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        rig.World.Bcd.ReadFails = true;

        ProviderState state = await rig.ReadAsync();
        Assert.True(state.FilterCurrent);   // what is running is known from the disk
        Assert.Null(state.FilterNext);      // what boots next is unknown
        Assert.Equal(ProbeOutcome.Partial, state.Outcome);
        Assert.Null(state.FindVolume("C:")!.ProtectedNext);
        Assert.NotEmpty(state.Issues);
    }

    [Fact]
    public async Task A_deep_chain_recommends_consolidation()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        VhdxControl control = rig.Control();
        for (int n = 2; n <= 9; n++)
        {
            control.Versions.Add(new VhdxVersion { N = n, File = VhdxPaths.VersionFileName(n), Parent = n - 1, CreatedAt = rig.Clock.UtcNow });
        }

        control.CurrentVersion = 9;
        rig.SaveControl(control);
        BootReport boot = (await rig.ReadAsync()).Boot!;
        Assert.Equal(9, boot.ChainDepth);
        Assert.True(boot.ConsolidationRecommended);
    }

    // ------------------------------------------------------------------ never recreate the running disk

    [Fact]
    public async Task The_running_disk_and_its_chain_are_never_touched_through_a_full_life_cycle()
    {
        VhdxRig rig = await TwoVersionsAsync();
        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        await rig.BootAsync();
        await rig.Provider.DiscardThawAsync(CancellationToken.None);
        await rig.BootUntilStableAsync();
        await rig.Provider.RollbackBaselineAsync(1, CancellationToken.None);
        await rig.BootUntilStableAsync();

        Assert.Equal(0, rig.World.RunningTouches);
    }

    [Fact]
    public async Task A_child_of_the_baseline_cannot_be_created_while_the_baseline_is_the_running_disk()
    {
        var rig = new VhdxRig();
        rig.World.Running = rig.World.Version(1);
        Assert.Contains("being used", rig.World.CreateDifferencing(rig.World.P("x.vhdx"), rig.World.Version(1)));
    }

    // ------------------------------------------------------------------ plumbing

    [Fact]
    public async Task Unsupported_operations_are_refused_and_overlay_size_is_rejected()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        Assert.False((await rig.Provider.CommitFileAsync(@"C:\x", CancellationToken.None)).Success);
        Assert.False((await rig.Provider.CommitRegistryAsync(@"HKLM\SOFTWARE\x", null, CancellationToken.None)).Success);
        Assert.False((await rig.Provider.SetServicingModeAsync(true, CancellationToken.None)).Success);
        Assert.True((await rig.Provider.AddExclusionsAsync([], CancellationToken.None)).Success);
        Assert.False((await rig.Provider.AddExclusionsAsync([new ExclusionEntry(ExclusionKind.File, @"C:\x")], CancellationToken.None)).Success);
        Assert.False((await rig.Provider.ConfigureOverlayAsync(new OverlayRequest(OverlayType.Ram, 1024, null, null), CancellationToken.None)).Success);
        Assert.True((await rig.Provider.ConfigureOverlayAsync(new OverlayRequest(null, null, 100, 200), CancellationToken.None)).Success);
    }

    [Fact]
    public async Task The_diskpart_fallback_is_used_when_the_virtdisk_path_fails()
    {
        var primary = new ScriptedDisks("virtdisk refused");
        var secondary = new ScriptedDisks(null);
        var composite = new FallbackDifferencingDiskService(primary, secondary);

        Assert.Null(composite.CreateDifferencing("c", "p"));
        Assert.Equal("diskpart", composite.LastCreateMethod);

        var both = new FallbackDifferencingDiskService(new ScriptedDisks("a"), new ScriptedDisks("b"));
        Assert.Contains("a; fallback: b", both.CreateDifferencing("c", "p"));
        Assert.Null(both.LastCreateMethod);

        Assert.Null(new FallbackDifferencingDiskService(new ScriptedDisks(null), new ScriptedDisks("never")).CreateDifferencing("c", "p"));
    }

    private sealed class ScriptedDisks : IDifferencingDiskService
    {
        private readonly string? _error;

        public ScriptedDisks(string? error) => _error = error;

        public string? CreateDifferencing(string childPath, string parentPath) => _error;

        public VirtualDiskParentInfo GetParentInfo(string path) => VirtualDiskParentInfo.Unknown("n/a");

        public VirtualDiskIdentifiers GetIdentifiers(string path) => VirtualDiskIdentifiers.Unknown("n/a");
    }

    [Fact]
    public void Diskpart_gets_its_script_on_standard_input_and_its_failures_are_described()
    {
        var runner = new FakeProcessRunner();
        runner.When(r => r.FileName.EndsWith("diskpart.exe"), new ProcessResult(0, "DiskPart successfully created the virtual disk file.", string.Empty));
        var service = new DiskpartDifferencingDiskService(runner, new FakePlatform());

        Assert.Null(service.CreateDifferencing(@"E:\DMSNative\child-b.vhdx", @"E:\DMSNative\base\v2.vhdx"));
        ProcessRequest request = runner.Requests.Single();
        Assert.Empty(request.Arguments);
        Assert.Contains(@"create vdisk file=""E:\DMSNative\child-b.vhdx"" parent=""E:\DMSNative\base\v2.vhdx""", request.StandardInput);
        Assert.Contains("exit", request.StandardInput);

        Assert.NotNull(service.CreateDifferencing("a\"b", "p"));
        Assert.Contains("exit 1", DiskpartDifferencingDiskService.Interpret(new ProcessResult(1, "error", string.Empty), "c"));
        Assert.Contains("timed out", DiskpartDifferencingDiskService.Interpret(new ProcessResult(-1, string.Empty, string.Empty, TimedOut: true), "c"));
        Assert.Contains("could not be started", DiskpartDifferencingDiskService.Interpret(new ProcessResult(-1, string.Empty, string.Empty, StartError: "nope"), "c"));
    }

    [Fact]
    public async Task The_window_before_the_first_rotation_is_documented_in_the_state_it_leaves()
    {
        // Before the rotation the frozen entry still names the RUNNING child: the report says the next child is not ready.
        var rig = new VhdxRig();
        rig.World.Boot();
        rig.NewService();
        ProviderState state = await rig.ReadAsync();
        Assert.False(state.Boot!.NextChildReady);
        Assert.Equal("child_a", state.Boot.NextBoot);
    }
}

/// <summary>The engine side of the provider hooks: a provider that needs a restart gets an immediate intent that goes through the guarded restart path.</summary>
public sealed class ProviderMaintenanceEngineTests
{
    [Fact]
    public async Task A_provider_restart_request_at_boot_is_carried_out_even_with_a_user_signed_in()
    {
        using var host = await TestEngineHost.CreateAsync(h => h.Sessions.Sessions.Add(new Core.Engine.UserSession(2, "bob", "PC", Core.Engine.SessionConnectState.Active, true)));
        host.Uwf.MaintainReason = "refreeze: start the new frozen session";

        await host.RestartServiceAsync();
        Assert.Empty(host.Restart.Scheduled); // recorded as an intent first
        await host.Engine.ProcessPendingRestartAsync(CancellationToken.None);

        Assert.Single(host.Restart.Scheduled);
        Assert.Contains("refreeze", host.Restart.Scheduled[0].Message);
    }

    [Fact]
    public async Task The_loop_guard_still_applies_to_provider_requested_restarts()
    {
        using var host = await TestEngineHost.CreateAsync(h => h.Options = new Core.Engine.FreezeEngineOptions { MaxRestartsPerWindow = 1 });
        host.Uwf.MaintainReason = "host volume critically low";

        for (int i = 0; i < 3; i++)
        {
            await host.Engine.VerifyStateAsync(CancellationToken.None);
            await host.Engine.ProcessPendingRestartAsync(CancellationToken.None);
            host.Clock.Advance(TimeSpan.FromMinutes(1));
        }

        Assert.Single(host.Restart.Scheduled); // the second and third were held back by the guard
    }

    [Fact]
    public async Task A_provider_without_a_restart_need_changes_nothing()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.Engine.VerifyStateAsync(CancellationToken.None);
        await host.Engine.ProcessPendingRestartAsync(CancellationToken.None);
        Assert.Empty(host.Restart.Scheduled);
    }
}
