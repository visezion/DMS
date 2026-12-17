using System.IO.Compression;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Security;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Microsoft.Win32;

namespace Dms.Agent.Core.Imaging;

/// <summary>The server endpoints of Imaging (device-signed requests). ApiClient implements it; tests use a fake.</summary>
public interface IImagingApi
{
    Task<JsonDocument> GetImagingPersonalizeAsync(string deploymentId, CancellationToken cancellationToken);

    Task<bool> PostImagingReportAsync(JsonElement result, CancellationToken cancellationToken);

    Task<(long ReceivedBytes, int ChunkBytes)> StartImagingCaptureUploadAsync(string deploymentId, long sizeBytes, string sha256, CancellationToken cancellationToken);

    Task<long> PutImagingCaptureChunkAsync(string deploymentId, long start, byte[] chunk, int length, long total, CancellationToken cancellationToken);

    Task<string> GetImagingDomainJoinBlobAsync(CancellationToken cancellationToken);

    /// <summary>The image enrolment token for a waiting <c>agent_seal</c> job of this PC (handed out once per job).</summary>
    Task<string> GetAgentSealTokenAsync(CancellationToken cancellationToken);
}

/// <summary>The downloads of Imaging (resumable for the big files). Production: <see cref="ArtifactFetcher"/>; tests use a fake.</summary>
public interface IImagingDownloads
{
    Task<string> ResumableAsync(string url, string path, string sha256, long sizeBytes, int chunkSize, IReadOnlyList<string> chunkHashes, CancellationToken cancellationToken);

    Task<string> MeasuredAsync(string url, string path, string sha256, CancellationToken cancellationToken);
}

/// <summary>Imaging downloads through the agent's artifact fetcher (origin rules, pinned TLS trust, hashes).</summary>
public sealed class FetcherDownloads : IImagingDownloads
{
    public Task<string> ResumableAsync(string url, string path, string sha256, long sizeBytes, int chunkSize, IReadOnlyList<string> chunkHashes, CancellationToken cancellationToken) =>
        new ArtifactFetcher(AgentSecurityContext.Current).DownloadResumableAsync(url, path, sha256, sizeBytes, chunkSize, chunkHashes, null, cancellationToken);

    public async Task<string> MeasuredAsync(string url, string path, string sha256, CancellationToken cancellationToken) =>
        (await new ArtifactFetcher(AgentSecurityContext.Current).DownloadMeasuredAsync(url, path, cancellationToken, sha256).ConfigureAwait(false)).Sha256;
}

/// <summary>Short texts from server answers.</summary>
public static class ImagingText
{
    public static string Message(string body)
    {
        try
        {
            using JsonDocument doc = JsonDocument.Parse(body);
            return doc.RootElement.TryGetProperty("message", out JsonElement m) ? m.GetString() ?? string.Empty : string.Empty;
        }
        catch (JsonException)
        {
            return body.Length > 200 ? body[..200] : body;
        }
    }
}

/// <summary>The image DMS put on this PC (<c>HKLM\SOFTWARE\DMS\Image</c>, written offline by the re-image), reported with the inventory.</summary>
public static class ImageMarker
{
    public static Dictionary<string, object?>? Read()
    {
        try
        {
            using RegistryKey? key = Registry.LocalMachine.OpenSubKey(@"SOFTWARE\DMS\Image");
            if (key is null)
            {
                return null;
            }

            var values = new Dictionary<string, object?>();
            foreach (string name in key.GetValueNames().Take(20))
            {
                if (name.Length is > 0 and <= 40 && key.GetValue(name) is string value)
                {
                    values[name] = value.Length > 200 ? value[..200] : value;
                }
            }

            return values.Count == 0 ? null : values;
        }
        catch (Exception ex) when (ex is System.Security.SecurityException or IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }
}

/// <summary>The durable record of the one imaging job in progress (<c>ProgramData\DMS\Agent\state\imaging\job.json</c>).</summary>
public sealed class ImagingJob
{
    [JsonPropertyName("command_id")] public string CommandId { get; set; } = string.Empty;

    [JsonPropertyName("kind")] public string Kind { get; set; } = string.Empty;

    [JsonPropertyName("payload")] public JsonElement Payload { get; set; }

    [JsonPropertyName("phase")] public string Phase { get; set; } = "start";

    [JsonPropertyName("attempts")] public int Attempts { get; set; } = 1;

    [JsonPropertyName("started_at")] public DateTimeOffset StartedAt { get; set; }

    [JsonPropertyName("final_status")] public string? FinalStatus { get; set; }

    [JsonPropertyName("final_message")] public string? FinalMessage { get; set; }

    [JsonPropertyName("result_posted")] public bool ResultPosted { get; set; }

    /// <summary>Set (and saved) before the result is posted when the job ends in a restart; cleared once the restart is scheduled. A resume performs it.</summary>
    [JsonPropertyName("restart_pending")] public bool RestartPending { get; set; }

    [JsonPropertyName("envelope")] public JsonElement Envelope { get; set; }
}

/// <summary>Posts the one final result of a deferred imaging job (the job processor implements it with the normal evidence fields).</summary>
public interface IImagingResultSink
{
    Task PostAsync(ImagingJob job, string status, int exitCode, Dictionary<string, object?> result, CancellationToken cancellationToken);
}

/// <summary>
/// Runs the imaging jobs in the background (a 6 GB download must not hold the check-in): <c>image_stage</c> (download the image, WinPE and drivers,
/// resumable and chunk-verified, and import them into the engine), <c>image_deploy</c> (fetch the one-time personalization, stage it with the agent
/// package, arm the WinPE re-image through the engine, report, restart), <c>image_capture</c> (prepare the reference PC: a detached SYSTEM script
/// removes agent and engine, runs sysprep and arms the capture), <c>image_cancel</c> and <c>domain_join_odj</c>. One job at a time; an agent restart
/// continues it (downloads resume from where they stopped).
/// </summary>
public sealed class ImagingRunner
{
    public const int MaxResumes = 3;
    private static readonly TimeSpan RestartWindow = TimeSpan.FromHours(6);
    private static readonly JsonSerializerOptions Json = new() { PropertyNameCaseInsensitive = true };

    private readonly ProtectionRuntime _rt;
    private readonly IImagingApi _api;
    private readonly Dms.Agent.Core.GroupPolicy.IDomainInfo _domain;
    private readonly IImagingResultSink _sink;
    private readonly IImagingDownloads _downloads;
    private readonly string _stateFile;
    private readonly object _gate = new();
    private Task? _running;
    private CancellationTokenSource? _workCts;
    private string? _workKind;

    public ImagingRunner(ProtectionRuntime runtime, IImagingApi api, IImagingResultSink sink, IImagingDownloads? downloads = null, string? stateDirectory = null, string? stagingRoot = null, string? recoveryRoot = null, Dms.Agent.Core.GroupPolicy.IDomainInfo? domain = null)
    {
        _rt = runtime;
        _domain = domain ?? new Dms.Agent.Core.GroupPolicy.SystemDomainInfo();
        _api = api;
        _sink = sink;
        _downloads = downloads ?? new FetcherDownloads();
        string dir = stateDirectory ?? Path.Combine(runtime.Paths.AgentStateDirectory, "imaging");
        _stateFile = Path.Combine(dir, "job.json");
        StagingRoot = stagingRoot ?? Path.Combine(Path.GetDirectoryName(runtime.Paths.EngineStagingRoot)!, "imaging-staging");
        RecoveryRoot = recoveryRoot ?? Path.Combine(Path.GetPathRoot(Environment.SystemDirectory) ?? @"C:\", "DMSRecovery");
    }

    public string StagingRoot { get; }

    public string RecoveryRoot { get; }

    public bool Busy
    {
        get
        {
            lock (_gate)
            {
                return _running is { IsCompleted: false };
            }
        }
    }

    /// <summary>Validates and starts a job; returns the immediate outcome (deferred, or a refusal).</summary>
    public (string Status, int ExitCode, object? Result) Start(string kind, CommandEnvelopeDto envelope, CancellationToken lifetime)
    {
        JsonElement payload = JsonSerializer.SerializeToElement(envelope.Payload);
        string? problem = Validate(kind, payload);
        if (problem is not null)
        {
            return ("failed", 2, new { message = problem, error = "invalid_payload" });
        }

        lock (_gate)
        {
            if (_running is { IsCompleted: false })
            {
                // image_cancel stops a running download instead of waiting for it (a 6 GB download can take hours); every other job waits.
                if (kind == ImagingHandlers.Cancel && _workKind == ImagingHandlers.Stage && _workCts is { } downloading)
                {
                    try
                    {
                        downloading.Cancel();
                    }
                    catch (ObjectDisposedException)
                    {
                        // The job just ended.
                    }

                    return ("success", 0, new { message = "The running image download was cancelled; its files are removed." });
                }

                return ("failed", 3, new { message = "Another imaging job is running on this PC.", error = "busy" });
            }

            ImagingJob? previous = Load();
            if (previous is { FinalStatus: not null } && (!previous.ResultPosted || previous.RestartPending))
            {
                // That job is finished but its result (or its restart) is still owed: a new job must not overwrite job.json before.
                _running = Task.Run(() => FinishAsync(previous, lifetime), CancellationToken.None);
                return ("failed", 3, new { message = "The previous imaging job is still reporting its result; try again in a minute.", error = "busy" });
            }

            var job = new ImagingJob
            {
                CommandId = envelope.CommandId,
                Kind = kind,
                Payload = payload,
                StartedAt = _rt.Clock(),
                Envelope = JsonSerializer.SerializeToElement(envelope),
            };
            Save(job);
            Launch(job, lifetime);
        }

        return (JobStatuses.Deferred, 0, null);
    }

    /// <summary>Starts the job in the background with a token <c>image_cancel</c> can cancel. Call inside the gate.</summary>
    private void Launch(ImagingJob job, CancellationToken lifetime)
    {
        CancellationTokenSource work = CancellationTokenSource.CreateLinkedTokenSource(lifetime);
        _workCts = work;
        _workKind = job.Kind;
        _running = Task.Run(async () =>
        {
            try
            {
                await RunAsync(job, lifetime, work.Token).ConfigureAwait(false);
            }
            finally
            {
                lock (_gate)
                {
                    if (ReferenceEquals(_workCts, work))
                    {
                        _workCts = null;
                        _workKind = null;
                    }
                }

                work.Dispose();
            }
        }, CancellationToken.None);
    }

    /// <summary>Continues an imaging job an agent restart interrupted, or posts the result it could not post.</summary>
    public void ResumeIfPending(CancellationToken lifetime)
    {
        lock (_gate)
        {
            if (_running is { IsCompleted: false })
            {
                return;
            }

            ImagingJob? job = Load();
            if (job is null)
            {
                return;
            }

            if (job.FinalStatus is not null)
            {
                // Finished: post the result if that was missed, and do the restart a stop (or a cancelled post) kept from happening.
                _running = job.ResultPosted && !job.RestartPending ? Task.CompletedTask : Task.Run(() => FinishAsync(job, lifetime), CancellationToken.None);
                return;
            }

            if (++job.Attempts > MaxResumes)
            {
                job.FinalStatus = "failed";
                job.FinalMessage = $"The imaging job was interrupted {MaxResumes} times (agent or PC restarts) and was given up.";
                Save(job);
                _running = Task.Run(() => FinishAsync(job, lifetime), CancellationToken.None);
                return;
            }

            Save(job);
            Launch(job, lifetime);
        }
    }

    private static string? Validate(string kind, JsonElement p)
    {
        string? deployment = Str(p, "deployment_id");
        if (kind != ImagingHandlers.DomainJoin && (deployment is null || !Guid.TryParse(deployment, out _)))
        {
            return "deployment_id is missing.";
        }

        return kind switch
        {
            ImagingHandlers.Stage => Str(p, "baseline_id") is { } id && IsToken(id) && p.TryGetProperty("image", out _) && p.TryGetProperty("winpe", out _) ? null : "baseline_id, image and winpe are required.",
            ImagingHandlers.Deploy => Str(p, "baseline_id") is { } b && IsToken(b) ? null : "baseline_id is required.",
            ImagingHandlers.Capture => Str(p, "capture_id") is { } c && IsToken(c) && p.TryGetProperty("winpe", out _) ? null : "capture_id and winpe are required.",
            _ => null,
        };
    }

    private async Task RunAsync(ImagingJob job, CancellationToken lifetime, CancellationToken ct)
    {
        string status = "failed";
        string message;
        try
        {
            (bool ok, string text) = job.Kind switch
            {
                ImagingHandlers.Stage => await StageAsync(job, ct).ConfigureAwait(false),
                ImagingHandlers.Deploy => await DeployAsync(job, ct).ConfigureAwait(false),
                ImagingHandlers.Capture => await CaptureAsync(job, ct).ConfigureAwait(false),
                ImagingHandlers.Cancel => await CancelAsync(job, ct).ConfigureAwait(false),
                ImagingHandlers.DomainJoin => await DomainJoinAsync(job, ct).ConfigureAwait(false),
                _ => (false, "unknown imaging job"),
            };
            status = ok ? "success" : "failed";
            message = text;
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested && !lifetime.IsCancellationRequested)
        {
            // image_cancel stopped the download (the agent itself keeps running): report it and remove what was downloaded.
            TryDelete(Path.Combine(StagingRoot, Str(job.Payload, "deployment_id") ?? "job-" + job.CommandId));
            message = "The image download was cancelled.";
        }
        catch (OperationCanceledException) when (lifetime.IsCancellationRequested)
        {
            return; // the agent stops; the job continues at its next start
        }
        catch (Exception ex)
        {
            message = ex.Message.Length > 400 ? ex.Message[..400] : ex.Message;
        }

        job.FinalStatus = status;
        job.FinalMessage = message;
        // The restart is saved with the result, before anything is posted: a stop between here and the restart, or a post that is cancelled,
        // leaves the flag for the resume path (the PC is armed or domain-joined and must restart).
        job.RestartPending = status == "success" && job.Kind is ImagingHandlers.Deploy or ImagingHandlers.DomainJoin;
        Save(job);
        await FinishAsync(job, lifetime).ConfigureAwait(false);
    }

    /// <summary>Posts the result if it is not posted yet, then performs the restart the job still owes. Safe to run again after a stop.</summary>
    private async Task FinishAsync(ImagingJob job, CancellationToken ct)
    {
        try
        {
            if (!job.ResultPosted)
            {
                await PostAsync(job, ct).ConfigureAwait(false);
            }

            if (job.RestartPending)
            {
                await RestartAsync(job, ct).ConfigureAwait(false);
            }
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested)
        {
            // The agent stops: ResumeIfPending continues with what is still owed (the flags are on disk).
        }
        catch (Exception ex)
        {
            _rt.Log.Warning("The imaging job could not be finished; it is tried again at the next start.", ex);
        }
    }

    private async Task PostAsync(ImagingJob job, CancellationToken ct)
    {
        try
        {
            await _sink.PostAsync(job, job.FinalStatus ?? "failed", job.FinalStatus == "success" ? 0 : 1,
                new Dictionary<string, object?> { ["message"] = job.FinalMessage, ["phase"] = job.Phase, ["deployment_id"] = Str(job.Payload, "deployment_id") }, ct).ConfigureAwait(false);
            job.ResultPosted = true;
            Save(job);
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            _rt.Log.Warning("The imaging result was not posted; it is posted again at the next start.", ex);
        }
    }

    // ---- stage ------------------------------------------------------------------------------------------------------------

    private async Task<(bool, string)> StageAsync(ImagingJob job, CancellationToken ct)
    {
        JsonElement p = job.Payload;
        string dir = StagingDirectory(job);
        FileSpec image = FileSpec.From(p.GetProperty("image"));
        FileSpec wim = FileSpec.From(p.GetProperty("winpe").GetProperty("wim"));
        FileSpec sdi = FileSpec.From(p.GetProperty("winpe").GetProperty("sdi"));
        FileSpec? drivers = p.TryGetProperty("drivers", out JsonElement d) && d.ValueKind == JsonValueKind.Object ? FileSpec.From(d) : null;

        // A resumed job already holds part of the files (finished or in a .part): only the rest needs space.
        long needed = StillNeeded(image, Path.Combine(dir, "image.wim")) + StillNeeded(wim, Path.Combine(dir, "boot.wim")) + StillNeeded(sdi, Path.Combine(dir, "boot.sdi"))
            + (drivers is null ? 0 : StillNeeded(drivers, Path.Combine(dir, "drivers.zip"))) + 2L * 1024 * 1024 * 1024;
        long free = new DriveInfo(Path.GetPathRoot(dir)!).AvailableFreeSpace;
        if (free < needed)
        {
            return (false, $"Not enough free space: {free / 1048576} MB free, {needed / 1048576} MB needed for the download.");
        }

        Phase(job, "download");
        await Fetch(wim, Path.Combine(dir, "boot.wim"), ct).ConfigureAwait(false);
        await Fetch(sdi, Path.Combine(dir, "boot.sdi"), ct).ConfigureAwait(false);
        if (drivers is not null)
        {
            await Fetch(drivers, Path.Combine(dir, "drivers.zip"), ct).ConfigureAwait(false);
        }

        await Fetch(image, Path.Combine(dir, "image.wim"), ct).ConfigureAwait(false);

        Phase(job, "import");
        JsonElement pe = p.GetProperty("winpe");
        (bool okPe, string pePlain) = await ConsoleAsync(["recovery", "import-winpe", "--wim", Path.Combine(dir, "boot.wim"), "--wim-sha256", wim.Sha256, "--sdi", Path.Combine(dir, "boot.sdi"), "--sdi-sha256", sdi.Sha256, "--arch", Str(pe, "architecture") ?? "amd64", "--json"], TimeSpan.FromMinutes(10), ct).ConfigureAwait(false);
        if (!okPe)
        {
            return (false, "The engine did not import the WinPE: " + pePlain);
        }

        var args = new List<string> { "recovery", "import-image", "--file", Path.Combine(dir, "image.wim"), "--id", Str(p, "baseline_id")!, "--sha256", image.Sha256, "--index", (Int(p.GetProperty("image"), "index") ?? 1).ToString(System.Globalization.CultureInfo.InvariantCulture), "--json" };
        if (Str(p.GetProperty("image"), "name") is { } name)
        {
            args.AddRange(["--name", name]);
        }

        if (Str(p.GetProperty("image"), "build") is { } build)
        {
            args.AddRange(["--build", build]);
        }

        if (p.TryGetProperty("generalized", out JsonElement g) && g.ValueKind == JsonValueKind.True)
        {
            args.Add("--generalized");
        }

        (bool okImage, string imagePlain) = await ConsoleAsync(args, TimeSpan.FromMinutes(30), ct).ConfigureAwait(false);
        if (okImage)
        {
            // The engine moves the file into \DMSRecovery\images (and deletes it when the baseline was already there): nothing stays behind
            // unless it copied it. Drivers stay: the deploy needs them.
            TryDeleteFile(Path.Combine(dir, "image.wim"));
            TryDeleteFile(Path.Combine(dir, "image.wim.part"));
        }

        return okImage ? (true, "The image, the WinPE" + (drivers is null ? string.Empty : " and the drivers") + " are on the PC and verified.") : (false, "The engine did not import the image: " + imagePlain);
    }

    // ---- deploy -----------------------------------------------------------------------------------------------------------

    private async Task<(bool, string)> DeployAsync(ImagingJob job, CancellationToken ct)
    {
        JsonElement p = job.Payload;
        string dir = StagingDirectory(job);
        string personal = Path.Combine(dir, "personalize");
        if (job.Phase is "personalized" or "arming" or "armed")
        {
            // A resume. The server hands the personalization out once (a second fetch is a 409), so it is never fetched again; what is on
            // disk of it (answer file with the domain join data, token) goes at once.
            TryDelete(personal);
            return await ResumeDeployAsync(job, ct).ConfigureAwait(false);
        }

        try
        {
            Phase(job, "personalized");
            using JsonDocument doc = await _api.GetImagingPersonalizeAsync(Str(p, "deployment_id")!, ct).ConfigureAwait(false);
            await WritePersonalizationAsync(doc.RootElement, personal, ct).ConfigureAwait(false);

            var args = new List<string> { "recovery", "reimage", "--baseline", Str(p, "baseline_id")!, "--unattend", Path.Combine(personal, "unattend.xml"), "--bootstrap", Path.Combine(personal, "bootstrap"), "--require-bitlocker-off", "--json" };
            string zip = Path.Combine(dir, "drivers.zip");
            if (File.Exists(zip))
            {
                string driversDir = Path.Combine(personal, "drivers");
                ZipFile.ExtractToDirectory(zip, driversDir, overwriteFiles: true);
                args.AddRange(["--drivers", driversDir]);
            }

            if (p.TryGetProperty("bootex", out JsonElement bootex) && bootex.ValueKind == JsonValueKind.True)
            {
                args.Add("--bootex");
            }

            if (p.TryGetProperty("marker", out JsonElement marker) && marker.ValueKind == JsonValueKind.Object)
            {
                args.AddRange(["--marker", string.Join(';', marker.EnumerateObject().Where(m => m.Value.ValueKind is JsonValueKind.String or JsonValueKind.Number)
                    .Select(m => m.Name + "=" + m.Value.ToString().Replace(";", ",", StringComparison.Ordinal).Replace("=", "-", StringComparison.Ordinal)))]);
            }

            Phase(job, "arming");
            (bool ok, string plain) = await ConsoleAsync(args, TimeSpan.FromMinutes(10), ct).ConfigureAwait(false);
            if (!ok)
            {
                return (false, "The engine did not arm the re-image: " + plain);
            }

            Phase(job, "armed");
            return (true, "Armed: the PC restarts into WinPE and is re-imaged.");
        }
        finally
        {
            // The engine copied what it needs into \DMSRecovery\stage; this copy (answer file with the domain join data, token) goes.
            TryDelete(personal);
        }
    }

    private async Task<(bool, string)> ResumeDeployAsync(ImagingJob job, CancellationToken ct)
    {
        if (job.Phase == "armed")
        {
            // The engine armed it before the stop: only the report and the restart are missing.
            return (true, "Armed: the PC restarts into WinPE and is re-imaged.");
        }

        if (job.Phase == "personalized")
        {
            return (false, "The re-image was interrupted after its one-time personalization was fetched. Cancel it and deploy again.");
        }

        // "arming": the engine may have been in the middle of "recovery reimage" or may have finished it. Withdraw whatever it armed, because the PC
        // must not re-image later on its own after this job reported a failure.
        bool? armed = await EngineArmedAsync(ct).ConfigureAwait(false);
        if (armed == false)
        {
            return (false, "The re-image was interrupted while it was armed; the engine holds nothing armed and the PC keeps its Windows. Deploy again.");
        }

        (bool cancelled, string plain) = await ConsoleAsync(["recovery", "cancel", "--json"], TimeSpan.FromMinutes(2), ct).ConfigureAwait(false);
        string state = armed == true ? "The engine had armed it" : "The engine state could not be read";
        return cancelled
            ? (false, $"The re-image was interrupted while it was being armed. {state}; it was withdrawn and the PC keeps its Windows. Deploy again.")
            : (false, $"The re-image was interrupted while it was being armed. {state} and the withdrawal failed ({plain}): the PC may still re-image at its next restart. Run image_cancel.");
    }

    /// <summary><c>recovery status --json</c>: true when a re-image is pending or the one-time boot is armed, false when not, null when the engine did not say.</summary>
    private async Task<bool?> EngineArmedAsync(CancellationToken ct)
    {
        ProcessResult run = await _rt.Processes.RunAsync(new ProcessRequest(_rt.Paths.EngineConsoleExe, ["recovery", "status", "--json"], TimeSpan.FromMinutes(2)), ct).ConfigureAwait(false);
        if (!run.Started || run.ExitCode != 0)
        {
            return null;
        }

        try
        {
            using JsonDocument doc = JsonDocument.Parse(run.StandardOutput);
            JsonElement root = doc.RootElement;
            if (root.ValueKind != JsonValueKind.Object)
            {
                return null;
            }

            bool boot = root.TryGetProperty("boot_sequence_armed", out JsonElement b) && b.ValueKind == JsonValueKind.True;
            bool pending = root.TryGetProperty("pending", out JsonElement p) && p.ValueKind == JsonValueKind.Object;
            return boot || pending;
        }
        catch (JsonException)
        {
            return null;
        }
    }

    /// <summary>Writes the answer file, the bootstrap, its configuration and the verified agent package.</summary>
    private async Task WritePersonalizationAsync(JsonElement answer, string personal, CancellationToken ct)
    {
        TryDelete(personal);
        string bootstrap = Path.Combine(personal, "bootstrap");
        Directory.CreateDirectory(bootstrap);
        _rt.HardenDirectory?.Invoke(personal);
        await File.WriteAllTextAsync(Path.Combine(personal, "unattend.xml"), answer.GetProperty("unattend_xml").GetString(), new UTF8Encoding(false), ct).ConfigureAwait(false);
        await File.WriteAllTextAsync(Path.Combine(bootstrap, "imaging-bootstrap.ps1"), answer.GetProperty("bootstrap_script").GetString(), new UTF8Encoding(false), ct).ConfigureAwait(false);

        JsonElement config = answer.GetProperty("bootstrap_config");
        JsonElement package = config.GetProperty("agent_package");
        if (package.ValueKind != JsonValueKind.Object)
        {
            throw new InvalidOperationException("The server has no active agent release for the re-imaged PC.");
        }

        string fileName = Path.GetFileName(package.GetProperty("file_name").GetString() ?? "agent.msi");
        string sha = package.GetProperty("sha256").GetString() ?? string.Empty;
        string downloaded = await _downloads.MeasuredAsync(package.GetProperty("url").GetString() ?? string.Empty, Path.Combine(bootstrap, fileName), sha, ct).ConfigureAwait(false);
        if (!string.Equals(downloaded, sha, StringComparison.OrdinalIgnoreCase))
        {
            throw new InvalidOperationException("The agent package did not match its SHA-256.");
        }

        var cfg = new Dictionary<string, object?>
        {
            ["deployment_id"] = config.GetProperty("deployment_id").GetString(),
            ["api_base_url"] = config.GetProperty("api_base_url").GetString(),
            ["enrollment_token"] = config.GetProperty("enrollment_token").GetString(),
            ["trust_bundle_b64"] = config.TryGetProperty("trust_bundle_b64", out JsonElement t) && t.ValueKind == JsonValueKind.String ? t.GetString() : null,
            ["package_file"] = fileName,
            ["package_sha256"] = sha,
            ["lab_allow_http"] = string.Equals(Environment.GetEnvironmentVariable("DMS_ALLOW_INSECURE_HTTP", EnvironmentVariableTarget.Machine), "true", StringComparison.OrdinalIgnoreCase),
        };
        await File.WriteAllTextAsync(Path.Combine(bootstrap, "bootstrap-config.json"), JsonSerializer.Serialize(cfg), new UTF8Encoding(false), ct).ConfigureAwait(false);
    }

    // ---- capture ----------------------------------------------------------------------------------------------------------

    private async Task<(bool, string)> CaptureAsync(ImagingJob job, CancellationToken ct)
    {
        JsonElement p = job.Payload;
        foreach (DriveInfo drive in DriveInfo.GetDrives().Where(x => x.DriveType == DriveType.Fixed && x.IsReady))
        {
            if (File.Exists(Path.Combine(drive.Name, "DMSNative", "provision.json")))
            {
                return (false, "This PC uses DMS Native Protection. Capture a reference PC without it (a virtual machine is best).");
            }
        }

        if (!File.Exists(_rt.Paths.EngineConsoleExe))
        {
            return (false, "The DMS protection engine is not installed on this PC.");
        }

        string dir = StagingDirectory(job);
        string prep = Path.Combine(RecoveryRoot, "prep");
        string tools = Path.Combine(RecoveryRoot, "tools");
        string script = Path.Combine(tools, "capture-prep.ps1");
        bool resumePrepared = job.Phase == "prepared" && File.Exists(script) && Directory.Exists(prep);
        if (!resumePrepared && job.Phase is "personalized" or "prepared")
        {
            // A resume after the one-time personalization was fetched (the server answers a second fetch with 409) and the script is not there.
            TryDelete(prep);
            return (false, "The capture preparation was interrupted after its one-time personalization was fetched. Start the capture again.");
        }

        // prep holds the answer file, the rebind token (bootstrap-config.json) and the seal token: it stays only while the script needs it.
        bool prepared = false;
        bool keepPrep = false;
        try
        {
            if (!resumePrepared)
            {
                FileSpec wim = FileSpec.From(p.GetProperty("winpe").GetProperty("wim"));
                FileSpec sdi = FileSpec.From(p.GetProperty("winpe").GetProperty("sdi"));
                Phase(job, "download");
                await Fetch(wim, Path.Combine(dir, "boot.wim"), ct).ConfigureAwait(false);
                await Fetch(sdi, Path.Combine(dir, "boot.sdi"), ct).ConfigureAwait(false);
                (bool okPe, string pePlain) = await ConsoleAsync(["recovery", "import-winpe", "--wim", Path.Combine(dir, "boot.wim"), "--wim-sha256", wim.Sha256, "--sdi", Path.Combine(dir, "boot.sdi"), "--sdi-sha256", sdi.Sha256, "--json"], TimeSpan.FromMinutes(10), ct).ConfigureAwait(false);
                if (!okPe)
                {
                    return (false, "The engine did not import the WinPE: " + pePlain);
                }

                Phase(job, "personalized");
                bool keepSealed = p.TryGetProperty("keep_sealed_agent", out JsonElement keep) && keep.ValueKind == JsonValueKind.True;
                using (JsonDocument doc = await _api.GetImagingPersonalizeAsync(Str(p, "deployment_id")!, ct).ConfigureAwait(false))
                {
                    await WritePersonalizationAsync(doc.RootElement, prep, ct).ConfigureAwait(false);
                    if (keepSealed)
                    {
                        // The image enrolment token of the sealed agent: read by "seal --token-file" as SYSTEM, then deleted by the script.
                        if (Str(doc.RootElement, "seal_token") is not { Length: > 0 } sealToken)
                        {
                            return (false, "The server sent no image enrolment token for the sealed agent.");
                        }

                        await File.WriteAllTextAsync(Path.Combine(prep, "seal-token.txt"), sealToken, new UTF8Encoding(false), ct).ConfigureAwait(false);
                    }
                }

                // The engine is removed with the agent before sysprep: its console runs from \DMSRecovery\tools to arm the capture afterwards.
                CopyTree(_rt.Paths.EngineInstallDirectory, Path.Combine(tools, "engine"));
                await File.WriteAllTextAsync(script, CapturePrepScript(Str(p, "deployment_id")!, Str(p, "capture_id")!, Str(p, "capture_name") ?? "DMS capture", RecoveryRoot, keepSealed), new UTF8Encoding(false), ct).ConfigureAwait(false);
                Phase(job, "prepared");
            }

            // The task starts in two minutes: schtasks needs the date too, or a task registered shortly before midnight is already in the past.
            DateTime at = DateTime.Now.AddMinutes(2);
            string time = at.ToString("HH:mm", System.Globalization.CultureInfo.InvariantCulture);
            string taskCommand = $"powershell.exe -NoProfile -ExecutionPolicy Bypass -File \"{script}\"";
            string schtasks = Path.Combine(Environment.SystemDirectory, "schtasks.exe");
            ProcessResult create = await _rt.Processes.RunAsync(new ProcessRequest(schtasks,
                ["/Create", "/TN", @"DMS\CapturePrep", "/SC", "ONCE", "/SD", at.ToString("d", System.Globalization.CultureInfo.CurrentCulture), "/ST", time, "/RU", "SYSTEM", "/RL", "HIGHEST", "/F", "/TR", taskCommand], TimeSpan.FromMinutes(1)), ct).ConfigureAwait(false);
            if (!create.Succeeded)
            {
                // /SD is read in the date format of the system; when that is refused, the time alone still works (except around midnight).
                create = await _rt.Processes.RunAsync(new ProcessRequest(schtasks,
                    ["/Create", "/TN", @"DMS\CapturePrep", "/SC", "ONCE", "/ST", time, "/RU", "SYSTEM", "/RL", "HIGHEST", "/F", "/TR", taskCommand], TimeSpan.FromMinutes(1)), ct).ConfigureAwait(false);
            }

            if (!create.Succeeded)
            {
                return (false, "The capture task could not be registered: " + create.StandardError);
            }

            prepared = true;
            return (true, "Prepared: in about two minutes the PC removes the DMS agent and engine, runs sysprep and restarts into WinPE to be captured.");
        }
        catch (OperationCanceledException) when (job.Phase == "prepared")
        {
            keepPrep = true; // the agent stops after the script was written: the resume registers the task (the personalization cannot be fetched again)
            throw;
        }
        finally
        {
            if (!prepared && !keepPrep)
            {
                TryDelete(prep);
            }
        }
    }

    /// <summary>The detached script (SYSTEM task) that turns the reference PC into a capturable, generalized Windows.</summary>
    internal static string CapturePrepScript(string deploymentId, string captureId, string captureName, string recoveryRoot, bool keepSealedAgent = false)
    {
        string q(string s) => "'" + s.Replace("'", "''", StringComparison.Ordinal) + "'";
        string keep = keepSealedAgent ? "$true" : "$false";
        return $$"""
            # DMS capture preparation (generated by the DMS agent). Runs once as SYSTEM.
            $ErrorActionPreference = 'Continue'
            $root = {{q(recoveryRoot)}}
            $log = Join-Path $root 'logs\capture-prep.log'
            $keepSealed = {{keep}}
            $agentExe = Join-Path $env:ProgramFiles 'DMS Agent\Dms.Agent.Service.exe'
            $sealTokenFile = Join-Path $root 'prep\seal-token.txt'
            $generalized = $false
            New-Item -ItemType Directory -Force -Path (Join-Path $root 'logs') | Out-Null
            function Log([string] $t) { Add-Content -LiteralPath $log -Value ("{0} {1}" -f (Get-Date).ToString('s'), $t) }
            function Write-Result([bool] $ok, [string] $why) {
                $r = [ordered]@{ op = 'capture'; ok = $ok; message = $why; deployment_id = {{q(deploymentId)}}; finished_at = (Get-Date).ToUniversalTime().ToString('o'); steps = @() }
                ($r | ConvertTo-Json) | Set-Content -LiteralPath (Join-Path $root 'result.json') -Encoding UTF8
            }
            # What the personalization brought (answer file with the domain join data, rebind token, image enrolment token) goes as soon as it is not needed.
            function Remove-PrepSecrets {
                foreach ($f in 'prep\seal-token.txt', 'prep\unattend.xml', 'prep\bootstrap\bootstrap-config.json') {
                    $path = Join-Path $root $f
                    if (Test-Path -LiteralPath $path) { Remove-Item -LiteralPath $path -Force -ErrorAction SilentlyContinue }
                }
            }
            function Fail([string] $why) {
                if ($generalized) { $why = "$why The PC is already generalized by sysprep: it runs Windows setup (OOBE) at its next start and cannot be used as it was." }
                Log "FAILED: $why"
                Write-Result $false $why
                # Put the DMS agent back. The bootstrap installs it from the staged package with the rebind token of this deployment's personalization,
                # which the server bound to THIS device record (and its hardware UUID): the PC comes back as the same device, although %ProgramData%\DMS
                # (its identity) was deleted before sysprep. A sealed agent is unsealed first, or it would stay silent (the bootstrap replaces its image token).
                if ($keepSealed) {
                    if (Test-Path -LiteralPath $sealTokenFile) { Remove-Item -LiteralPath $sealTokenFile -Force -ErrorAction SilentlyContinue }
                    if (Test-Path -LiteralPath $agentExe) { & $agentExe unseal | Out-Null }
                }
                & powershell.exe -NoProfile -ExecutionPolicy Bypass -File (Join-Path $root 'prep\bootstrap\imaging-bootstrap.ps1') -Source CaptureFailed
                Remove-PrepSecrets
                exit 1
            }
            # A script that is killed leaves this result behind (the next successful step replaces or removes it).
            Write-Result $false 'capture preparation was interrupted'
            try {
                if ($keepSealed) {
                    # The agent stays in the image, sealed: no identity, the image enrolment token; every PC made from the image enrols on its own.
                    Log 'removing the DMS engine; sealing the DMS agent for the image'
                    Stop-Service -Name 'DmsFreeze' -Force -ErrorAction SilentlyContinue
                    & sc.exe delete 'DmsFreeze' | Out-Null
                    Stop-Service -Name 'DMSAgent' -Force -ErrorAction SilentlyContinue
                    Start-Sleep -Seconds 5
                    foreach ($p in (Join-Path $env:ProgramFiles 'DMS Freeze'), (Join-Path $env:ProgramData 'DMS\Freeze')) {
                        if (Test-Path -LiteralPath $p) { Remove-Item -LiteralPath $p -Recurse -Force -ErrorAction SilentlyContinue }
                    }
                    $sealOut = & $agentExe seal --token-file $sealTokenFile 2>&1 | Out-String
                    $sealExit = $LASTEXITCODE
                    Remove-Item -LiteralPath $sealTokenFile -Force -ErrorAction SilentlyContinue
                    Log $sealOut
                    if ($sealExit -ne 0) { Fail "sealing the DMS agent failed: $sealOut" }
                } else {
                    Log 'stopping the DMS agent and engine'
                    foreach ($svc in 'DMSAgent', 'DmsFreeze') {
                        Stop-Service -Name $svc -Force -ErrorAction SilentlyContinue
                        & sc.exe delete $svc | Out-Null
                    }
                    Start-Sleep -Seconds 5
                    foreach ($p in (Join-Path $env:ProgramFiles 'DMS Agent'), (Join-Path $env:ProgramFiles 'DMS Freeze'), (Join-Path $env:ProgramData 'DMS')) {
                        if (Test-Path -LiteralPath $p) { Remove-Item -LiteralPath $p -Recurse -Force -ErrorAction SilentlyContinue }
                    }
                }
                [Environment]::SetEnvironmentVariable('DMS_ENROLLMENT_TOKEN', $null, 'Machine')
                Log 'running sysprep /generalize /oobe /quit'
                $sysprep = Join-Path $env:SystemRoot 'System32\Sysprep\sysprep.exe'
                $p = Start-Process -FilePath $sysprep -ArgumentList '/generalize', '/oobe', '/quit', '/quiet' -Wait -PassThru
                if ($p.ExitCode -ne 0 -or -not (Test-Path -LiteralPath (Join-Path $env:SystemRoot 'System32\Sysprep\Sysprep_succeeded.tag'))) {
                    Fail "sysprep failed (exit $($p.ExitCode)); see C:\Windows\System32\Sysprep\Panther\setuperr.log (often a Store app installed for one user only)."
                }
                $generalized = $true
                Log 'arming the capture'
                $out = & (Join-Path $root 'tools\engine\dmsfreeze.exe') recovery arm-capture --id {{q(captureId)}} --name {{q(captureName)}} --unattend (Join-Path $root 'prep\unattend.xml') --bootstrap (Join-Path $root 'prep\bootstrap') --json 2>&1 | Out-String
                Log $out
                if ($LASTEXITCODE -ne 0) { Fail "arming the capture failed: $out" }
                # The engine copied the answer file and the bootstrap into \DMSRecovery\stage: the preparation copy (with the rebind token) goes now.
                Remove-Item -LiteralPath (Join-Path $root 'prep') -Recurse -Force -ErrorAction SilentlyContinue
                Remove-Item -LiteralPath (Join-Path $root 'result.json') -Force -ErrorAction SilentlyContinue
                Log 'restarting into WinPE'
                & schtasks.exe /Delete /TN 'DMS\CapturePrep' /F | Out-Null
                & shutdown.exe /r /t 5 /c 'DMS: capturing this computer' /d p:4:1
            }
            catch {
                Fail "capture preparation failed: $($_.Exception.Message)"
            }
            """;
    }

    // ---- cancel, domain join ----------------------------------------------------------------------------------------------

    private async Task<(bool, string)> CancelAsync(ImagingJob job, CancellationToken ct)
    {
        (bool ok, string plain) = await ConsoleAsync(["recovery", "cancel", "--json"], TimeSpan.FromMinutes(2), ct).ConfigureAwait(false);
        TryDelete(StagingDirectory(job));
        return ok ? (true, "The armed re-image was withdrawn; the PC keeps its Windows.") : (false, "The engine did not withdraw the re-image: " + plain);
    }

    private async Task<(bool, string)> DomainJoinAsync(ImagingJob job, CancellationToken ct)
    {
        // Fetching the blob claims it once on the server, so every refusal comes first.
        ProtectionSnapshot snapshot = await _rt.Reports.GetSnapshotAsync(TimeSpan.Zero, ct).ConfigureAwait(false);
        if (snapshot.SystemVolumeChangesDiscarded)
        {
            return (false, "This PC is protected (frozen) in this session: the domain join would be undone at the next restart. Thaw it and restart it first.");
        }

        if (_domain.IsDomainJoined())
        {
            return (false, "This PC is already joined to a domain. It must leave that domain before it can join another.");
        }

        string blob = await _api.GetImagingDomainJoinBlobAsync(ct).ConfigureAwait(false);
        string file = Path.Combine(Path.GetTempPath(), "dms-odj-" + Guid.NewGuid().ToString("N") + ".txt");
        try
        {
            await File.WriteAllBytesAsync(file, DomainJoinFileBytes(blob), ct).ConfigureAwait(false);
            ProcessResult run = await _rt.Processes.RunAsync(new ProcessRequest(Path.Combine(Environment.SystemDirectory, "djoin.exe"),
                ["/requestODJ", "/loadfile", file, "/windowspath", Environment.GetEnvironmentVariable("SystemRoot") ?? @"C:\Windows", "/localos"], TimeSpan.FromMinutes(5)), ct).ConfigureAwait(false);
            return run.Succeeded ? (true, "Joined to the domain; the PC restarts.") : (false, $"djoin failed (exit {run.ExitCode}): {(run.StandardOutput + run.StandardError).Trim()}");
        }
        finally
        {
            // The ODJ blob (the PC's domain join secret) is removed whatever happened; IO and access errors are ignored.
            TryDeleteFile(file);
        }
    }

    /// <summary>
    /// The file djoin /requestODJ /loadfile reads: the base64 blob as UTF-16LE with the byte order mark FF FE and a terminating NUL, the
    /// format of djoin's own /savefile and of Samba's "net offlinejoin provision savefile=". Without the mark djoin refuses it with
    /// "The provisioning data is not valid: 0x57" (seen on Windows 11 24H2).
    /// </summary>
    public static byte[] DomainJoinFileBytes(string blob)
    {
        byte[] text = new UnicodeEncoding(bigEndian: false, byteOrderMark: false).GetBytes(blob.Trim() + "\0");
        byte[] bytes = new byte[text.Length + 2];
        bytes[0] = 0xFF;
        bytes[1] = 0xFE;
        Buffer.BlockCopy(text, 0, bytes, 2, text.Length);

        return bytes;
    }

    // ---- helpers ----------------------------------------------------------------------------------------------------------

    /// <summary>Restarts the PC after a deploy or a domain join and clears <see cref="ImagingJob.RestartPending"/> once the restart is scheduled.</summary>
    private async Task RestartAsync(ImagingJob job, CancellationToken ct)
    {
        if (_rt.Clock() - job.StartedAt > RestartWindow)
        {
            // A flag from long ago (the PC was restarted since, or the job is a leftover) must not restart a PC somebody works on.
            job.RestartPending = false;
            Save(job);
            _rt.Log.Warning("An old imaging job still asked for a restart; it was dropped.");
            return;
        }

        string message = job.Kind == ImagingHandlers.Deploy
            ? "DMS: this computer is being re-imaged; it restarts in 1 minute. Save your work: drive C: is replaced."
            : "DMS: this computer was joined to the domain and restarts in 1 minute.";
        int delay = Int(job.Payload, "restart_delay_seconds") is { } d && d is >= 10 and <= 3600 ? d : 60;
        bool scheduled = false;
        try
        {
            Dms.Freeze.Core.Engine.ScheduleRestartResult result = await _rt.Engine.ScheduleRestartAsync(new Dms.Freeze.Core.Engine.ScheduleRestartRequest
            {
                When = RestartWhen.Now, DelaySeconds = delay, Message = message, CommandId = job.CommandId + ":restart",
            }, ct).ConfigureAwait(false);
            scheduled = result.Restart.Scheduled;
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            _rt.Log.Warning("The engine did not schedule the restart; using shutdown.exe.", ex);
        }

        if (!scheduled)
        {
            // 1190: a shutdown is already pending (an earlier attempt of this job scheduled it).
            ProcessResult run = await _rt.Processes.RunAsync(new ProcessRequest(_rt.Paths.ShutdownExe, ["/r", "/t", delay.ToString(System.Globalization.CultureInfo.InvariantCulture), "/c", message, "/d", "p:4:1"], TimeSpan.FromSeconds(30)), ct).ConfigureAwait(false);
            scheduled = run.Succeeded || run.ExitCode == 1190;
        }

        if (scheduled)
        {
            job.RestartPending = false;
            Save(job);
        }
    }

    private async Task<(bool Ok, string Message)> ConsoleAsync(IReadOnlyList<string> args, TimeSpan timeout, CancellationToken ct)
    {
        ProcessResult run = await _rt.Processes.RunAsync(new ProcessRequest(_rt.Paths.EngineConsoleExe, args, timeout), ct).ConfigureAwait(false);
        if (!run.Started)
        {
            return (false, "the DMS engine console could not be started (" + run.StartError + ")");
        }

        string error = string.Empty;
        try
        {
            using JsonDocument doc = JsonDocument.Parse(run.StandardOutput);
            if (doc.RootElement.TryGetProperty("ok", out JsonElement ok) && ok.ValueKind == JsonValueKind.True && run.ExitCode == 0)
            {
                return (true, string.Empty);
            }

            error = doc.RootElement.TryGetProperty("error", out JsonElement e) ? e.GetString() ?? string.Empty : string.Empty;
        }
        catch (JsonException)
        {
            error = (run.StandardOutput + " " + run.StandardError).Trim();
        }

        return (false, string.IsNullOrWhiteSpace(error) ? $"exit {run.ExitCode}" : (error.Length > 300 ? error[..300] : error));
    }

    private Task Fetch(FileSpec spec, string path, CancellationToken ct) =>
        _downloads.ResumableAsync(spec.Url, path, spec.Sha256, spec.SizeBytes, spec.ChunkSize, spec.ChunkHashes, ct);

    private string StagingDirectory(ImagingJob job)
    {
        string dir = Path.Combine(StagingRoot, Str(job.Payload, "deployment_id") ?? "job-" + job.CommandId);
        Directory.CreateDirectory(dir);
        _rt.HardenDirectory?.Invoke(StagingRoot);
        return dir;
    }

    private void Phase(ImagingJob job, string phase)
    {
        job.Phase = phase;
        Save(job);
    }

    private void Save(ImagingJob job)
    {
        lock (_gate)
        {
            Directory.CreateDirectory(Path.GetDirectoryName(_stateFile)!);
            File.WriteAllText(_stateFile + ".tmp", JsonSerializer.Serialize(job));
            File.Move(_stateFile + ".tmp", _stateFile, overwrite: true);
        }
    }

    private ImagingJob? Load()
    {
        try
        {
            return File.Exists(_stateFile) ? JsonSerializer.Deserialize<ImagingJob>(File.ReadAllText(_stateFile)) : null;
        }
        catch (Exception ex) when (ex is IOException or JsonException)
        {
            return null;
        }
    }

    private static void CopyTree(string from, string to)
    {
        Directory.CreateDirectory(to);
        foreach (string file in Directory.EnumerateFiles(from, "*", SearchOption.AllDirectories))
        {
            string target = Path.Combine(to, Path.GetRelativePath(from, file));
            Directory.CreateDirectory(Path.GetDirectoryName(target)!);
            File.Copy(file, target, overwrite: true);
        }
    }

    private static long StillNeeded(FileSpec spec, string path)
    {
        try
        {
            long present = File.Exists(path) ? new FileInfo(path).Length : File.Exists(path + ".part") ? new FileInfo(path + ".part").Length : 0;
            return Math.Max(0, spec.SizeBytes - Math.Min(present, spec.SizeBytes));
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return spec.SizeBytes;
        }
    }

    private static void TryDeleteFile(string path)
    {
        try
        {
            File.Delete(path);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
        }
    }

    private static void TryDelete(string dir)
    {
        try
        {
            if (Directory.Exists(dir))
            {
                Directory.Delete(dir, recursive: true);
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
        }
    }

    internal static string? Str(JsonElement e, string name) =>
        e.ValueKind == JsonValueKind.Object && e.TryGetProperty(name, out JsonElement v) && v.ValueKind == JsonValueKind.String ? v.GetString() : null;

    internal static int? Int(JsonElement e, string name) =>
        e.ValueKind == JsonValueKind.Object && e.TryGetProperty(name, out JsonElement v) && v.ValueKind == JsonValueKind.Number && v.TryGetInt32(out int i) ? i : null;

    private static bool IsToken(string value) => value.Length is > 0 and <= 40 && value.All(c => char.IsAsciiLetterOrDigit(c) || c is '-' or '_');

    /// <summary>A file to download as the server describes it.</summary>
    internal sealed record FileSpec(string Url, string Sha256, long SizeBytes, int ChunkSize, IReadOnlyList<string> ChunkHashes)
    {
        public static FileSpec From(JsonElement e) => new(
            Str(e, "url") ?? throw new InvalidOperationException("a file has no url"),
            Str(e, "sha256") ?? throw new InvalidOperationException("a file has no sha256"),
            e.GetProperty("size_bytes").GetInt64(),
            e.GetProperty("chunk_size").GetInt32(),
            e.GetProperty("chunk_hashes").EnumerateArray().Select(h => h.GetString() ?? string.Empty).ToArray());
    }
}

/// <summary>The imaging job handlers: they validate and start the background work (deferred result).</summary>
public static class ImagingHandlers
{
    public const string Stage = "image_stage";
    public const string Deploy = "image_deploy";
    public const string Capture = "image_capture";
    public const string Cancel = "image_cancel";
    public const string DomainJoin = "domain_join_odj";

    public static IEnumerable<IJobHandler> Create(ImagingRunner runner, Func<CancellationToken> lifetime) =>
        new[] { Stage, Deploy, Capture, Cancel, DomainJoin }.Select(type => (IJobHandler)new ImagingHandler(type, runner, lifetime));

    private sealed class ImagingHandler(string type, ImagingRunner runner, Func<CancellationToken> lifetime) : IJobHandler
    {
        public string JobType => type;

        public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken) =>
            Task.FromResult(runner.Start(type, envelope, lifetime()));
    }
}

/// <summary>
/// After a re-image or capture the freshly installed agent sends the WinPE runner's result (<c>\DMSRecovery\result.json</c>) once, and for a capture
/// uploads the captured WIM in signed, resumable chunks, then deletes it. Runs in the background from the check-in loop; one pass at a time.
/// </summary>
public sealed class ImagingReporter(IImagingApi api, string recoveryRoot, IProtectionLogger log)
{
    private readonly SemaphoreSlim _gate = new(1, 1);

    public string ResultFile => Path.Combine(recoveryRoot, "result.json");

    public void RunInBackground(CancellationToken ct)
    {
        if (!File.Exists(ResultFile) || _gate.CurrentCount == 0)
        {
            return;
        }

        _ = Task.Run(() => RunOnceAsync(ct), CancellationToken.None);
    }

    public async Task<bool> RunOnceAsync(CancellationToken ct)
    {
        if (!await _gate.WaitAsync(0, ct).ConfigureAwait(false))
        {
            return false;
        }

        try
        {
            if (!File.Exists(ResultFile))
            {
                return false;
            }

            using JsonDocument doc = JsonDocument.Parse(await File.ReadAllTextAsync(ResultFile, ct).ConfigureAwait(false));
            JsonElement result = doc.RootElement;
            if (!await api.PostImagingReportAsync(result, ct).ConfigureAwait(false))
            {
                return false;
            }

            string? op = ImagingRunner.Str(result, "op");
            string? captureFile = ImagingRunner.Str(result, "capture_file");
            bool ok = result.TryGetProperty("ok", out JsonElement okEl) && okEl.ValueKind == JsonValueKind.True;
            if (op == "capture" && ok && captureFile is not null && ImagingRunner.Str(result, "capture_sha256") is { } sha && ImagingRunner.Str(result, "deployment_id") is { } dep)
            {
                string wim = Path.Combine(recoveryRoot, "images", Path.GetFileName(captureFile));
                if (File.Exists(wim))
                {
                    if (!await UploadAsync(dep, wim, sha, ct).ConfigureAwait(false))
                    {
                        // The server did not confirm the whole image: the only copy stays on the PC and the next check-in continues.
                        log.Warning("The captured image was not confirmed as completely received; it is kept and uploaded again at the next check-in.");
                        return false;
                    }

                    File.Delete(wim);
                }
            }

            File.Move(ResultFile, Path.Combine(recoveryRoot, "result.reported.json"), overwrite: true);
            return true;
        }
        catch (Exception ex)
        {
            // Also a cancellation (the agent stops, or a request timed out): this runs in the background, nobody awaits it, and the next check-in tries again.
            log.Warning("The imaging result was not reported yet; it is tried again at the next check-in.", ex);
            return false;
        }
        finally
        {
            _gate.Release();
        }
    }

    /// <summary>The unit of the waits between retries (tests make it zero).</summary>
    internal TimeSpan RetryDelayUnit { get; init; } = TimeSpan.FromSeconds(1);

    /// <summary>Passes without the server's offset moving forward before the upload is given up (until the next check-in).</summary>
    internal int MaxStalledPasses { get; init; } = 12;

    /// <summary>Uploads the image; true only when the server's last answer says it holds exactly the whole file.</summary>
    private async Task<bool> UploadAsync(string deploymentId, string wim, string sha, CancellationToken ct)
    {
        long size = new FileInfo(wim).Length;
        (long offset, int chunkBytes) = await api.StartImagingCaptureUploadAsync(deploymentId, size, sha, ct).ConfigureAwait(false);
        byte[] buffer = new byte[Math.Clamp(chunkBytes, 1, 256 * 1024 * 1024)]; // the server decides the chunk size
        await using var file = new FileStream(wim, FileMode.Open, FileAccess.Read, FileShare.Read);
        int errors = 0;
        int stalled = 0;
        while (offset >= 0 && offset < size)
        {
            long before = offset;
            file.Seek(offset, SeekOrigin.Begin);
            int length = 0;
            while (length < buffer.Length && offset + length < size)
            {
                int n = await file.ReadAsync(buffer.AsMemory(length, (int)Math.Min(buffer.Length - length, size - offset - length)), ct).ConfigureAwait(false);
                if (n <= 0)
                {
                    break;
                }

                length += n;
            }

            if (length == 0)
            {
                throw new IOException("The captured image is shorter than its recorded size.");
            }

            try
            {
                offset = await api.PutImagingCaptureChunkAsync(deploymentId, offset, buffer, length, size, ct).ConfigureAwait(false);
                errors = 0;
            }
            catch (Exception ex) when ((ex is HttpRequestException || (ex is TaskCanceledException && !ct.IsCancellationRequested)) && ++errors <= 10)
            {
                // A timeout is a TaskCanceledException too; it is retried unless the agent itself is stopping.
                await Task.Delay(RetryDelayUnit * Math.Min(60, Math.Pow(2, errors)), ct).ConfigureAwait(false);
            }

            if (offset > before)
            {
                stalled = 0;
            }
            else if (++stalled > MaxStalledPasses)
            {
                throw new InvalidOperationException($"The server did not accept any data at offset {before} after {MaxStalledPasses} attempts.");
            }
            else if (errors == 0)
            {
                await Task.Delay(RetryDelayUnit * Math.Min(10, stalled), ct).ConfigureAwait(false);
            }
        }

        return offset == size;
    }
}

/// <summary>
/// <c>agent_seal</c>: prepares the agent of a reference PC for a golden image. It fetches the image enrolment token while the agent still has its
/// identity, keeps it as a pending seal and answers; once the result was sent the service removes the identity and stays silent until sysprep
/// (see <see cref="Runtime.AgentSeal"/>).
/// </summary>
public sealed class AgentSealHandler(IImagingApi api, Func<Runtime.AgentSeal> seal) : IJobHandler
{
    public const string Type = "agent_seal";

    public string JobType => Type;

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        Runtime.AgentSeal target = seal();
        if (target.Status().Sealed || target.PendingExists)
        {
            return ("failed", 1, new { message = "The agent is already sealed." });
        }

        foreach (DriveInfo drive in DriveInfo.GetDrives().Where(x => x.DriveType == DriveType.Fixed && x.IsReady))
        {
            if (File.Exists(Path.Combine(drive.Name, "DMSNative", "provision.json")))
            {
                return ("failed", 1, new { message = "This PC uses DMS Native Protection: its changes are discarded at restart. Seal a reference PC without it (a virtual machine is best)." });
            }
        }

        string token;
        try
        {
            token = await api.GetAgentSealTokenAsync(cancellationToken).ConfigureAwait(false);
        }
        catch (HttpRequestException ex)
        {
            return ("failed", 1, new { message = ex.Message });
        }

        // The same rule AgentSeal.Seal applies: a token it would refuse must not be reported as a successful seal.
        token = (token ?? string.Empty).Trim();
        if (token.Length < 16 || token.Any(char.IsWhiteSpace))
        {
            return ("failed", 1, new { message = "The server sent no usable image enrolment token; nothing was sealed." });
        }

        target.RequestPending(token);
        return ("success", 0, new { message = "Sealed after this answer: the agent removes its identity and stays silent until sysprep /generalize has run. Run sysprep and capture the image next; this device record stops reporting." });
    }
}
