using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>Student-facing hardening (0.4.4): no boot menu, boot-once recovery, the host volume hidden, \DMSNative locked.</summary>
public sealed class VhdxHardeningTests
{
    private static async Task<BootStoreSnapshot> Bcd(VhdxRig rig) => await rig.World.Bcd.ReadAsync(CancellationToken.None);

    private static async Task AssertMenuIs(VhdxRig rig, string? entry)
    {
        BootStoreSnapshot bcd = await Bcd(rig);
        Assert.Equal(new[] { entry }, bcd.Manager.DisplayOrder.ToArray());
        Assert.Equal(entry, bcd.Manager.DefaultId);
        Assert.Equal(0, bcd.Manager.TimeoutSeconds);
    }

    // ------------------------------------------------------------------ no boot menu

    [Fact]
    public async Task The_menu_shows_only_the_entry_that_boots_next_at_every_default_switch()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        VhdxControl control = rig.Control();
        await AssertMenuIs(rig, control.EntryFrozen);

        await rig.ConfigureAsync(VhdxRig.ThawRequest());           // frozen -> thaw
        await AssertMenuIs(rig, control.EntryThaw);
        await rig.BootAsync();
        await rig.ConfigureAsync(VhdxRig.FrozenRequest());         // thaw -> transition
        // step 1 of the refreeze: the transition entry boots next, and the frozen entry stays in the order (an older engine in the transition session may not know the display order)
        BootStoreSnapshot step1 = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Equal(new[] { control.EntryTransition, control.EntryFrozen }, step1.Manager.DisplayOrder.ToArray());
        Assert.Equal(control.EntryTransition, step1.Manager.DefaultId);
        Assert.Equal(0, step1.Manager.TimeoutSeconds);
        await rig.BootAsync();                                     // transition: step 2 sets the frozen entry
        await AssertMenuIs(rig, control.EntryFrozen);
        await rig.BootAsync();
        Assert.True((await rig.Provider.RollbackBaselineAsync(1, CancellationToken.None)).Success); // rollback
        await AssertMenuIs(rig, control.EntryFrozen);
        await rig.BootAsync();

        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        await rig.BootAsync();
        Assert.True((await rig.Provider.DiscardThawAsync(CancellationToken.None)).Success); // discard
        await AssertMenuIs(rig, control.EntryFrozen);
        Assert.Empty(rig.World.Bcd.Violations); // the default was never outside the display order, at any write
    }

    [Fact]
    public async Task Other_entries_in_the_menu_or_a_timeout_are_drift_repaired_and_reported_as_a_warning()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        VhdxControl control = rig.Control();
        rig.World.Bcd.DisplayOrder.Add(rig.OriginalEntry);
        rig.World.Bcd.Timeout = 10;

        ProviderState before = await rig.ReadAsync();
        Assert.Contains(before.Problems, p => p.Code == ErrorCodes.BootConfigurationTampered && p.Critical && p.Message.Contains("menu"));
        Assert.False(before.Boot!.BootEntries.Consistent);

        rig.Clock.Advance(TimeSpan.FromMinutes(5));
        await rig.Provider.MaintainAsync(CancellationToken.None);

        await AssertMenuIs(rig, control.EntryFrozen);
        Assert.NotNull((await Bcd(rig)).Find(rig.OriginalEntry)); // still in the store
        ProviderState after = await rig.ReadAsync();
        ProviderProblem warning = Assert.Single(after.Problems, p => p.Code == ErrorCodes.BootConfigurationTampered);
        Assert.False(warning.Critical);
        Assert.Contains("repaired at", warning.Message);
        Assert.True(after.Boot!.BootEntries.Consistent);
    }

    [Fact]
    public async Task A_non_zero_timeout_alone_is_repaired()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        rig.World.Bcd.Timeout = 5;
        rig.Clock.Advance(TimeSpan.FromMinutes(5));
        await rig.Provider.MaintainAsync(CancellationToken.None);
        Assert.Equal(0, (await Bcd(rig)).Manager.TimeoutSeconds);
    }

    [Fact]
    public async Task A_copied_entry_that_bcdedit_added_to_the_menu_is_removed_from_it()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        VhdxControl control = rig.Control();
        await rig.World.Bcd.DeleteEntryAsync(control.EntryThaw!, CancellationToken.None);
        control.EntryThaw = null;
        rig.SaveControl(control);

        Assert.True((await rig.ConfigureAsync(VhdxRig.FrozenRequest())).Success); // adopts nothing, copies the thaw entry (bcdedit /copy adds it to displayorder)
        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        BootStoreSnapshot bcd = await Bcd(rig);
        Assert.Single(bcd.Manager.DisplayOrder);
    }

    // ------------------------------------------------------------------ provisioning: menu, undo

    [Fact]
    public async Task Provisioning_hides_the_menu_remembers_the_old_order_and_undo_restores_it()
    {
        var rig = new ProvisionRig();
        rig.World.Bcd.DisplayOrder.Add("{aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa}"); // an unknown entry that no longer exists is not restored
        string other = rig.World.Bcd.AddLoader("Another OS", "partition=D:");
        BootStoreSnapshot before = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        string[] order = before.Manager.DisplayOrder.ToArray();

        ProvisionResult result = await rig.ProvisionAsync();
        Assert.True(result.Ok, result.Error);
        Assert.Equal("performed", ProvisionRig.Status(result, "menu_order"));
        Assert.Contains("boot-once service-os", result.Steps.Single(s => s.Name == "service_os_entry").Detail);
        BootStoreSnapshot hidden = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Single(hidden.Manager.DisplayOrder);
        Assert.Equal(0, hidden.Manager.TimeoutSeconds);

        ProvisionResult dry = await rig.Provisioner.UndoAsync("E:", dryRun: true, CancellationToken.None);
        Assert.Contains(dry.Steps, s => s.Name == "menu_order" && s.Status == "planned");
        Assert.Single((await rig.World.Bcd.ReadAsync(CancellationToken.None)).Manager.DisplayOrder);

        ProvisionResult undo = await rig.Provisioner.UndoAsync("E:", false, CancellationToken.None);
        Assert.True(undo.Ok, undo.Error);
        BootStoreSnapshot restored = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Equal(order.Where(id => restored.Find(id) is not null).ToArray(), restored.Manager.DisplayOrder.ToArray());
        Assert.Contains(rig.ServiceOs, restored.Manager.DisplayOrder);
        Assert.Contains(other, restored.Manager.DisplayOrder);
        Assert.Equal(30, restored.Manager.TimeoutSeconds);
        Assert.Equal(rig.ServiceOs, restored.Manager.DefaultId);
    }

    [Fact]
    public async Task A_dry_run_plans_the_menu_and_the_folder_lock()
    {
        var rig = new ProvisionRig();
        ProvisionResult plan = await rig.ProvisionAsync(new Dms.Freeze.Core.Providers.Vhdx.ProvisionRequest { BasePath = ProvisionRig.Source, DryRun = true });
        Assert.Equal("planned", ProvisionRig.Status(plan, "menu_order"));
        Assert.Equal("planned", ProvisionRig.Status(plan, "menu_timeout"));
        Assert.Equal("planned", ProvisionRig.Status(plan, "lock_folder"));
        Assert.Equal(0, rig.Security.Locks);
    }

    [Fact]
    public async Task A_failing_folder_lock_stops_the_provisioning_before_anything_is_changed_in_the_boot_configuration()
    {
        var rig = new ProvisionRig();
        rig.Security.LockError = "access denied";
        ProvisionResult result = await rig.ProvisionAsync();
        Assert.False(result.Ok);
        Assert.Contains("access denied", result.Error);
        Assert.Equal(rig.ServiceOs, (await rig.World.Bcd.ReadAsync(CancellationToken.None)).Manager.DefaultId);
        Assert.Single((await rig.World.Bcd.ReadAsync(CancellationToken.None)).OsLoaders);
    }

    // ------------------------------------------------------------------ boot once

    [Fact]
    public async Task Boot_once_service_os_sets_the_boot_sequence_to_the_remembered_loader_and_the_upkeep_leaves_it()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();

        ProviderOpResult result = await rig.Provider.BootOnceAsync("service-os", CancellationToken.None);

        Assert.True(result.Success, result.Message);
        Assert.Equal(new[] { rig.OriginalEntry }, rig.World.Bcd.BootSequence.ToArray());
        rig.Clock.Advance(TimeSpan.FromMinutes(5));
        await rig.Provider.MaintainAsync(CancellationToken.None);
        Assert.Equal(new[] { rig.OriginalEntry }, rig.World.Bcd.BootSequence.ToArray()); // not cleared as foreign
        Assert.True((await rig.ReadAsync()).Boot!.BootEntries.Consistent);
        await AssertMenuIs(rig, rig.Control().EntryFrozen); // the menu is still hidden

        rig.World.Boot(); // the next restart: the boot manager takes the sequence and boots the service OS once
        Assert.Null(rig.World.Running);
        Assert.Empty(rig.World.Bcd.BootSequence);
    }

    // ------------------------------------------------------------------ the recovery provider's one-time WinPE boot (0.6.1)

    private const string RecoveryDevice = @"ramdisk=[C:]\DMSRecovery\winpe\boot.wim,{ramdiskoptions}";

    private static void RecordPendingOp(VhdxRig rig, string? entryId)
    {
        var op = new Dms.Freeze.Core.Providers.Recovery.PendingOp { Op = "reimage", Nonce = "n1", EntryId = entryId };
        string path = Path.Combine(rig.World.HostRoot, "DMSRecovery", "pending-op.json");
        Assert.Null(rig.World.WriteAllBytes(path, System.Text.Encoding.UTF8.GetBytes(System.Text.Json.JsonSerializer.Serialize(op, FreezeJson.Indented))));
    }

    private static async Task<string[]> SequenceAfterUpkeepAsync(VhdxRig rig, params string[] sequence)
    {
        await rig.World.Bcd.SetBootSequenceAsync(sequence, CancellationToken.None);
        rig.Clock.Advance(TimeSpan.FromMinutes(5));
        await rig.Provider.MaintainAsync(CancellationToken.None);

        return (await Bcd(rig)).Manager.BootSequence.ToArray();
    }

    [Fact]
    public async Task The_upkeep_leaves_the_one_time_boot_of_the_recovery_entry_the_recovery_provider_recorded()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        string entry = rig.World.Bcd.AddLoader(Dms.Freeze.Core.Providers.Recovery.RecoveryPaths.EntryDescription, RecoveryDevice);
        RecordPendingOp(rig, entry);

        Assert.Equal(new[] { entry }, await SequenceAfterUpkeepAsync(rig, entry));
    }

    [Fact]
    public async Task A_recovery_looking_entry_without_a_recorded_pending_operation_is_still_foreign()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        string entry = rig.World.Bcd.AddLoader(Dms.Freeze.Core.Providers.Recovery.RecoveryPaths.EntryDescription, RecoveryDevice);

        Assert.Empty(await SequenceAfterUpkeepAsync(rig, entry)); // description text alone proves nothing
    }

    [Fact]
    public async Task A_pending_operation_that_names_another_entry_does_not_allow_a_recovery_looking_one()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        string entry = rig.World.Bcd.AddLoader(Dms.Freeze.Core.Providers.Recovery.RecoveryPaths.EntryDescription, RecoveryDevice);
        RecordPendingOp(rig, "{" + Guid.NewGuid() + "}");

        Assert.Empty(await SequenceAfterUpkeepAsync(rig, entry));
    }

    [Fact]
    public async Task A_recorded_entry_that_no_longer_boots_the_recovery_ramdisk_is_cleared_as_tampering()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        string wrongDevice = rig.World.Bcd.AddLoader(Dms.Freeze.Core.Providers.Recovery.RecoveryPaths.EntryDescription, "partition=D:");
        RecordPendingOp(rig, wrongDevice);
        Assert.Empty(await SequenceAfterUpkeepAsync(rig, wrongDevice));

        string renamed = rig.World.Bcd.AddLoader("Something else", RecoveryDevice);
        RecordPendingOp(rig, renamed);
        Assert.Empty(await SequenceAfterUpkeepAsync(rig, renamed));
    }

    [Fact]
    public async Task A_corrupt_pending_operation_file_never_allows_a_foreign_boot_sequence()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        string entry = rig.World.Bcd.AddLoader(Dms.Freeze.Core.Providers.Recovery.RecoveryPaths.EntryDescription, RecoveryDevice);
        rig.World.WriteAllBytes(Path.Combine(rig.World.HostRoot, "DMSRecovery", "pending-op.json"), "{ not json"u8.ToArray());

        Assert.Empty(await SequenceAfterUpkeepAsync(rig, entry));
    }

    [Fact]
    public async Task A_sequence_that_mixes_the_recovery_entry_with_a_foreign_one_is_cleared()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        string entry = rig.World.Bcd.AddLoader(Dms.Freeze.Core.Providers.Recovery.RecoveryPaths.EntryDescription, RecoveryDevice);
        string foreign = rig.World.Bcd.AddLoader("Foreign OS", "partition=D:");
        RecordPendingOp(rig, entry);

        Assert.Empty(await SequenceAfterUpkeepAsync(rig, entry, foreign));
    }

    [Fact]
    public async Task Boot_once_is_refused_for_unknown_targets_a_missing_original_and_a_baseline_booted_directly()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        Assert.Equal("unknown_target", (await rig.Provider.BootOnceAsync("winre", CancellationToken.None)).Details!["reason"]);

        VhdxControl control = rig.Control();
        control.EntryOriginal = null;
        rig.SaveControl(control);
        Assert.Equal("original_entry_missing", (await rig.Provider.BootOnceAsync("service-os", CancellationToken.None)).Details!["reason"]);
        Assert.Empty(rig.World.Bcd.BootSequence);

        var direct = new VhdxRig();
        direct.World.Bcd.DefaultId = direct.World.Bcd.AddLoader("base direct", @"vhd=[E:]\DMSNative\base\base-v1.vhdx");
        direct.World.Boot();
        direct.NewService();
        int ops = direct.World.Ops;
        Assert.Equal("baseline_booted_directly", (await direct.Provider.BootOnceAsync("service-os", CancellationToken.None)).Details!["reason"]);
        Assert.Equal(ops, direct.World.Ops);
    }

    [Fact]
    public async Task The_console_boot_once_command_works_from_the_service_os()
    {
        var rig = new ProvisionRig();
        await rig.ProvisionAsync();
        var io = new Dms.Freeze.Tests.Cli.FakeConsoleIo();
        var app = new Dms.Freeze.Console.ConsoleApp(io, null, () => rig.Provisioner);

        Assert.Equal(0, await app.RunAsync(["vhdx", "boot-once", "service-os"], CancellationToken.None));
        Assert.Equal(new[] { rig.ServiceOs }, rig.World.Bcd.BootSequence.ToArray());
        Assert.Contains("boots the service OS once", io.OutWriter.ToString());

        Assert.Equal(1, await app.RunAsync(["vhdx", "boot-once", "nope"], CancellationToken.None));
        Assert.Equal(2, await app.RunAsync(["vhdx", "boot-once"], CancellationToken.None));
    }

    // ------------------------------------------------------------------ hide the host volume

    private static int Bit(char letter) => 1 << (char.ToUpperInvariant(letter) - 'A');

    [Fact]
    public async Task A_thaw_session_hides_the_host_volume_and_keeps_the_other_hidden_drives()
    {
        var rig = new VhdxRig();
        rig.Registry.Set(VhdxOptions.NoDrivesKey, VhdxOptions.NoDrivesValue, Bit('Z')); // an administrator already hides Z:
        await rig.BootAsync();
        Assert.Equal(Bit('Z'), rig.Registry.GetDword(VhdxOptions.NoDrivesKey, VhdxOptions.NoDrivesValue)); // a frozen session cannot persist it: untouched
        BootReadinessCheck frozen = (await rig.ReadAsync()).Boot!.Readiness.Single(c => c.Id == "host_volume_hidden");
        Assert.False(frozen.Ok);
        Assert.Contains("thaw session", frozen.Detail);

        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        await rig.BootAsync(); // the thaw session

        int mask = rig.Registry.GetDword(VhdxOptions.NoDrivesKey, VhdxOptions.NoDrivesValue)!.Value;
        Assert.Equal(Bit('Z') | Bit('E'), mask); // E: is the host volume in this session, the old bit is kept
        Assert.Equal(Bit('E'), rig.Registry.GetDword(VhdxOptions.NoDrivesKey, VhdxOptions.NoViewOnDriveValue)); // and Explorer refuses to open it
        Assert.True((await rig.ReadAsync()).Boot!.Readiness.Single(c => c.Id == "host_volume_hidden").Ok);
    }

    [Fact]
    public async Task Refreezing_prepares_the_hiding_so_it_travels_into_the_next_baseline_and_not_hidden_never_blocks_freezing()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.ThawRequest())).Success);
        await rig.BootAsync();
        rig.Registry.Set(VhdxOptions.NoDrivesKey, VhdxOptions.NoDrivesValue, 0); // not hidden, whatever the reason

        ProviderOpResult freeze = await rig.ConfigureAsync(VhdxRig.FrozenRequest());

        Assert.True(freeze.Success, freeze.Message);
        Assert.Contains(freeze.Steps, s => s.Name == "host_volume_hidden" && s.Ok);
        Assert.Equal(Bit('E'), rig.Registry.GetDword(VhdxOptions.NoDrivesKey, VhdxOptions.NoDrivesValue));
    }

    [Fact]
    public async Task A_frozen_device_that_is_not_hidden_can_still_be_configured_frozen()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        Assert.True((await rig.ConfigureAsync(VhdxRig.FrozenRequest())).Success);
        Assert.True((await rig.Provider.PreflightProtectionAsync(["C:"], CancellationToken.None)).Success);
    }

    // ------------------------------------------------------------------ lock \DMSNative

    [Fact]
    public async Task The_folder_lock_is_reapplied_at_every_start_in_every_dms_session()
    {
        var rig = new VhdxRig();
        rig.Security.Locked = false; // somebody (or Windows) opened the folder
        await rig.BootAsync();
        Assert.True(rig.Security.Locked);
        Assert.Equal(1, rig.Security.Locks);
        Assert.Equal(@"E:\DMSNative", rig.Security.Paths.First());
        Assert.True((await rig.ReadAsync()).Boot!.Readiness.Single(c => c.Id == "dmsnative_acl_locked").Ok);

        await rig.BootAsync(); // already locked: nothing to do
        Assert.Equal(1, rig.Security.Locks);

        await rig.ConfigureAsync(VhdxRig.ThawRequest());
        rig.Security.Locked = false;
        await rig.BootAsync(); // thaw session
        Assert.Equal(2, rig.Security.Locks);
        await rig.ConfigureAsync(VhdxRig.FrozenRequest());
        rig.Security.Locked = false;
        await rig.BootAsync(); // transition session
        Assert.Equal(3, rig.Security.Locks);
    }

    [Fact]
    public async Task The_upkeep_relocks_a_folder_that_was_opened_during_the_session()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        rig.Security.Locked = false;
        rig.Clock.Advance(TimeSpan.FromMinutes(10));

        await rig.Provider.MaintainAsync(CancellationToken.None);

        Assert.True(rig.Security.Locked);
    }

    [Fact]
    public async Task A_failed_lock_never_throws_and_shows_as_a_failed_readiness_item_that_does_not_block()
    {
        var rig = new VhdxRig();
        rig.Security.Locked = false;
        rig.Security.LockError = "access denied";
        await rig.BootAsync(); // must not throw

        BootReadinessCheck acl = (await rig.ReadAsync()).Boot!.Readiness.Single(c => c.Id == "dmsnative_acl_locked");
        Assert.False(acl.Ok);
        Assert.True((await rig.ConfigureAsync(VhdxRig.FrozenRequest())).Success);
    }

    [Fact]
    public async Task A_baseline_booted_directly_is_never_locked_or_hidden()
    {
        var rig = new VhdxRig();
        rig.Security.Locked = false;
        rig.World.Bcd.DefaultId = rig.World.Bcd.AddLoader("base direct", @"vhd=[E:]\DMSNative\base\base-v1.vhdx");
        rig.World.Boot();
        rig.NewService();
        await rig.Provider.OnEngineStartAsync(CancellationToken.None);
        rig.Clock.Advance(TimeSpan.FromMinutes(10));
        await rig.Provider.MaintainAsync(CancellationToken.None);
        Assert.Equal(0, rig.Security.Locks);
        Assert.Null(rig.Registry.GetDword(VhdxOptions.NoDrivesKey, VhdxOptions.NoDrivesValue));
    }

    [Fact]
    public void The_acl_evaluation_accepts_only_system_and_administrators_with_blocked_inheritance()
    {
        AclRule system = new(DmsNativeAcl.System, "FullControl", true, false);
        AclRule admins = new(DmsNativeAcl.Administrators, "FullControl", true, false);
        Assert.True(DmsNativeAcl.Evaluate(true, [system, admins]).Locked);
        Assert.False(DmsNativeAcl.Evaluate(false, [system, admins]).Locked);                                  // inherits
        Assert.False(DmsNativeAcl.Evaluate(true, [system, admins, new AclRule("S-1-5-32-545", "Read", true, false)]).Locked); // Users
        Assert.False(DmsNativeAcl.Evaluate(true, [system, admins, new AclRule("S-1-5-11", "Read", true, false)]).Locked);     // Authenticated Users
        Assert.False(DmsNativeAcl.Evaluate(true, [system, admins, new AclRule("S-1-1-0", "Read", true, false)]).Locked);      // Everyone
        Assert.False(DmsNativeAcl.Evaluate(true, [system]).Locked);                                            // administrators missing
        Assert.False(DmsNativeAcl.Evaluate(true, [system, new AclRule(DmsNativeAcl.Administrators, "ReadAndExecute", true, false)]).Locked);
    }

    [Fact]
    public async Task The_readiness_items_are_reported_and_both_are_advisory()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        var readiness = (await rig.ReadAsync()).Boot!.Readiness;
        Assert.Contains(readiness, c => c.Id == "host_volume_hidden");
        Assert.Contains(readiness, c => c.Id == "dmsnative_acl_locked");
    }
}
