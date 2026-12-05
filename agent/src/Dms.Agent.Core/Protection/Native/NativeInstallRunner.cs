using System.Security.Cryptography;
using System.Text.Json;
using System.Text.Json.Nodes;
using System.Text.Json.Serialization;
using System.Text.RegularExpressions;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using FreezeErrors = Dms.Freeze.Core.ErrorCodes;

namespace Dms.Agent.Core.Protection.Native;

/// <summary>The durable record of a <c>protection_native_install</c> (<c>ProgramData\DMS\Agent\state\native-install\job.json</c>).</summary>
public sealed class NativeInstallJob
{
    public const string Running = "running";
    public const string Succeeded = "succeeded";
    public const string Failed = "failed";

    [JsonPropertyName("command_id")] public string CommandId { get; set; } = string.Empty;

    [JsonPropertyName("mode")] public string Mode { get; set; } = "convert";

    [JsonPropertyName("fixed_vhdx")] public bool FixedVhdx { get; set; }

    [JsonPropertyName("image_url")] public string? ImageUrl { get; set; }

    [JsonPropertyName("image_sha256")] public string? ImageSha256 { get; set; }

    [JsonPropertyName("image_size_bytes")] public long? ImageSizeBytes { get; set; }

    [JsonPropertyName("image_index")] public int ImageIndex { get; set; } = 1;

    /// <summary>The verified WIM in the staging folder (image mode), once it was downloaded.</summary>
    [JsonPropertyName("image_path")] public string? ImagePath { get; set; }

    [JsonPropertyName("restart_when")] public string RestartWhen { get; set; } = "now";

    [JsonPropertyName("restart_delay_seconds")] public int RestartDelaySeconds { get; set; } = 60;

    [JsonPropertyName("state")] public string State { get; set; } = Running;

    [JsonPropertyName("phase")] public string Phase { get; set; } = "preflight";

    [JsonPropertyName("percent")] public int Percent { get; set; }

    [JsonPropertyName("message")] public string? Message { get; set; }

    [JsonPropertyName("attempts")] public int Attempts { get; set; } = 1;

    [JsonPropertyName("started_at")] public DateTimeOffset StartedAt { get; set; }

    [JsonPropertyName("updated_at")] public DateTimeOffset UpdatedAt { get; set; }

    /// <summary>The outcome the server has to be told: kept until it was posted (an agent that stops in between posts it after its restart).</summary>
    [JsonPropertyName("final_status")] public string? FinalStatus { get; set; }

    [JsonPropertyName("final_result")] public JsonElement? FinalResult { get; set; }

    [JsonPropertyName("result_posted")] public bool ResultPosted { get; set; }

    /// <summary>The number of progress events made so far (the next id is derived from it, so a restarted agent never reuses an id).</summary>
    [JsonPropertyName("event_seq")] public int EventSeq { get; set; }

    /// <summary>The ids of the progress events this agent made for the job (bounded): they are not the engine's, so their acknowledgements are not forwarded to it.</summary>
    [JsonPropertyName("event_ids")] public List<string> EventIds { get; set; } = [];

    [JsonPropertyName("signed_command")] public JsonElement SignedCommand { get; set; }

    public SignedCommandDto GetSignedCommand() =>
        JsonSerializer.Deserialize<SignedCommandDto>(SignedCommand.GetRawText()) ?? throw new InvalidOperationException("the persisted command is unreadable");
}

/// <summary>One step of the install progress, as the server receives it: the engine event type <c>native_install_progress</c> with <c>{phase, percent, message?}</c>.</summary>
public sealed record NativeProgressEvent(string Id, DateTimeOffset At, string Severity, string Phase, int Percent, string? Message);

public sealed class NativeInstallStore(string directory, Action<string>? harden = null)
{
    private readonly object _gate = new();

    public string FilePath => Path.Combine(directory, "job.json");

    public NativeInstallJob? Load()
    {
        lock (_gate)
        {
            try
            {
                return File.Exists(FilePath) ? JsonSerializer.Deserialize<NativeInstallJob>(File.ReadAllText(FilePath)) : null;
            }
            catch (Exception ex) when (ex is IOException or JsonException or UnauthorizedAccessException)
            {
                return null;
            }
        }
    }

    public void Save(NativeInstallJob job)
    {
        lock (_gate)
        {
            Directory.CreateDirectory(directory);
            harden?.Invoke(directory);
            string temp = FilePath + ".tmp";
            File.WriteAllText(temp, JsonSerializer.Serialize(job));
            File.Move(temp, FilePath, overwrite: true);
        }
    }
}

/// <summary>Posts the one final result of a native install (the job processor implements it with the normal result evidence fields).</summary>
public interface INativeInstallResultSink
{
    Task PostAsync(NativeInstallJob job, string status, int exitCode, Dictionary<string, object?> result, CancellationToken cancellationToken);
}

public sealed class NativeInstallOptions
{
    public TimeSpan ConsoleTimeout { get; init; } = TimeSpan.FromHours(8);

    /// <summary>How many times an interrupted install is continued before it is cleaned up (<c>convert --abort</c>) and reported as failed.</summary>
    public int MaxResumes { get; init; } = 3;

    /// <summary>How long a finished install stays in the check-in report.</summary>
    public TimeSpan ReportFor { get; init; } = TimeSpan.FromHours(24);
}

/// <summary>
/// <c>protection_native_install</c>. The handler only starts the work: payload checks, the preflight (<c>dmsfreeze vhdx preflight --json</c>) and the refusals happen
/// there (so a refusal is an ordinary failed result); everything after that runs in the background and posts the one final result. The console
/// (<c>convert</c> / <c>build-baseline</c>) is itself resumable by phase, so after a restart of the agent the same command is simply run again (up to
/// <see cref="NativeInstallOptions.MaxResumes"/> times), then the install is cleaned up and reported as failed. Progress goes to the server as the
/// <c>native_install</c> object and as <c>native_install_progress</c> events of the next check-ins.
/// </summary>
public sealed partial class NativeInstallRunner
{
    private static readonly Regex ProgressLine = ProgressPattern();
    private readonly ProtectionRuntime _rt;
    private readonly NativeInstallStore _store;
    private readonly INativeInstallResultSink _sink;
    private readonly Func<SignedCommandDto, CancellationToken, Task<bool>> _verify;
    private readonly NativeInstallOptions _options;
    private readonly Func<CancellationToken, Task<bool>> _runsFromVirtualDisk;
    private readonly object _gate = new();
    private readonly List<NativeProgressEvent> _events = [];
    private CancellationToken _lifetime = CancellationToken.None;
    private int _lastBucket = -1;

    public NativeInstallRunner(
        ProtectionRuntime runtime, NativeInstallStore store, INativeInstallResultSink sink, Func<SignedCommandDto, CancellationToken, Task<bool>> verify, NativeInstallOptions? options = null,
        Func<CancellationToken, Task<bool>>? runsFromVirtualDisk = null)
    {
        _rt = runtime;
        _store = store;
        _sink = sink;
        _verify = verify;
        _options = options ?? new NativeInstallOptions();
        _runsFromVirtualDisk = runsFromVirtualDisk ?? DetectVirtualDiskBootAsync;
    }

    /// <summary>The <c>booted_from</c> values of the engine's <c>vhdx</c> boot report that are DMS virtual disks (everything but <c>other</c> / <c>unknown</c>).</summary>
    private static readonly string[] VirtualDiskSlots = ["child_a", "child_b", "thaw", "transition", "base"];

    /// <summary>
    /// True when this Windows runs from a DMS virtual disk, i.e. it IS the protected Windows a conversion produces. The engine's protection report
    /// (<c>vhdx</c> provider, <c>boot.booted_from</c>) decides; when the engine cannot answer, the Windows <c>IsNativeVhdBoot</c> API does (a physical
    /// install is never a native VHD boot, so a "true" there can never be a convertible PC).
    /// </summary>
    private async Task<bool> DetectVirtualDiskBootAsync(CancellationToken ct)
    {
        try
        {
            ProtectionReport report = await _rt.Engine.GetStatusAsync(null, ct).ConfigureAwait(false);
            if (report.Boot is { } boot && string.Equals(report.ActiveProvider ?? boot.Provider, "vhdx", StringComparison.OrdinalIgnoreCase))
            {
                return VirtualDiskSlots.Contains(boot.BootedFrom, StringComparer.OrdinalIgnoreCase);
            }

            return false;
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            _rt.Log.Warning("The engine could not say which disk Windows runs from; asking Windows.", ex);
        }

        try
        {
            return OperatingSystem.IsWindows() && IsNativeVhdBootNative(out bool native) && native;
        }
        catch (Exception ex) when (ex is DllNotFoundException or EntryPointNotFoundException)
        {
            return false;
        }
    }

    [System.Runtime.InteropServices.DllImport("kernel32.dll", EntryPoint = "IsNativeVhdBoot")]
    [return: System.Runtime.InteropServices.MarshalAs(System.Runtime.InteropServices.UnmanagedType.Bool)]
    private static extern bool IsNativeVhdBootNative([System.Runtime.InteropServices.MarshalAs(System.Runtime.InteropServices.UnmanagedType.Bool)] out bool native);

    [GeneratedRegex(@"^phase=(?<phase>[a-z_]+)\s+percent=(?<p>\d{1,3})\s*$")]
    private static partial Regex ProgressPattern();

    [GeneratedRegex("^[0-9a-fA-F]{64}$")]
    private static partial Regex Sha256Pattern();

    /// <summary>The background work that is running (tests await it).</summary>
    public Task? Active { get; private set; }

    // ------------------------------------------------------------------------------------------------------------------------
    // start
    // ------------------------------------------------------------------------------------------------------------------------

    public async Task<(string Status, int ExitCode, object? Result)> StartAsync(SignedCommandDto command, CancellationToken cancellationToken)
    {
        CommandEnvelopeDto envelope = command.Envelope;
        NativeInstallJob job;
        try
        {
            job = ParsePayload(envelope, command);
        }
        catch (PayloadException ex)
        {
            return Failure(FreezeErrors.InvalidRequest, ex.Message);
        }

        lock (_gate)
        {
            NativeInstallJob? existing = _store.Load();
            if (existing is { State: NativeInstallJob.Running })
            {
                if (existing.CommandId == job.CommandId)
                {
                    return (JobStatuses.Deferred, 0, null); // the same command delivered again: it is already running
                }

                return Failure(FreezeErrors.StateConflict, "Another DMS Native Protection installation is already running on this device.", "native_install_in_progress");
            }

            if (existing is { State: NativeInstallJob.Succeeded } && existing.CommandId == job.CommandId && existing.ResultPosted && existing.FinalResult is { } stored)
            {
                Dictionary<string, object?> replay = JsonSerializer.Deserialize<Dictionary<string, object?>>(stored.GetRawText()) ?? [];
                replay["replayed"] = true;
                return ("success", 0, replay);
            }
        }

        ProtectionSnapshot snapshot = await _rt.Reports.GetSnapshotAsync(TimeSpan.Zero, cancellationToken).ConfigureAwait(false);
        if (snapshot.SystemVolumeChangesDiscarded && !snapshot.MaintenanceActive)
        {
            return Failure(FreezeErrors.StateConflict, "The current session is protected: the system cannot be converted from a protected session. Thaw the device, restart it and run the installation from the original Windows.", "protected_session");
        }

        // The same preflight the dashboard showed: nothing starts unless it passes right now.
        ConsoleOutcome preflight = await RunConsoleAsync(["vhdx", "preflight", "--json", .. job.FixedVhdx ? new[] { "--fixed" } : []], TimeSpan.FromMinutes(5), null, cancellationToken).ConfigureAwait(false);
        if (preflight.Failure is { } startFailure)
        {
            return Failure(FreezeErrors.InstallFailed, startFailure);
        }

        JsonElement? report = TryParseJson(preflight.Output);
        if (report is null)
        {
            return Failure(FreezeErrors.InstallFailed, $"The preflight did not return a report (exit code {preflight.ExitCode}).", extra: new Dictionary<string, object?> { ["console_output_tail"] = Tail(preflight.Output) });
        }

        bool canConvert = report.Value.TryGetProperty("can_convert", out JsonElement can) && can.ValueKind == JsonValueKind.True;
        bool anyFail = report.Value.TryGetProperty("checks", out JsonElement checks) && checks.ValueKind == JsonValueKind.Array
            && checks.EnumerateArray().Any(c => c.TryGetProperty("status", out JsonElement s) && s.GetString() == "fail");
        if (!canConvert || anyFail)
        {
            bool installed = report.Value.TryGetProperty("already_installed", out JsonElement already) && already.ValueKind == JsonValueKind.True;
            return Failure(
                FreezeErrors.StateConflict,
                installed ? "DMS Native Protection is already installed on this device." : "The preflight failed; the device cannot be converted yet. Run protection_native_preflight for the reasons.",
                installed ? "native_layout_present" : "preflight_failed",
                new Dictionary<string, object?> { ["preflight"] = report.Value.Clone() });
        }

        job.StartedAt = _rt.Clock();
        job.UpdatedAt = job.StartedAt;
        job.Message = "starting";
        try
        {
            _store.Save(job);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return Failure(FreezeErrors.InstallFailed, $"The installation record could not be written: {ex.Message}");
        }

        Publish(job, "info");
        Launch(job);
        return (JobStatuses.Deferred, 0, null);
    }

    private static NativeInstallJob ParsePayload(CommandEnvelopeDto envelope, SignedCommandDto command)
    {
        PayloadReader payload = PayloadReader.From(envelope);
        string mode = payload.GetString("mode") ?? "convert";
        if (mode is not ("convert" or "image"))
        {
            throw new PayloadException("'mode' must be convert or image.");
        }

        var job = new NativeInstallJob
        {
            CommandId = envelope.CommandId,
            Mode = mode,
            FixedVhdx = payload.GetBool("fixed_vhdx") ?? false,
            SignedCommand = JsonSerializer.SerializeToElement(command),
        };

        if (mode == "image")
        {
            PayloadReader image = payload.GetObject("image") ?? throw new PayloadException("'image' ({url, sha256, index}) is required for mode image.");
            job.ImageUrl = image.RequireString("url").Trim();
            job.ImageSha256 = image.RequireString("sha256").Trim().ToLowerInvariant();
            job.ImageIndex = image.GetInt("index") ?? 1;
            job.ImageSizeBytes = image.GetLong("size_bytes");
            if (!Sha256Pattern().IsMatch(job.ImageSha256))
            {
                throw new PayloadException("'image.sha256' must be 64 hexadecimal characters.");
            }

            if (!Uri.TryCreate(job.ImageUrl, UriKind.Absolute, out Uri? uri) || uri.Scheme is not ("https" or "http"))
            {
                throw new PayloadException("'image.url' must be an http(s) URL.");
            }

            if (job.ImageIndex is < 1 or > 999)
            {
                throw new PayloadException("'image.index' must be between 1 and 999.");
            }

            if (job.ImageSizeBytes is <= 0)
            {
                throw new PayloadException("'image.size_bytes' must be positive.");
            }
        }

        RestartRequest? restart = payload.GetRestart();
        if (restart is not null)
        {
            job.RestartWhen = restart.When == RestartWhen.None ? "none" : "now";
            job.RestartDelaySeconds = Math.Max(restart.DelaySeconds, RestartPolicy.MinDelaySeconds);
        }

        return job;
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // resume
    // ------------------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// Continues an installation that was interrupted by a restart of the agent (or tells the server the result that was not posted yet). Runs in the background;
    /// never blocks the caller. Called by the worker at start and before every check-in.
    /// </summary>
    public void ResumeIfPending(CancellationToken lifetime)
    {
        lock (_gate)
        {
            if (_lifetime == CancellationToken.None)
            {
                _lifetime = lifetime;
            }

            if (Active is { IsCompleted: false })
            {
                return;
            }

            NativeInstallJob? job = _store.Load();
            if (job is null || job.ResultPosted)
            {
                return;
            }

            Active = Task.Run(() => ResumeAsync(job), lifetime);
        }
    }

    private async Task ResumeAsync(NativeInstallJob job)
    {
        try
        {
            bool valid;
            try
            {
                valid = await _verify(job.GetSignedCommand(), _lifetime).ConfigureAwait(false);
            }
            catch (OperationCanceledException) when (_lifetime.IsCancellationRequested)
            {
                throw;
            }
            catch (Exception ex)
            {
                _rt.Log.Warning("The persisted native install command could not be verified yet; retrying later.", ex);
                return;
            }

            if (!valid)
            {
                Finish(job, NativeInstallJob.Failed, 1, FailureResult(FreezeErrors.InstallFailed, "The persisted installation command failed verification and was not continued."));
                await PostPendingAsync(job).ConfigureAwait(false);
                return;
            }

            if (job.State != NativeInstallJob.Running)
            {
                await PostPendingAsync(job).ConfigureAwait(false);
                return;
            }

            // The record of a conversion is part of the image it captured: at the first boot of the protected Windows it still says "running".
            // That Windows runs from the DMS virtual disk, so the conversion is over (never run convert in it).
            if (await _runsFromVirtualDisk(_lifetime).ConfigureAwait(false))
            {
                _rt.Log.Warning($"The native install {job.CommandId} was still recorded as running, but this Windows runs from the DMS virtual disk: it is finished, not continued.");
                bool reachedDone = job.Phase == "done";
                Progress(job, "done", 100);
                Finish(job, NativeInstallJob.Succeeded, 0, new Dictionary<string, object?>
                {
                    ["message"] = reachedDone
                        ? "DMS Native Protection was installed; this Windows runs from the DMS virtual disk."
                        : "The installation finished: this Windows runs from the DMS virtual disk.",
                    ["mode"] = job.Mode,
                    ["phase"] = "done",
                    ["restart_scheduled"] = false,
                    ["completed_after_restart"] = true,
                });
                await PostPendingAsync(job).ConfigureAwait(false);
                return;
            }

            if (job.Attempts > _options.MaxResumes)
            {
                await _rt.Processes.RunAsync(new ProcessRequest(_rt.Paths.EngineConsoleExe, ["vhdx", "convert", "--abort"], TimeSpan.FromMinutes(10)), _lifetime).ConfigureAwait(false);
                Finish(job, NativeInstallJob.Failed, 1, FailureResult(
                    FreezeErrors.InstallFailed, $"The installation was interrupted {job.Attempts - 1} times; its temporary files were removed and the device is unchanged. Start it again.", "interrupted"));
                await PostPendingAsync(job).ConfigureAwait(false);
                return;
            }

            job.Attempts++;
            job.Message = "continuing after an interruption";
            Save(job);
            await RunAsync(job).ConfigureAwait(false);
        }
        catch (OperationCanceledException) when (_lifetime.IsCancellationRequested)
        {
            // the agent is stopping: the record stays "running" and the next start continues
        }
        catch (Exception ex)
        {
            _rt.Log.Warning($"Resuming the native install failed: {ex.GetType().Name}", ex);
        }
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // the run
    // ------------------------------------------------------------------------------------------------------------------------

    private void Launch(NativeInstallJob job)
    {
        CancellationToken lifetime = _lifetime;
        lock (_gate)
        {
            Active = Task.Run(async () =>
            {
                try
                {
                    await RunAsync(job).ConfigureAwait(false);
                }
                catch (OperationCanceledException) when (lifetime.IsCancellationRequested)
                {
                    // stopping: continued after the restart
                }
                catch (Exception ex)
                {
                    _rt.Log.Warning($"The native install run failed: {ex.GetType().Name}", ex);
                    Finish(job, NativeInstallJob.Failed, 1, FailureResult(FreezeErrors.InternalError, $"The installation could not run: {ex.Message}"));
                    await PostPendingAsync(job).ConfigureAwait(false);
                }
            });
        }
    }

    private async Task RunAsync(NativeInstallJob job)
    {
        CancellationToken ct = _lifetime;
        int scaleFrom = 0;
        double scale = 1.0;
        if (job.Mode == "image")
        {
            string? problem = await EnsureImageAsync(job, ct).ConfigureAwait(false);
            if (problem is not null)
            {
                Finish(job, NativeInstallJob.Failed, 1, problem.StartsWith("hash:", StringComparison.Ordinal)
                    ? FailureResult(FreezeErrors.ArtifactHashMismatch, problem[5..])
                    : FailureResult(FreezeErrors.DownloadFailed, problem));
                await PostPendingAsync(job).ConfigureAwait(false);
                return;
            }

            scaleFrom = 10;
            scale = 0.9;
        }

        var arguments = new List<string>();
        if (job.Mode == "image")
        {
            arguments.AddRange(["vhdx", "build-baseline", "--wim", job.ImagePath!, "--index", job.ImageIndex.ToString(System.Globalization.CultureInfo.InvariantCulture)]);
        }
        else
        {
            arguments.AddRange(["vhdx", "convert"]);
        }

        if (job.FixedVhdx)
        {
            arguments.Add("--fixed");
        }

        ConsoleOutcome outcome = await RunConsoleAsync(arguments, _options.ConsoleTimeout, line =>
        {
            Match match = ProgressLine.Match(line.Trim());
            if (match.Success)
            {
                int percent = Math.Clamp(int.Parse(match.Groups["p"].Value, System.Globalization.CultureInfo.InvariantCulture), 0, 100);
                Progress(job, match.Groups["phase"].Value, scaleFrom + (int)Math.Round(percent * scale));
            }
        }, ct).ConfigureAwait(false);

        if (outcome.Failure is { } startFailure)
        {
            Finish(job, NativeInstallJob.Failed, 1, FailureResult(FreezeErrors.InstallFailed, startFailure));
        }
        else if (outcome.TimedOut)
        {
            Finish(job, NativeInstallJob.Failed, 1, FailureResult(FreezeErrors.Timeout, "The installation did not finish within the time limit; run it again to continue, or remove it with 'dmsfreeze vhdx convert --abort'."));
        }
        else if (outcome.ExitCode != 0)
        {
            string reason = outcome.Output.Split(['\r', '\n'], StringSplitOptions.RemoveEmptyEntries).LastOrDefault(l => l.StartsWith("Failed in phase", StringComparison.Ordinal)) ?? $"The console exited with code {outcome.ExitCode}.";
            Dictionary<string, object?> failure = FailureResult(FreezeErrors.InstallFailed, ProtectionLogRedactor.Sanitize(reason));
            failure["console_exit_code"] = outcome.ExitCode;
            failure["rolled_back"] = outcome.Output.Contains("The PC is as it was", StringComparison.Ordinal);
            failure["console_output_tail"] = Tail(outcome.Output);
            Finish(job, NativeInstallJob.Failed, 1, failure);
        }
        else
        {
            var result = new Dictionary<string, object?>
            {
                ["message"] = "DMS Native Protection was installed; the device restarts into the protected Windows.",
                ["mode"] = job.Mode,
                ["phase"] = "done",
            };
            bool scheduled = job.RestartWhen != "none" && await ScheduleRestartAsync(job, ct).ConfigureAwait(false);
            result["restart_scheduled"] = scheduled;
            if (!scheduled)
            {
                result["restart_required"] = true;
                result["warnings"] = new[] { "No restart was scheduled; restart the device to boot the protected Windows." };
            }

            Progress(job, "done", 100);
            Finish(job, NativeInstallJob.Succeeded, 0, result);
        }

        // The downloaded WIM is not needed any more once the baseline exists (success) or the console cleaned everything up (rolled back). After any other failure
        // (a timeout, a failure after the provisioning) the console's install-state.json still points at this file and "run it again to continue" needs it.
        bool resumable = job.State == NativeInstallJob.Failed && !(job.FinalResult is { } final && final.TryGetProperty("rolled_back", out JsonElement rolled) && rolled.ValueKind == JsonValueKind.True);
        if (job.ImagePath is { } image && !resumable)
        {
            TryDelete(image);
        }

        await PostPendingAsync(job).ConfigureAwait(false);
    }

    private async Task<bool> ScheduleRestartAsync(NativeInstallJob job, CancellationToken ct)
    {
        try
        {
            Dms.Freeze.Core.Engine.ScheduleRestartResult result = await _rt.Engine.ScheduleRestartAsync(
                new Dms.Freeze.Core.Engine.ScheduleRestartRequest
                {
                    When = RestartWhen.Now,
                    DelaySeconds = job.RestartDelaySeconds,
                    Message = "DMS: native protection was installed; this computer restarts into the protected Windows.",
                    CommandId = job.CommandId + ":restart",
                }, ct).ConfigureAwait(false);
            if (result.Restart.Scheduled)
            {
                return true;
            }
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            _rt.Log.Warning("The engine did not schedule the restart; using shutdown.exe.", ex);
        }

        ProcessResult run = await _rt.Processes.RunAsync(
            new ProcessRequest(_rt.Paths.ShutdownExe, ["/r", "/t", job.RestartDelaySeconds.ToString(System.Globalization.CultureInfo.InvariantCulture), "/c", "DMS: native protection was installed; restarting into the protected Windows.", "/d", "p:4:1"], TimeSpan.FromSeconds(30)),
            ct).ConfigureAwait(false);
        return run.Succeeded;
    }

    /// <summary>Downloads and verifies the image (once; a later attempt finds the verified file). Returns a problem text (<c>hash:</c> prefix for a mismatch), or <c>null</c>.</summary>
    private async Task<string?> EnsureImageAsync(NativeInstallJob job, CancellationToken ct)
    {
        if (job.ImagePath is { } existing && File.Exists(existing) && string.Equals(Sha256Of(existing), job.ImageSha256, StringComparison.OrdinalIgnoreCase))
        {
            return null;
        }

        Progress(job, "download", 0);
        string? staging = PrepareStaging();
        if (staging is not null)
        {
            return staging;
        }

        DownloadedArtifact artifact;
        try
        {
            artifact = await _rt.Downloader.DownloadAsync(job.ImageUrl!, "native-baseline.wim", ct).ConfigureAwait(false);
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            return $"The image could not be downloaded: {ex.Message}";
        }

        if (job.ImageSizeBytes is { } size && artifact.SizeBytes != size)
        {
            TryDelete(artifact.Path);
            return $"The downloaded image is {artifact.SizeBytes} bytes; {size} bytes were expected.";
        }

        if (!string.Equals(artifact.Sha256Hex, job.ImageSha256, StringComparison.OrdinalIgnoreCase))
        {
            TryDelete(artifact.Path);
            return "hash:The SHA-256 of the downloaded image does not match the one the server announced. The image was not used.";
        }

        Progress(job, "download", 70);
        string target = Path.Combine(_rt.Paths.NativeStagingRoot, "baseline-" + job.CommandId.Replace("-", string.Empty) + ".wim");
        try
        {
            File.Move(artifact.Path, target, overwrite: true);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            TryDelete(artifact.Path);
            return $"The image could not be moved into the staging folder: {ex.Message}";
        }

        // The staging folder is the one nobody else can write to: the hash is checked again where DISM reads the file from.
        if (!string.Equals(Sha256Of(target), job.ImageSha256, StringComparison.OrdinalIgnoreCase))
        {
            TryDelete(target);
            return "hash:The staged copy of the image does not match the announced SHA-256.";
        }

        job.ImagePath = target;
        Save(job);
        Progress(job, "download", 100);
        return null;
    }

    private string? PrepareStaging()
    {
        try
        {
            SafeFolder.EnsureNoLinks(_rt.Paths.NativeStagingRoot, levels: 2);
            Directory.CreateDirectory(_rt.Paths.NativeStagingRoot);
            if (SafeFolder.IsLink(new DirectoryInfo(_rt.Paths.NativeStagingRoot)))
            {
                return "The staging folder is a link and cannot be used.";
            }

            _rt.HardenDirectory?.Invoke(_rt.Paths.NativeStagingRoot);
            return null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or System.Security.SecurityException)
        {
            return $"The staging folder cannot be used safely: {ex.Message}";
        }
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // console, state, events
    // ------------------------------------------------------------------------------------------------------------------------

    private sealed record ConsoleOutcome(int ExitCode, string Output, bool TimedOut, string? Failure);

    private async Task<ConsoleOutcome> RunConsoleAsync(IReadOnlyList<string> arguments, TimeSpan timeout, Action<string>? onLine, CancellationToken ct)
    {
        ProcessResult run = await _rt.Processes.RunAsync(new ProcessRequest(_rt.Paths.EngineConsoleExe, arguments, timeout) { OnOutput = onLine }, ct).ConfigureAwait(false);
        if (!run.Started)
        {
            return new ConsoleOutcome(-1, string.Empty, false, $"The engine console could not be started ({run.StartError}); the DMS Freeze engine must be installed first.");
        }

        return new ConsoleOutcome(run.ExitCode, run.StandardOutput + Environment.NewLine + run.StandardError, run.TimedOut, null);
    }

    private void Progress(NativeInstallJob job, string phase, int percent)
    {
        bool phaseChanged = phase != job.Phase;
        if (!phaseChanged && percent == job.Percent)
        {
            return;
        }

        job.Phase = phase;
        job.Percent = Math.Clamp(percent, 0, 100);
        job.Message = null;
        bool publish = phaseChanged || job.Percent / 10 != _lastBucket || job.Percent >= 100;
        if (phaseChanged || job.Percent % 5 == 0)
        {
            Save(job);
        }

        if (publish)
        {
            Publish(job, "info");
        }
    }

    private void Save(NativeInstallJob job)
    {
        job.UpdatedAt = _rt.Clock();
        try
        {
            _store.Save(job);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            _rt.Log.Warning("The native install record could not be written.", ex);
        }
    }

    private void Finish(NativeInstallJob job, string state, int exitCode, Dictionary<string, object?> result)
    {
        if (job.ResultPosted)
        {
            // The server already has the one result of this command: a second, different one is never made.
            _rt.Log.Warning($"The native install {job.CommandId} already has its result posted; a later outcome ({state}) is ignored.");
            return;
        }

        job.State = state;
        job.FinalStatus = state == NativeInstallJob.Succeeded ? "success" : "failed";
        job.FinalResult = JsonSerializer.SerializeToElement(result);
        job.Message = result.TryGetValue("message", out object? message) ? message as string : null;
        if (state == NativeInstallJob.Failed)
        {
            job.Message = result.TryGetValue("message", out object? text) ? text as string : "failed";
        }

        Save(job);
        Publish(job, state == NativeInstallJob.Failed ? "warning" : "info");
    }

    private async Task PostPendingAsync(NativeInstallJob job)
    {
        if (job.ResultPosted || job.FinalStatus is null || job.FinalResult is not { } stored)
        {
            return;
        }

        Dictionary<string, object?> result = JsonSerializer.Deserialize<Dictionary<string, object?>>(stored.GetRawText()) ?? [];
        try
        {
            await _rt.Reports.AttachAsync(result, _lifetime).ConfigureAwait(false);
            await _sink.PostAsync(job, job.FinalStatus, job.FinalStatus == "success" ? 0 : 1, result, _lifetime).ConfigureAwait(false);
            job.ResultPosted = true;
            Save(job);
        }
        catch (OperationCanceledException) when (_lifetime.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            // Not posted: the next ResumeIfPending (before the next check-in) tries again.
            _rt.Log.Warning("The native install result could not be posted yet; retrying later.", ex);
        }
    }

    private void Publish(NativeInstallJob job, string severity)
    {
        lock (_gate)
        {
            _lastBucket = job.Percent / 10;
            string id = EventId(job.CommandId, ++job.EventSeq);
            job.EventIds.Add(id);
            if (job.EventIds.Count > 200)
            {
                job.EventIds.RemoveAt(0);
            }

            Save(job);
            _events.Add(new NativeProgressEvent(id, _rt.Clock(), severity, job.Phase, job.Percent, job.Message));
            if (_events.Count > 50)
            {
                _events.RemoveAt(0);
            }
        }
    }

    /// <summary>
    /// The id of progress event number <paramref name="sequence"/> of a command: a name-based (version 5) UUID of <c>native-install:&lt;command_id&gt;:&lt;n&gt;</c>. The server only
    /// accepts events whose id is a UUID, and the same event always gets the same id.
    /// </summary>
    public static string EventId(string commandId, int sequence)
    {
        byte[] hash = SHA1.HashData(System.Text.Encoding.UTF8.GetBytes($"native-install:{commandId}:{sequence}"));
        byte[] bytes = hash[..16];
        bytes[6] = (byte)((bytes[6] & 0x0F) | 0x50);
        bytes[8] = (byte)((bytes[8] & 0x3F) | 0x80);
        string hex = Convert.ToHexString(bytes).ToLowerInvariant();
        return $"{hex[..8]}-{hex[8..12]}-{hex[12..16]}-{hex[16..20]}-{hex[20..]}";
    }

    /// <summary>True for an id this agent made for a native install (kept with the job record, so also after a restart).</summary>
    public bool IsAgentEventId(string id)
    {
        lock (_gate)
        {
            if (_events.Any(e => e.Id == id))
            {
                return true;
            }
        }

        return _store.Load()?.EventIds.Contains(id) == true;
    }

    /// <summary>The <c>native_install</c> object of the check-in report; <c>null</c> when there is nothing to say.</summary>
    public JsonObject? CurrentReport()
    {
        NativeInstallJob? job = _store.Load();
        if (job is null || (job.State != NativeInstallJob.Running && _rt.Clock() - job.UpdatedAt > _options.ReportFor))
        {
            return null;
        }

        return new JsonObject
        {
            ["command_id"] = job.CommandId,
            ["mode"] = job.Mode,
            ["state"] = job.State,
            ["phase"] = job.Phase,
            ["percent"] = job.Percent,
            ["message"] = job.Message,
            ["started_at"] = job.StartedAt.ToString("O"),
            ["updated_at"] = job.UpdatedAt.ToString("O"),
        };
    }

    /// <summary>The progress events the server has not acknowledged yet (the check-in report carries them as engine-style events).</summary>
    public IReadOnlyList<NativeProgressEvent> PendingEvents()
    {
        lock (_gate)
        {
            return _events.ToArray();
        }
    }

    public void AcknowledgeEvents(IEnumerable<string> ids)
    {
        lock (_gate)
        {
            HashSet<string> set = ids.ToHashSet(StringComparer.Ordinal);
            _events.RemoveAll(e => set.Contains(e.Id));
        }
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------------------------------------------------------------

    internal static Dictionary<string, object?> FailureResult(string code, string message, string? reason = null)
    {
        var result = new Dictionary<string, object?> { ["error_code"] = code, ["message"] = message };
        if (reason is not null)
        {
            result["error_details"] = new Dictionary<string, object?> { ["reason"] = reason };
        }

        return result;
    }

    private static (string Status, int ExitCode, object? Result) Failure(string code, string message, string? reason = null, Dictionary<string, object?>? extra = null)
    {
        Dictionary<string, object?> result = FailureResult(code, message, reason);
        if (extra is not null)
        {
            foreach ((string key, object? value) in extra)
            {
                result[key] = value;
            }
        }

        return ("failed", 1, result);
    }

    internal static JsonElement? TryParseJson(string output)
    {
        int start = output.IndexOf('{');
        int end = output.LastIndexOf('}');
        if (start < 0 || end <= start)
        {
            return null;
        }

        try
        {
            using JsonDocument document = JsonDocument.Parse(output[start..(end + 1)]);
            return document.RootElement.Clone();
        }
        catch (JsonException)
        {
            return null;
        }
    }

    internal static string[] Tail(string text) =>
        text.Split(['\r', '\n'], StringSplitOptions.RemoveEmptyEntries)
            .Select(line => ProtectionLogRedactor.Sanitize(line.Length > 400 ? line[..400] : line))
            .TakeLast(25)
            .ToArray();

    private static string Sha256Of(string path)
    {
        using FileStream stream = File.OpenRead(path);
        return Convert.ToHexString(SHA256.HashData(stream)).ToLowerInvariant();
    }

    private static void TryDelete(string path)
    {
        try
        {
            if (File.Exists(path))
            {
                File.Delete(path);
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // best effort
        }
    }
}
