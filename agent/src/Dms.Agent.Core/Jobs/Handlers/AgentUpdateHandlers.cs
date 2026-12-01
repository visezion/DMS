using System.Diagnostics;
using System.IO.Compression;
using System.Net;
using System.Net.Http;
using System.Net.Sockets;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;
using System.Text.RegularExpressions;
using System.Runtime.InteropServices;
using System.Security.Principal;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Microsoft.Win32;

namespace Dms.Agent.Core.Jobs.Handlers;

public sealed class AgentUpdateHandler : IJobHandler
{
    private readonly Func<AgentSecurityContext> _security;
    private readonly IUpdateLauncher _launcher;
    private readonly string? _updatesRoot;
    private readonly string? _installDirectory;
    private readonly Func<Uri, bool, HttpMessageHandler>? _handlerFactory;

    public AgentUpdateHandler()
        : this(null, null, null, null)
    {
    }

    /// <param name="security">The security wiring (default: the running agent's).</param>
    /// <param name="launcher">Starts the detached updater (tests substitute a fake: nothing is ever started).</param>
    /// <param name="updatesRoot">The update folder (default: <c>%ProgramData%\DMS\Updates</c>).</param>
    /// <param name="installDirectory">The installed program folder (default: the folder of the running agent).</param>
    /// <param name="handlerFactory">Creates the HTTP handler per origin (tests return a fake; the default pins the internal CA for the DMS server).</param>
    public AgentUpdateHandler(Func<AgentSecurityContext>? security, IUpdateLauncher? launcher, string? updatesRoot, string? installDirectory, Func<Uri, bool, HttpMessageHandler>? handlerFactory = null)
    {
        _handlerFactory = handlerFactory;
        _security = security ?? (() => AgentSecurityContext.Current);
        _launcher = launcher ?? new ExeUpdateLauncher();
        _updatesRoot = updatesRoot;
        _installDirectory = installDirectory;
    }

    public string JobType => "update_agent";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        string downloadUrl = envelope.Payload.TryGetValue("download_url", out var urlObj) ? urlObj?.ToString() ?? string.Empty : string.Empty;
        string expectedSha256 = envelope.Payload.TryGetValue("sha256", out var shaObj) ? shaObj?.ToString() ?? string.Empty : string.Empty;
        string fileName = envelope.Payload.TryGetValue("file_name", out var fileObj) ? fileObj?.ToString() ?? string.Empty : string.Empty;
        string? signature = envelope.Payload.TryGetValue("package_signature", out var sigObj) ? sigObj?.ToString() : null;

        if (string.IsNullOrWhiteSpace(downloadUrl))
        {
            return await FailAsync(envelope, new { error = "download_url missing" }, cancellationToken);
        }

        string programData = Environment.GetEnvironmentVariable("ProgramData") ?? @"C:\ProgramData";
        string updatesRoot = _updatesRoot ?? Path.Combine(programData, "DMS", "Updates");
        string root = Path.Combine(updatesRoot, DateTime.UtcNow.ToString("yyyyMMddHHmmss"));
        Directory.CreateDirectory(root);

        string inferredName = Path.GetFileName(fileName);
        if (string.IsNullOrWhiteSpace(inferredName))
        {
            try
            {
                inferredName = Path.GetFileName(new Uri(downloadUrl).AbsolutePath);
            }
            catch
            {
                inferredName = string.Empty;
            }
        }
        if (string.IsNullOrWhiteSpace(inferredName))
        {
            inferredName = "dms-agent-update.zip";
        }

        // Verify before anything is swapped: mandatory SHA-256, DMS origin (or a policy origin), signature against the pinned ROOT key when present.
        string artifactPath = Path.Combine(root, inferredName);
        ArtifactFetcher.Result fetched;
        try
        {
            fetched = await new ArtifactFetcher(_security(), _handlerFactory).DownloadAsync(downloadUrl, artifactPath, expectedSha256, inferredName, signature, agentUpdate: true, cancellationToken);
        }
        catch (DownloadRefusedException ex)
        {
            return await FailAsync(envelope, new { error = ex.Message, error_code = ex.Code }, cancellationToken);
        }

        string actualSha256 = fetched.Sha256;
        string signatureState = fetched.Signature.ToString().ToLowerInvariant();

        string ext = Path.GetExtension(artifactPath).ToLowerInvariant();
        if (ext == ".msi")
        {
            var result = await ProcessRunner.RunAsync("msiexec", $"/i \"{artifactPath}\" /qn /norestart", cancellationToken);
            string status = result.ExitCode is 0 or 3010 ? "success" : "failed";
            if (status == "failed")
            {
                var rollback = await JobHandlerSupport.TryRunRollbackAsync(envelope.Payload, cancellationToken);
                return (status, result.ExitCode, new { result.StdOut, result.StdErr, sha256 = actualSha256, signature = signatureState, rollback_attempted = rollback.Attempted, rollback_exit_code = rollback.ExitCode, rollback_stdout = rollback.StdOut, rollback_stderr = rollback.StdErr });
            }
            return (status, result.ExitCode, new { result.StdOut, result.StdErr, sha256 = actualSha256, signature = signatureState });
        }

        if (ext == ".exe")
        {
            var result = await ProcessRunner.RunAsync(artifactPath, "/quiet /norestart", cancellationToken);
            string status = result.ExitCode is 0 or 3010 ? "success" : "failed";
            if (status == "failed")
            {
                var rollback = await JobHandlerSupport.TryRunRollbackAsync(envelope.Payload, cancellationToken);
                return (status, result.ExitCode, new { result.StdOut, result.StdErr, sha256 = actualSha256, signature = signatureState, rollback_attempted = rollback.Attempted, rollback_exit_code = rollback.ExitCode, rollback_stdout = rollback.StdOut, rollback_stderr = rollback.StdErr });
            }
            return (status, result.ExitCode, new { result.StdOut, result.StdErr, sha256 = actualSha256, signature = signatureState });
        }

        if (ext != ".zip")
        {
            return await FailAsync(envelope, new { error = $"unsupported update artifact type: {ext}" }, cancellationToken);
        }

        string extractDir = Path.Combine(root, "bundle");
        Directory.CreateDirectory(extractDir);
        ZipFile.ExtractToDirectory(artifactPath, extractDir, true);

        string? agentRoot = AgentPackageLayout.FindAgentRoot(extractDir);
        IReadOnlyList<string> missing = agentRoot is null ? AgentPackageLayout.RequiredFiles : AgentPackageLayout.Missing(agentRoot);
        if (agentRoot is null || missing.Count > 0)
        {
            return await FailAsync(envelope, new { error = "the update package is incomplete", missing_files = missing }, cancellationToken);
        }

        int windowMinutes = 10;
        if (envelope.Payload.TryGetValue("rollback_window_minutes", out var windowObj) && int.TryParse(windowObj?.ToString(), out int parsedWindow))
        {
            windowMinutes = Math.Clamp(parsedWindow, 3, 60);
        }

        string installDirectory = (_installDirectory ?? AppContext.BaseDirectory).TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar);
        var state = new AgentUpdateState(updatesRoot);
        var plan = new AgentUpdatePlan
        {
            PendingId = Guid.NewGuid().ToString("N"),
            InstallDirectory = installDirectory,
            SourceDirectory = agentRoot,
            BackupDirectory = Path.Combine(updatesRoot, "previous"),
            HealthPath = state.HealthPath,
            ResultPath = state.ResultPath,
            RollbackWindowMinutes = windowMinutes,
            TargetSha256 = actualSha256,
            SecurityDirectory = _updatesRoot is null
                ? Path.Combine(programData, "DMS", "Security")
                : Path.Combine(Path.GetDirectoryName(updatesRoot.TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar)) ?? updatesRoot, "Security"),
        };
        state.WritePending(plan);

        // The updater is Dms.Agent.Updater.exe (C#, installed with the agent, allowed by the App Control path rule): no PowerShell, no script
        // file. The plan is hash-checked by the updater. Nothing from the downloaded package is executed except that same-version exe when the
        // installed agent has none yet.
        try
        {
            _launcher.Launch(plan);
        }
        catch (Exception ex) when (ex is IOException or System.ComponentModel.Win32Exception or UnauthorizedAccessException)
        {
            return await FailAsync(envelope, new { error = "the updater could not be started: " + ex.Message }, cancellationToken);
        }

        return ("success", 0, new
        {
            message = "update staged: the updater swaps the files, starts the service and rolls back automatically if the new version does not check in",
            artifact = artifactPath,
            sha256 = actualSha256,
            signature = signatureState,
            pending_id = plan.PendingId,
            rollback_window_minutes = windowMinutes,
            backup = plan.BackupDirectory,
        });
    }

    private static async Task<(string Status, int ExitCode, object? Result)> FailAsync(CommandEnvelopeDto envelope, object failure, CancellationToken cancellationToken)
    {
        var rollback = await JobHandlerSupport.TryRunRollbackAsync(envelope.Payload, cancellationToken);
        JsonObject payload = JsonSerializer.SerializeToNode(failure) as JsonObject ?? new JsonObject();
        payload["rollback_attempted"] = rollback.Attempted;
        payload["rollback_exit_code"] = rollback.ExitCode;
        payload["rollback_stdout"] = rollback.StdOut;
        payload["rollback_stderr"] = rollback.StdErr;
        return ("failed", 1, payload);
    }
}

/// <summary>
/// <c>set_agent_policy</c>: applies the signed agent policy (run_command, download origins, package signatures, inventory schedule). The
/// command itself is authenticated by the pinned trust root, so the policy is "signed server policy". Versions only increase.
/// </summary>
public sealed class AgentPolicyHandler : IJobHandler
{
    private readonly AgentPolicyStore _store;

    public AgentPolicyHandler(AgentPolicyStore store)
    {
        _store = store;
    }

    public string JobType => "set_agent_policy";

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        AgentPolicy? candidate;
        try
        {
            candidate = JsonSerializer.Deserialize<AgentPolicy>(JsonSerializer.Serialize(envelope.Payload));
        }
        catch (JsonException)
        {
            candidate = null;
        }

        if (candidate is null)
        {
            return Task.FromResult<(string, int, object?)>(("failed", 1, new { error = "policy payload is not valid" }));
        }

        if (!_store.TryApply(candidate, out string error))
        {
            return Task.FromResult<(string, int, object?)>(("failed", 1, new { error, current_version = _store.Current.Version }));
        }

        AgentPolicy applied = _store.Current;
        return Task.FromResult<(string, int, object?)>(("success", 0, new
        {
            applied = true,
            version = applied.Version,
            run_command_enabled = applied.RunCommand.Enabled,
            run_command_allowlist_count = applied.RunCommand.AllowlistSha256.Count,
            download_origins = applied.DownloadOrigins,
            require_package_signature = applied.RequirePackageSignature,
        }));
    }
}
