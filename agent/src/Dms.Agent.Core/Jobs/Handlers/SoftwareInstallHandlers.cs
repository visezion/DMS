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

/// <summary>
/// After an uninstaller reported success: checks with the package's detection that the app is really gone. Some uninstallers (Mozilla's
/// helper.exe) hand the work to a background copy and return at once, and on a lab PC Firefox stayed installed although winget reported
/// "Successfully uninstalled". So the check waits a while, and an app that is still there makes the job fail instead of counting as removed.
/// </summary>
public static class UninstallVerification
{
    public const string StillInstalledCode = "still_installed";

    public const string StillInstalledMessage = "The uninstaller reported success, but the app is still on the PC.";

    public static readonly TimeSpan DefaultTimeout = TimeSpan.FromMinutes(2);

    /// <summary>True when the detection no longer finds the app within <paramref name="timeout"/>, or when the job has no detection to check.</summary>
    public static async Task<bool> WaitUntilRemovedAsync(
        Dictionary<string, object?> payload, TimeSpan timeout, CancellationToken cancellationToken,
        Func<Dictionary<string, object?>, bool>? stillDetected = null, TimeSpan? interval = null)
    {
        if (!PolicyApplyHandler.HasDetection(payload))
        {
            return true;
        }
        stillDetected ??= PolicyApplyHandler.EvaluateDetection;
        DateTime until = DateTime.UtcNow + timeout;
        while (true)
        {
            if (!stillDetected(payload))
            {
                return true;
            }
            if (DateTime.UtcNow >= until)
            {
                return false;
            }
            await Task.Delay(interval ?? TimeSpan.FromSeconds(5), cancellationToken);
        }
    }
}

public sealed class WingetInstallHandler : IJobHandler
{
    public string JobType => "install_package";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        WingetCommand.Options? options = WingetCommand.Parse(envelope.Payload, out string problem);
        if (options is null)
        {
            return ("failed", 1, new { error = problem, error_code = "invalid_request" });
        }

        bool hasDetection = PolicyApplyHandler.HasDetection(envelope.Payload);
        if (hasDetection && PolicyApplyHandler.EvaluateDetection(envelope.Payload))
        {
            return ("success", 0, new { skipped = true, already_installed = true, reason = "detection_precheck_matched" });
        }

        string? winget = WingetCommand.Resolve();
        if (winget is null)
        {
            return ("failed", 1, new { error = WingetCommand.NotFoundMessage, error_code = WingetCommand.NotFoundCode });
        }

        WingetCommand.RunEnvironment environment = WingetCommand.StartEnvironment(winget);
        var result = await ProcessRunner.RunAsync(winget, WingetCommand.InstallArguments(options), cancellationToken, environment.WorkingDirectory, environment.PathPrefix);

        bool detected = !hasDetection || PolicyApplyHandler.EvaluateDetection(envelope.Payload);
        string status = InstallerExitCodes.IsWingetInstallSuccess(result.ExitCode) && detected ? "success" : "failed";
        if (status == "failed")
        {
            var rollback = await JobHandlerSupport.TryRunRollbackAsync(envelope.Payload, cancellationToken);
            return ("failed", result.ExitCode, new { result.StdOut, result.StdErr, skipped = false, detection_ok = detected, winget_path = winget, scope = options.Scope, version = options.Version, rollback_attempted = rollback.Attempted, rollback_exit_code = rollback.ExitCode, rollback_stdout = rollback.StdOut, rollback_stderr = rollback.StdErr });
        }
        return (status, result.ExitCode, new { result.StdOut, result.StdErr, skipped = false, detection_ok = detected, winget_path = winget, scope = options.Scope, version = options.Version, already_installed = result.ExitCode == InstallerExitCodes.WingetAlreadyInstalled, reboot_required = InstallerExitCodes.RequiresRestart(result.ExitCode) });
    }
}

public sealed class WingetUninstallHandler : IJobHandler
{
    public string JobType => "uninstall_package";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        WingetCommand.Options? options = WingetCommand.Parse(envelope.Payload, out string problem);
        if (options is null)
        {
            return ("failed", 1, new { error = problem, error_code = "invalid_request" });
        }
        string? winget = WingetCommand.Resolve();
        if (winget is null)
        {
            return ("failed", 1, new { error = WingetCommand.NotFoundMessage, error_code = WingetCommand.NotFoundCode });
        }

        WingetCommand.RunEnvironment environment = WingetCommand.StartEnvironment(winget);
        var result = await ProcessRunner.RunAsync(winget, WingetCommand.UninstallArguments(options), cancellationToken, environment.WorkingDirectory, environment.PathPrefix);

        // "No installed package found" means the app is already gone, which is what an uninstall wants.
        bool alreadyAbsent = result.ExitCode == InstallerExitCodes.WingetNoPackageFound;
        string status = InstallerExitCodes.IsWingetSuccess(result.ExitCode) || alreadyAbsent ? "success" : "failed";
        if (status == "success" && !await UninstallVerification.WaitUntilRemovedAsync(envelope.Payload, UninstallVerification.DefaultTimeout, cancellationToken))
        {
            return ("failed", result.ExitCode, new { result.StdOut, result.StdErr, winget_path = winget, error_code = UninstallVerification.StillInstalledCode, error = UninstallVerification.StillInstalledMessage });
        }
        return (status, result.ExitCode, new { result.StdOut, result.StdErr, winget_path = winget, scope = options.Scope, already_absent = alreadyAbsent, verified_removed = PolicyApplyHandler.HasDetection(envelope.Payload), reboot_required = InstallerExitCodes.RequiresRestart(result.ExitCode) });
    }
}

public sealed class MsiInstallHandler : IJobHandler
{
    public string JobType => "install_msi";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        string path = envelope.Payload.TryGetValue("path", out var pathObj) ? pathObj?.ToString() ?? string.Empty : string.Empty;
        string downloadUrl = envelope.Payload.TryGetValue("download_url", out var downloadObj) ? downloadObj?.ToString() ?? string.Empty : string.Empty;
        string expectedSha256 = envelope.Payload.TryGetValue("sha256", out var shaObj) ? shaObj?.ToString() ?? string.Empty : string.Empty;
        string fileName = envelope.Payload.TryGetValue("file_name", out var fileObj) ? fileObj?.ToString() ?? "package.msi" : "package.msi";
        string logPath = envelope.Payload.TryGetValue("log_path", out var logObj) ? logObj?.ToString() ?? "C:\\ProgramData\\DMS\\Logs\\msi.log" : "C:\\ProgramData\\DMS\\Logs\\msi.log";
        string msiArgs = envelope.Payload.TryGetValue("msi_args", out var argsObj) ? argsObj?.ToString() ?? "/qn /norestart" : "/qn /norestart";
        bool hasDetection = PolicyApplyHandler.HasDetection(envelope.Payload);
        if (hasDetection && PolicyApplyHandler.EvaluateDetection(envelope.Payload))
        {
            return ("success", 0, new { skipped = true, already_installed = true, reason = "detection_precheck_matched" });
        }

        string sha256 = string.Empty;
        bool downloadedArtifact = false;
        bool keepArtifact = envelope.Payload.TryGetValue("keep_artifact", out var keepObj)
            && bool.TryParse(keepObj?.ToString(), out var keepParsed)
            && keepParsed;
        if (string.IsNullOrWhiteSpace(path) && !string.IsNullOrWhiteSpace(downloadUrl))
        {
            var downloaded = await ProcessRunner.DownloadArtifactAsync(downloadUrl, fileName, expectedSha256, cancellationToken, envelope.Payload);
            path = downloaded.Path;
            sha256 = downloaded.Sha256;
            downloadedArtifact = true;
        }

        if (string.IsNullOrWhiteSpace(path) || !File.Exists(path))
        {
            return ("failed", 1, new { error = "path missing and download_url missing/failed" });
        }

        string args = $"/i \"{path}\" {msiArgs} /L*v \"{logPath}\"";
        var result = await ProcessRunner.RunAsync("msiexec", args, cancellationToken);
        bool detected = !hasDetection || PolicyApplyHandler.EvaluateDetection(envelope.Payload);
        string status = InstallerExitCodes.IsSuccess(result.ExitCode) && detected ? "success" : "failed";
        if (status == "failed")
        {
            var rollback = await JobHandlerSupport.TryRunRollbackAsync(envelope.Payload, cancellationToken);
            return (status, result.ExitCode, new { result.StdOut, result.StdErr, logPath, path, sha256, skipped = false, detection_ok = detected, rollback_attempted = rollback.Attempted, rollback_exit_code = rollback.ExitCode, rollback_stdout = rollback.StdOut, rollback_stderr = rollback.StdErr });
        }

        bool artifactRemoved = false;
        if (downloadedArtifact && !keepArtifact)
        {
            artifactRemoved = JobHandlerSupport.TryRemoveDownloadedArtifact(path);
        }

        return (status, result.ExitCode, new { result.StdOut, result.StdErr, logPath, path, sha256, skipped = false, detection_ok = detected, downloaded_artifact_removed = artifactRemoved, reboot_required = InstallerExitCodes.RequiresRestart(result.ExitCode) });
    }
}

public sealed class MsiUninstallHandler : IJobHandler
{
    public string JobType => "uninstall_msi";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        if (!envelope.Payload.TryGetValue("product_code", out var productCodeObj) || productCodeObj is null)
        {
            return ("failed", 1, new { error = "product_code missing" });
        }

        string productCode = productCodeObj.ToString() ?? string.Empty;
        if (string.IsNullOrWhiteSpace(productCode))
        {
            return ("failed", 1, new { error = "product_code empty" });
        }

        string msiArgs = envelope.Payload.TryGetValue("msi_args", out var argsObj) ? argsObj?.ToString() ?? "/qn /norestart" : "/qn /norestart";
        string args = $"/x \"{productCode}\" {msiArgs}";
        var result = await ProcessRunner.RunAsync("msiexec", args, cancellationToken);
        string status = InstallerExitCodes.IsSuccess(result.ExitCode) ? "success" : "failed";
        if (status == "success" && !await UninstallVerification.WaitUntilRemovedAsync(envelope.Payload, UninstallVerification.DefaultTimeout, cancellationToken))
        {
            return ("failed", result.ExitCode, new { result.StdOut, result.StdErr, product_code = productCode, error_code = UninstallVerification.StillInstalledCode, error = UninstallVerification.StillInstalledMessage });
        }
        return (status, result.ExitCode, new { result.StdOut, result.StdErr, product_code = productCode });
    }
}

public sealed class ExeInstallHandler : IJobHandler
{
    public string JobType => "install_exe";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        string path = envelope.Payload.TryGetValue("path", out var pathObj) ? pathObj?.ToString() ?? string.Empty : string.Empty;
        string downloadUrl = envelope.Payload.TryGetValue("download_url", out var downloadObj) ? downloadObj?.ToString() ?? string.Empty : string.Empty;
        string expectedSha256 = envelope.Payload.TryGetValue("sha256", out var shaObj) ? shaObj?.ToString() ?? string.Empty : string.Empty;
        string fileName = envelope.Payload.TryGetValue("file_name", out var fileObj) ? fileObj?.ToString() ?? "package.exe" : "package.exe";
        string args = envelope.Payload.TryGetValue("silent_args", out var argsObj) ? argsObj?.ToString() ?? "/S" : "/S";
        bool hasDetection = PolicyApplyHandler.HasDetection(envelope.Payload);
        if (hasDetection && PolicyApplyHandler.EvaluateDetection(envelope.Payload))
        {
            return ("success", 0, new { skipped = true, already_installed = true, reason = "detection_precheck_matched" });
        }

        string sha256 = string.Empty;
        bool downloadedArtifact = false;
        bool keepArtifact = envelope.Payload.TryGetValue("keep_artifact", out var keepObj)
            && bool.TryParse(keepObj?.ToString(), out var keepParsed)
            && keepParsed;
        if (string.IsNullOrWhiteSpace(path) && !string.IsNullOrWhiteSpace(downloadUrl))
        {
            var downloaded = await ProcessRunner.DownloadArtifactAsync(downloadUrl, fileName, expectedSha256, cancellationToken, envelope.Payload);
            path = downloaded.Path;
            sha256 = downloaded.Sha256;
            downloadedArtifact = true;
        }

        if (string.IsNullOrWhiteSpace(path))
        {
            return ("failed", 1, new { error = "path missing and download_url missing/failed" });
        }

        bool looksLikeFilesystemPath =
            Path.IsPathRooted(path)
            || path.Contains(Path.DirectorySeparatorChar)
            || path.Contains(Path.AltDirectorySeparatorChar);

        if (looksLikeFilesystemPath)
        {
            if (!File.Exists(path))
            {
                return ("failed", 1, new { error = "installer path not found", path });
            }
        }
        else
        {
            bool existsOnPath = await ProcessRunner.CommandExistsAsync(path, cancellationToken);
            if (!existsOnPath)
            {
                return ("failed", 1, new { error = "installer executable not found in PATH", path });
            }
        }

        var result = await ProcessRunner.RunAsync(path, args, cancellationToken);
        bool detected = !hasDetection || PolicyApplyHandler.EvaluateDetection(envelope.Payload);
        string status = InstallerExitCodes.IsSuccess(result.ExitCode) && detected ? "success" : "failed";
        if (status == "failed")
        {
            var rollback = await JobHandlerSupport.TryRunRollbackAsync(envelope.Payload, cancellationToken);
            return (status, result.ExitCode, new { result.StdOut, result.StdErr, path, sha256, skipped = false, detection_ok = detected, rollback_attempted = rollback.Attempted, rollback_exit_code = rollback.ExitCode, rollback_stdout = rollback.StdOut, rollback_stderr = rollback.StdErr });
        }

        bool artifactRemoved = false;
        if (downloadedArtifact && !keepArtifact)
        {
            artifactRemoved = JobHandlerSupport.TryRemoveDownloadedArtifact(path);
        }

        return (status, result.ExitCode, new { result.StdOut, result.StdErr, path, sha256, skipped = false, detection_ok = detected, downloaded_artifact_removed = artifactRemoved, reboot_required = InstallerExitCodes.RequiresRestart(result.ExitCode) });
    }
}

public sealed class ExeUninstallHandler : IJobHandler
{
    public string JobType => "uninstall_exe";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        if (!envelope.Payload.TryGetValue("command", out var commandObj) || commandObj is null)
        {
            return ("failed", 1, new { error = "command missing" });
        }

        string command = commandObj.ToString() ?? string.Empty;
        if (string.IsNullOrWhiteSpace(command))
        {
            return ("failed", 1, new { error = "command empty" });
        }

        bool agentUninstall = envelope.Payload.TryGetValue("agent_uninstall", out var uninstallObj)
            && uninstallObj is not null
            && bool.TryParse(uninstallObj.ToString(), out bool uninstallParsed)
            && uninstallParsed;
        if (agentUninstall)
        {
            var auth = AgentUninstallAuthorization.Validate(envelope.Payload);
            if (!auth.Allowed)
            {
                return ("failed", 1, new { error = auth.Error ?? "agent uninstall blocked", authorization = auth.Details });
            }
        }

        var result = await ProcessRunner.RunAsync("cmd.exe", $"/c {command}", cancellationToken);
        string status = InstallerExitCodes.IsSuccess(result.ExitCode) ? "success" : "failed";
        if (status == "success" && !agentUninstall && !await UninstallVerification.WaitUntilRemovedAsync(envelope.Payload, UninstallVerification.DefaultTimeout, cancellationToken))
        {
            return ("failed", result.ExitCode, new { result.StdOut, result.StdErr, command, error_code = UninstallVerification.StillInstalledCode, error = UninstallVerification.StillInstalledMessage });
        }
        return (status, result.ExitCode, new { result.StdOut, result.StdErr, command });
    }
}

public sealed class CustomInstallHandler : IJobHandler
{
    public string JobType => "install_custom";

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        // Backward-compatible alias for custom installers using the EXE flow.
        return new ExeInstallHandler().ExecuteAsync(envelope, cancellationToken);
    }
}

public sealed class ArchiveInstallHandler : IJobHandler
{
    public string JobType => "install_archive";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        string downloadUrl = envelope.Payload.TryGetValue("download_url", out var downloadObj) ? downloadObj?.ToString() ?? string.Empty : string.Empty;
        string expectedSha256 = envelope.Payload.TryGetValue("sha256", out var shaObj) ? shaObj?.ToString() ?? string.Empty : string.Empty;
        string fileName = envelope.Payload.TryGetValue("file_name", out var fileObj) ? fileObj?.ToString() ?? "package.zip" : "package.zip";
        string extractTo = envelope.Payload.TryGetValue("extract_to", out var extractObj) ? extractObj?.ToString() ?? string.Empty : string.Empty;
        string postInstallCommand = envelope.Payload.TryGetValue("post_install_command", out var postObj) ? postObj?.ToString() ?? string.Empty : string.Empty;
        bool stripTopLevel = envelope.Payload.TryGetValue("strip_top_level", out var stripObj)
            && bool.TryParse(stripObj?.ToString(), out var stripParsed)
            && stripParsed;
        bool cleanTarget = envelope.Payload.TryGetValue("clean_target", out var cleanObj)
            && bool.TryParse(cleanObj?.ToString(), out var cleanParsed)
            && cleanParsed;
        bool keepArtifact = envelope.Payload.TryGetValue("keep_artifact", out var keepObj)
            && bool.TryParse(keepObj?.ToString(), out var keepParsed)
            && keepParsed;
        bool hasDetection = PolicyApplyHandler.HasDetection(envelope.Payload);
        if (hasDetection && PolicyApplyHandler.EvaluateDetection(envelope.Payload))
        {
            return ("success", 0, new { skipped = true, already_installed = true, reason = "detection_precheck_matched" });
        }

        if (string.IsNullOrWhiteSpace(downloadUrl))
        {
            return ("failed", 1, new { error = "download_url missing" });
        }
        if (string.IsNullOrWhiteSpace(extractTo))
        {
            return ("failed", 1, new { error = "extract_to missing" });
        }

        string archivePath = string.Empty;
        string sha256 = string.Empty;
        bool downloadedArtifact = false;
        try
        {
            var downloaded = await ProcessRunner.DownloadArtifactAsync(downloadUrl, fileName, expectedSha256, cancellationToken, envelope.Payload);
            archivePath = downloaded.Path;
            sha256 = downloaded.Sha256;
            downloadedArtifact = true;

            string extension = Path.GetExtension(archivePath).Trim().ToLowerInvariant();
            if (extension != ".zip")
            {
                return ("failed", 1, new { error = "unsupported archive format; only .zip is supported", archivePath });
            }

            string targetDirectory = extractTo;
            if (cleanTarget && Directory.Exists(targetDirectory))
            {
                Directory.Delete(targetDirectory, true);
            }
            Directory.CreateDirectory(targetDirectory);

            string tempExtractDirectory = Path.Combine(Path.GetTempPath(), "dms-archive-extract-" + Guid.NewGuid().ToString("N"));
            Directory.CreateDirectory(tempExtractDirectory);
            ZipFile.ExtractToDirectory(archivePath, tempExtractDirectory, true);

            string sourceDirectory = tempExtractDirectory;
            if (stripTopLevel)
            {
                var dirs = Directory.GetDirectories(tempExtractDirectory);
                var files = Directory.GetFiles(tempExtractDirectory);
                if (dirs.Length == 1 && files.Length == 0)
                {
                    sourceDirectory = dirs[0];
                }
            }

            CopyDirectoryContents(sourceDirectory, targetDirectory);
            TryDeleteDirectory(tempExtractDirectory);

            int postExitCode = 0;
            string postStdOut = string.Empty;
            string postStdErr = string.Empty;
            if (!string.IsNullOrWhiteSpace(postInstallCommand))
            {
                var post = await ProcessRunner.RunShellCommandAsync(postInstallCommand, cancellationToken);
                postExitCode = post.ExitCode;
                postStdOut = post.StdOut;
                postStdErr = post.StdErr;
                if (!InstallerExitCodes.IsSuccess(postExitCode))
                {
                    return ("failed", postExitCode, new
                    {
                        error = "post_install_command failed",
                        post_install_exit_code = postExitCode,
                        post_install_stdout = postStdOut,
                        post_install_stderr = postStdErr,
                        extract_to = targetDirectory,
                        archive_path = archivePath,
                        sha256,
                    });
                }
            }

            bool detected = !hasDetection || PolicyApplyHandler.EvaluateDetection(envelope.Payload);
            if (!detected)
            {
                return ("failed", 2, new
                {
                    error = "detection check failed after archive install",
                    extract_to = targetDirectory,
                    archive_path = archivePath,
                    sha256,
                });
            }

            bool artifactRemoved = false;
            if (downloadedArtifact && !keepArtifact)
            {
                artifactRemoved = JobHandlerSupport.TryRemoveDownloadedArtifact(archivePath);
            }

            return ("success", 0, new
            {
                extract_to = targetDirectory,
                archive_path = archivePath,
                sha256,
                strip_top_level = stripTopLevel,
                clean_target = cleanTarget,
                downloaded_artifact_removed = artifactRemoved,
                post_install_exit_code = postExitCode,
                post_install_stdout = postStdOut,
                post_install_stderr = postStdErr,
                skipped = false,
                detection_ok = true,
            });
        }
        catch (Exception ex)
        {
            return ("failed", 1, new
            {
                error = ex.Message,
                archive_path = archivePath,
                sha256,
            });
        }
    }

    private static void CopyDirectoryContents(string sourceDirectory, string destinationDirectory)
    {
        foreach (string dirPath in Directory.GetDirectories(sourceDirectory, "*", SearchOption.AllDirectories))
        {
            string relative = Path.GetRelativePath(sourceDirectory, dirPath);
            string targetDir = Path.Combine(destinationDirectory, relative);
            Directory.CreateDirectory(targetDir);
        }

        foreach (string filePath in Directory.GetFiles(sourceDirectory, "*", SearchOption.AllDirectories))
        {
            string relative = Path.GetRelativePath(sourceDirectory, filePath);
            string targetFile = Path.Combine(destinationDirectory, relative);
            string? parent = Path.GetDirectoryName(targetFile);
            if (!string.IsNullOrWhiteSpace(parent))
            {
                Directory.CreateDirectory(parent);
            }
            File.Copy(filePath, targetFile, true);
        }
    }

    private static void TryDeleteDirectory(string path)
    {
        try
        {
            if (!string.IsNullOrWhiteSpace(path) && Directory.Exists(path))
            {
                Directory.Delete(path, true);
            }
        }
        catch
        {
            // Ignore non-critical cleanup errors.
        }
    }
}

public sealed class ArchiveUninstallHandler : IJobHandler
{
    public string JobType => "uninstall_archive";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        string removePath = envelope.Payload.TryGetValue("remove_path", out var removeObj) ? removeObj?.ToString() ?? string.Empty : string.Empty;
        string uninstallCommand = envelope.Payload.TryGetValue("command", out var commandObj) ? commandObj?.ToString() ?? string.Empty : string.Empty;

        if (string.IsNullOrWhiteSpace(removePath) && string.IsNullOrWhiteSpace(uninstallCommand))
        {
            return ("failed", 1, new { error = "remove_path or command required" });
        }

        bool removed = false;
        string removeError = string.Empty;
        if (!string.IsNullOrWhiteSpace(removePath))
        {
            try
            {
                if (Directory.Exists(removePath))
                {
                    Directory.Delete(removePath, true);
                    removed = true;
                }
                else if (File.Exists(removePath))
                {
                    File.Delete(removePath);
                    removed = true;
                }
            }
            catch (Exception ex)
            {
                removeError = ex.Message;
            }
        }

        int commandExitCode = 0;
        string commandStdOut = string.Empty;
        string commandStdErr = string.Empty;
        if (!string.IsNullOrWhiteSpace(uninstallCommand))
        {
            var commandResult = await ProcessRunner.RunShellCommandAsync(uninstallCommand, cancellationToken);
            commandExitCode = commandResult.ExitCode;
            commandStdOut = commandResult.StdOut;
            commandStdErr = commandResult.StdErr;
            if (!InstallerExitCodes.IsSuccess(commandExitCode))
            {
                return ("failed", commandExitCode, new
                {
                    error = "uninstall command failed",
                    command = uninstallCommand,
                    remove_path = removePath,
                    remove_error = removeError,
                    removed,
                    command_stdout = commandStdOut,
                    command_stderr = commandStdErr,
                });
            }
        }

        if (!string.IsNullOrWhiteSpace(removePath) && !removed && string.IsNullOrWhiteSpace(removeError))
        {
            removeError = "path not found";
        }

        bool success = string.IsNullOrWhiteSpace(removeError) || string.Equals(removeError, "path not found", StringComparison.OrdinalIgnoreCase);
        return (success ? "success" : "failed", success ? 0 : 1, new
        {
            command = uninstallCommand,
            remove_path = removePath,
            removed,
            remove_error = removeError,
            command_stdout = commandStdOut,
            command_stderr = commandStdErr,
        });
    }
}

public sealed class SoftwareInventoryReconcileHandler : IJobHandler
{
    public string JobType => "reconcile_software_inventory";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        var inventory = await JobHandlerSupport.CollectDeepSoftwareInventoryAsync(cancellationToken);
        return ("success", 0, new
        {
            inventory,
            source = "agent_reconcile",
        });
    }
}
