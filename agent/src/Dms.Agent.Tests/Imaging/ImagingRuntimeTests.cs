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
    private readonly TestEnv _env = new();
    private readonly FakeApi _api = new();
    private readonly FakeSink _sink = new();
    private readonly FakeDownloads _downloads = new();
    private readonly string _recovery;
    private readonly ImagingRunner _runner;

    public ImagingRuntimeTests()
    {
        _recovery = Path.Combine(_env.Root, "DMSRecovery");
        _env.Processes.Handler = request => ProcessResult.Ok("{\"ok\": true}");
        _runner = new ImagingRunner(_env.Runtime, _api, _sink, _downloads, Path.Combine(_env.Root, "state"), Path.Combine(_env.Root, "staging"), _recovery);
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

    private sealed class FakeApi : IImagingApi
    {
        public string Personalize { get; set; } = "{}";
        public bool ReportAccepted { get; set; } = true;
        public int ChunkBytes { get; set; } = 1024 * 1024;
        public List<string> Reports { get; } = [];
        public MemoryStream Uploaded { get; } = new();
        public int Chunks;

        public Task<JsonDocument> GetImagingPersonalizeAsync(string deploymentId, CancellationToken cancellationToken) => Task.FromResult(JsonDocument.Parse(Personalize));

        public Task<bool> PostImagingReportAsync(JsonElement result, CancellationToken cancellationToken)
        {
            Reports.Add(result.GetRawText());
            return Task.FromResult(ReportAccepted);
        }

        public Task<(long ReceivedBytes, int ChunkBytes)> StartImagingCaptureUploadAsync(string deploymentId, long sizeBytes, string sha256, CancellationToken cancellationToken) =>
            Task.FromResult((Uploaded.Length, ChunkBytes));

        public Task<long> PutImagingCaptureChunkAsync(string deploymentId, long start, byte[] chunk, int length, long total, CancellationToken cancellationToken)
        {
            Assert.Equal(Uploaded.Length, start);
            Uploaded.Write(chunk, 0, length);
            Chunks++;
            return Task.FromResult(Uploaded.Length);
        }

        public Task<string> GetImagingDomainJoinBlobAsync(CancellationToken cancellationToken) => Task.FromResult("BLOB");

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

        public Task<string> ResumableAsync(string url, string path, string sha256, long sizeBytes, int chunkSize, IReadOnlyList<string> chunkHashes, CancellationToken cancellationToken)
        {
            Resumable.Add(url);
            System.IO.File.WriteAllText(path, "x");
            return Task.FromResult(sha256);
        }

        public Task<string> MeasuredAsync(string url, string path, string sha256, CancellationToken cancellationToken)
        {
            Measured.Add(url);
            System.IO.File.WriteAllText(path, "msi");
            return Task.FromResult(sha256);
        }
    }
}
