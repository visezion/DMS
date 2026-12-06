using System.Security.AccessControl;
using System.Security.Principal;
using System.Text;
using Dms.Identity.LogonService.Bridge;
using Dms.Identity.LogonService.Config;
using Dms.Identity.LogonService.Grace;
using Dms.Identity.LogonService.Protocol;
using Microsoft.Extensions.Logging;
using Xunit;

namespace Dms.Identity.LogonService.Tests;

internal sealed class TestClock : TimeProvider
{
    private DateTimeOffset _now = new(2026, 12, 13, 8, 0, 0, TimeSpan.Zero);
    public override DateTimeOffset GetUtcNow() => _now;
    public void Advance(TimeSpan by) => _now += by;
}

/// <summary>The sign-in availability policy: deny (default), offline_grace, native (legacy), local accounts, the grace store, and old/new config compatibility.</summary>
public sealed class SignInAvailabilityTests : IDisposable
{
    private readonly string _dir = Path.Combine(Path.GetTempPath(), "dms-grace-test-" + Guid.NewGuid().ToString("N"));
    private readonly TestClock _clock = new();

    public SignInAvailabilityTests() => Directory.CreateDirectory(_dir);

    public void Dispose()
    {
        try
        {
            Directory.Delete(_dir, recursive: true);
        }
        catch (IOException)
        {
        }
    }

    private string GracePath => Path.Combine(_dir, "grace.dat");

    private FileOfflineGraceStore NewStore() => new(GracePath, new DpapiGraceProtector(), null, _clock, restrictToSystem: false);

    private static LogonServiceConfig Config(string extraJson = "")
    {
        string json = "{\"bridges\":[\"https://bridge1.example/\"],\"netbios_domain\":\"DMSLAB\",\"realm\":\"DMSLAB.EXAMPLE\"" + (extraJson.Length > 0 ? "," + extraJson : "") + "}";
        return LogonServiceConfig.Parse(Encoding.UTF8.GetBytes(json));
    }

    private (LogonCoordinator Coordinator, FakeBridge Bridge, StaticConfig Cfg) Build(LogonServiceConfig config, FileOfflineGraceStore? store = null)
    {
        var bridge = new FakeBridge();
        bridge.Behaviour["bridge1.example"] = FakeBridge.Reply("aligned", "jdoe");
        var cfg = new StaticConfig(config);
        var log = new CapturingLoggerProvider();
        var coordinator = new LogonCoordinator(cfg, bridge, new FakeDevice(), T.Factory(log).CreateLogger<LogonCoordinator>(), computerName: "LAB01-PC01", grace: store ?? NewStore());
        return (coordinator, bridge, cfg);
    }

    private static async Task<LogonResponse> Run(LogonCoordinator c, string user = "jdoe", string op = "logon")
    {
        using LogonRequest request = T.Request(op, user, newPassword: op == "change_password" ? T.NewSecret : null);
        return await c.HandleAsync(request, default);
    }

    // ---- config and version compatibility ------------------------------------------------------------

    [Theory]
    [InlineData("", BridgeUnavailablePolicy.Deny)]
    [InlineData("\"on_bridge_unavailable\":\"deny\"", BridgeUnavailablePolicy.Deny)]
    [InlineData("\"on_bridge_unavailable\":\"native\"", BridgeUnavailablePolicy.Native)]
    [InlineData("\"on_bridge_unavailable\":\"NATIVE\"", BridgeUnavailablePolicy.Native)]
    [InlineData("\"on_bridge_unavailable\":\"offline_grace\"", BridgeUnavailablePolicy.OfflineGrace)]
    [InlineData("\"on_bridge_unavailable\":\"something-from-the-future\"", BridgeUnavailablePolicy.Deny)]
    [InlineData("\"on_bridge_unavailable\":\"\"", BridgeUnavailablePolicy.Deny)]
    [InlineData("\"on_bridge_unavailable\":5", BridgeUnavailablePolicy.Deny)]
    [InlineData("\"on_bridge_unavailable\":\"deny\",\"sign_in_availability\":\"offline_grace\"", BridgeUnavailablePolicy.OfflineGrace)]
    [InlineData("\"on_bridge_unavailable\":\"native\",\"sign_in_availability\":\"deny\"", BridgeUnavailablePolicy.Deny)]
    [InlineData("\"on_bridge_unavailable\":\"native\",\"sign_in_availability\":\"bogus\"", BridgeUnavailablePolicy.Deny)]
    [InlineData("\"on_bridge_unavailable\":\"native\",\"sign_in_availability\":7", BridgeUnavailablePolicy.Deny)]
    [InlineData("\"sign_in_availability\":\"native\"", BridgeUnavailablePolicy.Native)]
    public void Policy_parsing_maps_unknown_values_to_deny_and_prefers_the_new_key(string json, BridgeUnavailablePolicy expected) =>
        Assert.Equal(expected, Config(json).OnBridgeUnavailable);

    [Theory]
    [InlineData("", 24)]
    [InlineData("\"offline_grace_hours\":48", 48)]
    [InlineData("\"offline_grace_hours\":0", 1)]
    [InlineData("\"offline_grace_hours\":-5", 1)]
    [InlineData("\"offline_grace_hours\":100000", 720)]
    [InlineData("\"offline_grace_hours\":\"many\"", 24)]
    public void Offline_grace_hours_are_bounded(string json, int expected) => Assert.Equal(expected, Config(json).OfflineGraceHours);

    // ---- deny (the default) --------------------------------------------------------------------------

    [Fact]
    public async Task Deny_shows_a_clear_unavailable_message_and_no_identity()
    {
        var (c, bridge, _) = Build(Config());
        bridge.Behaviour["bridge1.example"] = FakeBridge.Fail("connect_failure");
        var response = await Run(c);
        Assert.Equal("unavailable", response.Result);
        Assert.Null(response.Logon);
        Assert.Contains("sign-in service is unavailable", response.Message);
    }

    [Fact]
    public async Task Deny_never_falls_back_even_for_a_user_just_verified_online()
    {
        var store = NewStore();
        var (c, bridge, _) = Build(Config("\"sign_in_availability\":\"deny\""), store);
        Assert.Equal("ok", (await Run(c)).Result); // online success
        bridge.Behaviour["bridge1.example"] = FakeBridge.Fail("connect_failure");
        Assert.Equal("unavailable", (await Run(c)).Result);
    }

    // ---- local accounts always work -------------------------------------------------------------------

    [Theory]
    [InlineData(".\\\\LapsAdmin", "LapsAdmin")]
    [InlineData("LAB01-PC01\\\\LapsAdmin", "LapsAdmin")]
    [InlineData("lab01-pc01\\\\emergency", "emergency")]
    public async Task Local_accounts_work_in_deny_mode_without_touching_the_bridge(string typed, string expectedUser)
    {
        var (c, bridge, _) = Build(Config("\"sign_in_availability\":\"deny\""));
        bridge.Behaviour["bridge1.example"] = FakeBridge.Fail("connect_failure");
        var response = await Run(c, typed);
        Assert.Equal("ok", response.Result);
        Assert.Equal(new LogonIdentity("LAB01-PC01", expectedUser, null), response.Logon);
        Assert.Empty(bridge.Calls);
    }

    [Theory]
    [InlineData("deny")]
    [InlineData("offline_grace")]
    [InlineData("native")]
    public async Task Local_accounts_work_in_every_policy_and_even_with_an_empty_domain_config(string policy)
    {
        var (c, bridge, _) = Build(LogonServiceConfig.Parse(Encoding.UTF8.GetBytes("{\"sign_in_availability\":\"" + policy + "\"}")));
        var response = await Run(c, ".\\\\admin");
        Assert.Equal("ok", response.Result);
        Assert.Empty(bridge.Calls);
    }

    [Fact]
    public async Task A_local_account_password_change_is_pointed_to_windows_settings()
    {
        var (c, _, _) = Build(Config());
        var response = await Run(c, ".\\\\admin", "change_password");
        Assert.Equal("error", response.Result);
        Assert.Contains("Windows settings", response.Message);
    }

    [Theory]
    [InlineData("OTHERPC\\\\admin")]
    [InlineData("DMSLAB\\\\jdoe")]
    [InlineData("jdoe@dmslab.example")]
    [InlineData(".\\\\a\\\\b")]
    [InlineData(".\\\\")]
    [InlineData("\\\\admin")]
    public async Task Domain_qualified_and_malformed_names_are_not_local_and_are_denied_when_DMS_is_down(string typed)
    {
        var (c, bridge, _) = Build(Config());
        bridge.Behaviour["bridge1.example"] = FakeBridge.Fail("connect_failure");
        Assert.Equal("unavailable", (await Run(c, typed)).Result);
    }

    // ---- offline_grace ---------------------------------------------------------------------------------

    private async Task<(LogonCoordinator C, FakeBridge B)> GraceWithJdoeVerified(string extra = "")
    {
        var (c, bridge, _) = Build(Config("\"sign_in_availability\":\"offline_grace\"" + (extra.Length > 0 ? "," + extra : "")));
        Assert.Equal("ok", (await Run(c)).Result);
        bridge.Behaviour["bridge1.example"] = FakeBridge.Fail("connect_failure");
        return (c, bridge);
    }

    [Fact]
    public async Task Offline_grace_allows_native_for_a_user_verified_on_this_device_recently()
    {
        var (c, _) = await GraceWithJdoeVerified();
        _clock.Advance(TimeSpan.FromHours(23));
        var response = await Run(c);
        Assert.Equal("ok", response.Result);
        Assert.Equal(new LogonIdentity("DMSLAB", "jdoe", "jdoe@dmslab.example"), response.Logon);
    }

    [Fact]
    public async Task Offline_grace_expires_after_the_configured_hours_and_the_message_says_why()
    {
        var (c, _) = await GraceWithJdoeVerified("\"offline_grace_hours\":2");
        _clock.Advance(TimeSpan.FromMinutes(119));
        Assert.Equal("ok", (await Run(c)).Result);
        _clock.Advance(TimeSpan.FromMinutes(2));
        var response = await Run(c);
        Assert.Equal("unavailable", response.Result);
        Assert.Contains("last 2 hours", response.Message);
    }

    [Fact]
    public async Task Offline_grace_is_per_user_and_ignores_case()
    {
        var (c, _) = await GraceWithJdoeVerified();
        Assert.Equal("ok", (await Run(c, "JDoe")).Result);
        Assert.Equal("unavailable", (await Run(c, "someone.else")).Result);
        Assert.Equal("unavailable", (await Run(c, "jdoe@dmslab.example")).Result); // exactly the name that was verified, no stripping
    }

    [Fact]
    public async Task Offline_grace_never_applies_to_a_password_change()
    {
        var (c, _) = await GraceWithJdoeVerified();
        Assert.Equal("unavailable", (await Run(c, "jdoe", "change_password")).Result);
    }

    [Fact]
    public async Task A_wrong_password_never_creates_a_grace_record()
    {
        var (c, bridge, _) = Build(Config("\"sign_in_availability\":\"offline_grace\""));
        bridge.Behaviour["bridge1.example"] = FakeBridge.Reply("denied");
        Assert.Equal("denied", (await Run(c)).Result);
        bridge.Behaviour["bridge1.example"] = FakeBridge.Fail("connect_failure");
        Assert.Equal("unavailable", (await Run(c)).Result);
    }

    [Fact]
    public async Task Grace_survives_a_service_restart_because_it_is_stored_on_disk()
    {
        var (c, _) = await GraceWithJdoeVerified();
        _ = c;
        var (c2, bridge2, _) = Build(Config("\"sign_in_availability\":\"offline_grace\""), NewStore()); // new store instance reads the same file
        bridge2.Behaviour["bridge1.example"] = FakeBridge.Fail("connect_failure");
        Assert.Equal("ok", (await Run(c2)).Result);
    }

    [Fact]
    public async Task A_store_that_cannot_write_does_not_break_the_online_sign_in()
    {
        string blocked = Path.Combine(_dir, "is-a-directory");
        Directory.CreateDirectory(blocked);
        var store = new FileOfflineGraceStore(blocked, new DpapiGraceProtector(), null, _clock, restrictToSystem: false);
        var (c, bridge, _) = Build(Config("\"sign_in_availability\":\"offline_grace\""), store);
        Assert.Equal("ok", (await Run(c)).Result);
        bridge.Behaviour["bridge1.example"] = FakeBridge.Fail("connect_failure");
        Assert.Equal("ok", (await Run(c)).Result); // still remembered in memory for this service run
        Assert.False(new FileOfflineGraceStore(blocked, new DpapiGraceProtector(), null, _clock, restrictToSystem: false).WasVerifiedWithin("jdoe", TimeSpan.FromHours(1))); // but not persisted: fails closed after a restart
    }

    // ---- native (legacy) ---------------------------------------------------------------------------------

    [Fact]
    public async Task Native_legacy_still_signs_everybody_in_when_DMS_is_down()
    {
        var (c, bridge, _) = Build(Config("\"sign_in_availability\":\"native\""));
        bridge.Behaviour["bridge1.example"] = FakeBridge.Fail("connect_failure");
        Assert.Equal("ok", (await Run(c, "never.seen.before")).Result);
        Assert.Equal("unavailable", (await Run(c, "jdoe", "change_password")).Result);
    }

    // ---- the store itself -------------------------------------------------------------------------------

    [Fact]
    public void Store_holds_neither_user_names_nor_passwords_in_clear()
    {
        var store = NewStore();
        store.RecordSuccess("jdoe");
        store.RecordSuccess("Professor.Smith");
        byte[] raw = File.ReadAllBytes(GracePath);
        string asText = Encoding.UTF8.GetString(raw) + Encoding.Unicode.GetString(raw);
        Assert.DoesNotContain("jdoe", asText, StringComparison.OrdinalIgnoreCase);
        Assert.DoesNotContain("smith", asText, StringComparison.OrdinalIgnoreCase);
        Assert.DoesNotContain("users", asText); // the JSON structure itself is inside the DPAPI blob
    }

    [Fact]
    public void Decrypted_content_is_only_an_hmac_and_a_time_with_a_per_device_random_key()
    {
        NewStore().RecordSuccess("jdoe");
        byte[] clear = new DpapiGraceProtector().Unprotect(File.ReadAllBytes(GracePath))!;
        string json = Encoding.UTF8.GetString(clear);
        Assert.DoesNotContain("jdoe", json);
        Assert.DoesNotContain("password", json, StringComparison.OrdinalIgnoreCase);
        using var doc = System.Text.Json.JsonDocument.Parse(json);
        Assert.Equal(32, Convert.FromBase64String(doc.RootElement.GetProperty("key").GetString()!).Length);
        var user = doc.RootElement.GetProperty("users")[0];
        Assert.Equal(32, Convert.FromBase64String(user.GetProperty("h").GetString()!).Length); // SHA-256 HMAC
        Assert.True(user.GetProperty("t").GetInt64() > 1_700_000_000);

        // A second device (second file) gets another key, so the same user name hashes differently.
        string other = Path.Combine(_dir, "other.dat");
        new FileOfflineGraceStore(other, new DpapiGraceProtector(), null, _clock, false).RecordSuccess("jdoe");
        using var doc2 = System.Text.Json.JsonDocument.Parse(new DpapiGraceProtector().Unprotect(File.ReadAllBytes(other))!);
        Assert.NotEqual(doc.RootElement.GetProperty("key").GetString(), doc2.RootElement.GetProperty("key").GetString());
        Assert.NotEqual(user.GetProperty("h").GetString(), doc2.RootElement.GetProperty("users")[0].GetProperty("h").GetString());
    }

    [Fact]
    public void Store_size_is_bounded_and_the_oldest_users_drop_out_first()
    {
        var store = NewStore();
        for (int i = 0; i < FileOfflineGraceStore.MaxEntries + 40; i++)
        {
            store.RecordSuccess("user" + i);
            _clock.Advance(TimeSpan.FromSeconds(1));
        }

        Assert.True(new FileInfo(GracePath).Length < FileOfflineGraceStore.MaxFileBytes);
        var fresh = NewStore();
        Assert.False(fresh.WasVerifiedWithin("user0", TimeSpan.FromHours(24)));
        Assert.False(fresh.WasVerifiedWithin("user39", TimeSpan.FromHours(24)));
        Assert.True(fresh.WasVerifiedWithin("user40", TimeSpan.FromHours(24)));
        Assert.True(fresh.WasVerifiedWithin("user" + (FileOfflineGraceStore.MaxEntries + 39), TimeSpan.FromHours(24)));
    }

    [Fact]
    public void Entries_older_than_the_maximum_window_are_dropped_on_the_next_write()
    {
        var store = NewStore();
        store.RecordSuccess("old.user");
        _clock.Advance(TimeSpan.FromHours(721));
        store.RecordSuccess("new.user");
        var fresh = NewStore();
        Assert.False(fresh.WasVerifiedWithin("old.user", TimeSpan.FromHours(720)));
        Assert.True(fresh.WasVerifiedWithin("new.user", TimeSpan.FromHours(1)));
    }

    [Fact]
    public void A_record_dated_in_the_future_is_not_trusted()
    {
        var store = NewStore();
        store.RecordSuccess("jdoe");
        _clock.Advance(TimeSpan.FromHours(-3)); // clock moved back: the record now lies in the future
        Assert.False(NewStore().WasVerifiedWithin("jdoe", TimeSpan.FromHours(24)));
    }

    [Theory]
    [InlineData("garbage")]
    [InlineData("")]
    public void A_damaged_or_foreign_file_means_nobody_is_in_grace(string content)
    {
        File.WriteAllText(GracePath, content);
        var store = NewStore();
        Assert.False(store.WasVerifiedWithin("jdoe", TimeSpan.FromHours(24)));
        store.RecordSuccess("jdoe"); // and it heals itself
        Assert.True(NewStore().WasVerifiedWithin("jdoe", TimeSpan.FromHours(24)));
    }

    [Fact]
    public void The_window_cannot_exceed_the_retention_limit()
    {
        var store = NewStore();
        store.RecordSuccess("jdoe");
        Assert.False(store.WasVerifiedWithin("jdoe", TimeSpan.FromHours(721)));
    }

    [Fact]
    public void The_file_acl_is_system_only_with_inheritance_cut()
    {
        FileSecurity security = FileOfflineGraceStore.BuildSystemOnlySecurity();
        var rules = security.GetAccessRules(true, true, typeof(SecurityIdentifier)).Cast<FileSystemAccessRule>().ToList();
        var rule = Assert.Single(rules);
        Assert.Equal(new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null), rule.IdentityReference);
        Assert.Equal(AccessControlType.Allow, rule.AccessControlType);
        Assert.True(security.AreAccessRulesProtected);
    }
}
