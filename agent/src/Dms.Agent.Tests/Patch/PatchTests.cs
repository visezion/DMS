using System.Text.Json;
using Dms.Agent.Core.Patch;
using Dms.Agent.Core.Protection;
using Dms.Agent.Tests.Protection;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Patch;

internal sealed class FakeWua : IWindowsUpdateClient
{
    public List<PatchUpdateInfo> Pending { get; } = [];
    public bool Reboot { get; set; }
    public int SearchCalls { get; private set; }
    public int InstallCalls { get; private set; }
    public List<string> Installed { get; } = [];
    public HashSet<string> FailIds { get; } = [];

    public Task<IReadOnlyList<PatchUpdateInfo>> SearchPendingAsync(CancellationToken ct)
    {
        SearchCalls++;
        return Task.FromResult<IReadOnlyList<PatchUpdateInfo>>(Pending.ToList());
    }

    public Task<IReadOnlyList<PatchHistoryEntry>> GetHistoryAsync(int max, CancellationToken ct) =>
        Task.FromResult<IReadOnlyList<PatchHistoryEntry>>([new PatchHistoryEntry("old", "x", "install", "succeeded", 0, DateTimeOffset.UtcNow)]);

    public Task<PatchInstallOutcome> DownloadAndInstallAsync(IReadOnlyList<PatchUpdateInfo> updates, IProgress<PatchProgress>? progress, CancellationToken ct)
    {
        InstallCalls++;
        var items = updates.Select(u =>
        {
            bool fail = FailIds.Contains(u.UpdateId);
            if (!fail) { Installed.Add(u.UpdateId); }
            return new PatchInstallItemResult(u.UpdateId, u.KbArticles, u.Title, fail ? 4 : 2, fail ? unchecked((int)0x80070005) : 0, !fail && Reboot, fail ? "install failed" : null);
        }).ToList();
        return Task.FromResult(new PatchInstallOutcome(items, Reboot));
    }

    public bool IsRebootRequired() => Reboot;
}

internal sealed class FakeState(ProtectionSnapshot? snapshot) : IProtectionStateSource
{
    public Task<ProtectionSnapshot> GetSnapshotAsync(TimeSpan maxAge, CancellationToken ct) =>
        snapshot is null ? throw new InvalidOperationException("no state") : Task.FromResult(snapshot);
}

internal sealed class FakeDisk(long? free) : IPatchDiskProbe
{
    public long? FreeBytesOnSystemVolume() => free;
}

internal sealed class MemoryStore : IWuPolicyStore
{
    public Dictionary<string, object> Values { get; } = [];
    private static string K(string s, string n) => s + "|" + n;
    public object? Get(string subKey, string name) => Values.TryGetValue(K(subKey, name), out object? v) ? v : null;
    public void SetDword(string subKey, string name, int value) => Values[K(subKey, name)] = value;
    public void SetString(string subKey, string name, string value) => Values[K(subKey, name)] = value;
    public void Delete(string subKey, string name) => Values.Remove(K(subKey, name));
}

public class PatchTests
{
    private static ProtectionSnapshot Snap(EffectiveState state, bool maintenance = false, bool? systemProtected = null, bool engine = true) =>
        new(state, ReportSource.Engine, engine, engine, null, maintenance,
            state is EffectiveState.Protected, null, false, DateTimeOffset.UtcNow, "0.5.1", systemProtected);

    private static PatchUpdateInfo Upd(string id, string kb, string cls = "security", string? sev = "critical", long size = 50_000_000, bool input = false) =>
        new(id, 1, [kb], "Update " + kb, cls, sev, size, "can_request", DateTimeOffset.UtcNow.AddDays(-3), false, input);

    private static object Approved(params (string id, string kb)[] items) =>
        new { approved = items.Select(i => new { update_id = i.id, kb = i.kb }).ToArray() };

    // --- mapping ---------------------------------------------------------------------------------------------------

    [Theory]
    [InlineData("Security Updates", "security")]
    [InlineData("Critical Updates", "critical")]
    [InlineData("Definition Updates", "definition")]
    [InlineData("Drivers", "driver")]
    [InlineData("Upgrades", "feature")]
    [InlineData("Update Rollups", "rollup")]
    [InlineData("Something Else", "other")]
    public void Classification_comes_from_the_category_names(string category, string expected) =>
        Assert.Equal(expected, WuaMapping.Classify(["Windows 11", category]));

    [Fact]
    public void Critical_wins_over_security_and_kb_numbers_are_normalized()
    {
        Assert.Equal("critical", WuaMapping.Classify(["Security Updates", "Critical Updates"]));
        Assert.Equal(["KB5030211", "KB123"], WuaMapping.NormalizeKbs(["5030211", "kb123", "5030211"]));
        Assert.Equal("important", WuaMapping.NormalizeSeverity(" Important "));
        Assert.Null(WuaMapping.NormalizeSeverity(""));
        Assert.Equal("always", WuaMapping.RebootBehaviorName(1));
        Assert.Equal("failed", WuaMapping.ResultCodeName(4));
    }

    [Fact]
    public void Approval_matches_by_id_then_kb_and_skips_updates_that_need_input()
    {
        var a = Upd("id-a", "KB1");
        var b = Upd("id-b", "KB2");
        var c = Upd("id-c", "KB3", input: true);
        var d = Upd("id-d", "KB4");
        List<PatchUpdateInfo> picked = WuaMapping.SelectApproved([a, b, c, d], [new ApprovedUpdate("ID-A", null), new ApprovedUpdate(null, "kb2"), new ApprovedUpdate("id-c", null)]);
        Assert.Equal(["id-a", "id-b"], picked.Select(p => p.UpdateId));
    }

    // --- protection guard ------------------------------------------------------------------------------------------

    [Fact]
    public void Frozen_session_defers_and_thawed_or_maintenance_or_no_engine_allows()
    {
        Assert.Equal(PatchGuard.FrozenSession, PatchGuard.EvaluateProtection(Snap(EffectiveState.Protected)).Code);
        Assert.Equal(PatchGuard.FrozenSession, PatchGuard.EvaluateProtection(Snap(EffectiveState.Partial, systemProtected: true)).Code);
        Assert.True(PatchGuard.EvaluateProtection(Snap(EffectiveState.Partial, systemProtected: false)).Allowed); // data volume frozen only
        Assert.True(PatchGuard.EvaluateProtection(Snap(EffectiveState.Unprotected)).Allowed);
        Assert.True(PatchGuard.EvaluateProtection(Snap(EffectiveState.Maintenance, maintenance: true)).Allowed);
        Assert.True(PatchGuard.EvaluateProtection(Snap(EffectiveState.Unknown, engine: false)).Allowed);
        Assert.Equal(PatchGuard.ProtectionUnknown, PatchGuard.EvaluateProtection(Snap(EffectiveState.Unknown)).Code);
        Assert.Equal(PatchGuard.ProtectionUnknown, PatchGuard.EvaluateProtection(null).Code);
    }

    [Fact]
    public void Disk_guard_needs_twice_the_download_plus_a_reserve()
    {
        Assert.True(PatchGuard.EvaluateDisk(null, 10).Allowed);
        Assert.True(PatchGuard.EvaluateDisk(10L << 30, 1L << 30).Allowed);
        Assert.Equal(PatchGuard.LowDiskSpace, PatchGuard.EvaluateDisk(3L << 30, 1L << 30).Code);
    }

    // --- handlers --------------------------------------------------------------------------------------------------

    [Fact]
    public async Task Install_on_a_frozen_session_is_deferred_and_never_touches_windows_update()
    {
        var wua = new FakeWua();
        wua.Pending.Add(Upd("id-a", "KB1"));
        var handler = new PatchInstallHandler(wua, new FakeState(Snap(EffectiveState.Protected)), new FakeDisk(100L << 30));

        (string status, int _, object? result) = await handler.ExecuteAsync(Envelopes.Make("patch_install", Approved(("id-a", "KB1"))), default);

        Assert.Equal("failed", status);
        string json = JsonSerializer.Serialize(result);
        Assert.Contains("\"deferred\":\"frozen_session\"", json);
        Assert.Contains("\"error_code\":\"state_conflict\"", json);
        Assert.Equal(0, wua.SearchCalls);
        Assert.Equal(0, wua.InstallCalls);
    }

    [Fact]
    public async Task Install_in_a_thawed_session_installs_only_the_approved_updates_and_reports_reboot()
    {
        var wua = new FakeWua { Reboot = true };
        wua.Pending.AddRange([Upd("id-a", "KB1"), Upd("id-b", "KB2")]);
        var handler = new PatchInstallHandler(wua, new FakeState(Snap(EffectiveState.Unprotected)), new FakeDisk(100L << 30));

        (string status, int exit, object? result) = await handler.ExecuteAsync(Envelopes.Make("patch_install", Approved(("id-a", "KB1"), ("missing", "KB9"))), default);

        Assert.Equal("success", status);
        Assert.Equal(0, exit);
        Assert.Equal(["id-a"], wua.Installed);
        string json = JsonSerializer.Serialize(result);
        Assert.Contains("\"reboot_required\":true", json);
        Assert.Contains("not_offered", json);
        Assert.Contains("KB9", json);
    }

    [Fact]
    public async Task A_failed_update_makes_the_job_fail_with_its_hresult()
    {
        var wua = new FakeWua();
        wua.Pending.AddRange([Upd("id-a", "KB1"), Upd("id-b", "KB2")]);
        wua.FailIds.Add("id-b");
        var handler = new PatchInstallHandler(wua, new FakeState(Snap(EffectiveState.Maintenance, maintenance: true)), new FakeDisk(null));

        (string status, _, object? result) = await handler.ExecuteAsync(Envelopes.Make("patch_install", Approved(("id-a", "KB1"), ("id-b", "KB2"))), default);

        Assert.Equal("failed", status);
        string json = JsonSerializer.Serialize(result);
        Assert.Contains("completed_with_failures", json);
        Assert.Contains("id-b", json);
    }

    [Fact]
    public async Task Low_disk_space_defers_the_install()
    {
        var wua = new FakeWua();
        wua.Pending.Add(Upd("id-a", "KB1", size: 4L << 30));
        var handler = new PatchInstallHandler(wua, new FakeState(Snap(EffectiveState.Unprotected)), new FakeDisk(3L << 30));
        (string status, _, object? result) = await handler.ExecuteAsync(Envelopes.Make("patch_install", Approved(("id-a", "KB1"))), default);
        Assert.Equal("failed", status);
        Assert.Contains("low_disk_space", JsonSerializer.Serialize(result));
        Assert.Equal(0, wua.InstallCalls);
    }

    [Fact]
    public async Task Nothing_approved_installs_nothing()
    {
        var wua = new FakeWua();
        wua.Pending.Add(Upd("id-a", "KB1"));
        var handler = new PatchInstallHandler(wua, new FakeState(Snap(EffectiveState.Unprotected)), new FakeDisk(null));
        (string status, _, object? result) = await handler.ExecuteAsync(Envelopes.Make("patch_install", new { approved = Array.Empty<object>() }), default);
        Assert.Equal("success", status);
        Assert.Contains("nothing_approved", JsonSerializer.Serialize(result));
        Assert.Equal(0, wua.InstallCalls);
    }

    [Fact]
    public async Task Scan_works_on_a_frozen_session_and_reports_it()
    {
        var wua = new FakeWua();
        wua.Pending.AddRange([Upd("id-a", "KB1"), Upd("id-b", "KB2", "rollup", "important")]);
        var handler = new PatchScanHandler(wua, new FakeState(Snap(EffectiveState.Protected)));
        (string status, _, object? result) = await handler.ExecuteAsync(Envelopes.Make("patch_scan", new { history = 5 }), default);
        Assert.Equal("success", status);
        string json = JsonSerializer.Serialize(result);
        Assert.Contains("\"frozen_session\":true", json);
        Assert.Contains("KB2", json);
        Assert.Contains("IsInstalled=0 and IsHidden=0", json);
        Assert.Contains("\"history\"", json);
    }

    [Fact]
    public async Task Scan_failure_is_reported_not_thrown()
    {
        var handler = new PatchScanHandler(new ThrowingWua(), new FakeState(Snap(EffectiveState.Unprotected)));
        (string status, _, object? result) = await handler.ExecuteAsync(Envelopes.Make("patch_scan", new { }), default);
        Assert.Equal("failed", status);
        Assert.Contains("Windows Update scan failed", JsonSerializer.Serialize(result));
    }

    private sealed class ThrowingWua : IWindowsUpdateClient
    {
        public Task<IReadOnlyList<PatchUpdateInfo>> SearchPendingAsync(CancellationToken c) => throw new InvalidOperationException("0x8024402C");
        public Task<IReadOnlyList<PatchHistoryEntry>> GetHistoryAsync(int max, CancellationToken c) => throw new InvalidOperationException();
        public Task<PatchInstallOutcome> DownloadAndInstallAsync(IReadOnlyList<PatchUpdateInfo> u, IProgress<PatchProgress>? p, CancellationToken c) => throw new InvalidOperationException();
        public bool IsRebootRequired() => false;
    }

    // --- policy ----------------------------------------------------------------------------------------------------

    private static readonly DateTimeOffset Now = new(2026, 12, 1, 10, 0, 0, TimeSpan.Zero);

    [Fact]
    public void Policy_plan_writes_the_documented_values_and_removes_the_rest()
    {
        var store = new MemoryStore();
        store.Values["|DeferFeatureUpdatesPeriodInDays"] = 99; // leftover from an earlier policy
        store.Values["|DeferFeatureUpdates"] = 1;
        var policy = new WuPolicy
        {
            QualityDeferralDays = 7, TargetReleaseVersion = "24H2", TargetProductVersion = "Windows 11",
            ActiveHoursStart = 8, ActiveHoursEnd = 18, AutoUpdateOption = 4, ScheduledInstallDay = 0, ScheduledInstallTime = 3,
            NoAutoRebootWithLoggedOnUsers = true, PauseUpdates = true,
        };

        List<WuPolicyChange> changes = WuPolicyPlanner.Apply(store, WuPolicyPlanner.Plan(policy, Now));

        Assert.Equal(7, store.Values["|DeferQualityUpdatesPeriodInDays"]);
        Assert.Equal(1, store.Values["|DeferQualityUpdates"]);
        Assert.Equal("24H2", store.Values["|TargetReleaseVersionInfo"]);
        Assert.Equal(1, store.Values["|TargetReleaseVersion"]);
        Assert.Equal("Windows 11", store.Values["|ProductVersion"]);
        Assert.Equal(1, store.Values["|SetActiveHours"]);
        Assert.Equal(4, store.Values["AU|AUOptions"]);
        Assert.Equal(0, store.Values["AU|NoAutoUpdate"]);
        Assert.Equal(1, store.Values["AU|NoAutoRebootWithLoggedOnUsers"]);
        Assert.Equal("2026-12-01", store.Values["|PauseQualityUpdatesStartTime"]);
        Assert.False(store.Values.ContainsKey("|DeferFeatureUpdatesPeriodInDays"));
        Assert.Contains(changes, c => c.Path == "DeferFeatureUpdates" && c.After is null);
        // A second identical run changes nothing (idempotent).
        Assert.Empty(WuPolicyPlanner.Apply(store, WuPolicyPlanner.Plan(policy, Now)));
    }

    [Fact]
    public void No_auto_update_and_remove_all()
    {
        var store = new MemoryStore();
        WuPolicyPlanner.Apply(store, WuPolicyPlanner.Plan(new WuPolicy { NoAutoUpdate = true, AutoUpdateOption = 4 }, Now));
        Assert.Equal(1, store.Values["AU|NoAutoUpdate"]);
        Assert.False(store.Values.ContainsKey("AU|AUOptions"));
        WuPolicyPlanner.Apply(store, WuPolicyPlanner.PlanRemoveAll());
        Assert.Empty(store.Values);
    }

    [Theory]
    [InlineData(31, null, null, null)]
    [InlineData(null, 366, null, null)]
    [InlineData(null, null, 9, 12)] // not both ends: start only below
    public void Out_of_range_policy_is_rejected(int? quality, int? feature, int? start, int? end)
    {
        var p = new WuPolicy { QualityDeferralDays = quality, FeatureDeferralDays = feature, ActiveHoursStart = end is null ? start : start, ActiveHoursEnd = start == 9 ? null : end };
        Assert.Throws<ArgumentException>(() => WuPolicyPlanner.Plan(p, Now));
    }

    [Theory]
    [InlineData(1)]
    [InlineData(6)]
    public void Bad_auto_update_option_is_rejected(int option) =>
        Assert.Throws<ArgumentException>(() => WuPolicyPlanner.Plan(new WuPolicy { AutoUpdateOption = option }, Now));

    [Fact]
    public void Active_hours_longer_than_18_hours_and_bad_urls_are_rejected()
    {
        Assert.Throws<ArgumentException>(() => WuPolicyPlanner.Plan(new WuPolicy { ActiveHoursStart = 2, ActiveHoursEnd = 22 }, Now));
        Assert.Throws<ArgumentException>(() => WuPolicyPlanner.Plan(new WuPolicy { WsusServer = "file:///x" }, Now));
        Assert.Throws<ArgumentException>(() => WuPolicyPlanner.Plan(new WuPolicy { TargetReleaseVersion = "latest" }, Now));
    }

    [Fact]
    public async Task Policy_handler_defers_on_a_frozen_session_and_applies_in_a_thawed_one()
    {
        var store = new MemoryStore();
        object payload = new { policy = new { quality_deferral_days = 3, no_auto_reboot_with_logged_on_users = true } };

        var frozen = new PatchPolicyHandler(store, new FakeState(Snap(EffectiveState.Protected)));
        (string s1, _, object? r1) = await frozen.ExecuteAsync(Envelopes.Make("patch_policy", payload), default);
        Assert.Equal("failed", s1);
        Assert.Contains("frozen_session", JsonSerializer.Serialize(r1));
        Assert.Empty(store.Values);

        var thawed = new PatchPolicyHandler(store, new FakeState(Snap(EffectiveState.Unprotected)));
        (string s2, _, object? r2) = await thawed.ExecuteAsync(Envelopes.Make("patch_policy", payload), default);
        Assert.Equal("success", s2);
        Assert.Contains("\"changed_count\":3", JsonSerializer.Serialize(r2));
        Assert.Equal(3, store.Values["|DeferQualityUpdatesPeriodInDays"]);

        (string s3, _, object? r3) = await thawed.ExecuteAsync(Envelopes.Make("patch_policy", new { policy = new { quality_deferral_days = 99 } }), default);
        Assert.Equal("failed", s3);
        Assert.Contains("invalid_request", JsonSerializer.Serialize(r3));
    }
}
