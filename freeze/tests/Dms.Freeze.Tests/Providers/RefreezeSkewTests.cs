using Dms.Freeze.Core;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>
/// Version skew in the refreeze (engine 0.5.2). Lab: the transition session runs the engine inside the OLD version (0.4.3), which promoted the baseline and set the default to the frozen
/// entry but did not know the display-order hardening, so the order stayed [transition]; with timeout 0 the boot manager booted the first entry of the order (the transition session) again and
/// the machine looped through three restarts.
/// </summary>
public class RefreezeSkewTests
{
    /// <summary>An older engine: it sets the default and entries, but never writes the display order.</summary>
    private sealed class OldEngineBcd(IBootConfigurationStore inner) : IBootConfigurationStore
    {
        public Task<BootStoreSnapshot> ReadAsync(CancellationToken ct) => inner.ReadAsync(ct);

        public Task<BootCopyResult> CopyEntryAsync(string sourceId, string description, CancellationToken ct) => inner.CopyEntryAsync(sourceId, description, ct);

        public Task<string?> DeleteEntryAsync(string id, CancellationToken ct) => inner.DeleteEntryAsync(id, ct);

        public Task<string?> SetVhdDeviceAsync(string id, VhdReference vhd, CancellationToken ct) => inner.SetVhdDeviceAsync(id, vhd, ct);

        public Task<string?> SetDescriptionAsync(string id, string description, CancellationToken ct) => inner.SetDescriptionAsync(id, description, ct);

        public Task<string?> SetDefaultAsync(string id, CancellationToken ct) => inner.SetDefaultAsync(id, ct);

        public Task<string?> SetBootSequenceAsync(IReadOnlyList<string> ids, CancellationToken ct) => inner.SetBootSequenceAsync(ids, ct);

        public Task<string?> SetDisplayOrderAsync(IReadOnlyList<string> ids, CancellationToken ct) => Task.FromResult<string?>(null); // the old engine does not know the command

        public Task<string?> SetTimeoutAsync(int seconds, CancellationToken ct) => inner.SetTimeoutAsync(seconds, ct);

        public Task<string?> ClearBootSequenceAsync(CancellationToken ct) => inner.ClearBootSequenceAsync(ct);
    }

    private static async Task<VhdxRig> ThawedAsync()
    {
        var rig = new VhdxRig();
        rig.Options.ReserveMb = 0;
        await rig.BootAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest())).Success);
        await rig.BootAsync();
        rig.World.Write("maintenance-change");
        return rig;
    }

    private static async Task<BootManagerState> ManagerAsync(VhdxRig rig) => (await rig.World.Bcd.ReadAsync(CancellationToken.None)).Manager;

    [Fact]
    public async Task Refreeze_step_one_keeps_the_frozen_entry_in_the_menu_order_so_that_an_older_engine_in_the_transition_session_cannot_loop()
    {
        VhdxRig rig = await ThawedAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.FrozenRequest())).Success);
        VhdxControl control = rig.Control();
        BootManagerState step1 = await ManagerAsync(rig);
        Assert.Equal(control.EntryTransition, step1.DefaultId);
        Assert.Equal(new[] { control.EntryTransition, control.EntryFrozen }, step1.DisplayOrder.ToArray());
        Assert.Equal(0, step1.TimeoutSeconds); // the menu is still hidden

        // The transition session (R) boots; its engine is the OLD one: it promotes v-next, creates the child and sets the default to the frozen entry, but writes no display order.
        rig.World.Boot();
        Assert.Equal("transition.vhdx", rig.RunningName);
        rig.BcdOverride = new OldEngineBcd(rig.World.CrashingBcd);
        rig.NewService();
        await rig.Provider.OnEngineStartAsync(CancellationToken.None);
        BootManagerState afterOld = await ManagerAsync(rig);
        Assert.Equal(control.EntryFrozen, afterOld.DefaultId);
        Assert.Equal(new[] { control.EntryTransition, control.EntryFrozen }, afterOld.DisplayOrder.ToArray()); // untouched: still holds the default

        // The next boot lands on the frozen child, not on the transition disk again.
        rig.World.Boot();
        Assert.StartsWith("child-", rig.RunningName);
        Assert.Equal(2, rig.Control().CurrentVersion);

        // The frozen session's engine (new) reduces the order to the frozen entry alone.
        rig.BcdOverride = null;
        rig.NewService();
        await rig.Provider.OnEngineStartAsync(CancellationToken.None);
        rig.Clock.Advance(TimeSpan.FromMinutes(10));
        await rig.Provider.MaintainAsync(CancellationToken.None);
        BootManagerState frozen = await ManagerAsync(rig);
        Assert.Equal(new[] { control.EntryFrozen }, frozen.DisplayOrder.ToArray());
        Assert.Equal(control.EntryFrozen, frozen.DefaultId);
        Assert.Empty(rig.World.Bcd.Violations);
    }

    [Fact]
    public async Task The_model_reproduces_the_lab_loop_when_the_order_holds_only_the_transition_entry()
    {
        VhdxRig rig = await ThawedAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.FrozenRequest())).Success);
        rig.World.Bcd.DisplayOrder.Clear(); // what 0.5.1 wrote: only the transition entry
        rig.World.Bcd.DisplayOrder.Add(rig.Control().EntryTransition!);
        rig.World.Boot();
        rig.BcdOverride = new OldEngineBcd(rig.World.CrashingBcd);
        rig.NewService();
        await rig.Provider.OnEngineStartAsync(CancellationToken.None);
        Assert.Equal(rig.Control().EntryFrozen, (await ManagerAsync(rig)).DefaultId);

        rig.World.Boot();

        Assert.Equal("transition.vhdx", rig.RunningName); // the default is outside the order: the boot manager boots the transition entry again
    }

    [Fact]
    public async Task A_new_engine_in_the_transition_session_repairs_a_default_that_is_outside_the_order()
    {
        VhdxRig rig = await ThawedAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.FrozenRequest())).Success);
        rig.World.Boot();
        rig.World.Bcd.DisplayOrder.Clear();
        rig.World.Bcd.DisplayOrder.Add(rig.Control().EntryTransition!);
        rig.NewService();
        await rig.Provider.OnEngineStartAsync(CancellationToken.None); // step 2 (default -> frozen), display order via the helper
        rig.Clock.Advance(TimeSpan.FromMinutes(10));
        await rig.Provider.MaintainAsync(CancellationToken.None);

        BootManagerState manager = await ManagerAsync(rig);
        Assert.Equal(new[] { rig.Control().EntryFrozen }, manager.DisplayOrder.ToArray());
        rig.World.Boot();
        Assert.StartsWith("child-", rig.RunningName);
    }

    [Fact]
    public async Task A_default_outside_the_display_order_is_reported_as_boot_configuration_tampering_and_repaired_in_a_frozen_session()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        VhdxControl control = rig.Control();
        rig.World.Bcd.DisplayOrder.Clear();
        rig.World.Bcd.DisplayOrder.Add(rig.OriginalEntry); // the default (frozen) is no longer in the order

        ProviderState before = await rig.ReadAsync();
        Assert.Contains(before.Problems, p => p.Code == ErrorCodes.BootConfigurationTampered && p.Message.Contains("not in the boot menu order"));

        rig.Clock.Advance(TimeSpan.FromMinutes(10));
        await rig.Provider.MaintainAsync(CancellationToken.None);

        Assert.Equal(new[] { control.EntryFrozen }, (await ManagerAsync(rig)).DisplayOrder.ToArray());
        Assert.Empty(rig.World.Bcd.Violations);
    }

    // ---------------------------------------------------------------------------------------------------------------- the boot-loop guard

    /// <summary>A transition session in phase idle (step 2 done) that, whatever is written, keeps starting the transition session: one more boot of it.</summary>
    private static async Task<VhdxRig> LoopingTransitionAsync()
    {
        VhdxRig rig = await ThawedAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.FrozenRequest())).Success);
        rig.World.Boot(); // R
        rig.NewService();
        await rig.Provider.OnEngineStartAsync(CancellationToken.None); // step 2: idle, default frozen
        Assert.Equal(VhdxPhase.Idle, rig.Control().Phase);
        // the machine nevertheless keeps booting the transition session (what an engine that cannot fix the boot configuration leaves behind)
        rig.World.Bcd.DefaultId = rig.Control().EntryTransition;
        rig.World.Bcd.DisplayOrder.Clear();
        rig.World.Bcd.DisplayOrder.Add(rig.Control().EntryTransition!);
        return rig;
    }

    private static async Task<string?> BootOfTransitionAsync(VhdxRig rig)
    {
        rig.Clock.Advance(TimeSpan.FromMinutes(2));
        rig.Info.NewBoot(); // a new boot of the same transition session
        rig.NewService();
        await rig.Provider.OnEngineStartAsync(CancellationToken.None);
        return await rig.Provider.MaintainAsync(CancellationToken.None);
    }

    private static string LoopFile(VhdxRig rig) => rig.World.P(@"persist\" + RefreezeLoopRecord.FileName);

    [Fact]
    public async Task The_transition_session_asks_for_the_restart_twice_then_the_third_boot_stops_repairs_reports_and_restarts_once_more()
    {
        VhdxRig rig = await LoopingTransitionAsync();
        rig.World.Bcd.IgnoreWrites = true; // nothing the engine writes sticks: the machine keeps booting the transition session
        string? first = await BootOfTransitionAsync(rig);
        string? second = await BootOfTransitionAsync(rig);
        Assert.NotNull(first);
        Assert.NotNull(second);
        Assert.Contains("refreeze", first);
        Assert.Empty(await rig.Provider.TakeEventsAsync(CancellationToken.None));

        rig.World.Bcd.IgnoreWrites = false; // the repair can write now
        string? third = await BootOfTransitionAsync(rig);

        Assert.NotNull(third); // restarts once more, after the repair
        ProviderEventNote critical = Assert.Single(await rig.Provider.TakeEventsAsync(CancellationToken.None), e => e.Type == ErrorCodes.RefreezeBootLoop);
        Assert.Equal(Dms.Freeze.Core.Models.EventSeverity.Critical, critical.Severity);
        Assert.Equal(true, critical.Details["repaired"]);
        Assert.Contains("repaired the boot configuration", (string)critical.Details["message"]!);
        VhdxControl control = rig.Control();
        BootManagerState manager = await ManagerAsync(rig);
        Assert.Equal(control.EntryFrozen, manager.DefaultId);
        Assert.Equal(new[] { control.EntryFrozen }, manager.DisplayOrder.ToArray());
        ProviderState state = await rig.ReadAsync();
        Assert.Contains(state.Problems, p => p.Code == ErrorCodes.RefreezeBootLoop && p.Critical);
        Assert.True(rig.World.Exists(LoopFile(rig))); // persisted on the host

        // the upkeep of the same boot keeps asking for that one restart (the engine dedupes it)
        Assert.NotNull(await rig.Provider.MaintainAsync(CancellationToken.None));

        // and the boot after the repair lands on the frozen child: the loop is over and the record is removed
        rig.World.Boot();
        Assert.StartsWith("child-", rig.RunningName);
        rig.Info.NewBoot();
        rig.NewService();
        await rig.Provider.OnEngineStartAsync(CancellationToken.None);
        await rig.Provider.MaintainAsync(CancellationToken.None);
        Assert.False(rig.World.Exists(LoopFile(rig)));
    }

    [Fact]
    public async Task If_the_repair_fails_the_restarts_stop_and_the_message_says_how_to_recover()
    {
        VhdxRig rig = await LoopingTransitionAsync();
        rig.World.Bcd.IgnoreWrites = true;
        await BootOfTransitionAsync(rig);
        await BootOfTransitionAsync(rig);
        rig.World.DeleteFile(rig.World.P("child-" + rig.Control().FrozenChild + ".vhdx")); // the default cannot be pointed at a missing file: no repair possible

        string? third = await BootOfTransitionAsync(rig);

        Assert.Null(third);
        ProviderEventNote critical = Assert.Single(await rig.Provider.TakeEventsAsync(CancellationToken.None), e => e.Type == ErrorCodes.RefreezeBootLoop);
        Assert.Equal(false, critical.Details["repaired"]);
        Assert.Contains("boot-once service-os", (string)critical.Details["message"]!);
        Assert.Null(await BootOfTransitionAsync(rig)); // and it stays quiet: no further restarts
    }

    [Fact]
    public async Task The_counter_survives_an_engine_restart_and_the_same_boot_is_not_counted_twice()
    {
        VhdxRig rig = await LoopingTransitionAsync();
        rig.World.Bcd.IgnoreWrites = true;
        await BootOfTransitionAsync(rig);
        RefreezeLoopRecord afterFirst = System.Text.Json.JsonSerializer.Deserialize<RefreezeLoopRecord>(System.Text.Encoding.UTF8.GetString(rig.World.ReadAllBytes(LoopFile(rig))!))!;
        Assert.Equal(1, afterFirst.Count);

        // the upkeep runs again and the engine service restarts inside the same boot: still one boot
        await rig.Provider.MaintainAsync(CancellationToken.None);
        rig.NewService();
        await rig.Provider.MaintainAsync(CancellationToken.None);
        RefreezeLoopRecord same = System.Text.Json.JsonSerializer.Deserialize<RefreezeLoopRecord>(System.Text.Encoding.UTF8.GetString(rig.World.ReadAllBytes(LoopFile(rig))!))!;
        Assert.Equal(1, same.Count);
        Assert.False(same.Tripped);

        await BootOfTransitionAsync(rig);
        Assert.Equal(2, System.Text.Json.JsonSerializer.Deserialize<RefreezeLoopRecord>(System.Text.Encoding.UTF8.GetString(rig.World.ReadAllBytes(LoopFile(rig))!))!.Count);
    }

    [Fact]
    public async Task A_normal_refreeze_never_trips_the_guard_and_leaves_no_record()
    {
        VhdxRig rig = await ThawedAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.FrozenRequest())).Success);
        int boots = await rig.BootUntilStableAsync();

        Assert.True(boots <= 3);
        Assert.StartsWith("child-", rig.RunningName);
        Assert.False(rig.World.Exists(LoopFile(rig)));
        Assert.DoesNotContain(await rig.Provider.TakeEventsAsync(CancellationToken.None), e => e.Type == ErrorCodes.RefreezeBootLoop);
        Assert.Empty(rig.World.Bcd.Violations);
    }

    // ---------------------------------------------------------------------------------------------------------------- the helper, used everywhere

    private static BootManagerState State(string? @default, params string[] order) => new(@default, order, Array.Empty<string>(), 0);

    private static FakeBootConfigurationStore Store(string @default, params string[] order)
    {
        var store = new FakeBootConfigurationStore();
        foreach (string id in order.Append(@default).Distinct())
        {
            store.AddLoader(id, "partition=C:", id);
        }

        store.DisplayOrder.Clear();
        store.DisplayOrder.AddRange(order);
        store.DefaultId = @default;
        return store;
    }

    [Fact]
    public async Task The_helper_widens_sets_the_default_then_narrows_and_the_default_is_in_the_order_after_every_write()
    {
        FakeBootConfigurationStore store = Store("{a}", "{a}");
        store.AddLoader("n", "partition=C:", "{b}");
        store.DisplayOrder.Remove("{b}");
        BootManagerState current = (await store.ReadAsync(CancellationToken.None)).Manager;

        Assert.Null(await BootDefaultOrder.SetAsync(store, current, "{b}", ["{b}"], CancellationToken.None));

        Assert.Equal(new[] { "displayorder {a} {b}", "default {b}", "displayorder {b}" }, store.Calls.Where(c => c.StartsWith("displayorder") || c.StartsWith("default")).ToArray());
        Assert.Equal("{b}", store.DefaultId);
        Assert.Equal(new[] { "{b}" }, store.DisplayOrder.ToArray());
        Assert.Empty(store.Violations);
    }

    [Fact]
    public async Task The_helper_writes_nothing_when_nothing_differs_and_one_write_when_only_the_order_is_wrong()
    {
        FakeBootConfigurationStore store = Store("{a}", "{a}");
        BootManagerState current = (await store.ReadAsync(CancellationToken.None)).Manager;
        Assert.Null(await BootDefaultOrder.SetAsync(store, current, "{a}", ["{a}"], CancellationToken.None));
        Assert.Empty(store.Calls);

        FakeBootConfigurationStore wrong = Store("{a}", "{x}");
        BootManagerState wrongState = (await wrong.ReadAsync(CancellationToken.None)).Manager;
        Assert.Null(await BootDefaultOrder.SetAsync(wrong, wrongState, "{a}", ["{a}"], CancellationToken.None));
        Assert.Single(wrong.Calls);
        Assert.Equal(new[] { "{a}" }, wrong.DisplayOrder.ToArray());
        Assert.Empty(wrong.Violations);
    }

    [Fact]
    public async Task The_helper_puts_the_new_default_first_in_a_final_order_that_lacks_it_and_stops_at_the_first_error()
    {
        FakeBootConfigurationStore store = Store("{a}", "{a}");
        store.AddLoader("n", "partition=C:", "{b}");
        store.DisplayOrder.Remove("{b}");
        BootManagerState current = (await store.ReadAsync(CancellationToken.None)).Manager;
        Assert.Null(await BootDefaultOrder.SetAsync(store, current, "{b}", ["{a}"], CancellationToken.None));
        Assert.Equal(new[] { "{b}", "{a}" }, store.DisplayOrder.ToArray());

        FakeBootConfigurationStore failing = Store("{a}", "{a}");
        failing.AddLoader("n", "partition=C:", "{b}");
        failing.DisplayOrder.Remove("{b}");
        BootManagerState state = (await failing.ReadAsync(CancellationToken.None)).Manager;
        failing.FailNext = "bcdedit failed";
        string? error = await BootDefaultOrder.SetAsync(failing, state, "{b}", ["{b}"], CancellationToken.None);
        Assert.NotNull(error);
        Assert.Equal("{a}", failing.DefaultId); // the default did not change after a failed first write
        Assert.Empty(failing.Violations);
    }

    [Fact]
    public async Task Provisioning_and_undo_never_leave_the_default_outside_the_display_order()
    {
        var rig = new ProvisionRig();
        ProvisionResult provisioned = await rig.ProvisionAsync();
        Assert.True(provisioned.Ok, provisioned.Error);
        Assert.Empty(rig.World.Bcd.Violations);

        ProvisionResult undo = await rig.Provisioner.UndoAsync("E:", false, CancellationToken.None);
        Assert.True(undo.Ok, undo.Error);
        Assert.Empty(rig.World.Bcd.Violations);
        BootManagerState manager = (await rig.World.Bcd.ReadAsync(CancellationToken.None)).Manager;
        Assert.Contains(manager.DisplayOrder, id => BcdIds.Equal(id, manager.DefaultId));
    }

    [Fact]
    public async Task The_whole_lifecycle_keeps_the_default_in_the_order_at_every_write()
    {
        var rig = new VhdxRig();
        rig.Options.ReserveMb = 0;
        await rig.BootAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest())).Success);
        await rig.BootAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.FrozenRequest())).Success);
        await rig.BootUntilStableAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest())).Success);
        await rig.BootAsync();
        Assert.True((await rig.Provider.DiscardThawAsync(CancellationToken.None)).Success);
        await rig.BootAsync();
        Assert.True((await rig.Provider.RollbackBaselineAsync(1, CancellationToken.None)).Success);
        await rig.BootAsync();
        Assert.True((await rig.Provider.BootOnceAsync("service-os", CancellationToken.None)).Success);

        Assert.Empty(rig.World.Bcd.Violations);
    }
}
