using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;
using Dms.Agent.Core.Jobs.Handlers;
using Dms.Agent.Core.Policies;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Security;
using Microsoft.Win32;
using Xunit;

namespace Dms.Agent.Tests.Policies;

/// <summary>F15 continuous enforcement and F17 per-user registry rules.</summary>
[Collection("EnvironmentSerial")]
public sealed class PolicyDriftMonitorTests : IDisposable
{
    private readonly string _root = Path.Combine(Path.GetTempPath(), "dms-drift-" + Guid.NewGuid().ToString("N"));
    private readonly string _testKey = @"Software\DMS-AgentTests\" + Guid.NewGuid().ToString("N");
    private readonly SignedFixtures _fixtures = new();
    private readonly PolicyEnforcementStore _store;
    private readonly FakeComplianceApi _api = new();
    private readonly Func<bool> _oldMode = UserRegistryHives.PerUserMode;
    private readonly Func<IEnumerable<(string Sid, RegistryKey Root)>> _oldProvider = UserRegistryHives.Provider;
    private readonly Func<string, string?> _oldAccountOf = UserRegistryHives.AccountOf;

    public PolicyDriftMonitorTests()
    {
        _store = new PolicyEnforcementStore(Path.Combine(_root, "policies"));
        UserRegistryHives.PerUserMode = () => false; // HKCU is the test user's own hive
    }

    public void Dispose()
    {
        UserRegistryHives.PerUserMode = _oldMode;
        UserRegistryHives.Provider = _oldProvider;
        UserRegistryHives.AccountOf = _oldAccountOf;
        Registry.CurrentUser.DeleteSubKeyTree(_testKey, false);
        try
        {
            Directory.Delete(_root, true);
        }
        catch
        {
            // best effort
        }
    }

    private sealed class FakeComplianceApi : IPolicyComplianceApi
    {
        public IReadOnlyCollection<string>? Assigned { get; set; }
        public List<PolicyComplianceResult> Reports { get; } = [];
        public Task<IReadOnlyCollection<string>?> GetAssignedPolicyVersionIdsAsync(CancellationToken cancellationToken) => Task.FromResult(Assigned);

        public Task<bool> PostComplianceAsync(IReadOnlyList<PolicyComplianceResult> results, CancellationToken cancellationToken)
        {
            Reports.AddRange(results);
            return Task.FromResult(true);
        }
    }

    private PolicyDriftMonitor Monitor(bool remediate = true, TimeSpan? maxAge = null) =>
        new(_store, new PolicyApplyHandler(), _api, _fixtures.NewVerifier(), () => _fixtures.DeviceId, new PolicyDriftOptions(TimeSpan.FromMinutes(30), maxAge ?? TimeSpan.FromDays(180), remediate));

    private object RegistryRule(string name, int value, bool enforce = true) => new
    {
        type = "registry",
        enforce,
        config = new { path = @"HKCU\" + _testKey, name, type = "DWORD", value },
    };

    private SignedCommandDto PolicyCommand(string versionId, object[] rules, DateTimeOffset? issuedAt = null) =>
        _fixtures.Sign("apply_policy", JsonSerializer.Serialize(new { policy_version_id = versionId, rules }), issuedAt);

    private SignedCommandDto PolicyCommand(string versionId, int priority, object[] rules) =>
        _fixtures.Sign("apply_policy", JsonSerializer.Serialize(new { policy_version_id = versionId, policy_priority = priority, rules }));

    /// <summary>Applies like the agent's job processor: the handler knows the other stored policies (verified) for priorities.</summary>
    private async Task<(string Status, int ExitCode, object? Result)> ApplyWithPrecedenceAsync(SignedCommandDto command)
    {
        var handler = new PolicyApplyHandler
        {
            EnforcementStore = _store,
            StoredPolicies = () => _store.VerifiedEntries(_fixtures.NewVerifier(), _fixtures.DeviceId, TimeSpan.FromDays(180)),
        };
        SignedCommandContext.Current = command;
        try
        {
            return await handler.ExecuteAsync(command.Envelope, CancellationToken.None);
        }
        finally
        {
            SignedCommandContext.Current = null;
        }
    }

    /// <summary>Applies the policy through the job handler, as the job processor does, so the store keeps it.</summary>
    private async Task<(string Status, int ExitCode, object? Result)> ApplyAsync(SignedCommandDto command)
    {
        var handler = new PolicyApplyHandler { EnforcementStore = _store };
        SignedCommandContext.Current = command;
        try
        {
            return await handler.ExecuteAsync(command.Envelope, CancellationToken.None);
        }
        finally
        {
            SignedCommandContext.Current = null;
        }
    }

    private int? ReadValue(string name)
    {
        using RegistryKey? key = Registry.CurrentUser.OpenSubKey(_testKey);
        return key?.GetValue(name) as int?;
    }

    private void SetValue(string name, int value)
    {
        using RegistryKey key = Registry.CurrentUser.CreateSubKey(_testKey, true);
        key.SetValue(name, value, RegistryValueKind.DWord);
    }

    [Fact]
    public async Task An_applied_policy_is_kept_and_a_cleanup_forgets_it()
    {
        string version = Guid.NewGuid().ToString();
        var result = await ApplyAsync(PolicyCommand(version, [RegistryRule("Lockdown", 1)]));
        Assert.Equal("success", result.Status);
        Assert.Equal([version], _store.List());

        await ApplyAsync(_fixtures.Sign("apply_policy", JsonSerializer.Serialize(new { policy_version_id = version, cleanup = true, rules = Array.Empty<object>() })));
        Assert.Empty(_store.List());
    }

    [Fact]
    public async Task A_command_without_its_signed_context_is_never_kept()
    {
        var command = PolicyCommand(Guid.NewGuid().ToString(), [RegistryRule("Lockdown", 1)]);
        await new PolicyApplyHandler { EnforcementStore = _store }.ExecuteAsync(command.Envelope, CancellationToken.None);
        Assert.Empty(_store.List());
    }

    [Fact]
    public async Task Drift_is_repaired_reported_and_audit_rules_are_only_reported()
    {
        string version = Guid.NewGuid().ToString();
        await ApplyAsync(PolicyCommand(version, [RegistryRule("Enforced", 1), RegistryRule("AuditOnly", 5, enforce: false)]));
        _api.Assigned = [version];
        PolicyDriftMonitor monitor = Monitor();

        // First run: in line (the audit rule was never set, so it reports drift once).
        SetValue("AuditOnly", 5);
        var first = await monitor.RunOnceAsync(CancellationToken.None, force: true);
        Assert.Equal(1, first["policies"]);
        Assert.Equal("compliant", Assert.Single(_api.Reports).Status);

        // Someone changes both values.
        SetValue("Enforced", 0);
        SetValue("AuditOnly", 9);
        _api.Reports.Clear();
        var second = await monitor.RunOnceAsync(CancellationToken.None, force: true);
        Assert.Equal(2, second["drifted_rules"]);
        Assert.Equal(1, second["repaired_rules"]);
        Assert.Equal(1, ReadValue("Enforced"));
        Assert.Equal(9, ReadValue("AuditOnly")); // audit mode: never changed
        PolicyComplianceResult report = Assert.Single(_api.Reports);
        Assert.Equal(version, report.PolicyVersionId);
        Assert.Equal("non_compliant", report.Status);
        Assert.Equal("drift_monitor", report.Details["source"]);
        Assert.Single((IEnumerable<object>)report.Details["repaired"]!);
        Assert.Single((IEnumerable<object>)report.Details["still_drifted"]!);

        // Nothing changed since: nothing to report.
        SetValue("AuditOnly", 5);
        await monitor.RunOnceAsync(CancellationToken.None, force: true);
        _api.Reports.Clear();
        await monitor.RunOnceAsync(CancellationToken.None, force: true);
        Assert.Empty(_api.Reports);
    }

    [Fact]
    public async Task Repair_can_be_switched_off()
    {
        string version = Guid.NewGuid().ToString();
        await ApplyAsync(PolicyCommand(version, [RegistryRule("Enforced", 1)]));
        SetValue("Enforced", 0);
        var result = await Monitor(remediate: false).RunOnceAsync(CancellationToken.None, force: true);
        Assert.Equal(0, result["repaired_rules"]);
        Assert.Equal(0, ReadValue("Enforced"));
        Assert.Equal("non_compliant", Assert.Single(_api.Reports).Status);
    }

    [Fact]
    public async Task Commands_are_never_run_by_the_monitor()
    {
        string marker = Path.Combine(_root, "command-ran.txt");
        Directory.CreateDirectory(_root);
        var command = PolicyCommand(Guid.NewGuid().ToString(), [new { type = "command", enforce = true, config = new { command = "cmd /c echo ran> \"" + marker + "\"" } }]);
        _store.Remember(command.Envelope.Payload["policy_version_id"]!.ToString()!, command);

        await Monitor().RunOnceAsync(CancellationToken.None, force: true);
        Assert.False(File.Exists(marker));
    }

    [Fact]
    public async Task Policies_the_server_no_longer_assigns_are_dropped_and_offline_keeps_them()
    {
        string keep = Guid.NewGuid().ToString();
        string gone = Guid.NewGuid().ToString();
        await ApplyAsync(PolicyCommand(keep, [RegistryRule("A", 1)]));
        await ApplyAsync(PolicyCommand(gone, [RegistryRule("B", 1)]));

        _api.Assigned = null; // offline: unknown
        var offline = await Monitor().RunOnceAsync(CancellationToken.None, force: true);
        Assert.Equal(0, offline["dropped"]);
        Assert.Equal(2, _store.List().Count);

        _api.Assigned = [keep];
        var online = await Monitor().RunOnceAsync(CancellationToken.None, force: true);
        Assert.Equal(1, online["dropped"]);
        Assert.Equal([keep], _store.List());
    }

    [Fact]
    public async Task Tampered_or_expired_stored_policies_are_refused_and_never_enforced()
    {
        string version = Guid.NewGuid().ToString();
        await ApplyAsync(PolicyCommand(version, [RegistryRule("Enforced", 1)]));
        string path = _store.PathFor(version);
        File.WriteAllText(path, File.ReadAllText(path).Replace("\"value\":1", "\"value\":7"));
        SetValue("Enforced", 0);

        var tampered = await Monitor().RunOnceAsync(CancellationToken.None, force: true);
        Assert.Equal(1, tampered["refused"]);
        Assert.Equal(0, ReadValue("Enforced"));
        Assert.Equal("error", Assert.Single(_api.Reports).Status);

        string old = Guid.NewGuid().ToString();
        _store.Remember(old, PolicyCommand(old, [RegistryRule("Old", 1)], DateTimeOffset.UtcNow.AddDays(-200)));
        await Monitor().RunOnceAsync(CancellationToken.None, force: true);
        Assert.DoesNotContain(old, _store.List());
        Assert.Null(ReadValue("Old"));
    }

    [Fact]
    public async Task Two_policies_that_disagree_on_a_value_are_reported_as_a_conflict_and_never_flip_it()
    {
        string a = Guid.NewGuid().ToString();
        string b = Guid.NewGuid().ToString();
        await ApplyAsync(PolicyCommand(a, [RegistryRule("Wallpaper", 1), RegistryRule("OnlyA", 1)]));
        await ApplyAsync(PolicyCommand(b, [RegistryRule("Wallpaper", 2)]));
        Assert.Equal(2, ReadValue("Wallpaper")); // the last one applied
        SetValue("OnlyA", 0);

        var result = await Monitor().RunOnceAsync(CancellationToken.None, force: true);
        Assert.Equal(2, ReadValue("Wallpaper")); // not flipped back to 1
        Assert.Equal(1, ReadValue("OnlyA")); // a value only one policy sets is still repaired
        Assert.Equal(1, result["repaired_rules"]);
        PolicyComplianceResult reportA = _api.Reports.Single(r => r.PolicyVersionId == a);
        Assert.Single((IEnumerable<object>)reportA.Details["conflicts"]!);
        Assert.Equal("non_compliant", reportA.Status);
    }

    [Fact]
    public async Task The_policy_with_the_higher_priority_wins_at_apply_and_in_drift_checks()
    {
        string high = Guid.NewGuid().ToString();
        string low = Guid.NewGuid().ToString();
        await ApplyWithPrecedenceAsync(PolicyCommand(high, 80, [RegistryRule("Wallpaper", 1)]));
        var lowResult = await ApplyWithPrecedenceAsync(PolicyCommand(low, 20, [RegistryRule("Wallpaper", 2), RegistryRule("OnlyLow", 7)]));
        Assert.Equal(1, ReadValue("Wallpaper")); // the lower priority did not overwrite it
        Assert.Equal(7, ReadValue("OnlyLow"));
        Assert.Equal("success", lowResult.Status);
        string json = JsonSerializer.Serialize(lowResult.Result);
        Assert.Contains("\"overridden_by\":\"" + high + "\"", json);

        // Someone changes the value: the drift check sets the winner's value back, the loser reports the rule as overridden.
        SetValue("Wallpaper", 3);
        _api.Assigned = [high, low];
        var run = await Monitor().RunOnceAsync(CancellationToken.None, force: true);
        Assert.Equal(1, ReadValue("Wallpaper"));
        Assert.Equal(1, run["repaired_rules"]);
        PolicyComplianceResult lowReport = _api.Reports.Single(r => r.PolicyVersionId == low);
        Assert.Equal("compliant", lowReport.Status);
        Assert.Single((IEnumerable<object>)lowReport.Details["overridden"]!);
        Assert.Empty((IEnumerable<object>)lowReport.Details["conflicts"]!);
    }

    [Fact]
    public async Task A_higher_priority_policy_applied_later_overwrites_the_lower_one()
    {
        string low = Guid.NewGuid().ToString();
        string high = Guid.NewGuid().ToString();
        await ApplyWithPrecedenceAsync(PolicyCommand(low, 10, [RegistryRule("Wallpaper", 2)]));
        await ApplyWithPrecedenceAsync(PolicyCommand(high, 90, [RegistryRule("Wallpaper", 1)]));
        Assert.Equal(1, ReadValue("Wallpaper"));

        _api.Assigned = [high, low];
        await Monitor().RunOnceAsync(CancellationToken.None, force: true);
        Assert.Equal(1, ReadValue("Wallpaper")); // the drift check does not flip it back to the lower priority
    }

    [Fact]
    public void Precedence_resolution_rules()
    {
        JsonElement Rules(params (string Name, int Value)[] values) => JsonSerializer.SerializeToElement(values.Select(v => RegistryRule(v.Name, v.Value)).ToArray());
        string a = Guid.NewGuid().ToString(), b = Guid.NewGuid().ToString(), c = Guid.NewGuid().ToString();

        // Same priority, different values: a conflict, no winner.
        var tie = PolicyPrecedence.Resolve([new(a, 50, Rules(("V", 1))), new(b, 50, Rules(("V", 2)))]);
        Assert.Single(tie.Conflicting);
        Assert.Null(tie.WinnerOver(a, tie.Conflicting.Single()));

        // Two leaders agree, a lower one disagrees: the lower one is overridden, the agreeing ones are not.
        var resolved = PolicyPrecedence.Resolve([new(a, 70, Rules(("V", 1))), new(b, 70, Rules(("V", 1))), new(c, 10, Rules(("V", 2)))]);
        Assert.Empty(resolved.Conflicting);
        string key = ("hkcu\\" + _testKey + "|v").ToLowerInvariant();
        Assert.NotNull(resolved.WinnerOver(c, key));
        Assert.Null(resolved.WinnerOver(a, key));

        // Priority from the payload: missing or invalid is the default, values are clamped.
        Assert.Equal(PolicyPrecedence.Default, PolicyPrecedence.PriorityOf(new Dictionary<string, object?>()));
        Assert.Equal(PolicyPrecedence.Default, PolicyPrecedence.PriorityOf(new Dictionary<string, object?> { ["policy_priority"] = "high" }));
        Assert.Equal(PolicyPrecedence.Max, PolicyPrecedence.PriorityOf(new Dictionary<string, object?> { ["policy_priority"] = 5000 }));
        Assert.Equal(0, PolicyPrecedence.PriorityOf(new Dictionary<string, object?> { ["policy_priority"] = JsonSerializer.SerializeToElement(-3) }));
    }

    [Fact]
    public async Task The_interval_is_respected_and_zero_turns_it_off()
    {
        var monitor = Monitor();
        await monitor.RunOnceAsync(CancellationToken.None, force: true);
        Assert.Equal("interval", (await monitor.RunOnceAsync(CancellationToken.None))["skipped"]);
        var off = new PolicyDriftMonitor(_store, new PolicyApplyHandler(), _api, _fixtures.NewVerifier(), () => _fixtures.DeviceId, new PolicyDriftOptions(TimeSpan.Zero, TimeSpan.FromDays(1), true));
        Assert.Equal(false, (await off.RunOnceAsync(CancellationToken.None, force: true))["enabled"]);
    }

    [Fact]
    public async Task Per_user_registry_rules_reach_every_signed_in_user_hive_not_the_service_account()
    {
        UserRegistryHives.PerUserMode = () => true;
        string[] sids = ["S-1-5-21-111-222-333-1001", "S-1-5-21-111-222-333-1002"];
        UserRegistryHives.Provider = () => sids.Select(sid => (sid, Registry.CurrentUser.CreateSubKey(_testKey + @"\hives\" + sid, true)!));
        string version = Guid.NewGuid().ToString();
        var rule = new { type = "registry", enforce = true, config = new { path = @"HKCU\Software\Policies\DMSTest", name = "NoControlPanel", type = "DWORD", value = 1 } };

        var result = await ApplyAsync(PolicyCommand(version, [rule]));
        Assert.Equal("success", result.Status);
        foreach (string sid in sids)
        {
            using RegistryKey? key = Registry.CurrentUser.OpenSubKey(_testKey + @"\hives\" + sid + @"\Software\Policies\DMSTest");
            Assert.Equal(1, key?.GetValue("NoControlPanel"));
        }
        Assert.Contains("2 signed-in user(s)", JsonSerializer.Serialize(result.Result));

        // A user changes it back: the drift check repairs it in that user's hive.
        using (RegistryKey key = Registry.CurrentUser.CreateSubKey(_testKey + @"\hives\" + sids[1] + @"\Software\Policies\DMSTest", true))
        {
            key.SetValue("NoControlPanel", 0, RegistryValueKind.DWord);
        }
        var drift = await Monitor().RunOnceAsync(CancellationToken.None, force: true);
        Assert.Equal(1, drift["repaired_rules"]);

        // Nobody signed in: nothing to change, not an error.
        UserRegistryHives.Provider = () => [];
        var nobody = await ApplyAsync(PolicyCommand(Guid.NewGuid().ToString(), [rule]));
        Assert.Equal("success", nobody.Status);
        Assert.Contains("nobody is signed in", JsonSerializer.Serialize(nobody.Result));
    }

    [Fact]
    public async Task A_policy_for_people_reaches_only_their_hives_and_refuses_machine_rules()
    {
        UserRegistryHives.PerUserMode = () => true;
        string[] sids = ["S-1-5-21-111-222-333-1001", "S-1-5-21-111-222-333-1002"];
        var accounts = new Dictionary<string, string> { [sids[0]] = @"DMSLAB\student001", [sids[1]] = @"DMSLAB\staff001" };
        UserRegistryHives.Provider = () => sids.Select(sid => (sid, Registry.CurrentUser.CreateSubKey(_testKey + @"\hives\" + sid, true)!));
        UserRegistryHives.AccountOf = sid => accounts.GetValueOrDefault(sid);
        string version = Guid.NewGuid().ToString();
        var userRule = new { type = "registry", enforce = true, config = new { path = @"HKCU\Software\Policies\DMSTest", name = "NoRun", type = "DWORD", value = 1 } };
        var machineRule = new { type = "registry", enforce = true, config = new { path = @"HKLM\SOFTWARE\Policies\DMSTest", name = "Never", type = "DWORD", value = 1 } };
        SignedCommandDto command = _fixtures.Sign("apply_policy", JsonSerializer.Serialize(new
        {
            policy_version_id = version, rules = new object[] { userRule, machineRule }, user_scope = new { accounts = new[] { @"dmslab\STUDENT001" } },
        }));

        var result = await ApplyAsync(command);
        using (RegistryKey? student = Registry.CurrentUser.OpenSubKey(_testKey + @"\hives\" + sids[0] + @"\Software\Policies\DMSTest"))
        using (RegistryKey? staff = Registry.CurrentUser.OpenSubKey(_testKey + @"\hives\" + sids[1] + @"\Software\Policies\DMSTest"))
        {
            Assert.Equal(1, student?.GetValue("NoRun"));
            Assert.Null(staff?.GetValue("NoRun"));
        }
        string json = JsonSerializer.Serialize(result.Result);
        Assert.Contains("1 signed-in user(s)", json);
        Assert.Contains("only contain per-user (HKCU) registry rules", json);
        Assert.Equal("non_compliant", result.Status);
        Assert.Null(UserRegistryHives.Scope); // restored after the run

        // The student changes it back: the drift check repairs it in the student's hive only.
        using (RegistryKey key = Registry.CurrentUser.CreateSubKey(_testKey + @"\hives\" + sids[0] + @"\Software\Policies\DMSTest", true))
        {
            key.SetValue("NoRun", 0, RegistryValueKind.DWord);
        }
        _api.Assigned = [version];
        var drift = await Monitor().RunOnceAsync(CancellationToken.None, force: true);
        Assert.Equal(1, drift["repaired_rules"]);
        using (RegistryKey? staff = Registry.CurrentUser.OpenSubKey(_testKey + @"\hives\" + sids[1] + @"\Software\Policies\DMSTest"))
        {
            Assert.Null(staff?.GetValue("NoRun"));
        }
    }

    [Fact]
    public async Task Signed_in_domain_accounts_are_reported_when_they_change()
    {
        string[] sids = ["S-1-5-21-111-222-333-1001", "S-1-5-21-111-222-333-1002", "S-1-5-21-111-222-333-1003"];
        var accounts = new Dictionary<string, string>
        {
            [sids[0]] = @"DMSLAB\student001", [sids[1]] = Environment.MachineName + @"\Victor", [sids[2]] = @"DMSLAB\staff001",
        };
        var loaded = new List<string> { sids[0], sids[1] };
        UserRegistryHives.Provider = () => loaded.Select(sid => (sid, Registry.CurrentUser.CreateSubKey(_testKey + @"\hives\" + sid, true)!)).ToList();
        UserRegistryHives.AccountOf = sid => accounts.GetValueOrDefault(sid);
        Assert.Equal([@"DMSLAB\student001"], UserRegistryHives.SignedInDomainAccounts()); // the local account is left out

        var api = new FakeSignedInApi();
        var reporter = new SignedInUsersReporter(api);
        DateTimeOffset t0 = DateTimeOffset.UtcNow;
        Assert.True(await reporter.RunOnceAsync(CancellationToken.None, t0));
        Assert.False(await reporter.RunOnceAsync(CancellationToken.None, t0.AddMinutes(1))); // unchanged
        loaded.Add(sids[2]);
        Assert.True(await reporter.RunOnceAsync(CancellationToken.None, t0.AddMinutes(2))); // staff001 signed in
        Assert.Equal([@"DMSLAB\staff001", @"DMSLAB\student001"], api.Sent.Last());
        Assert.True(await reporter.RunOnceAsync(CancellationToken.None, t0.AddMinutes(40))); // refresh
        api.Accept = false;
        loaded.Clear();
        Assert.False(await reporter.RunOnceAsync(CancellationToken.None, t0.AddMinutes(41)));
        api.Accept = true;
        Assert.True(await reporter.RunOnceAsync(CancellationToken.None, t0.AddMinutes(42))); // retried after the failure
        Assert.Empty(api.Sent.Last());
    }

    private sealed class FakeSignedInApi : ISignedInUsersApi
    {
        public bool Accept { get; set; } = true;
        public List<IReadOnlyList<string>> Sent { get; } = [];

        public Task<bool> PostSignedInUsersAsync(IReadOnlyList<string> accounts, CancellationToken cancellationToken)
        {
            if (Accept)
            {
                Sent.Add(accounts);
            }

            return Task.FromResult(Accept);
        }
    }

    [Theory]
    [InlineData("S-1-5-21-1004336348-1177238915-682003330-1001", true)]
    [InlineData("S-1-12-1-1234567890-1234567890-1234567890-1234567890", true)]
    [InlineData("S-1-5-21-1004336348-1177238915-682003330-1001_Classes", false)]
    [InlineData("S-1-5-18", false)]
    [InlineData(".DEFAULT", false)]
    [InlineData("S-1-5-19", false)]
    public void Only_real_user_hives_count(string sid, bool expected)
    {
        Assert.Equal(expected, UserRegistryHives.IsUserSid(sid));
    }
}
