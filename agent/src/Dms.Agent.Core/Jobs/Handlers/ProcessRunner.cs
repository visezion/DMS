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

internal static class ProcessRunner
{
    private const int MinDownloadTimeoutMinutes = 120;
    private const int MaxDownloadTimeoutMinutes = 400;

    /// <summary>
    /// A token that, when cancelled, ends (with everything it started) the processes that <see cref="RunAsync"/> starts in the current flow.
    /// The maintenance orchestrator offers it for the task it runs: a maintenance window that closes, or an operator who cancels it, must not leave
    /// an installer running into the restart. It is deliberately separate from the cancellation token of the call, which also fires when the
    /// service stops (an installer that is already running is left to finish then, as it always was).
    /// </summary>
    internal static readonly AsyncLocal<CancellationToken> KillOnCancel = new();

    private static void TryKillTree(Process process)
    {
        try
        {
            process.Kill(entireProcessTree: true);
        }
        catch (Exception)
        {
            // Already gone, or not ours any more.
        }
    }

    public static Task<(int ExitCode, string StdOut, string StdErr)> RunAsync(string fileName, string arguments, CancellationToken cancellationToken) =>
        RunAsync(fileName, arguments, cancellationToken, null, null);

    /// <summary>
    /// Like <see cref="RunAsync(string, string, CancellationToken)"/>, started in <paramref name="workingDirectory"/> (when given) and with
    /// <paramref name="pathPrefix"/> put in front of PATH for this process only (Windows also searches PATH for the DLLs a program loads).
    /// </summary>
    public static async Task<(int ExitCode, string StdOut, string StdErr)> RunAsync(string fileName, string arguments, CancellationToken cancellationToken, string? workingDirectory, string? pathPrefix)
    {
        var startInfo = new ProcessStartInfo
        {
            FileName = fileName,
            Arguments = arguments,
            RedirectStandardOutput = true,
            RedirectStandardError = true,
            // A closed stdin: tools that end with "Press Enter to Continue" (CiTool without --json) must never wait on an inherited input.
            RedirectStandardInput = true,
            UseShellExecute = false,
            CreateNoWindow = true,
        };
        if (!string.IsNullOrEmpty(workingDirectory) && Directory.Exists(workingDirectory))
        {
            startInfo.WorkingDirectory = workingDirectory;
        }
        if (!string.IsNullOrEmpty(pathPrefix))
        {
            startInfo.Environment["PATH"] = pathPrefix + ";" + (Environment.GetEnvironmentVariable("PATH") ?? string.Empty);
        }

        using var process = new Process { StartInfo = startInfo };

        process.Start();
        process.StandardInput.Close();
        CancellationToken kill = KillOnCancel.Value;
        using CancellationTokenRegistration killRegistration = kill.CanBeCanceled ? kill.Register(() => TryKillTree(process)) : default;
        // Both pipes are drained at the same time: reading one to the end first deadlocks when the child fills the other
        // pipe's buffer (about 4 KB to 64 KB, e.g. DISM, msiexec or PowerShell writing many errors) and then waits for it.
        Task<string> stdoutTask = process.StandardOutput.ReadToEndAsync(cancellationToken);
        Task<string> stderrTask = process.StandardError.ReadToEndAsync(cancellationToken);
        await Task.WhenAll(stdoutTask, stderrTask);
        await process.WaitForExitAsync(cancellationToken);
        return (process.ExitCode, await stdoutTask, await stderrTask);
    }

    /// <summary>Exit code reported when a policy command is stopped because its time limit passed (same value as GNU timeout).</summary>
    internal const int PolicyCommandTimedOutExitCode = 124;

    /// <summary>
    /// Like <see cref="RunAsync"/>, but the process (and every process it started) is killed when <paramref name="timeout"/> passes.
    /// A policy command runs as SYSTEM, so one that never ends must not hold the job pipeline or the device forever.
    /// Output written until then is returned and the exit code is <see cref="PolicyCommandTimedOutExitCode"/>.
    /// </summary>
    public static async Task<(int ExitCode, string StdOut, string StdErr)> RunWithTimeoutAsync(string fileName, string arguments, TimeSpan timeout, CancellationToken cancellationToken)
    {
        using var process = new Process
        {
            StartInfo = new ProcessStartInfo
            {
                FileName = fileName,
                Arguments = arguments,
                RedirectStandardOutput = true,
                RedirectStandardError = true,
                RedirectStandardInput = true,
                UseShellExecute = false,
                CreateNoWindow = true,
            }
        };

        process.Start();
        process.StandardInput.Close();
        CancellationToken kill = KillOnCancel.Value;
        using CancellationTokenRegistration killRegistration = kill.CanBeCanceled ? kill.Register(() => TryKillTree(process)) : default;
        using var timeoutSource = new CancellationTokenSource(timeout);
        using var linked = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken, timeoutSource.Token);
        Task<string> stdoutTask = process.StandardOutput.ReadToEndAsync();
        Task<string> stderrTask = process.StandardError.ReadToEndAsync();
        try
        {
            await process.WaitForExitAsync(linked.Token);
        }
        catch (OperationCanceledException)
        {
            TryKillTree(process);
            await Task.WhenAny(Task.WhenAll(stdoutTask, stderrTask), Task.Delay(TimeSpan.FromSeconds(10)));
            if (timeoutSource.IsCancellationRequested && !cancellationToken.IsCancellationRequested)
            {
                string partial = stdoutTask.IsCompletedSuccessfully ? stdoutTask.Result : string.Empty;
                return (PolicyCommandTimedOutExitCode, partial, $"command timed out after {(int)timeout.TotalSeconds} seconds and was stopped (process tree killed)");
            }

            throw;
        }

        return (process.ExitCode, await stdoutTask, await stderrTask);
    }

    /// <summary>
    /// Downloads an artifact under the security rules of the agent: a SHA-256 is mandatory (an empty value is refused, not skipped), the
    /// URL must be on the configured DMS server origin or on an origin of the signed policy, redirects are re-checked, and an Ed25519 package
    /// signature (<c>package_signature</c> in the payload) is verified when present (required when the signed policy says so).
    /// </summary>
    public static async Task<(string Path, string Sha256)> DownloadArtifactAsync(
        string downloadUrl,
        string fileName,
        string expectedSha256,
        CancellationToken cancellationToken,
        IReadOnlyDictionary<string, object?>? payload = null)
    {
        string programData = Environment.GetEnvironmentVariable("ProgramData") ?? @"C:\ProgramData";
        string root = Path.Combine(programData, "DMS", "Packages", DateTime.UtcNow.ToString("yyyyMMddHHmmss"));
        Directory.CreateDirectory(root);

        string safeName = string.IsNullOrWhiteSpace(fileName) ? "package.bin" : Path.GetFileName(fileName);
        string artifactPath = Path.Combine(root, safeName);
        string? signature = payload is not null && payload.TryGetValue("package_signature", out var sigObj) ? sigObj?.ToString() : null;
        ArtifactFetcher.Result fetched = await new ArtifactFetcher(AgentSecurityContext.Current)
            .DownloadAsync(downloadUrl, artifactPath, expectedSha256, safeName, signature, agentUpdate: false, cancellationToken);
        return (fetched.Path, fetched.Sha256);
    }

    public static HttpClient CreateArtifactDownloadHttpClient()
    {
        int timeoutMinutes = MinDownloadTimeoutMinutes;
        string? configured = Environment.GetEnvironmentVariable("DMS_DOWNLOAD_TIMEOUT_MINUTES");
        if (!string.IsNullOrWhiteSpace(configured) && int.TryParse(configured, out int parsed))
        {
            timeoutMinutes = Math.Clamp(parsed, MinDownloadTimeoutMinutes, MaxDownloadTimeoutMinutes);
        }

        return new HttpClient
        {
            Timeout = TimeSpan.FromMinutes(timeoutMinutes),
        };
    }

    public static Task<(int ExitCode, string StdOut, string StdErr)> RunShellCommandAsync(string command, CancellationToken cancellationToken)
    {
        if (RuntimeInformation.IsOSPlatform(OSPlatform.Windows))
        {
            return RunAsync("cmd.exe", $"/c {command}", cancellationToken);
        }
        if (RuntimeInformation.IsOSPlatform(OSPlatform.OSX))
        {
            return RunAsync("/bin/zsh", $"-lc \"{command.Replace("\"", "\\\"")}\"", cancellationToken);
        }
        return RunAsync("/bin/bash", $"-lc \"{command.Replace("\"", "\\\"")}\"", cancellationToken);
    }

    public static Task<(int ExitCode, string StdOut, string StdErr)> RunPolicyCommandAsync(string command, CancellationToken cancellationToken, TimeSpan? timeout = null)
    {
        if (!RuntimeInformation.IsOSPlatform(OSPlatform.Windows))
        {
            return timeout is { } limit
                ? RunWithTimeoutAsync("/bin/bash", $"-lc \"{command.Replace("\"", "\\\"")}\"", limit, cancellationToken)
                : RunShellCommandAsync(command, cancellationToken);
        }

        string fileName = "cmd.exe";
        string arguments = $"/c {command}";
        if (TrySplitCommand(command, out var splitFile, out var splitArgs) && IsPowerShellExecutable(splitFile))
        {
            fileName = splitFile;
            arguments = splitArgs;
        }

        return timeout is { } windowsLimit
            ? RunWithTimeoutAsync(fileName, arguments, windowsLimit, cancellationToken)
            : RunAsync(fileName, arguments, cancellationToken);
    }

    public static string EscapeForSchtasksTaskRun(string command)
    {
        if (string.IsNullOrEmpty(command))
        {
            return string.Empty;
        }

        // Normalize any quote-escapes so /TR receives exactly one backslash before embedded quotes.
        string normalized = Regex.Replace(command, "\\\\+\"", "\\\"");

        // Keep escaping idempotent to support payloads that already escaped embedded quotes.
        return Regex.Replace(normalized, "(?<!\\\\)\"", "\\\"");
    }

    private static bool IsPowerShellExecutable(string fileName)
    {
        string exe = Path.GetFileName(fileName).Trim();
        return exe.Equals("powershell.exe", StringComparison.OrdinalIgnoreCase)
            || exe.Equals("pwsh.exe", StringComparison.OrdinalIgnoreCase)
            || exe.Equals("powershell", StringComparison.OrdinalIgnoreCase)
            || exe.Equals("pwsh", StringComparison.OrdinalIgnoreCase);
    }

    private static bool TrySplitCommand(string command, out string fileName, out string arguments)
    {
        fileName = string.Empty;
        arguments = string.Empty;
        if (string.IsNullOrWhiteSpace(command))
        {
            return false;
        }

        string text = command.Trim();
        if (text.StartsWith('"'))
        {
            int endQuote = text.IndexOf('"', 1);
            if (endQuote <= 1)
            {
                return false;
            }

            fileName = text[1..endQuote];
            arguments = text[(endQuote + 1)..].TrimStart();
            return !string.IsNullOrWhiteSpace(fileName);
        }

        int firstSpace = text.IndexOf(' ');
        if (firstSpace < 0)
        {
            fileName = text;
            return true;
        }

        fileName = text[..firstSpace];
        arguments = text[(firstSpace + 1)..];
        return !string.IsNullOrWhiteSpace(fileName);
    }

    public static async Task<bool> CommandExistsAsync(string command, CancellationToken cancellationToken)
    {
        if (RuntimeInformation.IsOSPlatform(OSPlatform.Windows))
        {
            var r = await RunAsync("where", command, cancellationToken);
            return r.ExitCode == 0;
        }

        var linuxResult = await RunAsync("/bin/bash", $"-lc \"command -v {command}\"", cancellationToken);
        return linuxResult.ExitCode == 0;
    }
}
