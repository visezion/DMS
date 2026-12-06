using System.Diagnostics;
using Dms.Identity.AuthService.Logon;
using Dms.Identity.AuthService.Tests.Support;
using Xunit.Abstractions;

namespace Dms.Identity.AuthService.Tests;

/// <summary>
/// Measures the verifier itself (rate limit, bind, AD lookup, write, replica alignment) over the in-memory directories and prints p50/p95.
/// The fakes add no network time, so the numbers are the bridge's own overhead; the delayed scenario adds a fixed per-write latency to
/// show that the replica writes run in parallel (added time ~ one delay, not one per DC). The asserts are deliberately loose: this is a
/// measurement harness, not a flaky performance gate. Run with: dotnet test --filter VerifyBenchmark --logger "console;verbosity=detailed".
/// </summary>
public sealed class VerifyBenchmarkTests(ITestOutputHelper output)
{
    private const int Calls = 300;

    private static (double P50, double P95, double Max) Percentiles(List<double> ms)
    {
        ms.Sort();
        double At(double q) => ms[Math.Min(ms.Count - 1, (int)Math.Ceiling(q * ms.Count) - 1)];
        return (At(0.50), At(0.95), ms[^1]);
    }

    private async Task<(double P50, double P95, double Max)> RunAsync(string label, int replicas, bool inSync, TimeSpan writeDelay)
    {
        var h = new Harness(o =>
        {
            o.RateLimit.PerUsernamePerMinute = 100000;
            o.RateLimit.PerDevicePerMinute = 100000;
            for (int i = 0; i < replicas; i++) o.Samba.Hosts.Add($"dc{i + 2}.test");
        }, seedUser: false);
        for (int i = 0; i < Calls; i++)
        {
            string user = "user" + i;
            h.AddLdapUser(user, Secrets.UserPassword, "20261101090000Z");
            h.AddAdUser(user, inSync ? "dms-pwd:20261101090000Z" : "dms-pwd:20250101000000Z", adPassword: "old");
        }

        for (int i = 0; i < replicas; i++)
        {
            h.World.AddDc($"dc{i + 2}.test");
            if (writeDelay > TimeSpan.Zero) h.World.Delays[$"dc{i + 2}.test"] = writeDelay;
        }

        if (writeDelay > TimeSpan.Zero) h.World.Delays[FakeLdapWorld.AdHost] = writeDelay;

        await h.VerifyAsync(Harness.Request("user0", device: "warmup"), "warmup"); // JIT and pool warm-up, not measured
        var times = new List<double>();
        for (int i = 1; i < Calls; i++)
        {
            var watch = Stopwatch.StartNew();
            var res = await h.VerifyAsync(Harness.Request("user" + i, device: "dev-" + i), "dev-" + i);
            watch.Stop();
            Assert.Equal(inSync ? LogonStatus.InSync : LogonStatus.Aligned, res.Status);
            times.Add(watch.Elapsed.TotalMilliseconds);
        }

        var p = Percentiles(times);
        output.WriteLine($"BENCH {label,-48} n={times.Count} p50={p.P50:F2} ms  p95={p.P95:F2} ms  max={p.Max:F2} ms");
        return p;
    }

    [Fact]
    public async Task VerifyBenchmark_reports_p50_and_p95()
    {
        var inSync = await RunAsync("in_sync (no AD write)", 0, true, TimeSpan.Zero);
        var one = await RunAsync("aligned, 1 DC", 0, false, TimeSpan.Zero);
        var three = await RunAsync("aligned, write DC + 2 replicas", 2, false, TimeSpan.Zero);
        var oneSlow = await RunAsync("aligned, 1 DC, 20 ms per AD write", 0, false, TimeSpan.FromMilliseconds(20));
        var threeSlow = await RunAsync("aligned, write DC + 2 replicas, 20 ms per write", 2, false, TimeSpan.FromMilliseconds(20));

        Assert.True(inSync.P95 < 250 && one.P95 < 250 && three.P95 < 250, "the verifier's own overhead must stay far below the 8 s tile budget");
        // Parallel replica writes: two replicas add roughly one write latency (plus scheduling slack), not two.
        Assert.True(threeSlow.P50 - oneSlow.P50 < 55, $"replica writes should run in parallel: {oneSlow.P50:F1} ms -> {threeSlow.P50:F1} ms");
    }
}
