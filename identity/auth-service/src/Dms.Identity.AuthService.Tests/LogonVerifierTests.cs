using System.Text;
using System.Text.Json;
using Dms.Identity.AuthService.Directory;
using Dms.Identity.AuthService.Logon;
using Dms.Identity.AuthService.Tests.Support;

namespace Dms.Identity.AuthService.Tests;

public sealed class LogonVerifierTests
{
    [Fact]
    public async Task InSync_marker_matches_and_no_AD_write_happens()
    {
        var h = new Harness();
        h.AddAdUser("jdoe", "dms-pwd:20261101090000Z", adPassword: null);

        var res = await h.VerifyAsync(Harness.Request());

        Assert.Equal(LogonStatus.InSync, res.Status);
        Assert.Equal("jdoe", res.SamAccountName);
        Assert.Equal("LAB", res.NetbiosDomain);
        Assert.Equal("LAB.TEST", res.Realm);
        Assert.Equal(FakeLdapWorld.AdHost, res.WriteDc);
        Assert.Empty(h.World.AdWrites);
    }

    [Fact]
    public async Task Aligned_marker_differs_writes_unicodePwd_utf16_and_marker_in_one_modify()
    {
        var h = new Harness();
        h.AddAdUser("jdoe", "dms-pwd:20250101000000Z", adPassword: "old");

        var res = await h.VerifyAsync(Harness.Request());

        Assert.Equal(LogonStatus.Aligned, res.Status);
        var write = Assert.Single(h.World.AdWrites);
        Assert.Equal("modify", write.Kind);
        Assert.Equal(h.AdDn("jdoe"), write.Dn);
        var pwd = Assert.Single(write.Changes, c => c.Name == "unicodePwd");
        Assert.Equal(ModificationKindOf("Replace"), pwd.Kind.ToString());
        Assert.Equal(Encoding.Unicode.GetBytes("\"" + Secrets.UserPassword + "\""), pwd.Values[0]); // quoted, UTF-16LE
        var marker = Assert.Single(write.Changes, c => c.Name == "adminDescription");
        Assert.Equal("dms-pwd:20261101090000Z", Encoding.UTF8.GetString(marker.Values[0]));
        Assert.Equal(Secrets.UserPassword, h.World.Ad.Passwords[h.AdDn("jdoe")]);
    }

    [Fact]
    public async Task Missing_marker_is_aligned()
    {
        var h = new Harness();
        h.AddAdUser("jdoe", marker: null, adPassword: "old");
        Assert.Equal(LogonStatus.Aligned, (await h.VerifyAsync(Harness.Request())).Status);
    }

    [Fact]
    public async Task Wrong_password_is_denied_and_AD_is_never_contacted()
    {
        var h = new Harness();
        h.AddAdUser("jdoe", "dms-pwd:20250101000000Z", adPassword: "old");

        var res = await h.VerifyAsync(Harness.Request(password: "not-the-password"));

        Assert.Equal(LogonStatus.Denied, res.Status);
        Assert.Equal("invalid_credentials", res.Reason);
        Assert.DoesNotContain(FakeLdapWorld.AdHost, h.World.Connections);
        Assert.Empty(h.World.Operations.Where(o => o.Server == FakeLdapWorld.AdHost));
    }

    [Fact]
    public async Task Unknown_user_gets_the_same_answer_as_a_wrong_password()
    {
        var h = new Harness();
        var unknown = await h.VerifyAsync(Harness.Request(user: "nobody"));
        var wrong = await h.VerifyAsync(Harness.Request(password: "nope"));
        Assert.Equal(wrong.Status, unknown.Status);
        Assert.Equal(wrong.Reason, unknown.Reason);
        Assert.DoesNotContain(FakeLdapWorld.AdHost, h.World.Connections);
    }

    [Fact]
    public async Task Empty_password_never_reaches_a_bind()
    {
        var h = new Harness();
        var res = await h.VerifyAsync(Harness.Request(password: ""));
        Assert.Equal(LogonStatus.Denied, res.Status);
        Assert.Empty(h.World.Connections);
    }

    [Fact]
    public async Task Ppolicy_locked_account_maps_to_locked()
    {
        var h = new Harness(seedUser: false);
        h.AddLdapUser("jdoe", Secrets.UserPassword, "20261101090000Z", ("pwdAccountLockedTime", "20261203115900Z"));
        // The server refuses a locked account even with the right password; the fake does the same.
        h.World.OpenLdap.Passwords[Harness.UserDn] = "something-else-so-bind-fails";

        var res = await h.VerifyAsync(Harness.Request());

        Assert.Equal(LogonStatus.Locked, res.Status);
        Assert.Empty(h.World.AdWrites);
    }

    [Fact]
    public async Task Ppolicy_expired_password_maps_to_expired()
    {
        var h = new Harness(seedUser: false);
        h.AddLdapUser("jdoe", Secrets.UserPassword, "20261101090000Z", ("pwdEndTime", "20261201000000Z"));
        var res = await h.VerifyAsync(Harness.Request());
        Assert.Equal(LogonStatus.Expired, res.Status);
        Assert.DoesNotContain(FakeLdapWorld.AdHost, h.World.Connections);
    }

    [Fact]
    public async Task Ppolicy_reset_flag_maps_to_must_change()
    {
        var h = new Harness(seedUser: false);
        h.AddLdapUser("jdoe", Secrets.UserPassword, "20261101090000Z", ("pwdReset", "TRUE"));
        var res = await h.VerifyAsync(Harness.Request());
        Assert.Equal(LogonStatus.MustChange, res.Status);
    }

    [Fact]
    public async Task Disabled_by_mapping_is_reported_as_disabled()
    {
        var h = new Harness(o => { o.OpenLdap.DisabledAttribute = "loginShell"; o.OpenLdap.DisabledValues.Add("/sbin/nologin"); }, seedUser: false);
        h.AddLdapUser("jdoe", Secrets.UserPassword, "20261101090000Z", ("loginShell", "/sbin/nologin"));
        Assert.Equal(LogonStatus.Disabled, (await h.VerifyAsync(Harness.Request())).Status);
    }

    [Fact]
    public async Task Disabled_AD_account_is_reported_as_disabled_without_write()
    {
        var h = new Harness();
        h.AddAdUser("jdoe", "dms-pwd:x", "old", uac: 514);
        Assert.Equal(LogonStatus.Disabled, (await h.VerifyAsync(Harness.Request())).Status);
        Assert.Empty(h.World.AdWrites);
    }

    [Fact]
    public async Task Rate_limit_per_username_denies_the_sixth_attempt_with_retry_after()
    {
        var h = new Harness();
        for (int i = 0; i < 5; i++)
        {
            Assert.NotEqual("rate_limited", (await h.VerifyAsync(Harness.Request(password: "bad"))).Reason);
        }

        var sixth = await h.VerifyAsync(Harness.Request());
        Assert.Equal(LogonStatus.Denied, sixth.Status);
        Assert.Equal("rate_limited", sixth.Reason);
        Assert.InRange(sixth.RetryAfterSeconds ?? 0, 1, 60);

        h.Time.Advance(TimeSpan.FromSeconds(61));
        Assert.NotEqual("rate_limited", (await h.VerifyAsync(Harness.Request(password: "bad"))).Reason);
    }

    [Fact]
    public async Task Rate_limit_per_device_applies_across_usernames()
    {
        var h = new Harness(o => o.RateLimit.PerDevicePerMinute = 3);
        for (int i = 0; i < 3; i++)
        {
            await h.VerifyAsync(Harness.Request(user: "user" + i, password: "x", device: "dev-9"), "dev-9");
        }

        var res = await h.VerifyAsync(Harness.Request(user: "another", password: "x", device: "dev-9"), "dev-9");
        Assert.Equal("rate_limited", res.Reason);

        var otherDevice = await h.VerifyAsync(Harness.Request(user: "another", password: "x", device: "dev-8"), "dev-8");
        Assert.NotEqual("rate_limited", otherDevice.Reason);
    }

    [Fact]
    public async Task Unknown_AD_user_is_provisioned_when_enabled()
    {
        var h = new Harness();

        var res = await h.VerifyAsync(Harness.Request());

        Assert.Equal(LogonStatus.Aligned, res.Status);
        var add = Assert.Single(h.World.Operations, o => o.Kind == "add");
        Assert.Equal(h.AdDn("jdoe"), add.Dn);
        string Value(string name) => Encoding.UTF8.GetString(add.Changes.Single(c => c.Name == name).Values[0]);
        Assert.Equal("jdoe", Value("sAMAccountName"));
        Assert.Equal("Jane", Value("givenName"));
        Assert.Equal("Doe", Value("sn"));
        Assert.Equal("Jane Doe", Value("displayName"));
        Assert.Equal("jdoe@lab.test", Value("mail"));
        Assert.Equal("E-jdoe", Value("employeeID"));
        Assert.Equal("jdoe@lab.test", Value("userPrincipalName"));
        Assert.Equal("514", Value("userAccountControl")); // created disabled, no password
        // Then password + marker are set and the account is enabled in one modify.
        var modify = Assert.Single(h.World.Operations, o => o.Kind == "modify");
        Assert.Contains(modify.Changes, c => c.Name == "unicodePwd");
        Assert.Equal("512", Encoding.UTF8.GetString(modify.Changes.Single(c => c.Name == "userAccountControl").Values[0]));
    }

    [Fact]
    public async Task Unknown_AD_user_is_not_provisioned_when_disabled()
    {
        var h = new Harness(o => o.Samba.AutoProvision = false);
        var res = await h.VerifyAsync(Harness.Request());
        Assert.Equal(LogonStatus.NotProvisioned, res.Status);
        Assert.Empty(h.World.AdWrites);
    }

    [Theory]
    [InlineData("averyveryverylongusername1")]
    [InlineData("jane@doe")]
    [InlineData("a/b")]
    public async Task Invalid_sAMAccountName_is_refused_not_renamed(string uid)
    {
        var h = new Harness(seedUser: false);
        h.AddLdapUser(uid, Secrets.UserPassword, "20261101090000Z");

        var res = await h.VerifyAsync(Harness.Request(user: uid));

        Assert.Equal(LogonStatus.NotProvisioned, res.Status);
        Assert.StartsWith("invalid_sam_account_name", res.Reason);
        Assert.Empty(h.World.Operations.Where(o => o.Server == FakeLdapWorld.AdHost));
    }

    [Fact]
    public async Task No_pwdChangedTime_falls_back_to_a_bind_test_against_the_write_DC()
    {
        var h = new Harness(seedUser: false);
        h.AddLdapUser("jdoe", Secrets.UserPassword, pwdChangedTime: null);
        h.AddAdUser("jdoe", marker: null, adPassword: Secrets.UserPassword);
        var inSync = await h.VerifyAsync(Harness.Request());
        Assert.Equal(LogonStatus.InSync, inSync.Status);
        Assert.Empty(h.World.AdWrites);

        h.World.Ad.Passwords[h.AdDn("jdoe")] = "different";
        var aligned = await h.VerifyAsync(Harness.Request());
        Assert.Equal(LogonStatus.Aligned, aligned.Status);
        Assert.Equal(Secrets.UserPassword, h.World.Ad.Passwords[h.AdDn("jdoe")]);
    }

    [Fact]
    public async Task Change_password_verifies_old_changes_OpenLDAP_then_aligns_AD()
    {
        var h = new Harness();
        h.AddAdUser("jdoe", "dms-pwd:20261101090000Z", Secrets.UserPassword);

        var res = await h.VerifyAsync(Harness.Request(op: "change_password", newPassword: Secrets.NewPassword));

        Assert.Equal(LogonStatus.Changed, res.Status);
        Assert.Equal(Secrets.NewPassword, h.World.OpenLdap.Passwords[Harness.UserDn]);
        var ext = Assert.Single(h.World.Operations, o => o.Kind == "extended");
        Assert.Equal("1.3.6.1.4.1.4203.1.11.1", ext.Oid);
        Assert.Equal(Secrets.NewPassword, h.World.Ad.Passwords[h.AdDn("jdoe")]);
        string marker = h.World.Ad.Entries[h.AdDn("jdoe")]["adminDescription"][0];
        Assert.Equal("dms-pwd:" + h.World.OpenLdap.Entries[Harness.UserDn]["pwdChangedTime"][0], marker);
        // OpenLDAP changed before AD was written.
        Assert.True(h.World.Operations.IndexOf(ext) < h.World.Operations.FindIndex(o => o.Server == FakeLdapWorld.AdHost && o.Kind == "modify"));
    }

    /// <summary>OpenLDAP wrapper whose entry lookup starts failing after the Password Modify went through.</summary>
    private sealed class FailingRereadDirectory(IOpenLdapDirectory inner) : IOpenLdapDirectory
    {
        private bool _changed;

        public Task<OpenLdapUser?> FindUserAsync(string username, CancellationToken ct) =>
            _changed ? throw new DirectoryException(DirectoryErrorKind.Unavailable, "down after the change") : inner.FindUserAsync(username, ct);

        public Task<BindResult> BindUserAsync(OpenLdapUser user, string password, CancellationToken ct) => inner.BindUserAsync(user, password, ct);

        public async Task ChangePasswordAsync(OpenLdapUser user, string oldPassword, string newPassword, CancellationToken ct)
        {
            await inner.ChangePasswordAsync(user, oldPassword, newPassword, ct);
            _changed = true;
        }

        public Task<IReadOnlyList<HostHealth>> ProbeAsync(CancellationToken ct) => inner.ProbeAsync(ct);
    }

    [Fact]
    public async Task Change_password_still_aligns_AD_when_the_entry_cannot_be_re_read_afterwards()
    {
        var h = new Harness();
        h.AddAdUser("jdoe", "dms-pwd:20261101090000Z", Secrets.UserPassword);
        var openLdap = new OpenLdapDirectory(h.Settings, h.World, new ListLogger<OpenLdapDirectory>(h.Logs), h.Time);
        var verifier = new LogonVerifier(h.Settings, new FailingRereadDirectory(openLdap), h.Samba, h.Limiter, h.Events, new ListLogger<LogonVerifier>(h.Logs), h.Time);

        var res = await verifier.VerifyAsync(Harness.Request(op: "change_password", newPassword: Secrets.NewPassword), "dev-1", TimeSpan.FromSeconds(10), CancellationToken.None);

        Assert.Equal(LogonStatus.Changed, res.Status);
        Assert.Equal(Secrets.NewPassword, h.World.OpenLdap.Passwords[Harness.UserDn]);
        Assert.Equal(Secrets.NewPassword, h.World.Ad.Passwords[h.AdDn("jdoe")]);
        // The marker is the old pwdChangedTime, so the next sign-in sees a mismatch and realigns.
        Assert.NotEqual("dms-pwd:" + h.World.OpenLdap.Entries[Harness.UserDn]["pwdChangedTime"][0], h.World.Ad.Entries[h.AdDn("jdoe")]["adminDescription"][0]);
    }

    [Theory]
    [InlineData("jdoe\nforged log line")]
    [InlineData("jd\u0000oe")]
    public async Task A_username_with_control_characters_is_refused_before_any_directory_access(string user)
    {
        var h = new Harness();

        var res = await h.VerifyAsync(Harness.Request(user: user));

        Assert.Equal(LogonStatus.Denied, res.Status);
        Assert.Equal("invalid_request", res.Reason);
        Assert.Empty(h.World.Connections);
        Assert.DoesNotContain("\nforged", h.AllLogs);
    }

    [Fact]
    public async Task Change_password_with_wrong_old_password_is_denied_without_any_change()
    {
        var h = new Harness();
        var res = await h.VerifyAsync(Harness.Request(password: "wrong", op: "change_password", newPassword: Secrets.NewPassword));
        Assert.Equal(LogonStatus.Denied, res.Status);
        Assert.DoesNotContain(h.World.Operations, o => o.Kind == "extended");
        Assert.DoesNotContain(FakeLdapWorld.AdHost, h.World.Connections);
    }

    [Fact]
    public async Task Change_password_refused_by_policy_is_denied_and_leaves_AD_alone()
    {
        var h = new Harness();
        var res = await h.VerifyAsync(Harness.Request(op: "change_password", newPassword: "abc"));
        Assert.Equal(LogonStatus.Denied, res.Status);
        Assert.Equal("new_password_rejected", res.Reason);
        Assert.Equal(Secrets.UserPassword, h.World.OpenLdap.Passwords[Harness.UserDn]);
        Assert.Empty(h.World.AdWrites);
    }

    [Fact]
    public async Task AD_rejecting_the_password_is_reported_as_unavailable_with_a_reason()
    {
        var h = new Harness(seedUser: false);
        h.AddLdapUser("jdoe", "weak", "20261101090000Z");
        h.AddAdUser("jdoe", null, null);
        var res = await h.VerifyAsync(Harness.Request(password: "weak"));
        Assert.Equal(LogonStatus.Unavailable, res.Status);
        Assert.Equal("ad_rejected_password", res.Reason);
    }

    [Fact]
    public async Task OpenLDAP_down_is_reported_as_unavailable()
    {
        var h = new Harness();
        h.World.OpenLdap.Down = true;
        var res = await h.VerifyAsync(Harness.Request());
        Assert.Equal(LogonStatus.Unavailable, res.Status);
    }

    [Fact]
    public async Task Events_carry_the_outcome_but_no_password()
    {
        var h = new Harness();
        h.AddAdUser("jdoe", "dms-pwd:20261101090000Z", null);
        await h.VerifyAsync(Harness.Request());
        var e = Assert.Single(h.Events.Events);
        Assert.Equal("in_sync", e.Result);
        Assert.Equal("jdoe", e.Username);
        Assert.Equal("LAB01-PC01", e.Computer);
        Assert.DoesNotContain(Secrets.UserPassword, JsonSerializer.Serialize(e));
    }

    [Fact]
    public async Task Passwords_never_appear_in_logs_responses_events_or_ToString()
    {
        var h = new Harness();
        h.AddAdUser("jdoe", "dms-pwd:20250101000000Z", "old");
        var secrets = new[] { Secrets.UserPassword, Secrets.NewPassword, Secrets.SearchPassword, Secrets.ResetPassword, "wrong-guess-123" };

        var outputs = new List<string>();
        var ok = Harness.Request();
        outputs.Add(ok.ToString());
        outputs.Add(JsonSerializer.Serialize(await h.VerifyAsync(ok)));
        outputs.Add(JsonSerializer.Serialize(await h.VerifyAsync(Harness.Request(password: "wrong-guess-123"))));
        outputs.Add(JsonSerializer.Serialize(await h.VerifyAsync(Harness.Request(op: "change_password", newPassword: Secrets.NewPassword))));
        h.World.Ad.Down = true;
        outputs.Add(JsonSerializer.Serialize(await h.VerifyAsync(Harness.Request(password: Secrets.NewPassword))));
        outputs.AddRange(h.Events.Events.Select(e => JsonSerializer.Serialize(e)));
        outputs.AddRange(h.World.Operations.SelectMany(o => o.Changes.Select(c => c.ToString())));
        outputs.Add(h.AllLogs);

        Assert.True(h.Logs.Count > 0);
        foreach (string text in outputs)
        {
            foreach (string secret in secrets)
            {
                Assert.DoesNotContain(secret, text);
            }
        }
    }

    private static string ModificationKindOf(string name) => name;
}
