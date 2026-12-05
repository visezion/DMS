using System.Text.Json;
using Dms.Agent.Core.GroupPolicy;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;
using Xunit;

namespace Dms.Agent.Tests.GroupPolicy;

internal sealed class FakeGpoProcess : IGpoProcess
{
    public List<(string Exe, string[] Args)> Calls { get; } = [];
    public List<string> XmlPaths { get; } = [];
    public bool TimeOut { get; set; }
    public int GpUpdateExit { get; set; }
    public string GpUpdateOutput { get; set; } = "Updating policy...\r\nComputer Policy update has completed successfully.";

    /// <summary>Fixture written for the user scope; <c>null</c> writes nothing (gpresult prints "no RSOP data").</summary>
    public string? UserFixture { get; set; } = "computer-and-user.xml";

    public Task<GpoProcessResult> RunAsync(string exe, IReadOnlyList<string> args, TimeSpan timeout, CancellationToken ct)
    {
        Calls.Add((exe, args.ToArray()));
        if (TimeOut)
        {
            return Task.FromResult(new GpoProcessResult(-1, string.Empty, string.Empty, true, 1));
        }

        if (Path.GetFileName(exe).Equals("gpupdate.exe", StringComparison.OrdinalIgnoreCase))
        {
            return Task.FromResult(new GpoProcessResult(GpUpdateExit, GpUpdateOutput, string.Empty, false, 1234));
        }

        int x = args.ToList().IndexOf("/x");
        string path = args[x + 1];
        XmlPaths.Add(path);
        bool user = args.Contains("user");
        string? fixture = user ? UserFixture : "computer.xml";
        if (fixture is null)
        {
            return Task.FromResult(new GpoProcessResult(0, "INFO: The user \"CORP\\alice\" does not have RSOP data.", string.Empty, false, 5));
        }

        File.Copy(GpResultParserTests.Fixture(fixture), path);
        return Task.FromResult(new GpoProcessResult(0, "Writing report", string.Empty, false, 5));
    }
}

internal sealed class FakeDomain(bool joined = true, string computer = "PC-LAB-01") : IDomainInfo
{
    public bool IsDomainJoined() => joined;

    public string ComputerName => computer;
}

internal sealed class FakeGpoWts : IWtsApi
{
    public List<WtsSession> Sessions { get; } = [];

    public IReadOnlyList<WtsSession> EnumerateSessions() => Sessions;

    public bool SendMessage(int sessionId, string title, string message, int timeoutSeconds) => false;

    public bool Logoff(int sessionId) => false;

    public bool Disconnect(int sessionId) => false;
}

public sealed class GroupPolicyHandlerTests : IDisposable
{
    private readonly string _temp = Path.Combine(Path.GetTempPath(), "dms-gpo-test-" + Guid.NewGuid().ToString("N"));
    private readonly FakeGpoProcess _process = new();
    private readonly FakeGpoWts _wts = new();
    private const string SysDir = @"C:\Windows\System32";

    public void Dispose()
    {
        try
        {
            Directory.Delete(_temp, true);
        }
        catch (IOException)
        {
        }
    }

    private GpoReportCollector Collector(bool joined = true) => new(_process, new FakeDomain(joined), _wts, _temp, SysDir);

    private GpoReportHandler Report(bool joined = true) => new(Collector(joined), new FakeDomain(joined));

    private GpoRefreshHandler Refresh(bool joined = true) => new(_process, new FakeDomain(joined), Collector(joined), SysDir);

    private static CommandEnvelopeDto Envelope(string type, Dictionary<string, object?>? payload = null) =>
        new() { CommandId = "c1", DeviceId = "d1", Type = type, Payload = payload ?? [] };

    private static Dictionary<string, object?> Dict(object? result) => Assert.IsType<Dictionary<string, object?>>(result);

    private void AddSession(string user, string domain, WtsConnectState state = WtsConnectState.Active) =>
        _wts.Sessions.Add(new WtsSession(_wts.Sessions.Count + 1, user, domain, state));

    private int LeftoverFiles() => Directory.Exists(_temp) ? Directory.GetFiles(_temp).Length : 0;

    [Fact]
    public async Task Report_runs_gpresult_computer_scope_with_exact_argv()
    {
        var (status, code, result) = await Report().ExecuteAsync(Envelope("gpo_report"), CancellationToken.None);

        Assert.Equal(("success", 0), (status, code));
        var call = Assert.Single(_process.Calls);
        Assert.Equal(Path.Combine(SysDir, "gpresult.exe"), call.Exe);
        Assert.Equal(new[] {"/scope", "computer", "/x", _process.XmlPaths[0], "/f" }, call.Args);
        Assert.StartsWith(_temp, _process.XmlPaths[0]);
        Dictionary<string, object?> d = Dict(result);
        Assert.Equal(1, d["schema"]);
        Assert.Equal(true, d["domain_joined"]);
        Assert.NotNull(d["computer"]);
        Assert.Null(d["user"]);
        Assert.Equal("not_requested", d["user_skipped_reason"]);
        Assert.True(DateTimeOffset.TryParse((string)d["collected_at"]!, out _));
        Assert.Equal(0, LeftoverFiles());
    }

    [Fact]
    public async Task Report_result_serializes_to_the_contract_json()
    {
        var (_, _, result) = await Report().ExecuteAsync(Envelope("gpo_report"), CancellationToken.None);

        using JsonDocument doc = JsonDocument.Parse(JsonSerializer.Serialize(result));
        JsonElement computer = doc.RootElement.GetProperty("computer");
        Assert.Equal(3, computer.GetProperty("applied").GetArrayLength());
        Assert.Equal(6, computer.GetProperty("denied").GetArrayLength());
        Assert.Equal("{31B2F340-016D-11D2-945F-00C04FB984F9}", computer.GetProperty("applied")[1].GetProperty("guid").GetString());
        Assert.Equal(JsonValueKind.Null, doc.RootElement.GetProperty("user").ValueKind);
    }

    [Fact]
    public async Task Report_with_user_runs_user_scope_for_a_domain_session()
    {
        AddSession("alice", "CORP");

        var (status, _, result) = await Report().ExecuteAsync(
            Envelope("gpo_report", new() { ["include_user"] = true }), CancellationToken.None);

        Assert.Equal("success", status);
        Assert.Equal(2, _process.Calls.Count);
        Assert.Equal(new[] {"/scope", "user", "/user", @"CORP\alice", "/x", _process.XmlPaths[1], "/f" }, _process.Calls[1].Args);
        Dictionary<string, object?> d = Dict(result);
        Assert.NotNull(d["user"]);
        Assert.Null(d["user_skipped_reason"]);
        Assert.Equal(0, LeftoverFiles());
    }

    [Fact]
    public async Task Include_user_accepts_a_json_element_boolean()
    {
        AddSession("alice", "CORP");
        using JsonDocument doc = JsonDocument.Parse("{\"include_user\":true}");

        await Report().ExecuteAsync(Envelope("gpo_report", new() { ["include_user"] = doc.RootElement.GetProperty("include_user").Clone() }), CancellationToken.None);

        Assert.Equal(2, _process.Calls.Count);
    }

    [Fact]
    public async Task Non_boolean_include_user_is_ignored()
    {
        AddSession("alice", "CORP");

        await Report().ExecuteAsync(Envelope("gpo_report", new() { ["include_user"] = "true" }), CancellationToken.None);

        Assert.Single(_process.Calls);
    }

    [Theory]
    [InlineData("PC-LAB-01")]
    [InlineData("pc-lab-01")]
    public async Task Session_whose_domain_is_the_computer_name_is_skipped(string domain)
    {
        AddSession("victor", domain);

        var (status, _, result) = await Report().ExecuteAsync(
            Envelope("gpo_report", new() { ["include_user"] = true }), CancellationToken.None);

        Assert.Equal("success", status);
        Assert.Single(_process.Calls);
        Dictionary<string, object?> d = Dict(result);
        Assert.Null(d["user"]);
        Assert.Equal("no_domain_user", d["user_skipped_reason"]);
    }

    [Fact]
    public async Task No_session_means_no_domain_user()
    {
        var (_, _, result) = await Report().ExecuteAsync(Envelope("gpo_report", new() { ["include_user"] = true }), CancellationToken.None);

        Assert.Equal("no_domain_user", Dict(result)["user_skipped_reason"]);
    }

    [Theory]
    [InlineData("alice", "CORP;calc")]
    [InlineData("al\"ice", "CORP")]
    [InlineData("alice /x", "CORP\\..")]
    [InlineData("alice", "")]
    public async Task Invalid_names_never_reach_gpresult(string user, string domain)
    {
        AddSession(user, domain);

        var (status, _, result) = await Report().ExecuteAsync(Envelope("gpo_report", new() { ["include_user"] = true }), CancellationToken.None);

        Assert.Equal("success", status);
        Assert.Single(_process.Calls);
        Assert.NotNull(Dict(result)["user_skipped_reason"]);
        Assert.Null(Dict(result)["user"]);
    }

    [Fact]
    public async Task Invalid_domain_name_is_failed_not_run()
    {
        AddSession("alice", "CORP;calc");

        var (_, _, result) = await Report().ExecuteAsync(Envelope("gpo_report", new() { ["include_user"] = true }), CancellationToken.None);

        Assert.Equal("failed", Dict(result)["user_skipped_reason"]);
    }

    [Fact]
    public async Task User_without_rsop_data_is_reported_as_rsop_unavailable()
    {
        AddSession("alice", "CORP");
        _process.UserFixture = null;

        var (status, _, result) = await Report().ExecuteAsync(Envelope("gpo_report", new() { ["include_user"] = true }), CancellationToken.None);

        Assert.Equal("success", status);
        Assert.Equal("rsop_unavailable", Dict(result)["user_skipped_reason"]);
        Assert.Equal(0, LeftoverFiles());
    }

    [Fact]
    public async Task Active_domain_session_is_preferred()
    {
        AddSession("bob", "CORP", WtsConnectState.Disconnected);
        AddSession("alice", "CORP", WtsConnectState.Active);

        await Report().ExecuteAsync(Envelope("gpo_report", new() { ["include_user"] = true }), CancellationToken.None);

        Assert.Contains(@"CORP\alice", _process.Calls[1].Args);
    }

    [Fact]
    public async Task Timeout_fails_the_job_and_leaves_no_files()
    {
        _process.TimeOut = true;

        var (status, code, result) = await Report().ExecuteAsync(Envelope("gpo_report"), CancellationToken.None);

        Assert.Equal(("failed", 1), (status, code));
        Assert.Contains("timed out", (string)Dict(result)["message"]!);
        Assert.Equal(0, LeftoverFiles());
    }

    [Fact]
    public async Task Not_domain_joined_reports_domain_joined_false_without_running_anything()
    {
        var (status, code, result) = await Report(joined: false).ExecuteAsync(Envelope("gpo_report"), CancellationToken.None);

        Assert.Equal(("success", 0), (status, code));
        Assert.Empty(_process.Calls);
        Dictionary<string, object?> d = Dict(result);
        Assert.Equal(false, d["domain_joined"]);
        Assert.Null(d["computer"]);
    }

    [Fact]
    public async Task Refresh_runs_gpupdate_with_exact_argv_and_no_report()
    {
        var (status, code, result) = await Refresh().ExecuteAsync(Envelope("gpo_refresh"), CancellationToken.None);

        Assert.Equal(("success", 0), (status, code));
        var call = Assert.Single(_process.Calls);
        Assert.Equal(Path.Combine(SysDir, "gpupdate.exe"), call.Exe);
        Assert.Equal(new[] {"/target:computer", "/force", "/wait:600"}, call.Args);
        Dictionary<string, object?> d = Dict(result);
        var refresh = Assert.IsType<Dictionary<string, object?>>(d["refresh"]);
        Assert.Equal(true, refresh["ran"]);
        Assert.Equal(0, refresh["exit_code"]);
        Assert.Equal(1234L, refresh["duration_ms"]);
        Assert.Equal(false, refresh["timed_out"]);
        Assert.Contains("completed successfully", (string)refresh["output_excerpt"]!);
        Assert.Null(d["computer"]);
    }

    [Fact]
    public async Task Refresh_with_report_after_merges_the_report()
    {
        AddSession("alice", "CORP");

        var (status, _, result) = await Refresh().ExecuteAsync(
            Envelope("gpo_refresh", new() { ["report_after"] = true, ["include_user"] = true }), CancellationToken.None);

        Assert.Equal("success", status);
        Assert.Equal(3, _process.Calls.Count);
        Assert.EndsWith("gpupdate.exe", _process.Calls[0].Exe);
        Dictionary<string, object?> d = Dict(result);
        Assert.NotNull(d["computer"]);
        Assert.NotNull(d["user"]);
        Assert.NotNull(d["refresh"]);
    }

    [Fact]
    public async Task Refresh_reports_a_non_zero_exit_code()
    {
        _process.GpUpdateExit = 1;

        var (status, code, result) = await Refresh().ExecuteAsync(Envelope("gpo_refresh"), CancellationToken.None);

        Assert.Equal(("failed", 1), (status, code));
        var refresh = Assert.IsType<Dictionary<string, object?>>(Dict(result)["refresh"]);
        Assert.Equal(1, refresh["exit_code"]);
        Assert.Contains("exit code 1", (string)Dict(result)["message"]!);
    }

    [Fact]
    public async Task Refresh_timeout_is_reported()
    {
        _process.TimeOut = true;

        var (status, _, result) = await Refresh().ExecuteAsync(Envelope("gpo_refresh"), CancellationToken.None);

        Assert.Equal("failed", status);
        var refresh = Assert.IsType<Dictionary<string, object?>>(Dict(result)["refresh"]);
        Assert.Equal(true, refresh["timed_out"]);
    }

    [Fact]
    public async Task Refresh_output_excerpt_is_capped_at_2_kb()
    {
        _process.GpUpdateOutput = new string('x', 10_000);

        var (_, _, result) = await Refresh().ExecuteAsync(Envelope("gpo_refresh"), CancellationToken.None);

        var refresh = Assert.IsType<Dictionary<string, object?>>(Dict(result)["refresh"]);
        Assert.Equal(2048, ((string)refresh["output_excerpt"]!).Length);
    }

    [Fact]
    public async Task Refresh_on_a_workgroup_pc_does_not_run_gpupdate()
    {
        var (status, _, result) = await Refresh(joined: false).ExecuteAsync(Envelope("gpo_refresh"), CancellationToken.None);

        Assert.Equal("success", status);
        Assert.Empty(_process.Calls);
        var refresh = Assert.IsType<Dictionary<string, object?>>(Dict(result)["refresh"]);
        Assert.Equal(false, refresh["ran"]);
    }

    [Fact]
    public void Factory_exposes_both_job_types_and_notice_list_has_gpo_refresh()
    {
        string[] types = GroupPolicyHandlers.Create(new FakeGpoWts()).Select(h => h.JobType).ToArray();

        Assert.Equal(new[] {"gpo_report", "gpo_refresh"}, types);
        Assert.Contains("gpo_refresh", ProtectionJobTypes.NoticeJobTypes);
        Assert.DoesNotContain("gpo_report", ProtectionJobTypes.NoticeJobTypes);
        // Both are long enough: the default limit is hours, not the 2-minute short limit.
        Assert.True(JobProcessor.DefaultJobTimeout("gpo_refresh") >= TimeSpan.FromMinutes(15));
        Assert.True(JobProcessor.DefaultJobTimeout("gpo_report") >= TimeSpan.FromMinutes(15));
    }
}
