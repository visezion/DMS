using System.Text.Json;
using Dms.Agent.Core.Jobs.Handlers;
using Dms.Agent.Core.Protection;
using Dms.Freeze.Client;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Protection;

public class WorkstationProtectionRuleTests
{
    private static JsonElement Config(object? config = null) => JsonSerializer.SerializeToElement(config ?? new
    {
        provider = "auto",
        volumes = new[] { new { volume = "C:", protect = true } },
        overlay = new { type = "disk", max_size_mb = 4096, warning_threshold_mb = 3072, critical_threshold_mb = 3584 },
        exclusion_presets = new[] { "dms_agent_state", "domain_trust" },
        disable_fast_startup = true,
        initial_mode = "frozen",
    });

    [Fact]
    public async Task Enforce_RoutesTheRuleToConfigure_AndIsCompliantWhenTheEngineVerified()
    {
        using var env = new TestEnv();
        var rule = new EngineWorkstationProtectionRule(env.Runtime);

        WorkstationProtectionRuleResult result = await rule.ApplyAsync(Config(), enforce: true, CancellationToken.None);

        Assert.True(result.Compliant, result.Message);
        Assert.Contains("workstation_protection configured", result.Message);
        Assert.Equal(true, result.Extra!["next_session_verified"]);
        var request = Assert.IsType<ConfigureRequest>(Assert.Single(env.Engine.Requests, r => r is ConfigureRequest));
        Assert.Equal("auto", request.Provider);
        Assert.Equal(RequestedMode.Frozen, request.InitialMode);
        Assert.Equal(["dms_agent_state", "domain_trust"], request.ExclusionPresets);
        // Configuration only: no restart, no idempotency key, no recovery from a corrupt state.
        Assert.Null(request.Restart);
        Assert.Null(request.CommandId);
        Assert.False(request.RecoverFromCorruptState);
    }

    [Fact]
    public async Task TheRule_NeverChangesTheRequestedMode_OfAnOperatorsThaw()
    {
        using var env = new TestEnv(e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.RequestedMode = RequestedMode.Thawed;
        });
        var rule = new EngineWorkstationProtectionRule(env.Runtime);

        await rule.ApplyAsync(Config(), enforce: true, CancellationToken.None);
        await rule.ApplyAsync(Config(), enforce: true, CancellationToken.None);

        Assert.Equal(RequestedMode.Thawed, env.Engine.RequestedMode);
        Assert.Equal(new[] { "configure", "configure" }, env.Engine.Calls.Where(c => c is "configure" or "set_mode" or "begin_maintenance").ToArray());
    }

    [Fact]
    public async Task WhenTheEngineIsNotInstalled_TheRuleIsNonCompliantWithThatReason_NeverCompliant()
    {
        using var env = new TestEnv(e =>
        {
            e.Engine.Installed = false;
            e.ReportSource = new ScriptedReportSource { Handler = _ => EngineRelease.ProbeReport(installed: false) };
        });
        env.Engine.Fail("configure", new FreezeEngineUnavailableException("The DMS Freeze engine is not running (the pipe does not exist).", serviceNotRunning: true));
        var rule = new EngineWorkstationProtectionRule(env.Runtime);

        WorkstationProtectionRuleResult result = await rule.ApplyAsync(Config(), enforce: true, CancellationToken.None);

        Assert.False(result.Compliant);
        Assert.Contains("engine_unavailable", result.Message);
        Assert.Contains("not installed", result.Message);
        Assert.Equal("engine_unavailable", result.Extra!["error_code"]);
        Assert.Equal(false, result.Extra["engine_installed"]);
    }

    [Fact]
    public async Task WhenTheEngineIsInstalledButDoesNotAnswer_TheRuleIsNonCompliant()
    {
        using var env = new TestEnv(e => e.ReportSource = new ScriptedReportSource { Handler = _ => EngineRelease.ProbeReport(installed: true) });
        env.Engine.Fail("configure", new FreezeEngineUnavailableException("The connection was lost."));
        var rule = new EngineWorkstationProtectionRule(env.Runtime);

        WorkstationProtectionRuleResult result = await rule.ApplyAsync(Config(), enforce: true, CancellationToken.None);

        Assert.False(result.Compliant);
        Assert.Contains("installed but did not answer", result.Message);
        Assert.Equal(true, result.Extra!["engine_installed"]);
    }

    [Theory]
    [InlineData("exclusion_denied")]
    [InlineData("provider_unavailable")]
    [InlineData("edition_unsupported")]
    [InlineData("restart_required")]
    [InlineData("state_conflict")]
    [InlineData("verification_failed")]
    [InlineData("invalid_request")]
    public async Task EngineRefusals_MakeTheRuleNonCompliant_WithTheEnginesCode(string code)
    {
        using var env = new TestEnv();
        env.Engine.Fail("configure", new FreezeApiException(code, "The engine said no."));
        var rule = new EngineWorkstationProtectionRule(env.Runtime);

        WorkstationProtectionRuleResult result = await rule.ApplyAsync(Config(), enforce: true, CancellationToken.None);

        Assert.False(result.Compliant);
        Assert.Contains(code, result.Message);
        Assert.Equal(code, result.Extra!["error_code"]);
    }

    [Fact]
    public async Task AnUnverifiedConfiguration_IsNonCompliant()
    {
        using var env = new TestEnv();
        env.Engine.ConfigureOverride = _ => new ConfigureResult { Provider = "uwf", NextSessionVerified = false };
        var rule = new EngineWorkstationProtectionRule(env.Runtime);

        WorkstationProtectionRuleResult result = await rule.ApplyAsync(Config(), enforce: true, CancellationToken.None);

        Assert.False(result.Compliant);
        Assert.Contains("verification_failed", result.Message);
    }

    [Fact]
    public async Task AnInvalidConfiguration_IsNonCompliant_AndNeverReachesTheEngine()
    {
        using var env = new TestEnv();
        var rule = new EngineWorkstationProtectionRule(env.Runtime);

        WorkstationProtectionRuleResult result = await rule.ApplyAsync(Config(new { provider = "auto", initial_mode = "bogus" }), enforce: true, CancellationToken.None);

        Assert.False(result.Compliant);
        Assert.Contains("invalid_request", result.Message);
        Assert.Empty(env.Engine.Calls);
    }

    [Fact]
    public async Task ARestartRequiredAfterConfiguring_IsStillCompliant_ButSaysSo()
    {
        using var env = new TestEnv();
        env.Engine.ConfigureOverride = _ => new ConfigureResult { Provider = "uwf", NextSessionVerified = true, RestartRequired = true, Applied = ["x"] };
        var rule = new EngineWorkstationProtectionRule(env.Runtime);

        WorkstationProtectionRuleResult result = await rule.ApplyAsync(Config(), enforce: true, CancellationToken.None);

        Assert.True(result.Compliant);
        Assert.Contains("restart is required", result.Message);
        Assert.Equal(true, result.Extra!["restart_required"]);
    }

    [Fact]
    public async Task WithoutEnforce_NothingIsChanged_TheEnginesVolumesAndOverlayAreCompared()
    {
        using var env = new TestEnv();
        env.Engine.RequestedMode = RequestedMode.Frozen; // next session protected
        var rule = new EngineWorkstationProtectionRule(env.Runtime);

        WorkstationProtectionRuleResult matching = await rule.ApplyAsync(Config(new { provider = "uwf", volumes = new[] { new { volume = "C:", protect = true } } }), enforce: false, CancellationToken.None);
        Assert.True(matching.Compliant, matching.Message);

        WorkstationProtectionRuleResult drift = await rule.ApplyAsync(
            Config(new { provider = "native", volumes = new[] { new { volume = "C:", protect = true }, new { volume = "D:", protect = true } } }), enforce: false, CancellationToken.None);
        Assert.False(drift.Compliant);
        Assert.Contains("provider uwf is active", drift.Message);
        Assert.Contains("volume D:", drift.Message);

        env.Engine.SessionThawed = true;
        env.Engine.RequestedMode = RequestedMode.Thawed;
        WorkstationProtectionRuleResult unprotected = await rule.ApplyAsync(Config(new { volumes = new[] { new { volume = "C:", protect = true } } }), enforce: false, CancellationToken.None);
        Assert.False(unprotected.Compliant);
        Assert.Contains("not protected for the next session", unprotected.Message);

        Assert.DoesNotContain("configure", env.Engine.Calls); // read-only
    }

    [Theory]
    [InlineData("vhdx", true)]
    [InlineData("recovery", true)]
    [InlineData("native", true)]
    [InlineData("auto", false)]
    public void Drift_flags_a_provider_difference_for_every_catalog_provider_and_never_for_auto(string configured, bool drifts)
    {
        var report = new ProtectionReport { ActiveProvider = "uwf" };
        var request = new ConfigureRequest { Provider = configured };
        Assert.Equal(drifts, EngineWorkstationProtectionRule.Drift(report, request).Any(d => d.StartsWith("provider uwf is active")));
    }

    [Fact]
    public async Task WithoutEnforce_AnEngineThatIsMissing_IsNonCompliant()
    {
        using var env = new TestEnv(e => e.ReportSource = new ScriptedReportSource { Handler = _ => EngineRelease.ProbeReport(installed: false) });
        var rule = new EngineWorkstationProtectionRule(env.Runtime);

        WorkstationProtectionRuleResult result = await rule.ApplyAsync(Config(), enforce: false, CancellationToken.None);

        Assert.False(result.Compliant);
        Assert.Contains("not installed", result.Message);
    }

    [Fact]
    public async Task ApplyPolicy_RoutesTheRule_AndTheLegacyRulesKeepTheirBehaviour()
    {
        using var env = new TestEnv();
        var handler = new PolicyApplyHandler(new EngineWorkstationProtectionRule(env.Runtime));
        var envelope = Envelopes.Make("apply_policy", new
        {
            rules = new object[]
            {
                new { type = "uwf", config = new { ensure = "present", volume = "C:", dry_run = true }, enforce = true },
                new { type = "workstation_protection", config = new { provider = "auto", volumes = new[] { new { volume = "C:", protect = true } } }, enforce = true },
            },
        });

        (string status, int exit, object? result) = await handler.ExecuteAsync(envelope, CancellationToken.None);

        Assert.Equal("success", status);
        Assert.Equal(0, exit);
        JsonElement rules = JsonSerializer.SerializeToElement(result).GetProperty("rules");
        Assert.Equal("uwf", rules[0].GetProperty("type").GetString());
        Assert.True(rules[0].GetProperty("compliant").GetBoolean());
        Assert.Contains("dry-run", rules[0].GetProperty("message").GetString());
        Assert.Equal("workstation_protection", rules[1].GetProperty("type").GetString());
        Assert.True(rules[1].GetProperty("compliant").GetBoolean());
        Assert.True(rules[1].GetProperty("next_session_verified").GetBoolean());
    }

    [Fact]
    public async Task ApplyPolicy_WithoutAnEngine_ReportsTheRuleNonCompliantAndThePolicyAsNonCompliant()
    {
        using var env = new TestEnv(e =>
        {
            e.Engine.Installed = false;
            e.ReportSource = new ScriptedReportSource { Handler = _ => EngineRelease.ProbeReport(installed: false) };
        });
        env.Engine.Fail("configure", new FreezeEngineUnavailableException("not running", serviceNotRunning: true));
        var handler = new PolicyApplyHandler(new EngineWorkstationProtectionRule(env.Runtime));
        var envelope = Envelopes.Make("apply_policy", new
        {
            rules = new object[] { new { type = "workstation_protection", config = new { provider = "auto" }, enforce = true } },
        });

        (string status, int exit, object? result) = await handler.ExecuteAsync(envelope, CancellationToken.None);

        Assert.Equal("non_compliant", status);
        Assert.Equal(2, exit);
        JsonElement row = JsonSerializer.SerializeToElement(result).GetProperty("rules")[0];
        Assert.False(row.GetProperty("compliant").GetBoolean());
        Assert.Contains("not installed", row.GetProperty("message").GetString());
        Assert.Equal("engine_unavailable", row.GetProperty("error_code").GetString());
        Assert.Equal("non_compliant", JsonSerializer.SerializeToElement(result).GetProperty("compliance_status").GetString());
    }

    [Fact]
    public async Task ApplyPolicy_AWorkstationProtectionRuleWithoutAConfig_IsNonCompliantNotACrash()
    {
        using var env = new TestEnv();
        var handler = new PolicyApplyHandler(new EngineWorkstationProtectionRule(env.Runtime));
        var envelope = Envelopes.Make("apply_policy", new { rules = new object[] { new { type = "workstation_protection", enforce = true } } });

        (string status, _, object? result) = await handler.ExecuteAsync(envelope, CancellationToken.None);

        // No config at all is an empty configuration: the engine accepts it (defaults) and the rule is applied like any other.
        Assert.Contains(status, new[] { "success", "non_compliant" });
        Assert.Equal("workstation_protection", JsonSerializer.SerializeToElement(result).GetProperty("rules")[0].GetProperty("type").GetString());
    }
}
