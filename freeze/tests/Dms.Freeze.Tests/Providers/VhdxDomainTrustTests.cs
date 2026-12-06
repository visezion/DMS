using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Core.Providers.Vhdx.Install;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>
/// A frozen domain-joined PC returns to its baseline at every restart, so the machine account password Windows changes every 30 days would be forgotten (trust
/// relationship failed). The baseline gets Netlogon DisablePasswordChange = 1; an undo puts back only what DMS changed.
/// </summary>
public sealed class VhdxDomainTrustTests
{
    private const string Value = @"Services\Netlogon\Parameters\DisablePasswordChange";

    private static ProvisionRig DomainRig()
    {
        var rig = new ProvisionRig();
        rig.Info.Facts = rig.Info.Facts with { DomainJoined = true };
        return rig;
    }

    private static ProvisionRecord Record(ProvisionRig rig) =>
        System.Text.Json.JsonSerializer.Deserialize<ProvisionRecord>(System.Text.Encoding.UTF8.GetString(rig.World.ReadAllBytes(@"E:\DMSNative\provision.json")!))!;

    [Fact]
    public async Task A_domain_joined_baseline_gets_DisablePasswordChange_and_the_result_says_so()
    {
        var rig = DomainRig();
        ProvisionResult result = await rig.ProvisionAsync();

        Assert.True(result.Ok, result.Error);
        Assert.True(result.DomainPasswordChangeDisabled);
        Assert.Equal(1, rig.Offline.Registry[Value]);
        Assert.Contains(@"Services\Netlogon\Parameters\DisablePasswordChange=1", rig.Offline.Dwords);
        Assert.Contains("DisablePasswordChange = 1", result.Steps.Last(s => s.Name == "offline_prepare").Detail);
        ProvisionRecord record = Record(rig);
        Assert.NotNull(record.DomainPasswordChange);
        Assert.True(record.DomainPasswordChange!.DmsSet);
        Assert.Null(record.DomainPasswordChange.Previous);
        // the identifier was sealed after this change, so the child accepts the baseline
        Assert.Equal(rig.World.GetIdentifiers(@"E:\DMSNative\base\base-v1.vhdx").Identifier.ToString(), rig.Control()!.Versions.Single().Identifier);
    }

    [Fact]
    public async Task A_PC_that_is_not_domain_joined_is_left_alone()
    {
        var rig = new ProvisionRig();
        ProvisionResult result = await rig.ProvisionAsync();

        Assert.True(result.Ok, result.Error);
        Assert.False(result.DomainPasswordChangeDisabled);
        Assert.DoesNotContain(rig.Offline.Dwords, d => d.Contains("DisablePasswordChange"));
        Assert.Null(Record(rig).DomainPasswordChange);
    }

    [Fact]
    public async Task An_unreadable_domain_membership_is_not_treated_as_joined()
    {
        var rig = new ProvisionRig();
        rig.Info.Facts = rig.Info.Facts with { DomainJoined = null };
        Assert.False((await rig.ProvisionAsync()).DomainPasswordChangeDisabled);
        Assert.DoesNotContain(rig.Offline.Registry.Keys, k => k.Contains("Netlogon"));
    }

    [Fact]
    public async Task The_image_path_does_not_ask_this_PC_because_the_image_is_not_joined()
    {
        var rig = DomainRig();
        ProvisionResult result = await rig.ProvisionAsync(new ProvisionRequest { BasePath = ProvisionRig.Source, DomainJoined = false });
        Assert.True(result.Ok, result.Error);
        Assert.False(result.DomainPasswordChangeDisabled);
        Assert.DoesNotContain(rig.Offline.Dwords, d => d.Contains("DisablePasswordChange"));
    }

    [Fact]
    public async Task Undo_restores_the_previous_value_when_DMS_set_it()
    {
        var rig = DomainRig();
        rig.Offline.Registry[Value] = 0; // the administrator had it explicitly off
        Assert.True((await rig.ProvisionAsync()).Ok);
        Assert.Equal(1, rig.Offline.Registry[Value]);
        Assert.Equal(0, Record(rig).DomainPasswordChange!.Previous);

        ProvisionResult undo = await rig.Provisioner.UndoAsync("E:", false, CancellationToken.None);

        Assert.True(undo.Ok, undo.Error);
        Assert.Equal(0, rig.Offline.Registry[Value]);
        Assert.Equal("performed", ProvisionRig.Status(undo, "domain_password_change"));
        Assert.False(rig.Offline.Attached);
    }

    [Fact]
    public async Task Undo_removes_the_value_when_it_did_not_exist_before()
    {
        var rig = DomainRig();
        Assert.True((await rig.ProvisionAsync()).Ok);

        ProvisionResult undo = await rig.Provisioner.UndoAsync("E:", false, CancellationToken.None);

        Assert.True(undo.Ok, undo.Error);
        Assert.False(rig.Offline.Registry.ContainsKey(Value));
        Assert.Contains(Value, rig.Offline.Deleted);
    }

    [Fact]
    public async Task Undo_leaves_a_value_the_administrator_already_had_at_1()
    {
        var rig = DomainRig();
        rig.Offline.Registry[Value] = 1;
        ProvisionResult result = await rig.ProvisionAsync();
        Assert.True(result.Ok, result.Error);
        Assert.True(result.DomainPasswordChangeDisabled);
        Assert.False(Record(rig).DomainPasswordChange!.DmsSet);
        Assert.DoesNotContain(rig.Offline.Dwords, d => d.Contains("DisablePasswordChange")); // nothing written

        int opens = rig.Offline.Opens;
        ProvisionResult undo = await rig.Provisioner.UndoAsync("E:", false, CancellationToken.None);

        Assert.True(undo.Ok, undo.Error);
        Assert.Equal(1, rig.Offline.Registry[Value]);
        Assert.Equal(opens, rig.Offline.Opens); // the baseline is not even opened
        Assert.DoesNotContain(undo.Steps, s => s.Name == "domain_password_change");
    }

    [Fact]
    public async Task Undo_does_not_overwrite_a_value_somebody_changed_since()
    {
        var rig = DomainRig();
        Assert.True((await rig.ProvisionAsync()).Ok);
        rig.Offline.Registry[Value] = 0;

        ProvisionResult undo = await rig.Provisioner.UndoAsync("E:", false, CancellationToken.None);

        Assert.True(undo.Ok, undo.Error);
        Assert.Equal(0, rig.Offline.Registry[Value]);
        Assert.Empty(rig.Offline.Deleted);
    }

    [Fact]
    public async Task A_failed_restore_is_a_warning_and_never_stops_the_uninstall()
    {
        var rig = DomainRig();
        Assert.True((await rig.ProvisionAsync()).Ok);
        rig.Offline.DeleteError = "hive busy";

        ProvisionResult undo = await rig.Provisioner.UndoAsync("E:", false, CancellationToken.None);

        Assert.True(undo.Ok, undo.Error);
        Assert.Equal("warning", ProvisionRig.Status(undo, "domain_password_change"));
        Assert.False(rig.World.Exists(rig.World.P("child-a.vhdx")));
        Assert.Null(rig.Control());
        Assert.False(rig.Offline.Attached);
    }

    [Fact]
    public async Task Undo_skips_the_restore_while_the_baseline_is_in_use()
    {
        var rig = DomainRig();
        Assert.True((await rig.ProvisionAsync()).Ok);
        rig.Host.InUse.Add(@"E:\DMSNative\base\base-v1.vhdx");

        ProvisionResult undo = await rig.Provisioner.UndoAsync("E:", false, CancellationToken.None);

        Assert.True(undo.Ok, undo.Error);
        Assert.Equal("warning", ProvisionRig.Status(undo, "domain_password_change"));
        Assert.Equal(1, rig.Offline.Registry[Value]);
    }

    [Fact]
    public async Task Undo_dry_run_plans_the_restore_and_changes_nothing()
    {
        var rig = DomainRig();
        Assert.True((await rig.ProvisionAsync()).Ok);
        int opens = rig.Offline.Opens;

        ProvisionResult plan = await rig.Provisioner.UndoAsync("E:", true, CancellationToken.None);

        Assert.Equal("planned", ProvisionRig.Status(plan, "domain_password_change"));
        Assert.Equal(opens, rig.Offline.Opens);
        Assert.Equal(1, rig.Offline.Registry[Value]);
    }

    [Fact]
    public async Task A_failed_write_fails_the_provisioning_instead_of_leaving_a_baseline_that_loses_the_domain()
    {
        var rig = DomainRig();
        rig.Offline.ReadError = "reg query failed";
        ProvisionResult result = await rig.ProvisionAsync();
        Assert.False(result.Ok);
        Assert.Contains("machine account password", result.Error);
        Assert.False(rig.Offline.Attached);
    }

    [Fact]
    public async Task Power_loss_between_recording_and_writing_keeps_the_original_value_for_undo()
    {
        int steps;
        {
            var probe = DomainRig();
            await probe.ProvisionAsync();
            steps = probe.World.Ops;
        }

        for (int crash = 1; crash <= steps; crash++)
        {
            var r = DomainRig();
            r.Offline.Registry[Value] = 0;
            r.World.CrashAt = crash;
            try
            {
                await r.ProvisionAsync();
            }
            catch (PowerLossException)
            {
            }

            r.World.CrashAt = null;
            r.Offline.CloseError = null;
            Assert.True((await r.ProvisionAsync()).Ok, $"crash {crash}");
            Assert.Equal(0, Record(r).DomainPasswordChange!.Previous);
            Assert.Equal(1, r.Offline.Registry[Value]);

            ProvisionResult undo = await r.Provisioner.UndoAsync("E:", false, CancellationToken.None);
            Assert.True(undo.Ok, $"crash {crash}: {undo.Error}");
            Assert.Equal(0, r.Offline.Registry[Value]);
        }
    }

    [Theory]
    [InlineData(true, 0, true)] // domain joined: DMS set it
    [InlineData(true, 1, true)] // the baseline already had it
    [InlineData(false, 0, false)] // not domain joined: no record, nothing is claimed
    public async Task The_provider_reports_the_domain_secret_as_handled_only_when_the_record_says_so(bool domain, int existing, bool handled)
    {
        var rig = new ProvisionRig();
        rig.Info.Facts = rig.Info.Facts with { DomainJoined = domain };
        if (existing == 1)
        {
            rig.Offline.Registry[Value] = 1;
        }

        Assert.True((await rig.ProvisionAsync()).Ok);
        rig.World.Boot();
        var links = new VhdxStateLinks(rig.Dirs, @"C:\ProgramData\DMS\Freeze", @"C:\ProgramData\DMS\Agent\state");
        await links.EnsureAsync(@"E:\DMSNative\persist", CancellationToken.None);
        var manager = new VhdxSessionManager(rig.World.CrashingBcd, rig.World, rig.World, rig.Info, new FakeRegistry().Set(VhdxOptions.RegistryKey, VhdxOptions.ExpandOnMountValue, 4),
            new FakePlatform(), rig.Clock, links, new VhdxOptions());
        var provider = new VhdxProtectionProvider(manager, new FakePlatform(), rig.Info);
        await provider.OnEngineStartAsync(CancellationToken.None);

        Core.Providers.ProviderState state = await provider.ReadStateAsync(["C:"], CancellationToken.None);

        Assert.Equal(handled, state.Exclusions!.PersistDomainSecretNext);
        Assert.Equal(handled, state.Exclusions.PersistDomainSecretCurrent);
    }

    [Fact]
    public async Task The_preflight_says_DMS_handles_the_machine_account_password()
    {
        var rig = DomainRig();
        PreflightReport report = await new NativePreflight(rig.Info, new FakePlatform(), new FakeInstallHost(rig.World), rig.World, new VhdxOptions())
            .RunAsync(new InstallRequest { HostVolume = "E:" }, CancellationToken.None);
        InstallCheck check = report.Checks.Single(c => c.Id == "domain_join");
        Assert.Equal("warn", check.Status);
        Assert.Contains("DMS handles", check.Detail);
        Assert.Contains("DisablePasswordChange", check.Detail);
    }

    [Fact]
    public async Task Convert_records_the_flag_in_the_install_state_and_the_result()
    {
        var rig = new InstallRig();
        rig.Rig.Info.Facts = rig.Rig.Info.Facts with { DomainJoined = true };
        InstallResult result = await rig.RunAsync();

        Assert.True(result.Ok, result.Error);
        Assert.True(result.DomainPasswordChangeDisabled);
        Assert.True(rig.State()!.DomainPasswordChangeDisabled);
        Assert.Equal(1, rig.Rig.Offline.Registry[Value]);

        var plain = new InstallRig();
        InstallResult other = await plain.RunAsync();
        Assert.True(other.Ok, other.Error);
        Assert.False(other.DomainPasswordChangeDisabled);
        Assert.False(plain.State()!.DomainPasswordChangeDisabled);
    }
}
