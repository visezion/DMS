using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Native;
using Dms.Agent.Core.Protocol;
using Dms.Freeze.Core.Abstractions;
using Xunit;

namespace Dms.Agent.Tests.Protection;

internal sealed class NativeSink : INativeInstallResultSink
{
    public List<(NativeInstallJob Job, string Status, int ExitCode, Dictionary<string, object?> Result)> Posted { get; } = [];

    public Exception? Failure { get; set; }

    public Task PostAsync(NativeInstallJob job, string status, int exitCode, Dictionary<string, object?> result, CancellationToken cancellationToken)
    {
        if (Failure is not null)
        {
            throw Failure;
        }

        Posted.Add((job, status, exitCode, result));
        return Task.CompletedTask;
    }
}

/// <summary>A native install runner over a scripted console (<c>dmsfreeze.exe</c>) and a simulated engine. <see cref="NewAgentProcess"/> is a restart of the agent.</summary>
internal sealed class NativeHarness : IDisposable
{
    public const string GoodPreflight = """{"can_convert":true,"checks":[{"id":"bitlocker","status":"pass","detail":"off"},{"id":"free_space","status":"warn","detail":"low"}],"estimate":{"temp_mb":28000,"minutes":30,"used_mb":40000,"vhdx_mb":100000,"required_free_mb":80000,"free_mb":200000,"fixed_vhdx":false},"host_volume":"C:","already_installed":false}""";

    public NativeHarness(Action<TestEnv>? configure = null, NativeInstallOptions? options = null)
    {
        Env = new TestEnv(e =>
        {
            e.Engine.SessionThawed = true;
            configure?.Invoke(e);
        });
        Store = new NativeInstallStore(Env.Paths.NativeInstallStateDirectory);
        Options = options ?? new NativeInstallOptions();
        Env.Processes.Handler = Console;
        Runner = NewAgentProcess();
    }

    public TestEnv Env { get; }

    public NativeInstallStore Store { get; }

    public NativeSink Sink { get; } = new();

    public NativeInstallOptions Options { get; }

    public NativeInstallRunner Runner { get; private set; }

    public Func<SignedCommandDto, Task<bool>> Verify { get; set; } = _ => Task.FromResult(true);

    /// <summary>What the console prints for <c>preflight --json</c>.</summary>
    public string PreflightJson { get; set; } = GoodPreflight;

    public int PreflightExit { get; set; }

    public int ConvertExit { get; set; }

    public string ConvertError { get; set; } = string.Empty;

    public string[] ConvertLines { get; set; } = ["phase=preflight percent=0", "phase=capture percent=6", "phase=capture percent=25", "phase=capture percent=45", "phase=apply percent=60", "phase=provision percent=90", "phase=done percent=100"];

    public List<string[]> ConsoleCalls { get; } = [];

    public int UninstallExit { get; set; }

    public string UninstallError { get; set; } = string.Empty;

    public int BootOnceExit { get; set; }

    public ProcessResult Console(ProcessRequest request)
    {
        if (!request.FileName.EndsWith("dmsfreeze.exe", StringComparison.OrdinalIgnoreCase))
        {
            return ProcessResult.Ok(); // shutdown.exe and others
        }

        string[] args = request.Arguments.ToArray();
        ConsoleCalls.Add(args);
        switch (args[1])
        {
            case "preflight":
                return new ProcessResult(PreflightExit, PreflightJson, string.Empty);
            case "convert" or "build-baseline":
                foreach (string line in ConvertLines)
                {
                    request.OnOutput?.Invoke(line);
                }

                return new ProcessResult(ConvertExit, string.Join(Environment.NewLine, ConvertLines), ConvertError);
            case "uninstall":
                return new ProcessResult(UninstallExit, UninstallExit == 0 ? "The removal is scheduled." : string.Empty, UninstallError);
            case "boot-once":
                return new ProcessResult(BootOnceExit, string.Empty, BootOnceExit == 0 ? string.Empty : "Failed: no layout");
            default:
                return ProcessResult.Ok();
        }
    }

    /// <summary>Whether this Windows runs from the DMS virtual disk; <c>null</c> uses the runner's own detection (the engine report, <see cref="FakeEngine.BootedFrom"/>).</summary>
    public Func<CancellationToken, Task<bool>>? RunsFromVirtualDisk { get; set; } = _ => Task.FromResult(false);

    public NativeInstallRunner NewAgentProcess() =>
        Runner = new NativeInstallRunner(Env.CreateRuntime(), Store, Sink, (command, _) => Verify(command), Options, RunsFromVirtualDisk);

    public static object Payload(string mode = "convert", bool fixedVhdx = false, object? image = null, object? restart = null) => new Dictionary<string, object?>
    {
        ["mode"] = mode,
        ["fixed_vhdx"] = fixedVhdx,
        ["image"] = image,
        ["restart"] = restart,
        ["command_id"] = Envelopes.NewId(),
    }.Where(p => p.Value is not null).ToDictionary(p => p.Key, p => p.Value);

    public Task<(string Status, int ExitCode, object? Result)> StartAsync(object payload, string? commandId = null) =>
        Runner.StartAsync(Envelopes.Signed(ProtectionJobTypes.NativeInstall, payload, commandId), CancellationToken.None);

    public async Task SettleAsync()
    {
        if (Runner.Active is { } active)
        {
            await active;
        }
    }

    public static JsonElement Json(object? result) => JsonSerializer.SerializeToElement(result);

    public void Dispose() => Env.Dispose();
}

public class NativeInstallTests
{
    private static JsonElement Result(object? result) => NativeHarness.Json(result);

    // ------------------------------------------------------------------------------------------------------------------------ preflight job

    [Fact]
    public async Task Preflight_returns_the_console_report_in_the_documented_shape()
    {
        using var h = new NativeHarness();

        var run = await HandlerRun.RunAsync(new ProtectionNativePreflightHandler(h.Env.Runtime), new { });

        Assert.Equal("success", run.Status);
        Assert.True(run.Result.GetProperty("can_convert").GetBoolean());
        Assert.Equal("bitlocker", run.Result.GetProperty("checks")[0].GetProperty("id").GetString());
        Assert.Equal("warn", run.Result.GetProperty("checks")[1].GetProperty("status").GetString());
        Assert.Equal(28000, run.Result.GetProperty("estimate").GetProperty("temp_mb").GetInt32());
        Assert.Equal(30, run.Result.GetProperty("estimate").GetProperty("minutes").GetInt32());
        Assert.Equal(new[] { "vhdx", "preflight", "--json" }, h.ConsoleCalls.Single());
        Assert.True(run.Result.Has("protection"));
    }

    [Fact]
    public async Task Preflight_passes_the_fixed_flag_and_reports_a_failing_pc_as_a_normal_result()
    {
        using var h = new NativeHarness();
        h.PreflightExit = 1;
        h.PreflightJson = """{"can_convert":false,"checks":[{"id":"bitlocker","status":"fail","detail":"BitLocker is on"}],"estimate":{"temp_mb":1,"minutes":2}}""";

        var run = await HandlerRun.RunAsync(new ProtectionNativePreflightHandler(h.Env.Runtime), new { fixed_vhdx = true });

        Assert.Equal("success", run.Status);
        Assert.False(run.Result.GetProperty("can_convert").GetBoolean());
        Assert.Equal("fail", run.Result.GetProperty("checks")[0].GetProperty("status").GetString());
        Assert.Contains("--fixed", h.ConsoleCalls.Single());
    }

    [Fact]
    public async Task Preflight_without_a_report_or_without_the_console_fails_cleanly()
    {
        using var h = new NativeHarness();
        h.PreflightJson = "Access denied";
        h.PreflightExit = 5;
        var garbled = await HandlerRun.RunAsync(new ProtectionNativePreflightHandler(h.Env.Runtime), new { });
        Assert.Equal("failed", garbled.Status);
        Assert.Equal("install_failed", garbled.Result.Str("error_code"));

        h.Env.Processes.Handler = _ => new ProcessResult(-1, string.Empty, string.Empty, StartError: "not found");
        var missing = await HandlerRun.RunAsync(new ProtectionNativePreflightHandler(h.Env.Runtime), new { });
        Assert.Equal("failed", missing.Status);
        Assert.Contains("engine must be installed", missing.Result.Str("message"));
    }

    // ------------------------------------------------------------------------------------------------------------------------ install: refusals

    [Theory]
    [InlineData("""{"mode":"bogus"}""")]
    [InlineData("""{"mode":"image"}""")]
    [InlineData("""{"mode":"image","image":{"url":"https://x/y.wim","sha256":"zz","index":1}}""")]
    [InlineData("""{"mode":"image","image":{"url":"ftp://x/y.wim","sha256":"0000000000000000000000000000000000000000000000000000000000000000","index":1}}""")]
    [InlineData("""{"mode":"image","image":{"url":"https://x/y.wim","sha256":"0000000000000000000000000000000000000000000000000000000000000000","index":0}}""")]
    public async Task Install_refuses_an_invalid_payload_before_anything_runs(string json)
    {
        using var h = new NativeHarness();
        var payload = JsonSerializer.Deserialize<Dictionary<string, object?>>(json)!;

        (string status, _, object? result) = await h.StartAsync(payload);

        Assert.Equal("failed", status);
        Assert.Equal("invalid_request", Result(result).Str("error_code"));
        Assert.Empty(h.ConsoleCalls);
        Assert.Null(h.Store.Load());
    }

    [Fact]
    public async Task Install_is_refused_while_the_session_is_protected()
    {
        using var h = new NativeHarness(e => e.Engine.SessionThawed = false);

        (string status, _, object? result) = await h.StartAsync(NativeHarness.Payload());

        Assert.Equal("failed", status);
        Assert.Equal("state_conflict", Result(result).Str("error_code"));
        Assert.Empty(h.ConsoleCalls);
    }

    [Fact]
    public async Task Install_is_refused_when_the_preflight_fails_and_names_the_reason()
    {
        using var h = new NativeHarness();
        h.PreflightExit = 1;
        h.PreflightJson = """{"can_convert":false,"checks":[{"id":"bitlocker","status":"fail","detail":"BitLocker is on"}],"estimate":{"temp_mb":1,"minutes":2}}""";

        (string status, _, object? result) = await h.StartAsync(NativeHarness.Payload());

        JsonElement r = Result(result);
        Assert.Equal("failed", status);
        Assert.Equal("state_conflict", r.Str("error_code"));
        Assert.Equal("preflight_failed", r.GetProperty("error_details").Str("reason"));
        Assert.Equal("fail", r.GetProperty("preflight").GetProperty("checks")[0].Str("status"));
        Assert.DoesNotContain(h.ConsoleCalls, c => c[1] == "convert");
        Assert.Null(h.Store.Load());
    }

    [Fact]
    public async Task Install_is_refused_when_a_layout_exists_and_when_any_check_failed_even_if_can_convert_says_true()
    {
        using var h = new NativeHarness();
        h.PreflightJson = """{"can_convert":false,"checks":[],"estimate":{"temp_mb":0,"minutes":0},"already_installed":true}""";
        (_, _, object? installed) = await h.StartAsync(NativeHarness.Payload());
        Assert.Equal("native_layout_present", Result(installed).GetProperty("error_details").Str("reason"));

        h.PreflightJson = """{"can_convert":true,"checks":[{"id":"x","status":"fail","detail":"d"}],"estimate":{"temp_mb":0,"minutes":0}}""";
        (string status, _, object? inconsistent) = await h.StartAsync(NativeHarness.Payload());
        Assert.Equal("failed", status);
        Assert.Equal("preflight_failed", Result(inconsistent).GetProperty("error_details").Str("reason"));
    }

    [Fact]
    public async Task Another_install_is_refused_and_the_same_command_is_not_started_twice()
    {
        using var h = new NativeHarness();
        var running = new NativeInstallJob
        {
            CommandId = "first", State = NativeInstallJob.Running, StartedAt = DateTimeOffset.UtcNow, SignedCommand = JsonSerializer.SerializeToElement(Envelopes.Signed(ProtectionJobTypes.NativeInstall, new { })),
        };
        h.Store.Save(running);

        (string status, _, object? result) = await h.StartAsync(NativeHarness.Payload(), commandId: "second");
        Assert.Equal("failed", status);
        Assert.Equal("native_install_in_progress", Result(result).GetProperty("error_details").Str("reason"));

        (string again, _, _) = await h.StartAsync(NativeHarness.Payload(), commandId: "first");
        Assert.Equal(JobStatuses.Deferred, again);
        Assert.Empty(h.ConsoleCalls);
    }

    // ------------------------------------------------------------------------------------------------------------------------ install: the run

    [Fact]
    public async Task Convert_runs_in_the_background_reports_progress_and_posts_one_result_with_a_scheduled_restart()
    {
        using var h = new NativeHarness();

        (string status, int exit, object? immediate) = await h.StartAsync(NativeHarness.Payload(fixedVhdx: true));

        Assert.Equal(JobStatuses.Deferred, status);
        Assert.Equal(0, exit);
        Assert.Null(immediate);
        await h.SettleAsync();

        Assert.Equal(new[] { "vhdx", "convert", "--fixed" }, h.ConsoleCalls.Last());
        (NativeInstallJob job, string posted, int code, Dictionary<string, object?> result) = Assert.Single(h.Sink.Posted);
        Assert.Equal("success", posted);
        Assert.Equal(0, code);
        Assert.Equal(true, Result(result).GetProperty("restart_scheduled").GetBoolean());
        Assert.Equal("done", Result(result).Str("phase"));
        Assert.True(Result(result).Has("protection"));
        Assert.Equal(1, h.Env.Engine.CountCalls("schedule_restart"));
        NativeInstallJob saved = h.Store.Load()!;
        Assert.Equal(NativeInstallJob.Succeeded, saved.State);
        Assert.True(saved.ResultPosted);
        Assert.Equal(100, saved.Percent);
        Assert.Equal("convert", job.Mode);
    }

    [Fact]
    public async Task Progress_goes_to_the_server_as_the_native_install_object_and_native_install_progress_events()
    {
        using var h = new NativeHarness();
        h.Env.Reports.NativeInstallReport = h.Runner.CurrentReport;
        h.Env.Reports.NativeInstallEvents = h.Runner.PendingEvents;
        h.Env.Reports.NativeInstallEventsAcknowledged = h.Runner.AcknowledgeEvents;
        h.Env.Reports.IsAgentEventId = h.Runner.IsAgentEventId;
        await h.StartAsync(NativeHarness.Payload());
        await h.SettleAsync();

        JsonElement report = (await h.Env.Reports.CollectForCheckinAsync(CancellationToken.None))!.Value;

        JsonElement native = report.GetProperty("native_install");
        Assert.Equal("succeeded", native.Str("state"));
        Assert.Equal("done", native.Str("phase"));
        Assert.Equal(100, native.GetProperty("percent").GetInt32());
        JsonElement[] events = report.GetProperty("events").EnumerateArray().Where(e => e.Str("type") == "native_install_progress").ToArray();
        Assert.NotEmpty(events);
        Assert.Contains(events, e => e.GetProperty("details").Str("phase") == "capture");
        Assert.All(events, e => Assert.True(Guid.TryParse(e.Str("id"), out Guid parsed) && parsed.ToString() == e.Str("id"), e.Str("id")));
        // percent never goes backwards
        int[] percents = events.Select(e => e.GetProperty("details").GetProperty("percent").GetInt32()).ToArray();
        Assert.Equal(percents.OrderBy(p => p).ToArray(), percents);

        // the server acknowledges them: they are not sent again, and the engine is never asked about ids it does not know
        await h.Env.Reports.AcknowledgeAsync(new ProtectionAckDto { EventIds = events.Select(e => e.Str("id")!).ToList() }, CancellationToken.None);
        Assert.Empty(h.Env.Engine.AckedEventIds);
        JsonElement next = (await h.Env.Reports.CollectForCheckinAsync(CancellationToken.None))!.Value;
        Assert.DoesNotContain(next.GetProperty("events").EnumerateArray(), e => e.Str("type") == "native_install_progress");
    }

    [Fact]
    public async Task Event_ids_are_name_based_uuids_that_are_stable_across_agent_restarts_and_never_reused()
    {
        using var h = new NativeHarness();
        h.Env.Reports.NativeInstallEvents = h.Runner.PendingEvents;
        await h.StartAsync(NativeHarness.Payload(), commandId: "stable-cmd");
        await h.SettleAsync();
        string[] first = h.Runner.PendingEvents().Select(e => e.Id).ToArray();
        Assert.NotEmpty(first);
        Assert.All(first, id => Assert.True(Guid.TryParse(id, out Guid g) && g.ToString() == id && id[14] == '5'));
        Assert.Equal(first.Length, first.Distinct().Count());
        // the id of event n is a pure function of the command id and n
        Assert.Equal(first[0], NativeInstallRunner.EventId("stable-cmd", 1));
        Assert.Equal(NativeInstallRunner.EventId("stable-cmd", 2), first[1]);
        Assert.NotEqual(NativeInstallRunner.EventId("other", 1), first[0]);

        // a restarted agent recognises them as its own (so the engine is not asked about them) and continues the numbering
        h.NewAgentProcess();
        Assert.All(first, id => Assert.True(h.Runner.IsAgentEventId(id)));
        Assert.False(h.Runner.IsAgentEventId(Guid.NewGuid().ToString()));
        int seq = h.Store.Load()!.EventSeq;
        Assert.Equal(first.Length, seq);
        Assert.DoesNotContain(NativeInstallRunner.EventId("stable-cmd", seq + 1), first);
    }

    [Fact]
    public async Task A_failing_console_posts_a_failed_result_with_the_reason_and_whether_the_pc_is_unchanged()
    {
        using var h = new NativeHarness();
        h.ConvertExit = 1;
        h.ConvertLines = ["phase=snapshot percent=3"];
        h.ConvertError = "Failed in phase snapshot: the snapshot (VSS shadow copy) of C: could not be created: disabled" + Environment.NewLine + "The PC is as it was (the temporary files were removed).";

        await h.StartAsync(NativeHarness.Payload());
        await h.SettleAsync();

        (NativeInstallJob _, string status, int code, Dictionary<string, object?> result) = Assert.Single(h.Sink.Posted);
        JsonElement r = Result(result);
        Assert.Equal("failed", status);
        Assert.Equal(1, code);
        Assert.Equal("install_failed", r.Str("error_code"));
        Assert.Contains("snapshot", r.Str("message"));
        Assert.True(r.GetProperty("rolled_back").GetBoolean());
        Assert.Equal(NativeInstallJob.Failed, h.Store.Load()!.State);
        Assert.Equal(0, h.Env.Engine.CountCalls("schedule_restart"));
    }

    [Fact]
    public async Task A_restart_of_none_is_honoured_and_reported()
    {
        using var h = new NativeHarness();
        await h.StartAsync(NativeHarness.Payload(restart: new { when = "none" }));
        await h.SettleAsync();

        JsonElement r = Result(h.Sink.Posted.Single().Result);
        Assert.False(r.GetProperty("restart_scheduled").GetBoolean());
        Assert.True(r.GetProperty("restart_required").GetBoolean());
        Assert.Equal(0, h.Env.Engine.CountCalls("schedule_restart"));
    }

    [Fact]
    public async Task The_image_mode_downloads_verifies_the_hash_runs_build_baseline_and_removes_the_image()
    {
        using var h = new NativeHarness();
        byte[] wim = [1, 2, 3, 4, 5, 6, 7, 8];
        h.Env.Downloader.Content = wim;
        var image = new { url = "https://dms.example/images/win11.wim?sig=1", sha256 = EngineRelease.Sha256(wim), index = 3, size_bytes = wim.Length };

        await h.StartAsync(NativeHarness.Payload("image", image: image));
        await h.SettleAsync();

        string[] call = h.ConsoleCalls.Last();
        Assert.Equal(new[] { "vhdx", "build-baseline", "--wim" }, call[..3]);
        Assert.StartsWith(h.Env.Paths.NativeStagingRoot, call[3]);
        Assert.Equal(new[] { "--index", "3" }, call[4..6]);
        Assert.Equal("success", h.Sink.Posted.Single().Status);
        Assert.False(File.Exists(call[3])); // the downloaded WIM is deleted once the baseline exists
        Assert.Single(h.Env.Downloader.Requests);
    }

    [Theory]
    [InlineData(false, false)] // not rolled back: the console's install-state still points at the WIM, "run it again to continue" needs it
    [InlineData(true, true)] // rolled back: nothing refers to it any more
    public async Task A_failed_image_install_keeps_the_downloaded_image_only_when_the_console_can_still_continue(bool rolledBack, bool deleted)
    {
        using var h = new NativeHarness();
        byte[] wim = [1, 2, 3, 4, 5, 6, 7, 8];
        h.Env.Downloader.Content = wim;
        h.ConvertExit = 1;
        h.ConvertLines = ["phase=provision percent=50"];
        h.ConvertError = "Failed in phase provision: the provisioning failed" + (rolledBack ? Environment.NewLine + "The PC is as it was (the temporary files were removed)." : string.Empty);
        var image = new { url = "https://dms.example/images/win11.wim", sha256 = EngineRelease.Sha256(wim), index = 1, size_bytes = wim.Length };

        await h.StartAsync(NativeHarness.Payload("image", image: image));
        await h.SettleAsync();

        Assert.Equal("failed", h.Sink.Posted.Single().Status);
        string path = h.ConsoleCalls.Last()[3];
        Assert.Equal(!deleted, File.Exists(path));
    }

    [Fact]
    public async Task A_wrong_image_hash_or_size_is_refused_before_the_console_runs()
    {
        using var h = new NativeHarness();
        byte[] wim = [1, 2, 3, 4];
        h.Env.Downloader.Content = wim;
        var wrongHash = new { url = "https://dms.example/w.wim", sha256 = new string('a', 64), index = 1 };

        await h.StartAsync(NativeHarness.Payload("image", image: wrongHash));
        await h.SettleAsync();

        JsonElement mismatch = Result(h.Sink.Posted.Single().Result);
        Assert.Equal("artifact_hash_mismatch", mismatch.Str("error_code"));
        Assert.DoesNotContain(h.ConsoleCalls, c => c[1] == "build-baseline");

        h.Store.Save(new NativeInstallJob { CommandId = "old", State = NativeInstallJob.Failed, ResultPosted = true, SignedCommand = JsonSerializer.SerializeToElement(Envelopes.Signed(ProtectionJobTypes.NativeInstall, new { })) });
        var wrongSize = new { url = "https://dms.example/w.wim", sha256 = EngineRelease.Sha256(wim), index = 1, size_bytes = 99 };
        await h.StartAsync(NativeHarness.Payload("image", image: wrongSize));
        await h.SettleAsync();
        Assert.Equal("download_failed", Result(h.Sink.Posted.Last().Result).Str("error_code"));
    }

    [Fact]
    public async Task A_failed_download_is_reported_as_download_failed()
    {
        using var h = new NativeHarness();
        h.Env.Downloader.Failure = new HttpRequestException("503");
        var image = new { url = "https://dms.example/w.wim", sha256 = new string('b', 64), index = 1 };

        await h.StartAsync(NativeHarness.Payload("image", image: image));
        await h.SettleAsync();

        Assert.Equal("download_failed", Result(h.Sink.Posted.Single().Result).Str("error_code"));
    }

    // ------------------------------------------------------------------------------------------------------------------------ resume

    private static NativeInstallJob Interrupted(string commandId = "cmd-1", int attempts = 1) => new()
    {
        CommandId = commandId,
        State = NativeInstallJob.Running,
        Phase = "capture",
        Percent = 30,
        Attempts = attempts,
        StartedAt = DateTimeOffset.UtcNow,
        SignedCommand = JsonSerializer.SerializeToElement(Envelopes.Signed(ProtectionJobTypes.NativeInstall, new { mode = "convert", command_id = commandId }, commandId)),
    };

    [Fact]
    public async Task After_a_restart_of_the_agent_the_same_install_is_continued_and_finishes()
    {
        using var h = new NativeHarness();
        h.Store.Save(Interrupted());
        h.NewAgentProcess();

        h.Runner.ResumeIfPending(CancellationToken.None);
        await h.SettleAsync();

        Assert.Equal(new[] { "vhdx", "convert" }, h.ConsoleCalls.Single());
        Assert.Equal("success", h.Sink.Posted.Single().Status);
        Assert.Equal(2, h.Store.Load()!.Attempts);
        // a further call does nothing: the outcome was posted
        h.Runner.ResumeIfPending(CancellationToken.None);
        await h.SettleAsync();
        Assert.Single(h.Sink.Posted);
    }

    [Fact]
    public async Task Too_many_interruptions_clean_up_with_abort_and_report_a_clean_failure()
    {
        using var h = new NativeHarness();
        h.Store.Save(Interrupted(attempts: h.Options.MaxResumes + 1));
        h.NewAgentProcess();

        h.Runner.ResumeIfPending(CancellationToken.None);
        await h.SettleAsync();

        Assert.Equal(new[] { "vhdx", "convert", "--abort" }, h.ConsoleCalls.Single());
        JsonElement r = Result(h.Sink.Posted.Single().Result);
        Assert.Equal("install_failed", r.Str("error_code"));
        Assert.Equal("interrupted", r.GetProperty("error_details").Str("reason"));
        Assert.Contains("unchanged", r.Str("message"));
    }

    [Fact]
    public async Task A_persisted_command_that_does_not_verify_is_not_continued_and_one_that_cannot_be_checked_yet_waits()
    {
        using var h = new NativeHarness();
        h.Store.Save(Interrupted());
        h.Verify = _ => throw new HttpRequestException("keyset unavailable");
        h.NewAgentProcess();
        h.Runner.ResumeIfPending(CancellationToken.None);
        await h.SettleAsync();
        Assert.Empty(h.ConsoleCalls);
        Assert.Empty(h.Sink.Posted);
        Assert.Equal(NativeInstallJob.Running, h.Store.Load()!.State);

        h.Verify = _ => Task.FromResult(false);
        h.NewAgentProcess();
        h.Runner.ResumeIfPending(CancellationToken.None);
        await h.SettleAsync();
        Assert.Empty(h.ConsoleCalls);
        Assert.Equal("failed", h.Sink.Posted.Single().Status);
    }

    [Fact]
    public async Task A_result_that_was_not_posted_before_the_agent_stopped_is_posted_after_the_restart_and_only_once()
    {
        using var h = new NativeHarness();
        h.Sink.Failure = new HttpRequestException("server down");
        await h.StartAsync(NativeHarness.Payload());
        await h.SettleAsync();
        Assert.False(h.Store.Load()!.ResultPosted);
        Assert.Equal(NativeInstallJob.Succeeded, h.Store.Load()!.State);

        h.Sink.Failure = null;
        h.NewAgentProcess();
        h.Runner.ResumeIfPending(CancellationToken.None);
        await h.SettleAsync();

        Assert.Single(h.Sink.Posted);
        Assert.True(h.Store.Load()!.ResultPosted);
        Assert.Equal(1, h.ConsoleCalls.Count(c => c[1] == "convert")); // not installed twice
        h.NewAgentProcess();
        h.Runner.ResumeIfPending(CancellationToken.None);
        await h.SettleAsync();
        Assert.Single(h.Sink.Posted);
    }

    [Fact]
    public async Task A_repeated_command_after_success_returns_the_original_result()
    {
        using var h = new NativeHarness();
        await h.StartAsync(NativeHarness.Payload(), commandId: "same");
        await h.SettleAsync();

        (string status, _, object? replay) = await h.StartAsync(NativeHarness.Payload(), commandId: "same");

        Assert.Equal("success", status);
        Assert.True(Result(replay).GetProperty("replayed").GetBoolean());
        Assert.Equal(1, h.ConsoleCalls.Count(c => c[1] == "convert"));
    }

    // ------------------------------------------------------------------------------------------------------------------------ resume inside the protected Windows

    [Theory]
    [InlineData("capture", "this Windows runs from the DMS virtual disk")]
    [InlineData("done", "this Windows runs from the DMS virtual disk")]
    public async Task A_job_resumed_inside_the_protected_windows_is_finished_as_succeeded_and_never_converts_again(string phase, string expected)
    {
        using var h = new NativeHarness();
        h.RunsFromVirtualDisk = _ => Task.FromResult(true);
        NativeInstallJob job = Interrupted();
        job.Phase = phase;
        h.Store.Save(job);
        h.NewAgentProcess();

        h.Runner.ResumeIfPending(CancellationToken.None);
        await h.SettleAsync();

        Assert.Empty(h.ConsoleCalls); // no vhdx convert (nor preflight, nor --abort)
        (_, string status, int code, Dictionary<string, object?> result) = Assert.Single(h.Sink.Posted);
        Assert.Equal("success", status);
        Assert.Equal(0, code);
        Assert.Contains(expected, Result(result).Str("message"));
        NativeInstallJob saved = h.Store.Load()!;
        Assert.Equal(NativeInstallJob.Succeeded, saved.State);
        Assert.True(saved.ResultPosted);
        h.NewAgentProcess();
        h.Runner.ResumeIfPending(CancellationToken.None);
        await h.SettleAsync();
        Assert.Single(h.Sink.Posted);
        Assert.Empty(h.ConsoleCalls);
    }

    [Theory]
    [InlineData("child_a", true)]
    [InlineData("thaw", true)]
    [InlineData("base", true)]
    [InlineData("other", false)]
    [InlineData("unknown", false)]
    [InlineData(null, false)]
    public async Task The_engine_report_decides_whether_windows_runs_from_the_virtual_disk(string? bootedFrom, bool virtualDisk)
    {
        using var h = new NativeHarness();
        h.RunsFromVirtualDisk = null; // the runner's own detection
        h.Env.Engine.BootedFrom = bootedFrom;
        h.Store.Save(Interrupted());
        h.NewAgentProcess();

        h.Runner.ResumeIfPending(CancellationToken.None);
        await h.SettleAsync();

        Assert.Equal(!virtualDisk, h.ConsoleCalls.Any(c => c[1] == "convert"));
        Assert.Equal("success", h.Sink.Posted.Single().Status);
    }

    [Fact]
    public async Task A_job_whose_result_was_already_posted_is_not_posted_or_changed_again()
    {
        using var h = new NativeHarness();
        h.RunsFromVirtualDisk = _ => Task.FromResult(true);
        NativeInstallJob job = Interrupted();
        job.State = NativeInstallJob.Running;
        job.ResultPosted = true;
        h.Store.Save(job);
        h.NewAgentProcess();

        h.Runner.ResumeIfPending(CancellationToken.None);
        await h.SettleAsync();

        Assert.Empty(h.Sink.Posted);
        Assert.Empty(h.ConsoleCalls);

        // and a late failure (an old run that ends after the post) cannot replace the posted success
        h.Store.Save(new NativeInstallJob { CommandId = "p", State = NativeInstallJob.Succeeded, FinalStatus = "success", FinalResult = NativeHarness.Json(new { message = "ok" }), ResultPosted = true, SignedCommand = job.SignedCommand });
        h.NewAgentProcess();
        h.Runner.ResumeIfPending(CancellationToken.None);
        await h.SettleAsync();
        Assert.Empty(h.Sink.Posted);
        Assert.Equal("success", h.Store.Load()!.FinalStatus);
    }

    // ------------------------------------------------------------------------------------------------------------------------ uninstall and boot once

    [Fact]
    public async Task Uninstall_requests_the_removal_and_schedules_the_restart()
    {
        using var h = new NativeHarness();

        var run = await HandlerRun.RunAsync(new ProtectionNativeUninstallHandler(h.Env.Runtime), new { reason = "lab reimage", command_id = Envelopes.NewId() });

        Assert.Equal("success", run.Status);
        Assert.Equal(new[] { "vhdx", "uninstall", "--request" }, h.ConsoleCalls.Single());
        Assert.True(run.Result.GetProperty("restart_scheduled").GetBoolean());
        Assert.Equal(1, h.Env.Engine.CountCalls("schedule_restart"));
    }

    [Fact]
    public async Task Uninstall_that_the_console_refuses_is_a_state_conflict_and_restarts_nothing()
    {
        using var h = new NativeHarness();
        h.UninstallExit = 1;
        h.UninstallError = "Failed in phase uninstall_request: DMS Native Protection is not installed on this PC";

        var run = await HandlerRun.RunAsync(new ProtectionNativeUninstallHandler(h.Env.Runtime), new { command_id = Envelopes.NewId() });

        Assert.Equal("failed", run.Status);
        Assert.Equal("state_conflict", run.Result.Str("error_code"));
        Assert.Contains("not installed", run.Result.Str("message"));
        Assert.Equal(0, h.Env.Engine.CountCalls("schedule_restart"));
    }

    [Fact]
    public async Task Uninstall_is_idempotent_by_command_id_and_checks_the_reason_length()
    {
        using var h = new NativeHarness();
        string id = Envelopes.NewId();
        await HandlerRun.RunAsync(new ProtectionNativeUninstallHandler(h.Env.Runtime), new { command_id = id }, id);
        var again = await HandlerRun.RunAsync(new ProtectionNativeUninstallHandler(h.Env.Runtime), new { command_id = id }, id);

        Assert.Equal("success", again.Status);
        Assert.True(again.Result.GetProperty("replayed").GetBoolean());
        Assert.Single(h.ConsoleCalls);

        var tooLong = await HandlerRun.RunAsync(new ProtectionNativeUninstallHandler(h.Env.Runtime), new { reason = new string('x', 501) });
        Assert.Equal("invalid_request", tooLong.Result.Str("error_code"));
    }

    [Fact]
    public async Task Boot_once_sets_the_one_time_boot_and_restarts_only_when_asked()
    {
        using var h = new NativeHarness();
        var without = await HandlerRun.RunAsync(new ProtectionNativeBootOnceHandler(h.Env.Runtime), new { target = "service-os", command_id = Envelopes.NewId() });
        Assert.Equal("success", without.Status);
        Assert.Equal(new[] { "vhdx", "boot-once", "service-os" }, h.ConsoleCalls.Single());
        Assert.False(without.Result.GetProperty("restart_scheduled").GetBoolean());
        Assert.Equal(0, h.Env.Engine.CountCalls("schedule_restart"));

        var with = await HandlerRun.RunAsync(new ProtectionNativeBootOnceHandler(h.Env.Runtime),
            new { target = "service-os", restart = new { when = "now", delay_seconds = 90, message = "recovery boot" }, command_id = Envelopes.NewId() });
        Assert.Equal("success", with.Status);
        Assert.True(with.Result.GetProperty("restart_scheduled").GetBoolean());
        Assert.Equal(1, h.Env.Engine.CountCalls("schedule_restart"));
    }

    [Fact]
    public async Task Boot_once_needs_the_service_os_target_and_reports_a_console_refusal()
    {
        using var h = new NativeHarness();
        var bad = await HandlerRun.RunAsync(new ProtectionNativeBootOnceHandler(h.Env.Runtime), new { target = "recovery" });
        Assert.Equal("invalid_request", bad.Result.Str("error_code"));
        var missing = await HandlerRun.RunAsync(new ProtectionNativeBootOnceHandler(h.Env.Runtime), new { });
        Assert.Equal("invalid_request", missing.Result.Str("error_code"));

        h.BootOnceExit = 1;
        var refused = await HandlerRun.RunAsync(new ProtectionNativeBootOnceHandler(h.Env.Runtime), new { target = "service-os" });
        Assert.Equal("failed", refused.Status);
        Assert.Equal("state_conflict", refused.Result.Str("error_code"));
    }

    // ------------------------------------------------------------------------------------------------------------------------ wiring

    [Fact]
    public void The_four_job_types_are_protection_jobs()
    {
        foreach (string type in new[] { "protection_native_preflight", "protection_native_install", "protection_native_uninstall", "protection_native_boot_once" })
        {
            Assert.True(ProtectionJobTypes.IsProtectionJob(type), type);
        }
    }

    [Fact]
    public void The_job_processor_registers_the_native_handlers()
    {
        using var h = new NativeHarness();
        var processor = new JobProcessor(new FakeJobApi(), new JobProcessorOptions { Runtime = h.Env.Runtime });

        foreach (string type in new[] { "protection_native_preflight", "protection_native_install", "protection_native_uninstall", "protection_native_boot_once" })
        {
            Assert.True(processor.Handlers.ContainsKey(type), type);
        }

        Assert.IsAssignableFrom<ISignedCommandJobHandler>(processor.Handlers["protection_native_install"]);
    }
}
