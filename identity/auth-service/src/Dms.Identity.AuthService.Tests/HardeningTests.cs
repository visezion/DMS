using System.Text;
using Dms.Identity.AuthService.Config;
using Dms.Identity.AuthService.Directory;
using Dms.Identity.AuthService.Logon;
using Dms.Identity.AuthService.Tests.Support;

namespace Dms.Identity.AuthService.Tests;

/// <summary>Half-provisioned versus DMS-disabled accounts, multi-DC password alignment and the password-policy group.</summary>
public sealed class HardeningTests
{
    private const string GroupDn = "CN=DMS OpenLDAP Password Policy,CN=Users,DC=lab,DC=test";
    private const string GoodPassword = "Good-Pass!2026x";

    private static int Uac(Harness h, string sam, FakeServer? server = null) =>
        int.Parse((server ?? h.World.Ad).Entries[h.AdDn(sam)]["userAccountControl"][0]);

    private static void AddGroup(Harness h, params string[] members)
    {
        var attrs = new List<(string, string)> { ("objectClass", "group"), ("sAMAccountName", "DMS OpenLDAP Password Policy") };
        attrs.AddRange(members.Select(m => ("member", m)));
        h.World.Ad.Add(GroupDn, attrs.ToArray());
    }

    // ---- half-provisioned versus disabled ----------------------------------------------------------

    [Theory]
    [InlineData(null)]
    [InlineData("")]
    [InlineData("   ")]
    public async Task Disabled_DMS_created_account_without_marker_is_completed_and_enabled(string? marker)
    {
        var h = new Harness();
        h.AddAdUser("jdoe", marker, adPassword: null, uac: 514, dmsCreated: true);

        var res = await h.VerifyAsync(Harness.Request());

        Assert.Equal(LogonStatus.Aligned, res.Status);
        Assert.Equal("half_provisioned_completed", res.Reason);
        Assert.Equal(512, Uac(h, "jdoe"));
        Assert.Equal(Secrets.UserPassword, h.World.Ad.Passwords[h.AdDn("jdoe")]);
        Assert.Equal("dms-pwd:20261101090000Z", h.World.Ad.Entries[h.AdDn("jdoe")]["adminDescription"][0]);
    }

    [Theory]
    [InlineData("dms-off:1796000000", true)]
    [InlineData("dms-pwd:20261101090000Z", true)]
    [InlineData("disabled by helpdesk ticket 42", true)]
    [InlineData("dms-off:1796000000", false)]
    [InlineData("dms-pwd:20261101090000Z", false)]
    [InlineData(null, false)] // an administrator's own account without our creation tag
    [InlineData("", false)]
    public async Task Disabled_account_with_any_other_marker_or_without_creation_tag_stays_refused(string? marker, bool dmsCreated)
    {
        var h = new Harness();
        h.AddAdUser("jdoe", marker, adPassword: "old", uac: 514, dmsCreated: dmsCreated);

        var res = await h.VerifyAsync(Harness.Request());

        Assert.Equal(LogonStatus.Disabled, res.Status);
        Assert.Equal("ad_account_disabled", res.Reason);
        Assert.Empty(h.World.AdWrites);
        Assert.Equal(514, Uac(h, "jdoe"));
    }

    [Fact]
    public async Task Creation_tags_the_account_so_it_can_be_recognised_later()
    {
        var h = new Harness();
        await h.VerifyAsync(Harness.Request());
        var entry = h.World.Ad.Entries[h.AdDn("jdoe")];
        Assert.Equal(SambaDirectory.ProvisionTagValue, entry[SambaDirectory.ProvisionTagAttribute][0]);
    }

    [Fact]
    public async Task A_failed_second_step_of_creation_no_longer_locks_the_user_out_forever()
    {
        var h = new Harness(seedUser: false);
        h.AddLdapUser("jdoe", "weak", "20261101090000Z");

        // First sign-in: the account is created, but AD refuses the password, so the account stays disabled.
        var first = await h.VerifyAsync(Harness.Request(password: "weak"));
        Assert.Equal(LogonStatus.Unavailable, first.Status);
        Assert.Equal("ad_rejected_password", first.Reason);
        Assert.Equal(514, Uac(h, "jdoe"));

        // The user changes the OpenLDAP password to an acceptable one: the next sign-in completes the account.
        h.World.OpenLdap.Passwords[Harness.UserDn] = GoodPassword;
        var second = await h.VerifyAsync(Harness.Request(password: GoodPassword));

        Assert.Equal(LogonStatus.Aligned, second.Status);
        Assert.Equal(512, Uac(h, "jdoe"));
        Assert.Equal(GoodPassword, h.World.Ad.Passwords[h.AdDn("jdoe")]);
        // And from then on it is an ordinary account.
        Assert.Equal(LogonStatus.InSync, (await h.VerifyAsync(Harness.Request(password: GoodPassword))).Status);
    }

    // ---- password policy group ---------------------------------------------------------------------

    private static Harness WithGroup(bool member = false, bool failGroupWrite = false)
    {
        var h = new Harness(o => o.Samba.PasswordPolicyGroupDn = GroupDn);
        AddGroup(h, member ? [h.AdDn("jdoe")] : []);
        if (failGroupWrite) h.World.FailModify.Add(GroupDn);
        return h;
    }

    [Fact]
    public async Task New_user_is_added_to_the_policy_group_before_the_password_is_written()
    {
        var h = WithGroup();

        var res = await h.VerifyAsync(Harness.Request());

        Assert.Equal(LogonStatus.Aligned, res.Status);
        var ops = h.World.Operations.Where(o => o.Server == FakeLdapWorld.AdHost && o.Kind == "modify").ToList();
        int group = ops.FindIndex(o => o.Dn == GroupDn);
        int password = ops.FindIndex(o => o.Changes.Any(c => c.Name == "unicodePwd"));
        Assert.True(group >= 0 && password >= 0 && group < password, "group membership must be written first");
        Assert.Contains(h.AdDn("jdoe"), h.World.Ad.Entries[GroupDn]["member"]);
    }

    [Fact]
    public async Task Already_a_member_is_success_and_writes_nothing_to_the_group()
    {
        var h = WithGroup(member: true);
        Assert.Equal(LogonStatus.Aligned, (await h.VerifyAsync(Harness.Request())).Status);
        Assert.DoesNotContain(h.World.Operations, o => o.Dn == GroupDn);
    }

    [Fact]
    public async Task A_failing_group_write_is_tolerated_and_logged_without_secrets()
    {
        var h = WithGroup(failGroupWrite: true);

        var res = await h.VerifyAsync(Harness.Request());

        Assert.Equal(LogonStatus.Aligned, res.Status); // the password write still happens (and the server may refuse it: ad_rejected_password)
        Assert.Contains("password policy group", h.AllLogs);
        Assert.DoesNotContain(Secrets.UserPassword, h.AllLogs);
        Assert.DoesNotContain(Secrets.ResetPassword, h.AllLogs);
    }

    [Fact]
    public async Task Policy_refusal_after_a_failed_group_add_takes_the_ordinary_rejected_password_path()
    {
        var h = new Harness(o => o.Samba.PasswordPolicyGroupDn = GroupDn, seedUser: false);
        h.AddLdapUser("jdoe", "weak", "20261101090000Z");
        AddGroup(h);
        h.World.FailModify.Add(GroupDn);
        var res = await h.VerifyAsync(Harness.Request(password: "weak"));
        Assert.Equal("ad_rejected_password", res.Reason);
    }

    [Fact]
    public async Task Completing_a_half_provisioned_account_also_adds_it_to_the_group()
    {
        var h = WithGroup();
        h.AddAdUser("jdoe", null, null, uac: 514, dmsCreated: true);
        Assert.Equal(LogonStatus.Aligned, (await h.VerifyAsync(Harness.Request())).Status);
        Assert.Contains(h.AdDn("jdoe"), h.World.Ad.Entries[GroupDn]["member"]);
    }

    [Fact]
    public async Task Without_a_configured_group_nothing_is_written_to_any_group()
    {
        var h = new Harness();
        await h.VerifyAsync(Harness.Request());
        Assert.DoesNotContain(h.World.Operations, o => o.Dn.StartsWith("CN=DMS OpenLDAP", StringComparison.Ordinal));
    }

    [Fact]
    public async Task An_existing_synced_user_is_not_touched_in_the_group()
    {
        var h = WithGroup();
        h.AddAdUser("jdoe", "dms-pwd:20261101090000Z", null);
        Assert.Equal(LogonStatus.InSync, (await h.VerifyAsync(Harness.Request())).Status);
        Assert.Empty(h.World.AdWrites);
    }

    [Theory]
    [InlineData("CN=Group,CN=Users,DC=lab,DC=test", true)]
    [InlineData("CN=DMS OpenLDAP Password Policy,CN=Users,DC=lab,DC=test", true)]
    [InlineData("not a dn", false)]
    [InlineData("CN=Group", false)]
    [InlineData("CN=Group,CN=Users,DC=other,DC=net", false)] // outside the base DN
    [InlineData("CN=Gr\u0001oup,DC=lab,DC=test", false)]
    public void Password_policy_group_dn_is_validated_when_set(string dn, bool valid)
    {
        var h = new Harness(o => o.Samba.PasswordPolicyGroupDn = dn);
        var problems = OptionsValidator.ValidateEffective(h.Options.OpenLdap, h.Options.Samba, h.Options.RateLimit);
        Assert.Equal(valid, !problems.Any(p => p.Contains("PasswordPolicyGroupDn")));
    }

    [Fact]
    public void Empty_password_policy_group_is_valid_and_the_backend_value_overrides_and_can_clear_it()
    {
        var h = new Harness();
        Assert.True(h.Settings.Current.Configured);
        Assert.True(h.Settings.Apply(new RemoteConfig { Samba = new RemoteConfig.RemoteSamba { PasswordPolicyGroupDn = GroupDn } }));
        Assert.Equal(GroupDn, h.Settings.Current.Samba.PasswordPolicyGroupDn);
        Assert.False(h.Settings.Apply(new RemoteConfig { Samba = new RemoteConfig.RemoteSamba { PasswordPolicyGroupDn = "garbage" } }));
        Assert.Equal(GroupDn, h.Settings.Current.Samba.PasswordPolicyGroupDn); // invalid value rejected as a whole
        Assert.True(h.Settings.Apply(new RemoteConfig { Samba = new RemoteConfig.RemoteSamba { PasswordPolicyGroupDn = "" } }));
        Assert.Equal("", h.Settings.Current.Samba.PasswordPolicyGroupDn);
    }

    // ---- multi-DC alignment ------------------------------------------------------------------------

    private static Harness TwoReplicas(out FakeServer dc2, out FakeServer dc3, Action<AuthServiceOptions>? more = null)
    {
        var h = new Harness(o =>
        {
            o.Samba.Hosts.AddRange(["dc2.test", "dc3.test"]);
            more?.Invoke(o);
        });
        h.AddAdUser("jdoe", "dms-pwd:20250101000000Z", adPassword: "old");
        dc2 = h.World.AddDc("dc2.test");
        dc3 = h.World.AddDc("dc3.test");
        return h;
    }

    [Fact]
    public async Task Password_and_marker_are_written_to_every_other_reachable_DC()
    {
        var h = TwoReplicas(out var dc2, out var dc3);

        var res = await h.VerifyAsync(Harness.Request());

        Assert.Equal(LogonStatus.Aligned, res.Status);
        foreach (var dc in new[] { h.World.Ad, dc2, dc3 })
        {
            Assert.Equal(Secrets.UserPassword, dc.Passwords[h.AdDn("jdoe")]);
            Assert.Equal("dms-pwd:20261101090000Z", dc.Entries[h.AdDn("jdoe")]["adminDescription"][0]);
        }

        Assert.Equal(2, res.TimingsMs["ad_replicas_ok"]);
        Assert.Equal(0, res.TimingsMs["ad_replicas_failed"]);
        Assert.Contains("ad_replica_write", res.TimingsMs.Keys);
        Assert.Equal(res.TimingsMs["ad_replicas_ok"], h.Events.Events.Single().TimingsMs["ad_replicas_ok"]);
        Assert.Equal(1, h.World.AdWrites.Count());
    }

    [Fact]
    public async Task A_down_replica_is_counted_and_never_fails_the_sign_in()
    {
        var h = TwoReplicas(out var dc2, out var dc3);
        dc2.Down = true;

        var res = await h.VerifyAsync(Harness.Request());

        Assert.Equal(LogonStatus.Aligned, res.Status);
        Assert.Equal(1, res.TimingsMs["ad_replicas_ok"]);
        Assert.Equal(1, res.TimingsMs["ad_replicas_failed"]);
        Assert.Equal(Secrets.UserPassword, dc3.Passwords[h.AdDn("jdoe")]);
        Assert.Contains("1 of 2 other domain controllers", h.AllLogs);
        Assert.DoesNotContain(Secrets.UserPassword, h.AllLogs);
        Assert.DoesNotContain(Secrets.ResetPassword, h.AllLogs);
    }

    [Fact]
    public async Task A_slow_replica_is_cut_off_by_its_own_timeout_and_does_not_stall_the_sign_in()
    {
        var h = TwoReplicas(out _, out var dc3, o => o.Samba.AlignDcTimeoutMs = 300);
        h.World.Delays["dc2.test"] = TimeSpan.FromSeconds(8);

        var watch = System.Diagnostics.Stopwatch.StartNew();
        var res = await h.VerifyAsync(Harness.Request());
        watch.Stop();

        Assert.Equal(LogonStatus.Aligned, res.Status);
        Assert.True(watch.ElapsedMilliseconds < 3000, $"took {watch.ElapsedMilliseconds} ms");
        Assert.Equal(1, res.TimingsMs["ad_replicas_ok"]);
        Assert.Equal(1, res.TimingsMs["ad_replicas_failed"]);
        Assert.Equal(Secrets.UserPassword, dc3.Passwords[h.AdDn("jdoe")]);
    }

    [Fact]
    public async Task A_replica_that_does_not_have_a_brand_new_account_yet_is_counted_as_failed_not_created()
    {
        var h = new Harness(o => o.Samba.Hosts.Add("dc2.test"));
        var dc2 = h.World.AddDc("dc2.test"); // no jdoe on it
        var res = await h.VerifyAsync(Harness.Request());

        Assert.Equal(LogonStatus.Aligned, res.Status);
        Assert.Equal(1, res.TimingsMs["ad_replicas_failed"]);
        Assert.False(dc2.Entries.ContainsKey(h.AdDn("jdoe"))); // replication delivers it, the bridge never creates it twice
    }

    [Fact]
    public async Task In_sync_sign_in_writes_to_no_replica()
    {
        var h = TwoReplicas(out _, out _);
        h.World.Ad.Entries[h.AdDn("jdoe")]["adminDescription"] = ["dms-pwd:20261101090000Z"];
        var res = await h.VerifyAsync(Harness.Request());
        Assert.Equal(LogonStatus.InSync, res.Status);
        Assert.Empty(h.World.WritesOn("dc2.test"));
        Assert.DoesNotContain("ad_replicas_ok", res.TimingsMs.Keys);
    }

    [Fact]
    public async Task Alignment_can_be_switched_off()
    {
        var h = TwoReplicas(out var dc2, out _, o => o.Samba.AlignOtherDcs = false);
        var res = await h.VerifyAsync(Harness.Request());
        Assert.Equal(LogonStatus.Aligned, res.Status);
        Assert.Empty(h.World.WritesOn("dc2.test"));
        Assert.Equal("old", dc2.Passwords[h.AdDn("jdoe")]);
    }

    [Fact]
    public async Task An_explicit_DC_list_replaces_the_hosts_list_and_the_write_DC_is_never_written_twice()
    {
        var h = TwoReplicas(out var dc2, out var dc3, o => o.Samba.AlignDcs = ["dc3.test", "DC1.TEST", FakeLdapWorld.AdHost]);
        var res = await h.VerifyAsync(Harness.Request());
        Assert.Equal(LogonStatus.Aligned, res.Status);
        Assert.Equal(1, res.TimingsMs["ad_replicas_ok"]);
        Assert.Equal(0, res.TimingsMs["ad_replicas_failed"]);
        Assert.Empty(h.World.WritesOn("dc2.test"));
        Assert.Equal(Secrets.UserPassword, dc3.Passwords[h.AdDn("jdoe")]);
        Assert.Equal(1, h.World.AdWrites.Count());
    }

    [Fact]
    public void Replica_list_excludes_the_write_DC_and_duplicates_case_insensitively()
    {
        var o = new SambaOptions { WriteDc = "dc1.test", Hosts = ["DC1.test", "dc2.test", "DC2.TEST", " dc3.test "] };
        Assert.Equal(["dc2.test", "dc3.test"], SambaDirectory.ReplicaHosts(o));
        o.AlignDcs = ["dc4.test"];
        Assert.Equal(["dc4.test"], SambaDirectory.ReplicaHosts(o));
        o.AlignOtherDcs = false;
        Assert.Empty(SambaDirectory.ReplicaHosts(o));
    }

    [Fact]
    public void Backend_can_deliver_the_replica_settings()
    {
        var h = new Harness();
        Assert.True(h.Settings.Apply(new RemoteConfig
        {
            Samba = new RemoteConfig.RemoteSamba { AlignDcs = ["dc2.test"], AlignOtherDcs = false, AlignDcTimeoutMs = 900 },
        }));
        var s = h.Settings.Current.Samba;
        Assert.Equal(["dc2.test"], s.AlignDcs);
        Assert.False(s.AlignOtherDcs);
        Assert.Equal(900, s.AlignDcTimeoutMs);
        Assert.False(h.Settings.Apply(new RemoteConfig { Samba = new RemoteConfig.RemoteSamba { AlignDcTimeoutMs = 5 } }));
    }

    [Fact]
    public async Task Change_password_aligns_the_replicas_with_the_new_password()
    {
        var h = TwoReplicas(out var dc2, out _);
        h.World.Ad.Passwords[h.AdDn("jdoe")] = Secrets.UserPassword;
        var res = await h.VerifyAsync(Harness.Request(op: "change_password", newPassword: Secrets.NewPassword));
        Assert.Equal(LogonStatus.Changed, res.Status);
        Assert.Equal(Secrets.NewPassword, dc2.Passwords[h.AdDn("jdoe")]);
        // the replica write carries the UTF-16 quoted password exactly like the primary write
        var w = h.World.WritesOn("dc2.test").Single().Changes.Single(c => c.Name == "unicodePwd");
        Assert.Equal(Encoding.Unicode.GetBytes("\"" + Secrets.NewPassword + "\""), w.Values[0]);
    }
}
