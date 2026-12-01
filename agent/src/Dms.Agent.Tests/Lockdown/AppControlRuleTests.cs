using System.Text.Json;
using Dms.Agent.Core.Jobs.Handlers;
using Dms.Agent.Core.Lockdown;
using Dms.Agent.Core.Protocol;
using Xunit;

namespace Dms.Agent.Tests.Lockdown;

public class AppControlRuleTests
{
    private static readonly string[] Approval = ["A-1"];

    private static object EnforceConfig(DateTimeOffset now, int revision = 1, int minHours = 72, object? extra = null) => new
    {
        mode = "enforce",
        revision,
        min_audit_hours = minHours,
        approval = new { approval_id = "A-1", approved_by = "admin@school", approver_type = "human", approved_at_utc = now.AddHours(-1).ToString("O") },
    };

    [Fact]
    public async Task First_deployment_on_win11_22H2_uses_citool_in_audit_without_restart()
    {
        using var lab = new LockdownLab(build: 22631);
        lab.SimulateCiTool();

        AppControlRuleResult r = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit", revision = 1 }), true, default);

        Assert.True(r.Compliant, r.Message);
        Assert.Contains(lab.Executor.CiToolCalls, a => a.StartsWith("--update-policy", StringComparison.Ordinal) && a.Contains("{6F1E2B8C-3A4D-4C5E-9B7A-D15C0A11AC01}.cip", StringComparison.Ordinal));
        Assert.False((bool)r.Extra!["reboot_required"]!);
        Assert.Equal("audit", r.Extra["mode"]);
        AppControlState state = lab.Store.Load();
        Assert.Equal("audit", state.Mode);
        Assert.Equal(lab.Clock, state.AuditStartedUtc);
        string xml = lab.Compiler.LastXmlByCip["{6F1E2B8C-3A4D-4C5E-9B7A-D15C0A11AC01}.cip"];
        Assert.Contains(AppControlPolicyBuilder.OptionAuditMode, AppControlPolicyBuilder.ReadOptions(xml));
        Assert.Contains("<VersionEx>10.1.0.1</VersionEx>", xml);
    }

    [Fact]
    public async Task Windows10_places_the_file_and_refreshes_through_wmi()
    {
        using var lab = new LockdownLab(build: 19045);

        AppControlRuleResult r = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);

        Assert.True(r.Compliant, r.Message);
        Assert.True(File.Exists(Path.Combine(lab.Paths.ActivePoliciesDirectory, "{6F1E2B8C-3A4D-4C5E-9B7A-D15C0A11AC01}.cip")));
        Assert.Empty(lab.Executor.CiToolCalls);
        Assert.Contains(lab.Executor.Calls, c => c.File.EndsWith("powershell.exe", StringComparison.OrdinalIgnoreCase));
        Assert.False((bool)r.Extra!["reboot_required"]!);
    }

    [Fact]
    public async Task Windows10_refresh_refused_reports_pending_restart_and_does_not_redeploy_every_cycle()
    {
        using var lab = new LockdownLab(build: 19045);
        lab.Executor.Handler = (_, _) => (4, string.Empty, "refused");

        AppControlRuleResult first = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        Assert.False(first.Compliant);
        Assert.StartsWith("pending_restart", first.Message);
        Assert.True((bool)first.Extra!["reboot_required"]!);
        int calls = lab.Executor.Calls.Count;

        AppControlRuleResult second = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        Assert.StartsWith("pending_restart", second.Message);
        Assert.Equal(calls, lab.Executor.Calls.Count);

        // After a restart the flag clears and the policy counts as deployed.
        lab.BootTime = lab.Clock.AddMinutes(5);
        lab.Clock = lab.Clock.AddMinutes(10);
        lab.Executor.Handler = (_, _) => (0, string.Empty, string.Empty);
        AppControlRuleResult third = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        Assert.True(third.Compliant, third.Message);
    }

    [Fact]
    public async Task Agent_never_asks_for_a_restart()
    {
        using var lab = new LockdownLab(build: 19045);
        lab.Executor.Handler = (_, _) => (4, string.Empty, "refused");
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        await lab.Rule.RemoveAsync(default);
        Assert.DoesNotContain(lab.Executor.Calls, c => c.File.Contains("shutdown", StringComparison.OrdinalIgnoreCase) || c.Args.Contains("Restart-Computer", StringComparison.OrdinalIgnoreCase));
    }

    [Fact]
    public async Task First_enforce_request_deploys_audit_instead_and_reports_the_refusal()
    {
        using var lab = new LockdownLab();
        lab.SimulateCiTool();

        AppControlRuleResult r = await lab.Rule.ApplyAsync(LockdownLab.Config(EnforceConfig(lab.Clock)), true, default);

        Assert.False(r.Compliant);
        Assert.Contains("enforce_refused (base_not_audited)", r.Message);
        Assert.Equal("audit", r.Extra!["effective_mode"]);
        Assert.Equal("audit", lab.Store.Load().Mode);
        Assert.Contains(lab.SecurityEvents, e => e.Kind == "app_control_enforce_refused");
    }

    [Fact]
    public async Task Enforce_after_audit_period_deploys_without_the_audit_option()
    {
        using var lab = new LockdownLab();
        lab.SimulateCiTool();
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit", revision = 1 }), true, default);

        lab.Clock = lab.Clock.AddHours(80);
        AppControlRuleResult r = await lab.Rule.ApplyAsync(LockdownLab.Config(EnforceConfig(lab.Clock, revision: 1)), true, default);

        Assert.True(r.Compliant, r.Message);
        Assert.Equal("enforce", r.Extra!["mode"]);
        string xml = lab.Compiler.LastXmlByCip["{6F1E2B8C-3A4D-4C5E-9B7A-D15C0A11AC01}.cip"];
        Assert.DoesNotContain(AppControlPolicyBuilder.OptionAuditMode, AppControlPolicyBuilder.ReadOptions(xml));
        Assert.Contains("<VersionEx>10.1.0.2</VersionEx>", xml);
        AppControlState state = lab.Store.Load();
        Assert.Equal("enforce", state.Mode);
        Assert.NotNull(state.EnforcedSinceUtc);
        Assert.Equal("A-1", state.ApprovalId);
        Assert.Contains(lab.SecurityEvents, e => e.Kind == "app_control_enforced");
    }

    [Fact]
    public async Task Enforce_is_refused_while_audit_shows_a_dms_component_would_be_blocked()
    {
        using var lab = new LockdownLab();
        lab.SimulateCiTool();
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        lab.Clock = lab.Clock.AddHours(80);
        lab.Events.Events.Add(FakeEvents.Block(3076, Path.Combine(lab.Paths.ProgramFiles, "DMS Agent", "Dms.Agent.Service.exe"), at: lab.Clock.AddHours(-1)));

        AppControlRuleResult r = await lab.Rule.ApplyAsync(LockdownLab.Config(EnforceConfig(lab.Clock)), true, default);

        Assert.False(r.Compliant);
        Assert.Contains("dms_component_would_block", r.Message);
        Assert.Equal("audit", lab.Store.Load().Mode);
    }

    [Fact]
    public async Task Changed_base_content_goes_back_through_audit_even_when_enforcing()
    {
        using var lab = new LockdownLab();
        lab.SimulateCiTool();
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit", revision = 1 }), true, default);
        lab.Clock = lab.Clock.AddHours(80);
        await lab.Rule.ApplyAsync(LockdownLab.Config(EnforceConfig(lab.Clock, revision: 1)), true, default);
        Assert.Equal("enforce", lab.Store.Load().Mode);

        // Same approval, but the deny list changed (a base change): the new content is audited first.
        object changed = new
        {
            mode = "enforce",
            revision = 2,
            deny_file_names = new[] { "newtool.exe" },
            approval = new { approval_id = "A-1", approved_by = "admin@school", approver_type = "human", approved_at_utc = lab.Clock.AddHours(-1).ToString("O") },
        };
        AppControlRuleResult r = await lab.Rule.ApplyAsync(LockdownLab.Config(changed), true, default);

        Assert.False(r.Compliant);
        Assert.Contains("base_not_audited", r.Message);
        Assert.Equal("audit", lab.Store.Load().Mode);
    }

    [Fact]
    public async Task Supplemental_only_change_while_enforcing_needs_no_new_audit()
    {
        using var lab = new LockdownLab();
        lab.SimulateCiTool();
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit", revision = 1 }), true, default);
        lab.Clock = lab.Clock.AddHours(80);
        await lab.Rule.ApplyAsync(LockdownLab.Config(EnforceConfig(lab.Clock, revision: 1)), true, default);

        object approved = new
        {
            mode = "enforce",
            revision = 2,
            allow_hashes = new[] { new { name = "Approved tool", sha256 = new string('D', 64) } },
            approval = new { approval_id = "A-1", approved_by = "admin@school", approver_type = "human", approved_at_utc = lab.Clock.AddHours(-1).ToString("O") },
        };
        AppControlRuleResult r = await lab.Rule.ApplyAsync(LockdownLab.Config(approved), true, default);

        Assert.True(r.Compliant, r.Message);
        Assert.Equal("enforce", lab.Store.Load().Mode);
        Assert.Contains(lab.Compiler.LastXmlByCip.Keys, k => k.StartsWith("{6F1E2B8C-3A4D-4C5E-9B7A-D15C0A11AC02}", StringComparison.Ordinal));
        Assert.Contains(lab.Executor.CiToolCalls, a => a.Contains("AC02", StringComparison.Ordinal));
    }

    [Fact]
    public async Task Kill_switch_reverts_to_audit_and_blocks_enforce_until_a_newer_approval()
    {
        using var lab = new LockdownLab();
        lab.SimulateCiTool();
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit", revision = 1 }), true, default);
        lab.Clock = lab.Clock.AddHours(80);
        object enforce = EnforceConfig(lab.Clock, revision: 1);
        await lab.Rule.ApplyAsync(LockdownLab.Config(enforce), true, default);
        Assert.Equal("enforce", lab.Store.Load().Mode);

        lab.Clock = lab.Clock.AddHours(2);
        AppControlRuleResult reverted = await lab.Rule.RevertToAuditAsync("students blocked from the LMS", default);

        Assert.True(reverted.Compliant, reverted.Message);
        AppControlState state = lab.Store.Load();
        Assert.Equal("audit", state.Mode);
        Assert.NotNull(state.KillSwitchAtUtc);
        Assert.Null(state.EnforcedSinceUtc);
        Assert.Contains(lab.SecurityEvents, e => e.Kind == "app_control_kill_switch");

        // The old approval (older than the kill switch) cannot switch enforce back on.
        AppControlRuleResult again = await lab.Rule.ApplyAsync(LockdownLab.Config(enforce), true, default);
        Assert.False(again.Compliant);
        Assert.Contains("kill_switch_active", again.Message);

        // A newer approval can, because the audit period of this content already ran.
        lab.Clock = lab.Clock.AddHours(3);
        AppControlRuleResult fresh = await lab.Rule.ApplyAsync(LockdownLab.Config(EnforceConfig(lab.Clock, revision: 1)), true, default);
        Assert.True(fresh.Compliant, fresh.Message);
        Assert.Equal("enforce", lab.Store.Load().Mode);
    }

    [Fact]
    public async Task Kill_switch_removes_the_policy_when_audit_cannot_be_deployed()
    {
        using var lab = new LockdownLab();
        lab.SimulateCiTool();
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit", revision = 1 }), true, default);
        lab.Clock = lab.Clock.AddHours(80);
        await lab.Rule.ApplyAsync(LockdownLab.Config(EnforceConfig(lab.Clock, revision: 1)), true, default);
        Assert.Equal("enforce", lab.Store.Load().Mode);
        lab.Compiler.Fail = true;

        AppControlRuleResult r = await lab.Rule.RevertToAuditAsync("x", default);

        Assert.Contains("policy removed instead", r.Message);
        Assert.Contains(lab.Executor.CiToolCalls, a => a.StartsWith("--remove-policy", StringComparison.Ordinal));
    }

    [Fact]
    public async Task Kill_switch_with_nothing_deployed_is_a_no_op()
    {
        using var lab = new LockdownLab();
        AppControlRuleResult r = await lab.Rule.RevertToAuditAsync("x", default);
        Assert.True(r.Compliant);
        Assert.Empty(lab.Executor.Calls);
    }

    [Fact]
    public async Task Remove_with_citool_removes_supplemental_first_then_base_and_clears_state()
    {
        using var lab = new LockdownLab();
        lab.SimulateCiTool();
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { allow_paths = new[] { @"C:\Program Files\Vendor\*" } }), true, default);

        AppControlRuleResult r = await lab.Rule.RemoveAsync(default);

        Assert.True(r.Compliant, r.Message);
        List<string> removes = lab.Executor.CiToolCalls.Where(a => a.StartsWith("--remove-policy", StringComparison.Ordinal)).ToList();
        Assert.Equal(2, removes.Count);
        Assert.Contains("AC02", removes[0]);
        Assert.Contains("AC01", removes[1]);
        Assert.Null(lab.Store.Load().PolicyId);
        Assert.False((bool)r.Extra!["reboot_required"]!);
    }

    [Fact]
    public async Task Remove_on_windows10_neutralises_with_allow_all_then_deletes_without_restart()
    {
        using var lab = new LockdownLab(build: 19045);
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        string file = Path.Combine(lab.Paths.ActivePoliciesDirectory, "{6F1E2B8C-3A4D-4C5E-9B7A-D15C0A11AC01}.cip");
        Assert.True(File.Exists(file));

        AppControlRuleResult r = await lab.Rule.RemoveAsync(default);

        Assert.True(r.Compliant, r.Message);
        Assert.False(File.Exists(file));
        Assert.False((bool)r.Extra!["reboot_required"]!);
        Assert.Contains("allow-all", r.Message);
        Assert.Contains(lab.Compiler.LastXmlByCip, kv => kv.Key.Contains("neutral", StringComparison.Ordinal) && kv.Value.Contains("10.1.0.2"));
    }

    [Fact]
    public async Task Remove_on_windows10_without_allow_all_sample_needs_a_restart()
    {
        using var lab = new LockdownLab(build: 19045);
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        File.Delete(Path.Combine(lab.Paths.ExamplePoliciesDirectory, "AllowAll.xml"));

        AppControlRuleResult r = await lab.Rule.RemoveAsync(default);

        Assert.True((bool)r.Extra!["reboot_required"]!);
    }

    [Fact]
    public async Task Second_apply_of_the_same_config_changes_nothing()
    {
        using var lab = new LockdownLab();
        lab.SimulateCiTool();
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        int updates = lab.Executor.CiToolCalls.Count(a => a.StartsWith("--update-policy", StringComparison.Ordinal));

        AppControlRuleResult r = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);

        Assert.True(r.Compliant);
        Assert.False((bool)r.Extra!["changed"]!);
        Assert.Equal(updates, lab.Executor.CiToolCalls.Count(a => a.StartsWith("--update-policy", StringComparison.Ordinal)));
        Assert.Equal(1, lab.Store.Load().Counter);
    }

    [Fact]
    public async Task Policy_removed_by_a_local_admin_is_reasserted()
    {
        using var lab = new LockdownLab(build: 19045);
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        File.Delete(Path.Combine(lab.Paths.ActivePoliciesDirectory, "{6F1E2B8C-3A4D-4C5E-9B7A-D15C0A11AC01}.cip"));

        AppControlRuleResult check = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), false, default);
        Assert.False(check.Compliant);
        Assert.False(File.Exists(Path.Combine(lab.Paths.ActivePoliciesDirectory, "{6F1E2B8C-3A4D-4C5E-9B7A-D15C0A11AC01}.cip")));

        AppControlRuleResult fix = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        Assert.True(fix.Compliant, fix.Message);
        Assert.True(File.Exists(Path.Combine(lab.Paths.ActivePoliciesDirectory, "{6F1E2B8C-3A4D-4C5E-9B7A-D15C0A11AC01}.cip")));
    }

    [Fact]
    public async Task Tampered_policy_file_is_reasserted_because_its_hash_changed()
    {
        using var lab = new LockdownLab(build: 19045);
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        string file = Path.Combine(lab.Paths.ActivePoliciesDirectory, "{6F1E2B8C-3A4D-4C5E-9B7A-D15C0A11AC01}.cip");
        File.WriteAllText(file, "allow everything");

        AppControlRuleResult fix = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);

        Assert.True(fix.Compliant, fix.Message);
        Assert.NotEqual("allow everything", File.ReadAllText(file));
    }

    [Fact]
    public async Task Check_only_mode_changes_nothing()
    {
        using var lab = new LockdownLab();
        lab.SimulateCiTool();
        AppControlRuleResult r = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), false, default);
        Assert.False(r.Compliant);
        Assert.DoesNotContain(lab.Executor.CiToolCalls, a => a.StartsWith("--update-policy", StringComparison.Ordinal));
        Assert.Null(lab.Store.Load().PolicyId);
    }

    [Fact]
    public async Task Old_windows_is_unsupported_and_nothing_runs()
    {
        using var lab = new LockdownLab(build: 17763);
        AppControlRuleResult r = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        Assert.False(r.Compliant);
        Assert.Contains("unsupported_os", r.Message);
        Assert.Empty(lab.Executor.Calls);
    }

    [Fact]
    public async Task Missing_compiler_or_sample_is_reported_not_papered_over()
    {
        using var lab = new LockdownLab();
        lab.SimulateCiTool();
        lab.Compiler.Fail = true;
        lab.Compiler.FailMessage = "compiler_unavailable: ConvertFrom-CIPolicy is not available";
        AppControlRuleResult r = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        Assert.Equal("compiler_unavailable", r.Extra!["error_code"]);

        File.Delete(Path.Combine(lab.Paths.ExamplePoliciesDirectory, "AllowMicrosoft.xml"));
        lab.Compiler.Fail = false;
        AppControlRuleResult r2 = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        Assert.Equal("template_error", r2.Extra!["error_code"]);
    }

    [Fact]
    public async Task Failed_citool_update_is_non_compliant_and_leaves_no_state()
    {
        using var lab = new LockdownLab();
        lab.Executor.Handler = (_, _) => (1, string.Empty, "access denied");
        AppControlRuleResult r = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        Assert.False(r.Compliant);
        Assert.Equal("deploy_failed", r.Extra!["error_code"]);
        Assert.Null(lab.Store.Load().PolicyId);
    }

    [Fact]
    public async Task Revision_rollback_is_refused()
    {
        using var lab = new LockdownLab();
        lab.SimulateCiTool();
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit", revision = 5 }), true, default);
        AppControlRuleResult r = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit", revision = 4 }), true, default);
        Assert.Equal("revision_rollback", r.Extra!["error_code"]);
    }

    [Fact]
    public async Task Report_lists_policies_mode_version_and_bounded_audit_events()
    {
        using var lab = new LockdownLab();
        lab.SimulateCiTool();
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit", revision = 3 }), true, default);
        lab.Clock = lab.Clock.AddHours(1);
        lab.Events.Events.Add(FakeEvents.Block(3076, @"C:\Tools\a.exe", "AA", at: lab.Clock.AddMinutes(-5)));
        lab.Events.Events.Add(FakeEvents.Block(3077, @"C:\Tools\b.exe", "BB", at: lab.Clock.AddMinutes(-4)));

        Dictionary<string, object?> report = await lab.Rule.BuildReportAsync(5, 24, default);

        Assert.Equal("audit", report["mode"]);
        Assert.Equal("10.3.0.1", report["policy_version"]);
        Assert.Equal(true, report["dms_policy_present"]);
        Assert.Equal(false, report["signed"]);
        var policies = (List<Dictionary<string, object?>>)report["active_policies"]!;
        Assert.Contains(policies, p => (string?)p["policy_id"] == "6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac01" && (bool?)p["enforced"] == true);
        using JsonDocument doc = JsonDocument.Parse(JsonSerializer.Serialize(report["events"]));
        Assert.Equal(1, doc.RootElement.GetProperty("would_block_total").GetInt32());
        Assert.Equal(1, doc.RootElement.GetProperty("blocked_total").GetInt32());
    }

    [Fact]
    public async Task Report_on_windows10_marks_enforcement_as_unknown()
    {
        using var lab = new LockdownLab(build: 19045);
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        Dictionary<string, object?> report = await lab.Rule.BuildReportAsync(5, 24, default);
        var policies = (List<Dictionary<string, object?>>)report["active_policies"]!;
        Assert.Single(policies);
        Assert.Null(policies[0]["enforced"]);
        Assert.Equal("files", policies[0]["source"]);
    }

    [Fact]
    public async Task Unreadable_event_log_does_not_break_the_report()
    {
        using var lab = new LockdownLab();
        lab.SimulateCiTool();
        lab.Events.Throw = true;
        Dictionary<string, object?> report = await lab.Rule.BuildReportAsync(5, 24, default);
        Assert.Null(report["events"]);
    }

    [Fact]
    public async Task Invalid_config_is_non_compliant_and_changes_nothing()
    {
        using var lab = new LockdownLab();
        AppControlRuleResult r = await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "enforce-now" }), true, default);
        Assert.False(r.Compliant);
        Assert.Equal("invalid_config", r.Extra!["error_code"]);
        Assert.Empty(lab.Executor.Calls);
    }

    [Fact]
    public async Task Policy_handler_routes_app_control_and_device_control_rules()
    {
        var app = new RecordingAppControl();
        var dev = new RecordingDeviceControl();
        var handler = new PolicyApplyHandler(null, () => false, () => app, () => dev);
        var envelope = new CommandEnvelopeDto
        {
            CommandId = Guid.NewGuid().ToString(),
            DeviceId = Guid.NewGuid().ToString(),
            Type = "apply_policy",
            Payload = new()
            {
                ["rules"] = new object[]
                {
                    new { type = "app_control", enforce = true, config = new { mode = "audit" } },
                    new { type = "device_control", enforce = false, config = new { removable_storage = new { removable_disks = "read_only" } } },
                },
            },
        };

        var result = await handler.ExecuteAsync(envelope, CancellationToken.None);

        Assert.Equal("success", result.Status);
        Assert.True(app.Applied);
        Assert.False(dev.Apply);
        using JsonDocument doc = JsonDocument.Parse(JsonSerializer.Serialize(result.Result));
        Assert.Equal("app_control", doc.RootElement.GetProperty("rules")[0].GetProperty("type").GetString());
        Assert.Equal("audit", doc.RootElement.GetProperty("rules")[0].GetProperty("mode").GetString());
    }

    [Fact]
    public async Task Signature_bypass_refuses_app_control()
    {
        var app = new RecordingAppControl();
        var handler = new PolicyApplyHandler(null, () => true, () => app, null);
        var envelope = new CommandEnvelopeDto
        {
            CommandId = Guid.NewGuid().ToString(),
            DeviceId = Guid.NewGuid().ToString(),
            Type = "apply_policy",
            Payload = new() { ["rules"] = new object[] { new { type = "app_control", enforce = true, config = new { mode = "audit" } } } },
        };

        var result = await handler.ExecuteAsync(envelope, CancellationToken.None);

        Assert.Equal("non_compliant", result.Status);
        Assert.False(app.Applied);
    }

    [Fact]
    public async Task Job_handlers_run_revert_remove_and_report()
    {
        using var lab = new LockdownLab();
        lab.SimulateCiTool();
        await lab.Rule.ApplyAsync(LockdownLab.Config(new { mode = "audit" }), true, default);
        var envelope = new CommandEnvelopeDto { CommandId = "c", DeviceId = "d", Type = "x", Payload = new() { ["reason"] = "test", ["top"] = 3 } };

        var revert = await new AppControlRevertToAuditHandler(lab.Rule).ExecuteAsync(envelope, default);
        Assert.Equal("success", revert.Status);
        var report = await new AppControlReportHandler(lab.Rule).ExecuteAsync(envelope, default);
        Assert.Equal("success", report.Status);
        var remove = await new AppControlRemoveHandler(lab.Rule).ExecuteAsync(envelope, default);
        Assert.Equal("success", remove.Status);
        Assert.Equal("app_control_revert_to_audit", new AppControlRevertToAuditHandler(lab.Rule).JobType);
        Assert.Equal("app_control_remove", new AppControlRemoveHandler(lab.Rule).JobType);
        Assert.Equal("app_control_report", new AppControlReportHandler(lab.Rule).JobType);
    }

    private sealed class RecordingAppControl : IAppControlRule
    {
        public bool Applied { get; private set; }

        public Task<AppControlRuleResult> ApplyAsync(JsonElement config, bool apply, CancellationToken cancellationToken)
        {
            Applied = true;
            return Task.FromResult(new AppControlRuleResult(true, "ok", new Dictionary<string, object?> { ["mode"] = "audit" }));
        }
    }

    private sealed class RecordingDeviceControl : IDeviceControlRule
    {
        public bool Apply { get; private set; } = true;

        public Task<DeviceControlRuleResult> ApplyAsync(JsonElement config, bool apply, CancellationToken cancellationToken)
        {
            Apply = apply;
            return Task.FromResult(new DeviceControlRuleResult(true, "ok"));
        }
    }
}

public class DeviceControlRuleTests
{
    private static async Task<DeviceControlRuleResult> Run(FakeRegistry reg, object config, bool apply = true)
        => await new DeviceControlRule(reg).ApplyAsync(LockdownLab.Config(config), apply, default);

    private static string Disk => DeviceControlRule.RemovableRoot + "\\" + DeviceControlRule.StorageClasses["removable_disks"];

    [Fact]
    public async Task Read_only_sets_deny_write_and_clears_deny_read()
    {
        var reg = new FakeRegistry();
        reg.SetDword(Disk, "Deny_Read", 1);
        DeviceControlRuleResult r = await Run(reg, new { removable_storage = new { removable_disks = "read_only" } });
        Assert.True(r.Compliant, r.Message);
        Assert.Equal(1, reg.GetValue(Disk, "Deny_Write"));
        Assert.Null(reg.GetValue(Disk, "Deny_Read"));
    }

    [Fact]
    public async Task Deny_sets_both_and_allow_removes_both()
    {
        var reg = new FakeRegistry();
        await Run(reg, new { removable_storage = new { removable_disks = "deny", cd_dvd = "read_only" } });
        Assert.Equal(1, reg.GetValue(Disk, "Deny_Read"));
        Assert.Equal(1, reg.GetValue(Disk, "Deny_Write"));
        await Run(reg, new { removable_storage = new { removable_disks = "allow" } });
        Assert.Null(reg.GetValue(Disk, "Deny_Read"));
        Assert.Null(reg.GetValue(Disk, "Deny_Write"));
        // The CD/DVD class was not mentioned the second time and is left as it was.
        Assert.Equal(1, reg.GetValue(DeviceControlRule.RemovableRoot + "\\" + DeviceControlRule.StorageClasses["cd_dvd"], "Deny_Write"));
    }

    [Fact]
    public async Task Deny_all_uses_the_root_value()
    {
        var reg = new FakeRegistry();
        await Run(reg, new { removable_storage = new { deny_all = true } });
        Assert.Equal(1, reg.GetValue(DeviceControlRule.RemovableRoot, "Deny_All"));
        await Run(reg, new { removable_storage = new { deny_all = false } });
        Assert.Null(reg.GetValue(DeviceControlRule.RemovableRoot, "Deny_All"));
    }

    [Fact]
    public async Task Device_install_lists_are_written_as_numbered_values_with_enable_flag_and_layering()
    {
        var reg = new FakeRegistry();
        DeviceControlRuleResult r = await Run(reg, new
        {
            device_install = new
            {
                deny_device_classes = new[] { "{6bdd1fc6-810f-11d0-bec7-08002be2092f}" },
                deny_device_ids = new[] { @"USB\VID_0781&PID_5530", @"USBSTOR\DiskGeneric" },
                allow_instance_ids = new[] { @"USB\VID_1F75&PID_0917\47802411805883" },
                layered = true,
                retroactive = true,
            },
        });

        Assert.True(r.Compliant, r.Message);
        string rk = DeviceControlRule.RestrictionsKey;
        Assert.Equal(1, reg.GetValue(rk, "DenyDeviceClasses"));
        Assert.Equal("{6bdd1fc6-810f-11d0-bec7-08002be2092f}", reg.GetValue(rk + "\\DenyDeviceClasses", "1"));
        Assert.Equal(@"USB\VID_0781&PID_5530", reg.GetValue(rk + "\\DenyDeviceIDs", "1"));
        Assert.Equal(@"USBSTOR\DiskGeneric", reg.GetValue(rk + "\\DenyDeviceIDs", "2"));
        Assert.Equal(1, reg.GetValue(rk, "AllowInstanceIDs"));
        Assert.Equal(1, reg.GetValue(rk, "AllowDenyLayered"));
        Assert.Equal(1, reg.GetValue(rk, "DenyDeviceIDsRetroactive"));
    }

    [Fact]
    public async Task Replacing_a_list_removes_old_entries_and_an_empty_list_disables_it()
    {
        var reg = new FakeRegistry();
        await Run(reg, new { device_install = new { deny_device_ids = new[] { "A", "B", "C" } } });
        await Run(reg, new { device_install = new { deny_device_ids = new[] { "X" } } });
        string key = DeviceControlRule.RestrictionsKey + "\\DenyDeviceIDs";
        Assert.Equal("X", reg.GetValue(key, "1"));
        Assert.Null(reg.GetValue(key, "2"));
        await Run(reg, new { device_install = new { deny_device_ids = Array.Empty<string>() } });
        Assert.Null(reg.GetValue(DeviceControlRule.RestrictionsKey, "DenyDeviceIDs"));
        Assert.Null(reg.GetValue(key, "1"));
    }

    [Theory]
    [InlineData("{745a17a0-74d3-11d0-b6fe-00a0c90f57da}")]
    [InlineData("{4D36E96B-E325-11CE-BFC1-08002BE10318}")]
    [InlineData("{36fc9e60-c465-11cf-8056-444553540000}")]
    [InlineData("{4d36e967-e325-11ce-bfc1-08002be10318}")]
    [InlineData("{4d36e972-e325-11ce-bfc1-08002be10318}")]
    public async Task Classes_the_pc_cannot_work_without_are_never_denied(string guid)
    {
        var reg = new FakeRegistry();
        DeviceControlRuleResult r = await Run(reg, new { device_install = new { deny_device_classes = new[] { guid } } });
        Assert.False(r.Compliant);
        Assert.Contains("can not be denied", r.Message);
        Assert.Empty(reg.Values);
    }

    [Fact]
    public async Task Protected_classes_may_be_allow_listed()
    {
        var reg = new FakeRegistry();
        DeviceControlRuleResult r = await Run(reg, new { device_install = new { allow_device_classes = new[] { "{745a17a0-74d3-11d0-b6fe-00a0c90f57da}" } } });
        Assert.True(r.Compliant, r.Message);
    }

    [Theory]
    [InlineData("not a guid")]
    [InlineData("")]
    public async Task Bad_class_values_are_rejected(string value)
        => Assert.False((await Run(new FakeRegistry(), new { device_install = new { deny_device_classes = new[] { value } } })).Compliant);

    [Fact]
    public async Task Wildcards_unknown_modes_and_empty_config_are_rejected()
    {
        Assert.False((await Run(new FakeRegistry(), new { device_install = new { deny_device_ids = new[] { @"USB\VID_*" } } })).Compliant);
        Assert.False((await Run(new FakeRegistry(), new { removable_storage = new { removable_disks = "block" } })).Compliant);
        Assert.False((await Run(new FakeRegistry(), new { })).Compliant);
    }

    [Fact]
    public async Task Check_only_reports_drift_and_writes_nothing()
    {
        var reg = new FakeRegistry();
        DeviceControlRuleResult r = await Run(reg, new { removable_storage = new { removable_disks = "deny" } }, apply: false);
        Assert.False(r.Compliant);
        Assert.Empty(reg.Values);
        await Run(reg, new { removable_storage = new { removable_disks = "deny" } });
        Assert.True((await Run(reg, new { removable_storage = new { removable_disks = "deny" } }, apply: false)).Compliant);
        reg.DeleteValue(Disk, "Deny_Read");
        Assert.False((await Run(reg, new { removable_storage = new { removable_disks = "deny" } }, apply: false)).Compliant);
    }

    [Fact]
    public void Keys_match_the_documented_policy_locations()
    {
        Assert.Equal(@"SOFTWARE\Policies\Microsoft\Windows\RemovableStorageDevices", DeviceControlRule.RemovableRoot);
        Assert.Equal(@"SOFTWARE\Policies\Microsoft\Windows\DeviceInstall\Restrictions", DeviceControlRule.RestrictionsKey);
        Assert.Equal("{53f5630d-b6bf-11d0-94f2-00a0c91efb8b}", DeviceControlRule.StorageClasses["removable_disks"]);
    }
}
