using System.Text.Json;
using Dms.Agent.Core.Jobs.Handlers;
using Dms.Agent.Core.Pki;
using Dms.Agent.Core.Protection;
using Xunit;

namespace Dms.Agent.Tests.Protection;

internal sealed class FakeDomainMembership : IDomainMembership
{
    public JoinState State { get; set; } = new(true, "DMSLAB");
    public bool DomainController { get; set; }
    public int UnjoinResult { get; set; }
    public int JoinWorkgroupResult { get; set; }
    public List<int> UnjoinCalls { get; } = [];
    public List<string> WorkgroupCalls { get; } = [];

    public JoinState GetJoinState() => State;

    public bool IsDomainController() => DomainController;

    public int Unjoin(int options)
    {
        UnjoinCalls.Add(options);
        if (UnjoinResult == 0)
        {
            State = new JoinState(false, "WORKGROUP");
        }

        return UnjoinResult;
    }

    public int JoinWorkgroup(string workgroup)
    {
        WorkgroupCalls.Add(workgroup);
        return JoinWorkgroupResult;
    }
}

public class DomainLeaveTests
{
    private static async Task<(string Status, JsonElement Result)> RunAsync(TestEnv env, FakeDomainMembership fake, object payload)
    {
        var handler = new DomainLeaveHandler(env.Reports, fake);
        (string status, _, object? result) = await handler.ExecuteAsync(Envelopes.Make("domain_leave", payload), CancellationToken.None);
        return (status, JsonSerializer.SerializeToElement(result));
    }

    private static TestEnv Thawed() => new(e => e.Engine.SessionThawed = true);

    [Fact]
    public async Task AlreadyWorkgroup_IsSuccess_WithoutUnjoin()
    {
        using var env = Thawed();
        var fake = new FakeDomainMembership { State = new JoinState(false, "WORKGROUP") };
        var run = await RunAsync(env, fake, new { });
        Assert.Equal("success", run.Status);
        Assert.True(run.Result.GetProperty("already_workgroup").GetBoolean());
        Assert.Equal(JsonValueKind.Null, run.Result.GetProperty("previous_domain").ValueKind);
        Assert.Empty(fake.UnjoinCalls);
    }

    [Fact]
    public async Task Joined_UnjoinsWithOptionsZero_AndReportsFields()
    {
        using var env = Thawed();
        var fake = new FakeDomainMembership { State = new JoinState(true, "DMSLAB") };
        var run = await RunAsync(env, fake, new { workgroup = "LAB-WG", expected_domain = "dmslab.ciu.local" });
        Assert.Equal("success", run.Status);
        Assert.Equal([0], fake.UnjoinCalls);
        Assert.Equal("DMSLAB", run.Result.GetProperty("previous_domain").GetString());
        Assert.Equal("LAB-WG", run.Result.GetProperty("workgroup").GetString());
        Assert.False(run.Result.GetProperty("already_workgroup").GetBoolean());
        Assert.True(run.Result.GetProperty("restart_required").GetBoolean());
        Assert.True(run.Result.GetProperty("workgroup_set").GetBoolean());
        Assert.Equal(["LAB-WG"], fake.WorkgroupCalls);
    }

    [Fact]
    public async Task WorkgroupFailure_IsNotFatal()
    {
        using var env = Thawed();
        var fake = new FakeDomainMembership { JoinWorkgroupResult = 5 };
        var run = await RunAsync(env, fake, new { workgroup = "LAB-WG" });
        Assert.Equal("success", run.Status);
        Assert.False(run.Result.GetProperty("workgroup_set").GetBoolean());
        Assert.Equal("LAB-WG", run.Result.GetProperty("workgroup").GetString());
    }

    [Fact]
    public async Task DomainController_IsRefused()
    {
        using var env = Thawed();
        var fake = new FakeDomainMembership { DomainController = true };
        var run = await RunAsync(env, fake, new { });
        Assert.Equal("failed", run.Status);
        Assert.Equal("is_domain_controller", run.Result.GetProperty("error_code").GetString());
        Assert.Empty(fake.UnjoinCalls);
    }

    [Fact]
    public async Task Frozen_IsStateConflict_AndNothingIsUnjoined()
    {
        using var env = new TestEnv();
        var fake = new FakeDomainMembership();
        var run = await RunAsync(env, fake, new { });
        Assert.Equal("failed", run.Status);
        Assert.Equal("state_conflict", run.Result.GetProperty("error_code").GetString());
        Assert.Empty(fake.UnjoinCalls);
    }

    [Fact]
    public async Task UnjoinError_IsFailedWithWin32Error()
    {
        using var env = Thawed();
        var fake = new FakeDomainMembership { UnjoinResult = 1355 };
        var run = await RunAsync(env, fake, new { });
        Assert.Equal("failed", run.Status);
        Assert.Equal("unjoin_failed", run.Result.GetProperty("error_code").GetString());
        Assert.Equal(1355, run.Result.GetProperty("win32_error").GetInt32());
        Assert.Empty(fake.WorkgroupCalls);
    }

    [Theory]
    [InlineData("")]
    [InlineData("TOO-LONG-WORKGROUP-NAME")]
    [InlineData("bad name")]
    [InlineData("bad_name")]
    [InlineData("a;b")]
    public async Task InvalidWorkgroup_IsRefused(string workgroup)
    {
        using var env = Thawed();
        var fake = new FakeDomainMembership();
        var run = await RunAsync(env, fake, new { workgroup });
        if (workgroup.Length == 0)
        {
            Assert.Equal("success", run.Status); // empty means the default WORKGROUP
            return;
        }

        Assert.Equal("failed", run.Status);
        Assert.Equal("invalid_request", run.Result.GetProperty("error_code").GetString());
        Assert.Empty(fake.UnjoinCalls);
    }

    [Fact]
    public async Task ExpectedDomainMismatch_IsRefused()
    {
        using var env = Thawed();
        var fake = new FakeDomainMembership { State = new JoinState(true, "OTHERCO") };
        var run = await RunAsync(env, fake, new { expected_domain = "dmslab.ciu.local" });
        Assert.Equal("failed", run.Status);
        Assert.Equal("domain_mismatch", run.Result.GetProperty("error_code").GetString());
        Assert.Empty(fake.UnjoinCalls);
    }
}

internal sealed class RecordingCertificateStore : IDeviceCertificateStore
{
    public List<(string DeviceId, string Keep)> Removed { get; } = [];
    public bool Throw { get; set; }

    public PendingKey CreateKeyAndCsr(string deviceId) => throw new NotSupportedException();

    public System.Security.Cryptography.X509Certificates.X509Certificate2 Install(PendingKey pending, string certificatePem, string? chainPem, string deviceId) => throw new NotSupportedException();

    public void DiscardKey(string keyName) => throw new NotSupportedException();

    public System.Security.Cryptography.X509Certificates.X509Certificate2? FindCurrent(string deviceId) => null;

    public void RemoveSuperseded(string deviceId, string keepThumbprint)
    {
        if (Throw)
        {
            throw new InvalidOperationException("boom");
        }

        Removed.Add((deviceId, keepThumbprint));
    }
}

public class AgentUninstallCleanerTests
{
    private const string Data = @"C:\ProgramData\DMS";

    private static string[] Lines(int restart)
    {
        string work = Path.Combine(Data, "SelfUninstall");
        string script = AgentUninstallScript.Build("DMSAgent", @"C:\Program Files\DMS Agent", Data, Path.Combine(work, "u.log"), Path.Combine(work, "u.cmd"), work, restart);
        return script.Split(["\r\n", "\n"], StringSplitOptions.None);
    }

    [Theory]
    [InlineData(0)]
    [InlineData(60)]
    public void Script_AlwaysDeletesTheWatchdogTask_BeforeStoppingTheService(int restart)
    {
        string[] lines = Lines(restart);
        int task = Array.FindIndex(lines, l => l.StartsWith("schtasks /delete /tn \"DMSAgent-Watchdog\" /f", StringComparison.Ordinal));
        int stop = Array.FindIndex(lines, l => l.StartsWith("sc stop", StringComparison.Ordinal));
        Assert.True(task >= 0 && task < stop);
    }

    [Fact]
    public void Script_HasNoShutdownLine_WithoutRestart()
    {
        Assert.DoesNotContain(Lines(0), l => l.StartsWith("shutdown", StringComparison.Ordinal));
    }

    [Fact]
    public void Script_RestartLine_IsBeforeTheFinalCleanup()
    {
        string[] lines = Lines(90);
        int shutdown = Array.FindIndex(lines, l => l.StartsWith("shutdown /r /t 90 /c \"", StringComparison.Ordinal) && l.Contains("/d p:4:1"));
        int cd = Array.FindIndex(lines, l => l.StartsWith("cd /d", StringComparison.Ordinal));
        int done = Array.FindIndex(lines, l => l.Contains("] done>>", StringComparison.Ordinal));
        Assert.True(done < shutdown && shutdown < cd);
        Assert.StartsWith("(goto) 2>nul", lines[^1]);
    }

    private static async Task<(JsonElement Result, FakeLauncher Launcher, string Script)> RunAsync(object extra, RecordingCertificateStore store)
    {
        using var env = new TestEnv(e => e.Engine.SessionThawed = true);
        var launcher = new FakeLauncher();
        var handler = new AgentUninstallHandler(env.Reports, launcher, env.Paths.ProgramData, store);
        var payload = new Dictionary<string, object?>
        {
            ["admin_confirmed"] = true,
            ["admin_confirmed_at"] = DateTimeOffset.UtcNow.ToString("O"),
            ["admin_confirmation_nonce"] = "n-1",
            ["install_dir"] = @"C:\Program Files\DMS Agent",
        };
        foreach (var p in JsonSerializer.SerializeToElement(extra).EnumerateObject())
        {
            payload[p.Name] = p.Value.Clone();
        }

        (string status, _, object? result) = await handler.ExecuteAsync(Envelopes.Make("uninstall_agent", payload), CancellationToken.None);
        Assert.Equal("success", status);
        string script = File.ReadAllText(launcher.Launched[0].Script);
        return (JsonSerializer.SerializeToElement(result), launcher, script);
    }

    [Fact]
    public async Task CertificateRemoval_OnlyWhenFlagged()
    {
        var off = new RecordingCertificateStore();
        var run = await RunAsync(new { }, off);
        Assert.Empty(off.Removed);
        Assert.False(run.Result.GetProperty("device_certificate_removed").GetBoolean());
        Assert.Equal(0, run.Result.GetProperty("restart_after_seconds").GetInt32());

        var on = new RecordingCertificateStore();
        run = await RunAsync(new { remove_device_certificate = true }, on);
        Assert.Single(on.Removed);
        Assert.Equal(string.Empty, on.Removed[0].Keep);
        Assert.True(run.Result.GetProperty("device_certificate_removed").GetBoolean());
    }

    [Fact]
    public async Task CertificateRemovalFailure_IsNotFatal()
    {
        var store = new RecordingCertificateStore { Throw = true };
        var run = await RunAsync(new { remove_device_certificate = true }, store);
        Assert.False(run.Result.GetProperty("device_certificate_removed").GetBoolean());
    }

    [Theory]
    [InlineData(5, 30)]
    [InlineData(120, 120)]
    [InlineData(9999, 600)]
    [InlineData(-4, 0)]
    public async Task RestartAfterSeconds_IsClamped_AndWrittenToTheScript(int asked, int expected)
    {
        var run = await RunAsync(new { restart_after_seconds = asked }, new RecordingCertificateStore());
        Assert.Equal(expected, run.Result.GetProperty("restart_after_seconds").GetInt32());
        Assert.Equal(expected > 0, run.Script.Contains($"shutdown /r /t {expected} ", StringComparison.Ordinal));
    }
}
