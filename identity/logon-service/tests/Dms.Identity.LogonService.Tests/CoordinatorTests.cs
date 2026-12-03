using Microsoft.Extensions.Logging;
using Dms.Identity.LogonService.Bridge;
using Dms.Identity.LogonService.Protocol;
using Xunit;

namespace Dms.Identity.LogonService.Tests;

public class CoordinatorTests
{
    private static (LogonCoordinator Coordinator, FakeBridge Bridge, CapturingLoggerProvider Log, StaticConfig Config, FakeDevice Device) Build(
        Dictionary<string, Func<TimeSpan, CancellationToken, Task<BridgeReply>>>? behaviour = null, Dms.Identity.LogonService.Config.LogonServiceConfig? config = null)
    {
        var log = new CapturingLoggerProvider();
        var cfg = new StaticConfig(config ?? T.Config());
        var bridge = new FakeBridge();
        foreach (var pair in behaviour ?? [])
        {
            bridge.Behaviour[pair.Key] = pair.Value;
        }

        var device = new FakeDevice();
        var coordinator = new LogonCoordinator(cfg, bridge, device, T.Factory(log).CreateLogger<LogonCoordinator>(), computerName: "LAB01-PC01");
        return (coordinator, bridge, log, cfg, device);
    }

    [Theory]
    [InlineData("in_sync", "ok")]
    [InlineData("aligned", "ok")]
    [InlineData("changed", "ok")]
    [InlineData("denied", "denied")]
    [InlineData("locked", "locked")]
    [InlineData("disabled", "disabled")]
    [InlineData("expired", "expired")]
    [InlineData("must_change", "must_change")]
    [InlineData("not_provisioned", "denied")]
    public async Task Bridge_status_maps_to_tile_result(string status, string expected)
    {
        var (coordinator, bridge, _, _, _) = Build(new() { ["bridge1.example"] = FakeBridge.Reply(status, "jdoe") });
        using LogonRequest request = T.Request();
        LogonResponse response = await coordinator.HandleAsync(request, default);
        Assert.Equal(expected, response.Result);
        Assert.Equal("11111111-2222-3333-4444-555555555555", response.RequestId);
        Assert.Equal(expected == "ok", response.Logon is not null);
        Assert.Single(bridge.Calls);
    }

    [Fact]
    public async Task Ok_uses_bridge_identity_and_builds_upn_from_realm()
    {
        var (coordinator, _, _, _, _) = Build(new() { ["bridge1.example"] = FakeBridge.Reply("aligned", "john.doe", "LABDOM") });
        using LogonRequest request = T.Request();
        LogonResponse response = await coordinator.HandleAsync(request, default);
        Assert.Equal(new LogonIdentity("LABDOM", "john.doe", "john.doe@dmslab.example"), response.Logon);
    }

    [Fact]
    public async Task Failover_goes_to_the_next_bridge_on_transport_failure()
    {
        var config = T.Config(["https://b1.example/", "https://b2.example/"]);
        var (coordinator, bridge, _, _, _) = Build(new() { ["b1.example"] = FakeBridge.Fail("connect_failure"), ["b2.example"] = FakeBridge.Reply("in_sync", "jdoe") }, config);
        using LogonRequest request = T.Request();
        LogonResponse response = await coordinator.HandleAsync(request, default);
        Assert.Equal("ok", response.Result);
        Assert.Equal(["b1.example", "b2.example"], bridge.Calls);
    }

    [Fact]
    public async Task A_bridge_that_says_unavailable_is_skipped_for_the_next_one()
    {
        var config = T.Config(["https://b1.example/", "https://b2.example/"]);
        var (coordinator, bridge, _, _, _) = Build(new() { ["b1.example"] = FakeBridge.Reply("unavailable"), ["b2.example"] = FakeBridge.Reply("denied") }, config);
        using LogonRequest request = T.Request();
        Assert.Equal("denied", (await coordinator.HandleAsync(request, default)).Result);
        Assert.Equal(2, bridge.Calls.Count);
    }

    [Fact]
    public async Task A_definite_answer_is_not_retried_on_another_bridge()
    {
        var config = T.Config(["https://b1.example/", "https://b2.example/"]);
        var (coordinator, bridge, _, _, _) = Build(new() { ["b1.example"] = FakeBridge.Reply("denied"), ["b2.example"] = FakeBridge.Reply("in_sync") }, config);
        using LogonRequest request = T.Request();
        Assert.Equal("denied", (await coordinator.HandleAsync(request, default)).Result);
        Assert.Equal(["b1.example"], bridge.Calls);
    }

    [Fact]
    public async Task Degraded_native_answers_ok_without_alignment()
    {
        var (coordinator, _, _, _, _) = Build(new() { ["bridge1.example"] = FakeBridge.Fail("connect_failure") });
        using LogonRequest request = T.Request();
        LogonResponse response = await coordinator.HandleAsync(request, default);
        Assert.Equal("ok", response.Result);
        Assert.Equal(new LogonIdentity("DMSLAB", "jdoe", "jdoe@dmslab.example"), response.Logon);
    }

    [Fact]
    public async Task Degraded_deny_answers_unavailable()
    {
        var config = T.Config(policy: "deny");
        var (coordinator, _, _, _, _) = Build(new() { ["bridge1.example"] = FakeBridge.Fail("connect_failure") }, config);
        using LogonRequest request = T.Request();
        LogonResponse response = await coordinator.HandleAsync(request, default);
        Assert.Equal("unavailable", response.Result);
        Assert.Null(response.Logon);
    }

    [Fact]
    public async Task Degraded_native_never_applies_to_password_change()
    {
        var (coordinator, _, _, _, _) = Build(new() { ["bridge1.example"] = FakeBridge.Fail("connect_failure") });
        using LogonRequest request = T.Request("change_password", newPassword: T.NewSecret);
        Assert.Equal("unavailable", (await coordinator.HandleAsync(request, default)).Result);
    }

    [Fact]
    public async Task Degraded_native_without_a_netbios_domain_is_unavailable()
    {
        var config = T.Config(netbios: "");
        var (coordinator, _, _, _, _) = Build(new() { ["bridge1.example"] = FakeBridge.Fail("connect_failure") }, config);
        using LogonRequest request = T.Request();
        Assert.Equal("unavailable", (await coordinator.HandleAsync(request, default)).Result);
    }

    [Fact]
    public async Task No_device_certificate_is_treated_as_bridge_unavailable()
    {
        var (coordinator, bridge, _, _, device) = Build(new() { ["bridge1.example"] = FakeBridge.Reply("in_sync") });
        device.Identity = null;
        using LogonRequest request = T.Request();
        LogonResponse response = await coordinator.HandleAsync(request, default);
        Assert.Equal("ok", response.Result); // native policy
        Assert.Empty(bridge.Calls);
    }

    [Fact]
    public async Task Timeout_is_bounded_per_bridge_and_falls_through_to_degraded_mode()
    {
        var config = T.Config(["https://b1.example/", "https://b2.example/"], policy: "deny", timeoutMs: 500, totalMs: 7000);
        var (coordinator, bridge, _, _, _) = Build(new() { ["b1.example"] = FakeBridge.HangUntilTimeout(), ["b2.example"] = FakeBridge.HangUntilTimeout() }, config);
        using LogonRequest request = T.Request();
        var watch = System.Diagnostics.Stopwatch.StartNew();
        LogonResponse response = await coordinator.HandleAsync(request, default);
        Assert.Equal("unavailable", response.Result);
        Assert.Equal(2, bridge.Calls.Count);
        Assert.InRange(watch.ElapsedMilliseconds, 900, 3000);
    }

    [Fact]
    public async Task Total_budget_limits_the_whole_attempt()
    {
        var config = T.Config(["https://b1.example/", "https://b2.example/", "https://b3.example/"], policy: "deny", timeoutMs: 1000, totalMs: 1000);
        var (coordinator, bridge, _, _, _) = Build(new()
        {
            ["b1.example"] = FakeBridge.HangUntilTimeout(),
            ["b2.example"] = FakeBridge.HangUntilTimeout(),
            ["b3.example"] = FakeBridge.HangUntilTimeout(),
        }, config);
        using LogonRequest request = T.Request();
        var watch = System.Diagnostics.Stopwatch.StartNew();
        await coordinator.HandleAsync(request, default);
        Assert.True(watch.ElapsedMilliseconds < 1800, $"took {watch.ElapsedMilliseconds} ms");
        Assert.Single(bridge.Calls);
    }

    [Fact]
    public async Task Password_is_never_logged_on_any_path()
    {
        foreach (string status in new[] { "in_sync", "denied", "locked", "unavailable" })
        {
            var (coordinator, _, log, _, _) = Build(new() { ["bridge1.example"] = FakeBridge.Reply(status, "jdoe") });
            using LogonRequest request = T.Request(newPassword: null);
            await coordinator.HandleAsync(request, default);
            Assert.DoesNotContain(T.Secret, log.All);
            Assert.Contains("jdoe", log.All);
            Assert.Contains("11111111-2222-3333-4444-555555555555", log.All);
        }

        var (failing, _, failLog, _, _) = Build(new() { ["bridge1.example"] = FakeBridge.Fail("connect_failure") });
        using LogonRequest failRequest = T.Request();
        await failing.HandleAsync(failRequest, default);
        Assert.DoesNotContain(T.Secret, failLog.All);
        Assert.Contains("connect_failure", failLog.All);
    }

    [Theory]
    [InlineData("tls_failure", "native", "ok")]
    [InlineData("connect_failure", "deny", "unavailable")]
    [InlineData("timeout", "native", "ok")]
    public async Task Each_fallback_logs_one_warning_with_the_failure_kind_and_no_credentials(string kind, string policy, string expectedResult)
    {
        var (coordinator, _, log, _, _) = Build(new() { ["bridge1.example"] = FakeBridge.Fail(kind) }, T.Config(policy: policy));
        using LogonRequest request = T.Request(user: "jdoe");

        LogonResponse response = await coordinator.HandleAsync(request, default);

        Assert.Equal(expectedResult, response.Result);
        string warning = Assert.Single(log.Warnings);
        Assert.Contains("failure_kind=" + kind, warning);
        Assert.Contains("policy=" + policy, warning);
        Assert.DoesNotContain("jdoe", warning);
        Assert.DoesNotContain(T.Secret, log.All);
    }

    [Fact]
    public async Task A_bridge_answer_logs_no_fallback_warning()
    {
        var (coordinator, _, log, _, _) = Build(new() { ["bridge1.example"] = FakeBridge.Reply("denied", "jdoe") });
        using LogonRequest request = T.Request();
        await coordinator.HandleAsync(request, default);
        Assert.Empty(log.Warnings);
    }

    [Fact]
    public async Task An_unexpected_bridge_fault_follows_the_degraded_policy_instead_of_dropping_the_request()
    {
        var (coordinator, _, log, _, _) = Build(new() { ["bridge1.example"] = (_, _) => throw new System.Security.Cryptography.CryptographicException("bad pem") }, T.Config(policy: "deny"));
        using LogonRequest request = T.Request();
        LogonResponse response = await coordinator.HandleAsync(request, default);
        Assert.Equal("unavailable", response.Result);
        Assert.Contains("failure_kind=bridge_internal_error", Assert.Single(log.Warnings));
        Assert.DoesNotContain("bad pem", log.All);
    }

    [Fact]
    public async Task Response_json_never_contains_the_password()
    {
        var (coordinator, _, _, _, _) = Build(new() { ["bridge1.example"] = FakeBridge.Reply("in_sync", "jdoe") });
        using LogonRequest request = T.Request();
        LogonResponse response = await coordinator.HandleAsync(request, default);
        Assert.DoesNotContain(T.Secret, System.Text.Encoding.UTF8.GetString(response.ToJsonBytes()));
    }

    [Fact]
    public async Task Config_changes_apply_to_the_next_request()
    {
        var (coordinator, _, _, config, _) = Build(new() { ["bridge1.example"] = FakeBridge.Fail("connect_failure") });
        using LogonRequest first = T.Request();
        Assert.Equal("ok", (await coordinator.HandleAsync(first, default)).Result);
        config.Current = T.Config(policy: "deny");
        using LogonRequest second = T.Request();
        Assert.Equal("unavailable", (await coordinator.HandleAsync(second, default)).Result);
    }
}
