using System.Diagnostics;
using System.Runtime.InteropServices;
using System.Text.Json;
using Dms.Agent.Core.Jobs.Handlers;
using Xunit;

namespace Dms.Agent.Tests;

/// <summary>A policy <c>command</c> rule runs as SYSTEM: it always has a time limit, and the limit kills the whole process tree.</summary>
public sealed class PolicyCommandTimeoutTests
{
    private static JsonElement Config(string json) => JsonDocument.Parse(json).RootElement.Clone();

    [Fact]
    public void Rule_without_timeout_gets_the_ten_minute_default()
    {
        Assert.Equal(600, PolicyApplyHandler.ResolveCommandTimeoutSeconds(Config("{\"command\":\"x\"}")));
        Assert.Equal(600, PolicyApplyHandler.ResolveCommandTimeoutSeconds(Config("{\"command\":\"x\",\"timeout_seconds\":\"soon\"}")));
    }

    [Fact]
    public void Rule_timeout_is_used_and_clamped()
    {
        Assert.Equal(120, PolicyApplyHandler.ResolveCommandTimeoutSeconds(Config("{\"timeout_seconds\":120}")));
        Assert.Equal(30, PolicyApplyHandler.ResolveCommandTimeoutSeconds(Config("{\"timeout_seconds\":1}")));
        Assert.Equal(3600, PolicyApplyHandler.ResolveCommandTimeoutSeconds(Config("{\"timeout_seconds\":999999}")));
    }

    [Fact]
    public async Task Command_that_outlives_its_limit_is_killed_with_its_children()
    {
        if (!RuntimeInformation.IsOSPlatform(OSPlatform.Windows))
        {
            return;
        }

        var clock = Stopwatch.StartNew();
        // cmd.exe starts ping.exe as a child; killing only cmd.exe would leave ping holding the output pipe open for 30 seconds.
        var result = await ProcessRunner.RunPolicyCommandAsync("ping -n 30 127.0.0.1", CancellationToken.None, TimeSpan.FromSeconds(2));
        clock.Stop();

        Assert.Equal(ProcessRunner.PolicyCommandTimedOutExitCode, result.ExitCode);
        Assert.Contains("timed out", result.StdErr);
        Assert.True(clock.Elapsed < TimeSpan.FromSeconds(15), $"took {clock.Elapsed}");
    }

    [Fact]
    public async Task Command_that_finishes_in_time_returns_its_exit_code_and_output()
    {
        if (!RuntimeInformation.IsOSPlatform(OSPlatform.Windows))
        {
            return;
        }

        var result = await ProcessRunner.RunPolicyCommandAsync("echo dms-ok", CancellationToken.None, TimeSpan.FromSeconds(30));

        Assert.Equal(0, result.ExitCode);
        Assert.Contains("dms-ok", result.StdOut);
    }
}
