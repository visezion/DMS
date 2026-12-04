using Dms.Freeze.Core;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>The layout Windows runs from is authoritative, and the wire names are the contract's.</summary>
public sealed class VhdxAuthoritativeTests
{
    private static readonly string[] BootedFrom = ["child_a", "child_b", "thaw", "transition", "base", "other", "unknown"];
    private static readonly string[] NextBoot = ["child_a", "child_b", "thaw", "transition", "other", "unknown"];
    private static readonly string[] Session = ["frozen", "thawed", "transition", "unknown"];
    private static readonly string[] DefaultEntry = ["frozen", "thaw", "transition", "other", "unknown"];
    private static readonly string[] Phases = ["idle", "thaw_pending", "thawed", "refreeze_pending"];

    [Fact]
    public void Slots_have_the_contracts_snake_case_names()
    {
        Assert.Equal("child_a", VhdxPaths.Wire(VhdxSlot.ChildA));
        Assert.Equal("child_b", VhdxPaths.Wire(VhdxSlot.ChildB));
        Assert.Equal("thaw", VhdxPaths.Wire(VhdxSlot.Thaw));
        Assert.Equal("transition", VhdxPaths.Wire(VhdxSlot.Transition));
        Assert.Equal("base", VhdxPaths.Wire(VhdxSlot.Base));
        Assert.Equal("other", VhdxPaths.Wire(VhdxSlot.Other));
    }

    [Fact]
    public async Task Every_vhdx_enum_on_the_wire_uses_the_contract_spelling_in_every_session()
    {
        var rig = new VhdxRig();
        var seen = new List<string>();
        async Task Observe()
        {
            BootReport boot = (await rig.ReadAsync()).Boot!;
            ProviderCapability capability = await rig.Provider.DetectAsync(CancellationToken.None);
            Assert.Contains(boot.BootedFrom, BootedFrom);
            Assert.Contains(boot.Session, Session);
            Assert.Contains(boot.NextBoot, NextBoot);
            Assert.Contains(boot.BootEntries.Default, DefaultEntry);
            Assert.Contains(boot.Phase!, Phases);
            Assert.Equal(boot.BootedFrom, capability.Details["booted_from"]);
            Assert.Matches("^[a-z0-9_]+$", boot.BootedFrom);
            seen.Add(boot.BootedFrom);
        }

        await rig.BootAsync();
        await Observe();                       // child_a
        await rig.BootAsync();
        await Observe();                       // child_b
        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        await Observe();                       // thaw requested, still child_b
        await rig.BootAsync();
        await Observe();                       // thaw
        await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        await Observe();                       // refreeze pending, still thaw
        await rig.BootAsync();
        await Observe();                       // transition

        Assert.Equal(["child_a", "child_b", "child_b", "thaw", "thaw", "transition"], seen);

        string json = FreezeJson.Serialize((await rig.ReadAsync()).Boot!).Replace(" ", string.Empty);
        Assert.Contains("\"booted_from\":\"transition\"", json);
        Assert.Contains("\"session\":\"transition\"", json);
    }

    private static async Task<(TestEngineHost Host, VhdxRig Rig)> HostOverVhdxAsync()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        TestEngineHost host = await TestEngineHost.CreateAsync(h =>
        {
            h.NativeOverride = rig.Provider;
            h.Native.Capability = new ProviderCapability("native", false, ProviderReason.DriverNotInstalled);
        });
        return (host, rig);
    }

    [Fact]
    public async Task An_unconfigured_device_booted_from_a_frozen_child_reports_protected_with_vhdx_active()
    {
        (TestEngineHost host, _) = await HostOverVhdxAsync();
        using (host)
        {
            ProtectionReport report = await host.StatusAsync();

            Assert.Equal("vhdx", report.ActiveProvider);
            Assert.Equal(EffectiveState.Protected, report.EffectiveState);
            Assert.Null(report.RequestedMode); // never configured
            VolumeReport system = report.Volumes.Single(v => v.Volume == "C:");
            Assert.True(system.ProtectedCurrent);
            Assert.True(system.ProtectedNext);
            Assert.NotNull(report.Boot);
            Assert.Equal("child_a", report.Boot!.BootedFrom);
            Assert.Equal("frozen", report.Boot.Session);
            Assert.DoesNotContain(report.Errors, e => e.Code == ErrorCodes.ProviderConflict);
        }
    }

    [Fact]
    public async Task Booted_from_the_transition_disk_is_protected_and_booted_from_the_thaw_disk_is_not()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        await rig.BootAsync(); // T
        using (TestEngineHost thawHost = await TestEngineHost.CreateAsync(h => h.NativeOverride = rig.Provider))
        {
            ProtectionReport thawed = await thawHost.StatusAsync();
            Assert.Equal("vhdx", thawed.ActiveProvider);
            Assert.NotEqual(EffectiveState.Protected, thawed.EffectiveState);
            Assert.False(thawed.Volumes.Single(v => v.Volume == "C:").ProtectedCurrent);
            Assert.Equal("thaw", thawed.Boot!.BootedFrom);
        }

        await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        await rig.BootAsync(); // R
        using TestEngineHost transitionHost = await TestEngineHost.CreateAsync(h => h.NativeOverride = rig.Provider);
        ProtectionReport transition = await transitionHost.StatusAsync();
        Assert.Equal(EffectiveState.Protected, transition.EffectiveState);
        Assert.True(transition.Volumes.Single(v => v.Volume == "C:").ProtectedCurrent);
        Assert.Equal("transition", transition.Boot!.BootedFrom);
    }

    [Fact]
    public async Task A_baseline_booted_directly_is_unprotected_with_a_finding()
    {
        var rig = new VhdxRig();
        rig.World.Bcd.DefaultId = rig.World.Bcd.AddLoader("base direct", @"vhd=[E:]\DMSNative\base\base-v1.vhdx");
        rig.World.Boot();
        rig.NewService();
        using TestEngineHost host = await TestEngineHost.CreateAsync(h => h.NativeOverride = rig.Provider);

        ProtectionReport report = await host.StatusAsync();

        Assert.Equal("vhdx", report.ActiveProvider);
        Assert.NotEqual(EffectiveState.Protected, report.EffectiveState);
        Assert.False(report.Volumes.Single(v => v.Volume == "C:").ProtectedCurrent);
        Assert.Contains(report.Errors, e => e.Code == ErrorCodes.BaselineIntegrityFailed && e.Severity == EventSeverity.Critical);
        Assert.Equal("base", report.Boot!.BootedFrom);
    }

    [Theory]
    [InlineData("uwf")]
    [InlineData("native")]
    public async Task A_configured_provider_that_conflicts_with_the_dms_layout_is_reported_and_never_acted_on(string configured)
    {
        (TestEngineHost host, _) = await HostOverVhdxAsync();
        using (host)
        {
            host.Uwf.Calls.Clear();
            // The engine's own folders are excluded from protection, and vhdx refuses exclusions on a volume it protects. In this
            // test they live under TEMP, so asking to protect the TEMP drive would be refused before the conflicting provider is
            // stored. Not protecting it keeps the request acceptable on every machine; the conflict is about the provider.
            var request = new Core.Engine.ConfigureRequest { Provider = configured, Volumes = [new VolumeConfig { Volume = "C:", Protect = host.LayoutDrive != "C:" }] };
            try
            {
                await host.Engine.ConfigureAsync(request, CancellationToken.None);
            }
            catch (FreezeException)
            {
                // The vhdx provider may refuse the request (for example exclusions); what matters is that uwf and native were not touched.
            }

            ProtectionReport report = await host.StatusAsync();
            Assert.Equal("vhdx", report.ActiveProvider);
            Assert.Equal(EffectiveState.Protected, report.EffectiveState);
            ReportError conflict = Assert.Single(report.Errors, e => e.Code == ErrorCodes.ProviderConflict);
            Assert.Equal(EventSeverity.Warning, conflict.Severity);
            Assert.Contains(configured, conflict.Message);

            Assert.DoesNotContain(host.Uwf.Calls, c => c.StartsWith("configure", StringComparison.OrdinalIgnoreCase));
            Assert.DoesNotContain(host.Native.Calls, c => c.StartsWith("configure", StringComparison.OrdinalIgnoreCase));
        }
    }
}

/// <summary>Lab 0.4.1: a moved chain disk does not boot (its relative parent locator is wrong). A disk that is part of a chain is never moved.</summary>
public sealed class VhdxNoMoveTests
{
    [Fact]
    public async Task A_thaw_creates_its_child_directly_at_base_v2_next_to_its_parent()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();

        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest())).Success);

        Assert.True(rig.World.Exists(rig.World.Version(2)));
        Assert.Equal(rig.World.Version(1), rig.World.ParentOf(rig.World.Version(2)));
        Assert.Equal(Path.GetDirectoryName(rig.World.Version(1)), Path.GetDirectoryName(rig.World.Version(2))); // the same folder as its parent
        VhdxControl control = rig.Control();
        Assert.Equal(2, control.ThawVersion);
        Assert.Null(control.Find(2)); // not a baseline version yet
        BootStoreSnapshot bcd = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Equal(@"\DMSNative\base\v2.vhdx", bcd.Find(control.EntryThaw!)!.OsDeviceVhd!.Path);
        Assert.Equal(control.EntryThaw, bcd.Manager.DefaultId);

        await rig.BootAsync();
        Assert.Equal("v2.vhdx", rig.RunningName);
        Assert.Equal("thaw", (await rig.ReadAsync()).Boot!.BootedFrom); // recognised by the control record although it lives in base\
        Assert.Equal(0, rig.World.ChainMoves);
    }

    [Fact]
    public async Task Refreeze_promotes_without_a_single_move_and_keeps_the_same_file()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        await rig.BootAsync();
        rig.World.Write("maintenance-change");
        string file = rig.World.Version(2);
        Guid idBefore = rig.World.GetIdentifiers(file).Identifier!.Value;

        await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        await rig.BootUntilStableAsync();

        VhdxControl control = rig.Control();
        Assert.Equal(2, control.CurrentVersion);
        Assert.Null(control.ThawVersion);
        Assert.Equal("v2.vhdx", control.Find(2)!.File);
        Assert.Equal(1, control.Find(2)!.Parent);
        Assert.True(rig.World.Exists(file));
        Assert.Equal(idBefore, rig.World.GetIdentifiers(file).Identifier);
        Assert.Equal(file, rig.World.ParentOf(rig.World.P("child-a.vhdx")));
        Assert.Equal(0, rig.World.ChainMoves);
        Assert.Contains("maintenance-change", rig.VisibleNow());
    }

    [Fact]
    public async Task The_world_refuses_to_move_a_disk_that_has_a_parent_or_a_child()
    {
        var rig = new VhdxRig();
        string moved = rig.World.Version(9);
        Assert.NotNull(rig.World.MoveFile(rig.World.Version(1), moved)); // has a child (child-a)
        Assert.NotNull(rig.World.MoveFile(rig.World.P("child-a.vhdx"), rig.World.P("renamed.vhdx"))); // has a parent
        Assert.Equal(2, rig.World.ChainMoves);
        Assert.True(rig.World.Exists(rig.World.Version(1)));
    }

    [Fact]
    public async Task A_second_thaw_after_a_promotion_uses_the_next_number_and_the_chain_stays_unmoved()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        await rig.BootAsync();
        await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        await rig.BootUntilStableAsync();
        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        await rig.BootAsync();

        Assert.Equal("v3.vhdx", rig.RunningName);
        Assert.Equal(rig.World.Version(2), rig.World.ParentOf(rig.World.Version(3)));
        await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        await rig.BootUntilStableAsync();
        Assert.Equal(3, rig.Control().CurrentVersion);
        Assert.Equal(0, rig.World.ChainMoves);
    }

    [Fact]
    public async Task Discard_deletes_the_thaw_file_and_nothing_else_moves()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        await rig.BootAsync();
        Assert.True((await rig.Provider.DiscardThawAsync(CancellationToken.None)).Success);
        await rig.BootAsync();

        Assert.False(rig.World.Exists(rig.World.Version(2)));
        Assert.Null(rig.Control().ThawVersion);
        Assert.Equal(0, rig.World.ChainMoves);
    }

    [Fact]
    public async Task Power_loss_at_every_step_of_a_thaw_never_leaves_the_machine_unbootable_and_the_retry_completes()
    {
        int steps;
        {
            var probe = new VhdxRig();
            await probe.BootAsync();
            int before = probe.World.Ops;
            await probe.ConfigureAsync(VhdxRig.ThawRequest());
            steps = probe.World.Ops - before;
        }

        Assert.True(steps >= 3);
        for (int crash = 1; crash <= steps; crash++)
        {
            var rig = new VhdxRig();
            await rig.BootAsync();
            rig.CrashAfter(crash);
            try
            {
                await rig.ConfigureAsync(VhdxRig.ThawRequest());
            }
            catch (PowerLossException)
            {
            }

            rig.World.CrashAt = null;
            await rig.BootAsync(); // boots (frozen child or the thaw child)
            if (rig.RunningName != "v2.vhdx")
            {
                Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest())).Success, $"crash {crash}");
                await rig.BootAsync();
            }

            Assert.Equal("v2.vhdx", rig.RunningName);
            Assert.Equal(0, rig.World.ChainMoves);
        }
    }
}
