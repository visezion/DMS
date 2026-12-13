using System.Text.Json;
using Dms.Agent.Core.Jobs.Handlers;
using Xunit;

namespace Dms.Agent.Tests;

public class RemoteDesktopRuleTests
{
    private sealed class FakeRegistry : IRemoteDesktopRegistry
    {
        public int? Deny { get; set; } = 1;
        public int? PolicyDeny { get; set; }
        public int? Port { get; set; } = 3389;
        public void SetDeny(int value) => Deny = value;
    }

    /// <summary>A netsh that keeps rules by name, records every call and can fail "add".</summary>
    private sealed class FakeNetsh
    {
        public Dictionary<string, string> Rules { get; } = new(StringComparer.OrdinalIgnoreCase);
        public List<string> Calls { get; } = new();
        public bool FailAdd { get; set; }

        public Task<(int ExitCode, string StdOut, string StdErr)> Run(string file, string args, CancellationToken _)
        {
            Assert.Equal("netsh", file);
            Calls.Add(args);
            string name = args.Split("name=\"", 2)[1].Split('"', 2)[0];
            if (args.StartsWith("advfirewall firewall show rule", StringComparison.Ordinal))
            {
                return Task.FromResult(Rules.ContainsKey(name) ? (0, "Rule Name: " + name, "") : (1, "No rules match the specified criteria.", ""));
            }

            if (args.StartsWith("advfirewall firewall add rule", StringComparison.Ordinal))
            {
                if (FailAdd)
                {
                    return Task.FromResult((1, "", "error"));
                }

                Rules[name] = args;
                return Task.FromResult((0, "Ok.", ""));
            }

            if (args.StartsWith("advfirewall firewall set rule", StringComparison.Ordinal))
            {
                Rules[name] = args;
                return Task.FromResult((0, "Updated 1 rule(s).", ""));
            }

            if (args.StartsWith("advfirewall firewall delete rule", StringComparison.Ordinal))
            {
                Rules.Remove(name);
                return Task.FromResult((0, "Deleted 1 rule(s).", ""));
            }

            return Task.FromResult((1, "", "unexpected"));
        }
    }

    private static JsonElement Config(string json) => JsonDocument.Parse(json).RootElement;

    [Fact]
    public async Task Turning_on_sets_the_registry_and_opens_the_firewall_for_the_local_subnet_only()
    {
        var registry = new FakeRegistry();
        var netsh = new FakeNetsh();
        var (compliant, message) = await new RemoteDesktopRule(netsh.Run, registry).ApplyAsync(Config("{\"enabled\":true}"), true, CancellationToken.None);

        Assert.True(compliant, message);
        Assert.Equal(0, registry.Deny);
        Assert.Equal("remote_desktop: on, port 3389, firewall open for localsubnet", message);
        Assert.Contains("protocol=TCP localport=3389 remoteip=localsubnet profile=any", netsh.Rules[RemoteDesktopRule.TcpRuleName], StringComparison.Ordinal);
        Assert.Contains("protocol=UDP localport=3389 remoteip=localsubnet profile=any", netsh.Rules[RemoteDesktopRule.UdpRuleName], StringComparison.Ordinal);
        Assert.Contains("dir=in action=allow", netsh.Rules[RemoteDesktopRule.TcpRuleName], StringComparison.Ordinal);
    }

    [Fact]
    public async Task A_custom_port_and_allowed_subnets_are_used()
    {
        var registry = new FakeRegistry { Port = 3390 };
        var netsh = new FakeNetsh();
        var (compliant, message) = await new RemoteDesktopRule(netsh.Run, registry)
            .ApplyAsync(Config("{\"allow_from\":[\"10.20.0.0/16\",\"192.168.1.5\",\"localsubnet\"]}"), true, CancellationToken.None);

        Assert.True(compliant, message);
        Assert.Contains("localport=3390 remoteip=10.20.0.0/16,192.168.1.5,localsubnet", netsh.Rules[RemoteDesktopRule.TcpRuleName], StringComparison.Ordinal);
    }

    [Fact]
    public async Task Applying_again_updates_the_rules_in_place_and_never_deletes_them()
    {
        var registry = new FakeRegistry();
        var netsh = new FakeNetsh();
        var rule = new RemoteDesktopRule(netsh.Run, registry);
        await rule.ApplyAsync(Config("{}"), true, CancellationToken.None);
        netsh.Calls.Clear();

        var (compliant, _) = await rule.ApplyAsync(Config("{\"allow_from\":[\"10.0.0.0/8\"]}"), true, CancellationToken.None);

        Assert.True(compliant);
        Assert.DoesNotContain(netsh.Calls, c => c.StartsWith("advfirewall firewall delete", StringComparison.Ordinal));
        Assert.DoesNotContain(netsh.Calls, c => c.StartsWith("advfirewall firewall add", StringComparison.Ordinal));
        Assert.Contains("remoteip=10.0.0.0/8", netsh.Rules[RemoteDesktopRule.TcpRuleName], StringComparison.Ordinal);
        Assert.Equal(2, netsh.Rules.Count);
    }

    [Fact]
    public async Task Turning_off_sets_deny_and_removes_only_the_dms_rules()
    {
        var registry = new FakeRegistry { Deny = 0 };
        var netsh = new FakeNetsh();
        netsh.Rules[RemoteDesktopRule.TcpRuleName] = "x";
        netsh.Rules[RemoteDesktopRule.UdpRuleName] = "x";
        netsh.Rules["Remote Desktop - User Mode (TCP-In)"] = "windows";

        var (compliant, message) = await new RemoteDesktopRule(netsh.Run, registry).ApplyAsync(Config("{\"enabled\":false}"), true, CancellationToken.None);

        Assert.True(compliant, message);
        Assert.Equal(1, registry.Deny);
        Assert.Equal(new[] { "Remote Desktop - User Mode (TCP-In)" }, netsh.Rules.Keys.ToArray());
    }

    [Fact]
    public async Task On_in_the_registry_but_without_the_firewall_rule_is_not_compliant_in_audit_mode()
    {
        var registry = new FakeRegistry { Deny = 0 };
        var netsh = new FakeNetsh();
        var (compliant, message) = await new RemoteDesktopRule(netsh.Run, registry).ApplyAsync(Config("{}"), false, CancellationToken.None);

        Assert.False(compliant);
        Assert.Contains("firewall rule for it is missing", message, StringComparison.Ordinal);
        Assert.Empty(netsh.Rules);
        Assert.Equal(0, registry.Deny);
    }

    [Fact]
    public async Task A_group_policy_that_turns_remote_desktop_off_is_reported()
    {
        var registry = new FakeRegistry { PolicyDeny = 1 };
        var (compliant, message) = await new RemoteDesktopRule(new FakeNetsh().Run, registry).ApplyAsync(Config("{}"), true, CancellationToken.None);

        Assert.False(compliant);
        Assert.Contains("Group Policy", message, StringComparison.Ordinal);
    }

    [Fact]
    public async Task A_failed_netsh_add_is_not_compliant()
    {
        var netsh = new FakeNetsh { FailAdd = true };
        var (compliant, message) = await new RemoteDesktopRule(netsh.Run, new FakeRegistry()).ApplyAsync(Config("{}"), true, CancellationToken.None);

        Assert.False(compliant);
        Assert.Contains("could not be added", message, StringComparison.Ordinal);
    }

    [Theory]
    [InlineData("[\"any\"]")]
    [InlineData("[\"0.0.0.0/0\"]")]
    [InlineData("[\"10.0.0.0/8 remoteip=any\"]")]
    [InlineData("[\"10.0.0.1\\\" dir=out\"]")]
    [InlineData("[\"\"]")]
    [InlineData("[]")]
    [InlineData("\"10.0.0.0/8\"")]
    public async Task Invalid_or_too_wide_allow_from_is_refused_and_changes_nothing(string allowFrom)
    {
        var registry = new FakeRegistry();
        var netsh = new FakeNetsh();
        var (compliant, message) = await new RemoteDesktopRule(netsh.Run, registry).ApplyAsync(Config("{\"allow_from\":" + allowFrom + "}"), true, CancellationToken.None);

        Assert.False(compliant);
        Assert.StartsWith("remote_desktop: allow_from", message, StringComparison.Ordinal);
        Assert.Empty(netsh.Calls);
        Assert.Equal(1, registry.Deny);
    }

    [Theory]
    [InlineData("LocalSubnet", "localsubnet")]
    [InlineData("10.1.2.3", "10.1.2.3")]
    [InlineData("10.1.0.0/16", "10.1.0.0/16")]
    [InlineData("10.1.0.1-10.1.0.50", "10.1.0.1-10.1.0.50")]
    [InlineData("fd00::/8", "fd00::/8")]
    public void Valid_addresses_are_normalized(string input, string expected)
    {
        Assert.Equal(expected, RemoteDesktopRule.NormalizeAddress(input));
    }
}
