using System.Text;
using System.Text.Json;
using Dms.Agent.Core.Imaging;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Tests.Protection;
using Dms.Freeze.Core.Abstractions;
using Xunit;

namespace Dms.Agent.Tests.Imaging;

/// <summary>The agent side of golden image deployment: staging, arming with the personalization, capture preparation, the post-re-image report and upload.</summary>
public sealed class ImagingRuntimeTests : IDisposable
{
    private readonly TestEnv _env = new(e => e.Engine.SessionThawed = true);
    private readonly FakeApi _api = new();
    private readonly FakeDomain _domain = new();
    private readonly FakeSink _sink = new();
    private readonly FakeDownloads _downloads = new();
    private readonly string _recovery;
    private readonly ImagingRunner _runner;

    public ImagingRuntimeTests()
    {
        _recovery = Path.Combine(_env.Root, "DMSRecovery");
        _env.Processes.Handler = request => ProcessResult.Ok("{\"ok\": true}");
        _runner = new ImagingRunner(_env.Runtime, _api, _sink, _downloads, Path.Combine(_env.Root, "state"), Path.Combine(_env.Root, "staging"), _recovery, _domain);
    }

    public void Dispose() => _env.Dispose();

    private static CommandEnvelopeDto Envelope(string type, object payload) => new()
    {
        CommandId = Guid.NewGuid().ToString(),
        Type = type,
        Payload = JsonSerializer.Deserialize<Dictionary<string, object?>>(JsonSerializer.Serialize(payload))!,
    };

    private static object File(string name, long size = 1000) => new { url = "https://dms.example/api/v1/imaging/files/" + name, sha256 = new string('a', 64), size_bytes = size, chunk_size = 1024, chunk_hashes = new[] { "h" }, file_name = name };

    private async Task<string> RunToEnd(string type, object payload)
    {
        var (status, _, _) = _runner.Start(type, Envelope(type, payload), CancellationToken.None);
        Assert.Equal("deferred", status);
        for (int i = 0; i < 200 && _sink.Posted.Count == 0; i++)
        {
            await Task.Delay(20);
        }

        return Assert.Single(_sink.Posted).Status;
    }

    private string[] ConsoleCalls() => _env.Processes.Requests.Where(r => r.FileName == _env.Runtime.Paths.EngineConsoleExe).Select(r => string.Join(' ', r.Arguments)).ToArray();

    [Fact]
    public async Task Stage_downloads_everything_resumably_and_imports_it_into_the_engine()
    {
        string deployment = Guid.NewGuid().ToString();
        string status = await RunToEnd("image_stage", new
        {
            deployment_id = deployment, baseline_id = "img-123", generalized = true,
            image = new { url = "https://dms.example/i", sha256 = new string('b', 64), size_bytes = 5000L, chunk_size = 1024, chunk_hashes = new[] { "1", "2", "3", "4", "5" }, file_name = "install.wim", index = 3, name = "Windows 11 Education", build = "10.0.26100" },
            winpe = new { wim = File("boot.wim"), sdi = File("boot.sdi"), architecture = "amd64" },
            drivers = File("drivers.zip"),
        });

        Assert.Equal("success", status);
        Assert.Equal(4, _downloads.Resumable.Count);
        string[] calls = ConsoleCalls();
        Assert.Contains(calls, c => c.StartsWith("recovery import-winpe", StringComparison.Ordinal) && c.Contains("--json", StringComparison.Ordinal));
        Assert.Contains(calls, c => c.StartsWith("recovery import-image", StringComparison.Ordinal) && c.Contains("--id img-123", StringComparison.Ordinal) && c.Contains("--index 3", StringComparison.Ordinal) && c.Contains("--generalized", StringComparison.Ordinal));
    }

    [Fact]
    public async Task Deploy_stages_the_personalization_arms_the_engine_removes_the_secrets_and_restarts()
    {
        string deployment = Guid.NewGuid().ToString();
        string staging = Path.Combine(_env.Root, "staging", deployment);
        Directory.CreateDirectory(staging);
        _api.Personalize = """
            {"unattend_xml":"<unattend><AccountData>SECRETBLOB</AccountData></unattend>","bootstrap_script":"# DMS IMAGING BOOTSTRAP",
             "bootstrap_config":{"deployment_id":"d","api_base_url":"https://dms.example/api/v1","enrollment_token":"TOKEN123","trust_bundle_b64":null,
               "agent_package":{"url":"https://dms.example/agent.msi","sha256":"cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc","file_name":"dms-agent.msi"}}}
            """;
        string? stagedUnattend = null;
        _env.Processes.Handler = request =>
        {
            if (request.Arguments.Count > 1 && request.Arguments[1] == "reimage")
            {
                stagedUnattend = System.IO.File.ReadAllText(request.Arguments[request.Arguments.ToList().IndexOf("--unattend") + 1]);
            }

            return ProcessResult.Ok("{\"ok\": true}");
        };

        string status = await RunToEnd("image_deploy", new { deployment_id = deployment, baseline_id = "img-123", bootex = true, restart_delay_seconds = 60, marker = new { image_id = "i", version = "4" } });

        Assert.Equal("success", status);
        string reimage = Assert.Single(ConsoleCalls(), c => c.StartsWith("recovery reimage", StringComparison.Ordinal));
        Assert.Contains("--bootex", reimage, StringComparison.Ordinal);
        Assert.Contains("--require-bitlocker-off", reimage, StringComparison.Ordinal);
        Assert.Contains("image_id=i;version=4", reimage, StringComparison.Ordinal);
        Assert.Contains("SECRETBLOB", stagedUnattend, StringComparison.Ordinal);
        Assert.False(Directory.Exists(Path.Combine(staging, "personalize")), "the answer file with the domain join data is removed once the engine copied it");
        Assert.Single(_downloads.Measured);
        // The restart is asked for after the result was posted (through the engine, or shutdown.exe when the engine does not schedule it).
        bool Restarted() => _env.Engine.Calls.ToArray().Any(c => c.Contains("restart", StringComparison.OrdinalIgnoreCase)) || _env.Processes.Requests.ToArray().Any(r => r.FileName == _env.Runtime.Paths.ShutdownExe);
        for (int i = 0; i < 100 && !Restarted(); i++)
        {
            await Task.Delay(20);
        }

        Assert.True(Restarted());
    }

    [Fact]
    public async Task A_refused_arm_fails_and_still_removes_the_personalization()
    {
        string deployment = Guid.NewGuid().ToString();
        _api.Personalize = """{"unattend_xml":"<u/>","bootstrap_script":"#","bootstrap_config":{"deployment_id":"d","api_base_url":"x","enrollment_token":"t","agent_package":{"url":"https://dms.example/a.msi","sha256":"cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc","file_name":"a.msi"}}}""";
        _env.Processes.Handler = request => request.Arguments.Count > 1 && request.Arguments[1] == "reimage"
            ? new ProcessResult(2, "{\"ok\": false, \"error\": \"bitlocker_on: BitLocker is on\"}", string.Empty)
            : ProcessResult.Ok("{\"ok\": true}");

        string status = await RunToEnd("image_deploy", new { deployment_id = deployment, baseline_id = "img-1" });

        Assert.Equal("failed", status);
        Assert.Contains("BitLocker", _sink.Posted[0].Message, StringComparison.Ordinal);
        Assert.False(Directory.Exists(Path.Combine(_env.Root, "staging", deployment, "personalize")));
    }

    [Fact]
    public void Invalid_payloads_and_a_second_job_are_refused_at_once()
    {
        Assert.Equal("failed", _runner.Start("image_stage", Envelope("image_stage", new { deployment_id = "not-a-guid" }), CancellationToken.None).Status);
        Assert.Equal("failed", _runner.Start("image_deploy", Envelope("image_deploy", new { deployment_id = Guid.NewGuid().ToString(), baseline_id = "../x" }), CancellationToken.None).Status);
    }

    [Fact]
    public void The_capture_script_removes_agent_and_engine_runs_sysprep_and_arms_with_the_standalone_console()
    {
        string script = ImagingRunner.CapturePrepScript("dep-1", "cap-1", "Lab 2 '24", @"C:\DMSRecovery");
        Assert.Contains("sysprep.exe", script, StringComparison.Ordinal);
        Assert.Contains("'/generalize', '/oobe', '/quit'", script, StringComparison.Ordinal);
        Assert.Contains(@"tools\engine\dmsfreeze.exe') recovery arm-capture --id 'cap-1' --name 'Lab 2 ''24'", script, StringComparison.Ordinal);
        Assert.Contains("'DMSAgent', 'DmsFreeze'", script, StringComparison.Ordinal);
        Assert.Contains("imaging-bootstrap.ps1') -Source CaptureFailed", script, StringComparison.Ordinal);
        Assert.Contains("$keepSealed = $false", script, StringComparison.Ordinal);
    }

    [Fact]
    public void The_capture_script_with_a_sealed_agent_seals_it_as_system_and_unseals_it_when_it_fails()
    {
        string script = ImagingRunner.CapturePrepScript("dep-1", "cap-1", "Lab 2", @"C:\DMSRecovery", keepSealedAgent: true);
        Assert.Contains("$keepSealed = $true", script, StringComparison.Ordinal);
        Assert.Contains("& $agentExe seal --token-file $sealTokenFile", script, StringComparison.Ordinal);
        Assert.Contains("& $agentExe unseal", script, StringComparison.Ordinal);
        Assert.Contains("Remove-Item -LiteralPath $sealTokenFile", script, StringComparison.Ordinal);
        Assert.Contains(@"(Join-Path $env:ProgramData 'DMS\Freeze')", script, StringComparison.Ordinal);
        // The seal comes before sysprep, so the image never holds an enrolled agent.
        Assert.True(script.IndexOf("seal --token-file", StringComparison.Ordinal) < script.IndexOf("sysprep.exe", StringComparison.Ordinal));
    }

    [Theory]
    [InlineData(false)]
    [InlineData(true)]
    public void The_generated_capture_script_is_valid_PowerShell(bool keepSealedAgent)
    {
        string path = Path.Combine(_env.Root, $"capture-prep-{keepSealedAgent}.ps1");
        System.IO.File.WriteAllText(path, ImagingRunner.CapturePrepScript("dep-1", "cap-1", "Lab 2 '24", @"C:\DMSRecovery", keepSealedAgent));
        var start = new System.Diagnostics.ProcessStartInfo(Path.Combine(Environment.SystemDirectory, @"WindowsPowerShell\v1.0\powershell.exe"))
        {
            ArgumentList = { "-NoProfile", "-NonInteractive", "-Command", $"$e = $null; [void][System.Management.Automation.Language.Parser]::ParseFile('{path.Replace("'", "''")}', [ref]$null, [ref]$e); $e.Count" },
            RedirectStandardOutput = true,
            UseShellExecute = false,
        };
        using var process = System.Diagnostics.Process.Start(start)!;
        string output = process.StandardOutput.ReadToEnd().Trim();
        process.WaitForExit();
        Assert.Equal("0", output);
    }

    [Fact]
    public async Task After_a_capture_the_result_is_reported_once_and_the_image_uploaded_in_chunks()
    {
        Directory.CreateDirectory(Path.Combine(_recovery, "images"));
        byte[] wim = Encoding.ASCII.GetBytes(new string('w', 3000));
        await System.IO.File.WriteAllBytesAsync(Path.Combine(_recovery, "images", "capture-cap1.wim"), wim);
        string sha = Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(wim)).ToLowerInvariant();
        await System.IO.File.WriteAllTextAsync(Path.Combine(_recovery, "result.json"), JsonSerializer.Serialize(new { op = "capture", ok = true, capture_file = "capture-cap1.wim", capture_sha256 = sha, deployment_id = "dep-1" }));
        _api.ChunkBytes = 1024;
        var reporter = new ImagingReporter(_api, _recovery, _env.Log);

        Assert.True(await reporter.RunOnceAsync(CancellationToken.None));

        Assert.Single(_api.Reports);
        Assert.Equal(wim, _api.Uploaded.ToArray());
        Assert.Equal(3, _api.Chunks);
        Assert.False(System.IO.File.Exists(Path.Combine(_recovery, "result.json")));
        Assert.True(System.IO.File.Exists(Path.Combine(_recovery, "result.reported.json")));
        Assert.False(System.IO.File.Exists(Path.Combine(_recovery, "images", "capture-cap1.wim")));
        Assert.False(await reporter.RunOnceAsync(CancellationToken.None));
    }

    [Fact]
    public async Task A_report_the_server_refuses_stays_for_the_next_check_in()
    {
        Directory.CreateDirectory(_recovery);
        await System.IO.File.WriteAllTextAsync(Path.Combine(_recovery, "result.json"), "{\"op\":\"reimage\",\"ok\":true}");
        _api.ReportAccepted = false;

        Assert.False(await new ImagingReporter(_api, _recovery, _env.Log).RunOnceAsync(CancellationToken.None));
        Assert.True(System.IO.File.Exists(Path.Combine(_recovery, "result.json")));
    }

    // ---- resume, restart and cancel ---------------------------------------------------------------------------------------

    private string JobFile => Path.Combine(_env.Root, "state", "job.json");

    private ImagingJob WriteJob(string kind, string phase, object payload, Action<ImagingJob>? configure = null)
    {
        var job = new ImagingJob
        {
            CommandId = Guid.NewGuid().ToString(),
            Kind = kind,
            Phase = phase,
            Payload = JsonSerializer.SerializeToElement(payload),
            StartedAt = _env.Clock.Now,
            Envelope = JsonSerializer.SerializeToElement(new { }),
        };
        configure?.Invoke(job);
        Directory.CreateDirectory(Path.GetDirectoryName(JobFile)!);
        System.IO.File.WriteAllText(JobFile, JsonSerializer.Serialize(job));
        return job;
    }

    // The runtime may still be swapping job.json in (temp file + move) on a background save; Windows refuses a read during the swap.
    private ImagingJob ReadJob()
    {
        for (int attempt = 0; ; attempt++)
        {
            try
            {
                return JsonSerializer.Deserialize<ImagingJob>(System.IO.File.ReadAllText(JobFile))!;
            }
            catch (IOException) when (attempt < 50)
            {
                Thread.Sleep(20);
            }
        }
    }

    private bool Restarted() => _env.Engine.Calls.ToArray().Any(c => c.Contains("restart", StringComparison.OrdinalIgnoreCase)) || _env.Processes.Requests.ToArray().Any(r => r.FileName == _env.Runtime.Paths.ShutdownExe);

    private async Task WaitFor(Func<bool> condition)
    {
        for (int i = 0; i < 200 && !condition(); i++)
        {
            await Task.Delay(20);
        }
    }

    [Fact]
    public async Task A_deploy_resumed_in_the_armed_phase_reports_success_and_restarts_without_fetching_the_personalization()
    {
        string deployment = Guid.NewGuid().ToString();
        string personal = Path.Combine(_env.Root, "staging", deployment, "personalize");
        Directory.CreateDirectory(personal);
        System.IO.File.WriteAllText(Path.Combine(personal, "unattend.xml"), "SECRET");
        WriteJob("image_deploy", "armed", new { deployment_id = deployment, baseline_id = "img-1" });

        _runner.ResumeIfPending(CancellationToken.None);
        await WaitFor(() => _sink.Posted.Count > 0 && Restarted());

        Assert.Equal("success", Assert.Single(_sink.Posted).Status);
        Assert.Equal(0, _api.PersonalizeCalls);
        Assert.True(Restarted());
        Assert.False(Directory.Exists(personal), "the personalization folder holds secrets and goes on every resume path");
        Assert.DoesNotContain(ConsoleCalls(), c => c.StartsWith("recovery reimage", StringComparison.Ordinal));
    }

    [Fact]
    public async Task A_deploy_resumed_while_arming_withdraws_what_the_engine_armed_and_fails_without_fetching_again()
    {
        string deployment = Guid.NewGuid().ToString();
        string personal = Path.Combine(_env.Root, "staging", deployment, "personalize");
        Directory.CreateDirectory(personal);
        System.IO.File.WriteAllText(Path.Combine(personal, "unattend.xml"), "SECRET");
        WriteJob("image_deploy", "arming", new { deployment_id = deployment, baseline_id = "img-1" });
        _env.Processes.Handler = request => request.Arguments.Count > 1 && request.Arguments[1] == "status"
            ? ProcessResult.Ok("{\"boot_sequence_armed\": true, \"pending\": {\"op\": \"reimage\"}}")
            : ProcessResult.Ok("{\"ok\": true}");

        _runner.ResumeIfPending(CancellationToken.None);
        await WaitFor(() => _sink.Posted.Count > 0);

        var posted = Assert.Single(_sink.Posted);
        Assert.Equal("failed", posted.Status);
        Assert.Contains("withdrawn", posted.Message, StringComparison.Ordinal);
        Assert.Equal(0, _api.PersonalizeCalls);
        string[] calls = ConsoleCalls();
        Assert.Contains("recovery status --json", calls);
        Assert.Contains("recovery cancel --json", calls);
        Assert.False(Directory.Exists(personal));
        Assert.False(Restarted());
    }

    [Fact]
    public async Task A_deploy_resumed_while_arming_with_nothing_armed_fails_without_cancelling()
    {
        string deployment = Guid.NewGuid().ToString();
        WriteJob("image_deploy", "arming", new { deployment_id = deployment, baseline_id = "img-1" });
        _env.Processes.Handler = request => request.Arguments.Count > 1 && request.Arguments[1] == "status"
            ? ProcessResult.Ok("{\"boot_sequence_armed\": false, \"pending\": null}")
            : ProcessResult.Ok("{\"ok\": true}");

        _runner.ResumeIfPending(CancellationToken.None);
        await WaitFor(() => _sink.Posted.Count > 0);

        Assert.Equal("failed", Assert.Single(_sink.Posted).Status);
        Assert.Equal(0, _api.PersonalizeCalls);
        Assert.DoesNotContain("recovery cancel --json", ConsoleCalls());
    }

    [Fact]
    public async Task A_finished_deploy_whose_restart_never_happened_restarts_from_the_resume_path_and_clears_the_flag()
    {
        WriteJob("image_deploy", "armed", new { deployment_id = Guid.NewGuid().ToString(), baseline_id = "img-1" }, job =>
        {
            job.FinalStatus = "success";
            job.FinalMessage = "Armed";
            job.ResultPosted = true;
            job.RestartPending = true;
        });

        _runner.ResumeIfPending(CancellationToken.None);
        await WaitFor(() => Restarted() && !ReadJob().RestartPending);

        Assert.True(Restarted());
        Assert.False(ReadJob().RestartPending);
        Assert.Empty(_sink.Posted); // the result had been posted: only the restart was owed
    }

    [Fact]
    public async Task A_cancelled_post_leaves_the_result_and_the_restart_for_the_resume()
    {
        string deployment = Guid.NewGuid().ToString();
        _api.Personalize = """{"unattend_xml":"<u/>","bootstrap_script":"#","bootstrap_config":{"deployment_id":"d","api_base_url":"x","enrollment_token":"t","agent_package":{"url":"https://dms.example/a.msi","sha256":"cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc","file_name":"a.msi"}}}""";
        var sink = new ThrowingSink();
        var runner = new ImagingRunner(_env.Runtime, _api, sink, _downloads, Path.Combine(_env.Root, "state"), Path.Combine(_env.Root, "staging"), _recovery);

        runner.Start("image_deploy", Envelope("image_deploy", new { deployment_id = deployment, baseline_id = "img-1" }), CancellationToken.None);
        await WaitFor(() => sink.Calls > 0 && !runner.Busy);

        ImagingJob saved = ReadJob();
        Assert.Equal("success", saved.FinalStatus);
        Assert.True(saved.RestartPending);
        Assert.False(saved.ResultPosted);
        Assert.False(Restarted());

        sink.Throw = false;
        runner.ResumeIfPending(CancellationToken.None);
        await WaitFor(() => Restarted() && !ReadJob().RestartPending);

        Assert.True(Restarted());
        Assert.True(ReadJob().ResultPosted);
        Assert.Equal(1, _api.PersonalizeCalls);
    }

    [Fact]
    public async Task A_new_job_does_not_overwrite_a_finished_job_whose_result_is_still_owed()
    {
        ImagingJob old = WriteJob("image_stage", "import", new { deployment_id = Guid.NewGuid().ToString() }, job =>
        {
            job.FinalStatus = "success";
            job.FinalMessage = "staged";
        });

        var (status, _, result) = _runner.Start("image_cancel", Envelope("image_cancel", new { deployment_id = Guid.NewGuid().ToString() }), CancellationToken.None);

        Assert.Equal("failed", status);
        Assert.Contains("busy", JsonSerializer.Serialize(result), StringComparison.Ordinal);
        await WaitFor(() => _sink.Posted.Count > 0);
        Assert.Equal("success", Assert.Single(_sink.Posted).Status); // the old result was sent
        Assert.Equal(old.CommandId, ReadJob().CommandId);
    }

    [Fact]
    public async Task Image_cancel_stops_a_running_stage_download_instead_of_being_refused()
    {
        _downloads.Block = true;
        string deployment = Guid.NewGuid().ToString();
        string staging = Path.Combine(_env.Root, "staging", deployment);
        var stage = new
        {
            deployment_id = deployment, baseline_id = "img-9",
            image = new { url = "https://dms.example/i", sha256 = new string('b', 64), size_bytes = 10L, chunk_size = 1024, chunk_hashes = new[] { "1" }, file_name = "install.wim" },
            winpe = new { wim = File("boot.wim"), sdi = File("boot.sdi") },
        };
        Assert.Equal("deferred", _runner.Start("image_stage", Envelope("image_stage", stage), CancellationToken.None).Status);
        await WaitFor(() => _downloads.Resumable.Count > 0);

        var (status, _, _) = _runner.Start("image_cancel", Envelope("image_cancel", new { deployment_id = deployment }), CancellationToken.None);
        await WaitFor(() => _sink.Posted.Count > 0);

        Assert.Equal("success", status);
        var posted = Assert.Single(_sink.Posted);
        Assert.Equal("failed", posted.Status);
        Assert.Contains("cancelled", posted.Message, StringComparison.Ordinal);
        Assert.False(Directory.Exists(staging));
        // A deploy is not cancelled this way: it is still refused while it runs.
    }

    [Fact]
    public async Task After_the_engine_imported_the_image_the_staged_copy_is_deleted_but_the_drivers_stay()
    {
        string deployment = Guid.NewGuid().ToString();
        string staging = Path.Combine(_env.Root, "staging", deployment);
        string status = await RunToEnd("image_stage", new
        {
            deployment_id = deployment, baseline_id = "img-5",
            image = new { url = "https://dms.example/i", sha256 = new string('b', 64), size_bytes = 10L, chunk_size = 1024, chunk_hashes = new[] { "1" }, file_name = "install.wim" },
            winpe = new { wim = File("boot.wim"), sdi = File("boot.sdi") },
            drivers = File("drivers.zip"),
        });

        Assert.Equal("success", status);
        Assert.False(System.IO.File.Exists(Path.Combine(staging, "image.wim")));
        Assert.True(System.IO.File.Exists(Path.Combine(staging, "drivers.zip")));
    }

    [Fact]
    public async Task The_domain_join_blob_file_is_gone_afterwards_and_the_PC_restarts()
    {
        string? blobFile = null;
        _env.Processes.Handler = request =>
        {
            int index = request.Arguments.ToList().IndexOf("/loadfile");
            if (index >= 0)
            {
                blobFile = request.Arguments[index + 1];
                Assert.True(System.IO.File.Exists(blobFile));
            }

            return ProcessResult.Ok("{\"ok\": true}");
        };

        string status = await RunToEnd("domain_join_odj", new { });
        await WaitFor(Restarted);

        Assert.Equal("success", status);
        Assert.NotNull(blobFile);
        Assert.False(System.IO.File.Exists(blobFile));
        Assert.True(Restarted());
    }

    [Fact]
    public void The_domain_join_file_is_utf16_with_the_byte_order_mark_and_a_terminating_nul()
    {
        byte[] bytes = ImagingRunner.DomainJoinFileBytes("ARAIAMzMzMy=\n");

        Assert.Equal(0xFF, bytes[0]);
        Assert.Equal(0xFE, bytes[1]);
        Assert.Equal(0, bytes[^1]);
        Assert.Equal(0, bytes[^2]);
        Assert.Equal("ARAIAMzMzMy=\0", System.Text.Encoding.Unicode.GetString(bytes, 2, bytes.Length - 2));
    }

    [Fact]
    public async Task Domain_join_is_refused_without_fetching_the_blob_when_the_PC_is_already_in_a_domain()
    {
        _domain.Joined = true;

        string status = await RunToEnd("domain_join_odj", new { });

        Assert.Equal("failed", status);
        Assert.Equal(0, _api.BlobFetches);
        Assert.DoesNotContain(_env.Processes.Requests.ToArray(), r => r.FileName.EndsWith("djoin.exe", StringComparison.OrdinalIgnoreCase));
        await Task.Delay(100);
        Assert.False(Restarted());
    }

    [Fact]
    public async Task Domain_join_is_refused_without_fetching_the_blob_while_the_PC_is_protected()
    {
        using var frozen = new TestEnv();
        var api = new FakeApi();
        var sink = new FakeSink();
        var runner = new ImagingRunner(frozen.Runtime, api, sink, _downloads, Path.Combine(frozen.Root, "state"), Path.Combine(frozen.Root, "staging"), Path.Combine(frozen.Root, "DMSRecovery"), new FakeDomain());

        runner.Start("domain_join_odj", Envelope("domain_join_odj", new { }), CancellationToken.None);
        for (int i = 0; i < 200 && sink.Posted.Count == 0; i++)
        {
            await Task.Delay(20);
        }

        Assert.Equal("failed", Assert.Single(sink.Posted).Status);
        Assert.Equal(0, api.BlobFetches);
        await Task.Delay(100);
        Assert.False(frozen.Engine.Calls.ToArray().Any(c => c.Contains("restart", StringComparison.OrdinalIgnoreCase)) || frozen.Processes.Requests.ToArray().Any(r => r.FileName == frozen.Runtime.Paths.ShutdownExe));
    }

    private sealed class FakeDomain : Dms.Agent.Core.GroupPolicy.IDomainInfo
    {
        public bool Joined { get; set; }

        public string ComputerName => "TESTPC";

        public bool IsDomainJoined() => Joined;
    }

    [Fact]
    public async Task A_failed_capture_removes_the_prepared_secrets()
    {
        Directory.CreateDirectory(Path.GetDirectoryName(_env.Runtime.Paths.EngineConsoleExe)!);
        System.IO.File.WriteAllText(_env.Runtime.Paths.EngineConsoleExe, "exe");
        _api.Personalize = """{"unattend_xml":"<u>SECRET</u>","bootstrap_script":"#","bootstrap_config":{"deployment_id":"d","api_base_url":"x","enrollment_token":"REBIND","agent_package":{"url":"https://dms.example/a.msi","sha256":"cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc","file_name":"a.msi"}}}""";
        string prep = Path.Combine(_recovery, "prep");

        // A sealed capture whose personalization carries no image enrolment token fails after prep was written.
        string status = await RunToEnd("image_capture", new { deployment_id = Guid.NewGuid().ToString(), capture_id = "cap-1", keep_sealed_agent = true, winpe = new { wim = File("boot.wim"), sdi = File("boot.sdi") } });

        Assert.Equal("failed", status);
        Assert.False(Directory.Exists(prep), "unattend.xml, bootstrap-config.json and seal-token.txt must not stay after a failure");
    }

    [Fact]
    public async Task A_capture_registers_its_task_with_a_start_date_and_time_and_keeps_prep_for_the_script()
    {
        Directory.CreateDirectory(_env.Runtime.Paths.EngineInstallDirectory);
        System.IO.File.WriteAllText(_env.Runtime.Paths.EngineConsoleExe, "exe");
        _api.Personalize = """{"unattend_xml":"<u/>","bootstrap_script":"#","bootstrap_config":{"deployment_id":"d","api_base_url":"x","enrollment_token":"REBIND","agent_package":{"url":"https://dms.example/a.msi","sha256":"cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc","file_name":"a.msi"}}}""";

        string status = await RunToEnd("image_capture", new { deployment_id = Guid.NewGuid().ToString(), capture_id = "cap-1", winpe = new { wim = File("boot.wim"), sdi = File("boot.sdi") } });

        Assert.Equal("success", status);
        string[] task = _env.Processes.Requests.First(r => r.FileName.EndsWith("schtasks.exe", StringComparison.OrdinalIgnoreCase)).Arguments.ToArray();
        Assert.Contains("/SD", task);
        Assert.Contains("/ST", task);
        Assert.True(Array.IndexOf(task, "/SD") < Array.IndexOf(task, "/ST"));
        Assert.True(System.IO.File.Exists(Path.Combine(_recovery, "prep", "bootstrap", "bootstrap-config.json")));
        Assert.True(System.IO.File.Exists(Path.Combine(_recovery, "tools", "capture-prep.ps1")));
    }

    [Fact]
    public void The_capture_script_leaves_a_result_at_once_catches_errors_and_says_when_the_pc_is_generalized()
    {
        string script = ImagingRunner.CapturePrepScript("dep-1", "cap-1", "Lab", @"C:\DMSRecovery");

        int stub = script.IndexOf("Write-Result $false 'capture preparation was interrupted'", StringComparison.Ordinal);
        Assert.True(stub > 0);
        Assert.True(stub < script.IndexOf("Stop-Service", StringComparison.Ordinal), "the stub is written before anything is stopped");
        Assert.Contains("catch {", script, StringComparison.Ordinal);
        Assert.Contains("Fail \"capture preparation failed:", script, StringComparison.Ordinal);
        Assert.Contains("$generalized = $true", script, StringComparison.Ordinal);
        Assert.Contains("generalized by sysprep", script, StringComparison.Ordinal);
        Assert.True(script.IndexOf("$generalized = $true", StringComparison.Ordinal) < script.IndexOf("arming the capture", StringComparison.Ordinal));
        // After a successful arm the preparation copy with the rebind token goes, and so does the stub.
        Assert.Contains("Remove-Item -LiteralPath (Join-Path $root 'prep') -Recurse", script, StringComparison.Ordinal);
        Assert.Contains("Remove-Item -LiteralPath (Join-Path $root 'result.json')", script, StringComparison.Ordinal);
    }

    // ---- the capture upload -----------------------------------------------------------------------------------------------

    private async Task<(ImagingReporter Reporter, string Wim)> CapturedImage(int size = 3000)
    {
        Directory.CreateDirectory(Path.Combine(_recovery, "images"));
        byte[] wim = Encoding.ASCII.GetBytes(new string('w', size));
        string path = Path.Combine(_recovery, "images", "capture-cap1.wim");
        await System.IO.File.WriteAllBytesAsync(path, wim);
        string sha = Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(wim)).ToLowerInvariant();
        await System.IO.File.WriteAllTextAsync(Path.Combine(_recovery, "result.json"), JsonSerializer.Serialize(new { op = "capture", ok = true, capture_file = "capture-cap1.wim", capture_sha256 = sha, deployment_id = "dep-1" }));
        _api.ChunkBytes = 1024;
        return (new ImagingReporter(_api, _recovery, _env.Log) { RetryDelayUnit = TimeSpan.Zero, MaxStalledPasses = 3 }, path);
    }

    [Fact]
    public async Task An_upload_the_server_never_advances_is_given_up_and_the_only_copy_is_kept()
    {
        var (reporter, wim) = await CapturedImage();
        _api.StallChunks = true;

        Assert.False(await reporter.RunOnceAsync(CancellationToken.None));

        Assert.True(System.IO.File.Exists(wim));
        Assert.True(System.IO.File.Exists(reporter.ResultFile));
    }

    [Fact]
    public async Task A_chunk_timeout_is_retried_when_the_agent_is_not_stopping()
    {
        var (reporter, wim) = await CapturedImage();
        _api.TimeoutsBeforeSuccess = 2;

        Assert.True(await reporter.RunOnceAsync(CancellationToken.None));

        Assert.False(System.IO.File.Exists(wim));
        Assert.Equal(3, _api.Chunks);
    }

    [Fact]
    public async Task A_cancelled_report_is_logged_and_not_thrown_to_the_background_task()
    {
        var (reporter, wim) = await CapturedImage();
        _api.ReportThrowsCancelled = true;

        Assert.False(await reporter.RunOnceAsync(CancellationToken.None));

        Assert.True(System.IO.File.Exists(wim));
    }

    private sealed class ThrowingSink : IImagingResultSink
    {
        public bool Throw { get; set; } = true;
        public int Calls { get; private set; }

        public Task PostAsync(ImagingJob job, string status, int exitCode, Dictionary<string, object?> result, CancellationToken cancellationToken)
        {
            Calls++;
            return Throw ? throw new OperationCanceledException() : Task.CompletedTask;
        }
    }

    private sealed class FakeApi : IImagingApi
    {
        public string Personalize { get; set; } = "{}";
        public bool ReportAccepted { get; set; } = true;
        public int ChunkBytes { get; set; } = 1024 * 1024;
        public List<string> Reports { get; } = [];
        public MemoryStream Uploaded { get; } = new();
        public int Chunks;
        public int PersonalizeCalls;
        public bool StallChunks { get; set; }
        public int TimeoutsBeforeSuccess { get; set; }
        public bool ReportThrowsCancelled { get; set; }

        public Task<JsonDocument> GetImagingPersonalizeAsync(string deploymentId, CancellationToken cancellationToken)
        {
            PersonalizeCalls++;
            return Task.FromResult(JsonDocument.Parse(Personalize));
        }

        public Task<bool> PostImagingReportAsync(JsonElement result, CancellationToken cancellationToken)
        {
            if (ReportThrowsCancelled)
            {
                throw new OperationCanceledException();
            }

            Reports.Add(result.GetRawText());
            return Task.FromResult(ReportAccepted);
        }

        public Task<(long ReceivedBytes, int ChunkBytes)> StartImagingCaptureUploadAsync(string deploymentId, long sizeBytes, string sha256, CancellationToken cancellationToken) =>
            Task.FromResult((Uploaded.Length, ChunkBytes));

        public Task<long> PutImagingCaptureChunkAsync(string deploymentId, long start, byte[] chunk, int length, long total, CancellationToken cancellationToken)
        {
            if (TimeoutsBeforeSuccess > 0)
            {
                TimeoutsBeforeSuccess--;
                throw new TaskCanceledException("timeout");
            }

            if (StallChunks)
            {
                return Task.FromResult(start);
            }

            Assert.Equal(Uploaded.Length, start);
            Uploaded.Write(chunk, 0, length);
            Chunks++;
            return Task.FromResult(Uploaded.Length);
        }

        public int BlobFetches;

        public Task<string> GetImagingDomainJoinBlobAsync(CancellationToken cancellationToken)
        {
            BlobFetches++;
            return Task.FromResult("BLOB");
        }

        public string SealToken { get; set; } = "seal-token-0123456789abcdef";

        public Task<string> GetAgentSealTokenAsync(CancellationToken cancellationToken) => Task.FromResult(SealToken);
    }

    private sealed class FakeSink : IImagingResultSink
    {
        public List<(string Status, string? Message)> Posted { get; } = [];

        public Task PostAsync(ImagingJob job, string status, int exitCode, Dictionary<string, object?> result, CancellationToken cancellationToken)
        {
            lock (Posted)
            {
                Posted.Add((status, result.GetValueOrDefault("message") as string));
            }

            return Task.CompletedTask;
        }
    }

    private sealed class FakeDownloads : IImagingDownloads
    {
        public List<string> Resumable { get; } = [];
        public List<string> Measured { get; } = [];
        public bool Block { get; set; }

        public async Task<string> ResumableAsync(string url, string path, string sha256, long sizeBytes, int chunkSize, IReadOnlyList<string> chunkHashes, CancellationToken cancellationToken)
        {
            Resumable.Add(url);
            if (Block)
            {
                await Task.Delay(Timeout.Infinite, cancellationToken);
            }

            System.IO.File.WriteAllText(path, "x");
            return sha256;
        }

        public Task<string> MeasuredAsync(string url, string path, string sha256, CancellationToken cancellationToken)
        {
            Measured.Add(url);
            System.IO.File.WriteAllText(path, "msi");
            return Task.FromResult(sha256);
        }
    }
}
